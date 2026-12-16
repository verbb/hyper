<?php
namespace verbb\hyper\content;

use verbb\hyper\content\locators\MatrixNestedFieldLocator;
use verbb\hyper\content\locators\NeoNestedFieldLocator;
use verbb\hyper\content\locators\SuperTableNestedFieldLocator;
use verbb\hyper\content\locators\VizyNestedFieldLocator;
use verbb\hyper\fields\HyperField;

use Craft;
use craft\base\FieldInterface;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\Db;
use craft\helpers\Json;

use yii\db\Connection;
use yii\db\Expression;

use Generator;
use RuntimeException;

class ElementContentStore
{
    // Static Methods
    // =========================================================================

    public static function decodeStored(mixed $stored): mixed
    {
        if ($stored === null || $stored === '') {
            return null;
        }

        if (is_string($stored)) {
            return Json::decodeIfJson($stored) ?? $stored;
        }

        return $stored;
    }

    /**
     * Iterate a query's rows in pages ordered by its `id` column, which the query must select.
     *
     * @internal
     */
    public static function eachRowById(Query $query, Connection $db, int $batchSize = 100): Generator
    {
        // MySQL buffers a whole result set in PHP memory, which each() can't avoid. Paging keeps large
        // content scans, such as migrations and relation rebuilds, within the memory limit.
        $after = 0;

        do {
            $rows = (clone $query)
                ->andWhere(['>', 'id', $after])
                ->orderBy(['id' => SORT_ASC])
                ->limit($batchSize)
                ->all($db);

            foreach ($rows as $row) {
                $after = (int)$row['id'];

                yield $row;
            }
        } while (count($rows) === $batchSize);
    }


    // Properties
    // =========================================================================

    private Connection $_db;
    private bool $_includeClearedValues;
    private ?RawContent $_rawContent = null;


    // Public Methods
    // =========================================================================

    /**
     * Content transforms skip empty top-level values. Relation reconciliation opts in
     * to visiting cleared values too, as they can still have stale relation rows.
     */
    public function __construct(?Connection $db = null, bool $includeClearedValues = false)
    {
        $this->_db = $db ?? Craft::$app->getDb();
        $this->_includeClearedValues = $includeClearedValues;
    }

    public function findLayoutUids(FieldInterface $field): array
    {
        $uids = [];

        foreach (Craft::$app->getFields()->getAllLayouts() as $layout) {
            // One field can have several independently stored occurrences in a layout.
            foreach ($layout->getCustomFieldElements() as $fieldLayoutField) {
                if ($fieldLayoutField->getFieldUid() === $field->uid) {
                    $uids[] = $fieldLayoutField->uid;
                }
            }
        }

        return array_values(array_unique($uids));
    }

    public function eachFieldValue(
        FieldInterface $field,
        callable $callback,
        ?ModifyOptions $options = null,
    ): ModifyResult {
        return $this->_eachFieldValue($field, $callback, $options, true);
    }

    /**
     * Visits only the values without a durable element owner (embedded raw content and Vizy nodes), in the
     * same order as `eachFieldValue()`. Callers that ignore durable values skip scanning every owner row.
     *
     * @internal
     */
    public function eachNonDurableFieldValue(
        FieldInterface $field,
        callable $callback,
        ?ModifyOptions $options = null,
    ): ModifyResult {
        return $this->_eachFieldValue($field, $callback, $options, false);
    }

    public function eachTopLevelValue(
        FieldInterface $field,
        callable $callback,
        ?ModifyOptions $options = null,
    ): ModifyResult {
        $options ??= new ModifyOptions(includeNested: false);

        return $this->eachFieldValue($field, $callback, $options);
    }

    public function saveRow(int $rowId, array $content, ?string $sourceContent = null): void
    {
        $this->_db->transaction(function() use ($rowId, $content, $sourceContent): void {
            // A transform operates on a snapshot of the entire JSON row. Lock and
            // compare before replacing it so a later edit cannot be silently lost.
            $current = $this->_db->createCommand('SELECT [[content]] FROM {{%elements_sites}} WHERE [[id]] = :id FOR UPDATE', [':id' => $rowId])->queryScalar();

            if ($current === false || ($sourceContent !== null && $current !== $sourceContent)) {
                throw new RuntimeException("Content changed concurrently at row {$rowId}.");
            }

            // Associative decoding collapses {} and numeric-keyed objects to arrays.
            // Preserve those shapes wherever the migration did not change a value.
            $value = is_string($current) ? RawJson::preserve($current, $content) : $content;
            Db::update('{{%elements_sites}}', [
                'content' => $content ? new Expression(':content', [':content' => RawJson::encode($value)]) : null,
            ], ['id' => $rowId], db: $this->_db);
            $this->_rawContent ??= new RawContent();
            $this->_rawContent->invalidateAfterCommit($this->_db);
        });
    }


    // Private Methods
    // =========================================================================

    private function _eachFieldValue(
        FieldInterface $field,
        callable $callback,
        ?ModifyOptions $options,
        bool $includeDurable,
    ): ModifyResult {
        $options ??= new ModifyOptions();
        $options = $this->_withExpandedElementIds($field, $options);
        $result = new ModifyResult();

        // Top-level values always belong to a durable owner
        if ($includeDurable) {
            foreach ($this->findLayoutUids($field) as $layoutUid) {
                $this->_eachTopLevelValueForLayoutUid($field, $layoutUid, $callback, $options, $result);
            }
        }

        if ($options->includeNested) {
            $this->_eachEmbeddedValue($field, $callback, $options, $result);

            $finder = new NestedFieldPlacementFinder($this);

            foreach ($finder->findPlacements($field) as $placement) {
                $isVizy = $placement->locator instanceof VizyNestedFieldLocator;

                if ($isVizy && method_exists(Craft::$app->getPlugins()->getPlugin('vizy')?->getContent() ?? new \stdClass(), 'getRawContentAdapter')) {
                    continue;
                }

                // Matrix, Neo and Super Table values belong to a durable owner (see `_eachNestedValueForPlacement()`)
                if (!$includeDurable && !$isVizy) {
                    continue;
                }

                $this->_eachNestedValueForPlacement($field, $placement, $callback, $options, $result);
            }
        }

        return $result;
    }

    private function _eachEmbeddedValue(FieldInterface $field, callable $callback, ModifyOptions $options, ModifyResult $result): void
    {
        $content = \verbb\hyper\Hyper::$plugin->getContent();
        $map = $content->captureFieldLocations($field->uid);
        $run = function() use ($content, $map, $callback, $options, $result): void {
            $changed = $content->modifyFieldValues($map, function(mixed $raw, array $context) use ($callback, $options, $result): array {
                $parent = [];
                $ref = new ContentRef(
                    rowId: $context['rowId'],
                    elementId: $context['elementId'],
                    siteId: $context['siteId'],
                    layoutUid: $context['rootPlacementUid'],
                    jsonPath: Json::encode($context['path']),
                    value: $raw,
                    parentContent: $parent,
                    hasDurableOwner: false,
                );
                $result->matched++;

                if (!$callback($ref, $options, $result)) {
                    return Change::unchanged();
                }

                if ($options->dryRun) {
                    $result->wouldModify++;
                }

                return Change::replace($ref->value);
            }, ['db' => $this->_db, 'dryRun' => $options->dryRun, 'elementIds' => $options->elementIds,
                'contentContains' => $options->contentContains]);
            $result->modified += $changed['modified'];
        };

        // Legacy store callers did not have to open a transaction. Preserve that
        // convenience while the raw API itself keeps explicit transaction ownership.
        if ($options->dryRun || $this->_db->getTransaction()?->getIsActive()) {
            $run();
        } else {
            $this->_db->transaction($run);
        }
    }

    private function _eachTopLevelValueForLayoutUid(
        FieldInterface $field,
        string $layoutUid,
        callable $callback,
        ModifyOptions $options,
        ModifyResult $result,
    ): void {
        // A stored JSON null extracts as SQL NULL on PostgreSQL, so cleared values
        // are matched by the presence of their key instead.
        $hasValue = $this->_includeClearedValues
            ? $this->_jsonKeyExistsSql($layoutUid)
            : $this->_db->getQueryBuilder()->jsonExtract('content', [$layoutUid]) . ' IS NOT NULL';

        $query = (new Query())
            ->select(['content', 'id', 'elementId', 'siteId'])
            ->from('{{%elements_sites}}')
            ->where([
                'and',
                ['not', ['content' => null]],
                $hasValue,
            ]);

        $this->_applyContentQueryFilters($query, $options);

        if (!$options->includeNested) {
            $this->_excludeNestedElements($query, $field);
        }

        foreach (self::eachRowById($query, $this->_db) as $row) {
            if (!Json::isJsonObject($row['content'])) {
                continue;
            }

            $elementContent = Json::decode($row['content']) ?? [];

            if (!array_key_exists($layoutUid, $elementContent)) {
                continue;
            }

            $fieldContent = &$elementContent[$layoutUid];

            if (!$this->_includeClearedValues && ($fieldContent === null || $fieldContent === '')) {
                continue;
            }

            $result->matched++;

            $ref = new ContentRef(
                rowId: (int)$row['id'],
                elementId: (int)$row['elementId'],
                siteId: (int)$row['siteId'],
                layoutUid: $layoutUid,
                jsonPath: $layoutUid,
                value: $fieldContent,
                parentContent: $elementContent,
            );

            $changed = $callback($ref, $options, $result);

            if (!$changed) {
                continue;
            }

            if ($options->dryRun) {
                $result->wouldModify++;

                continue;
            }

            $elementContent[$layoutUid] = $ref->value;
            $this->saveRow((int)$row['id'], $elementContent, $row['content']);
            $result->modified++;
        }
    }

    private function _eachNestedValueForPlacement(
        FieldInterface $field,
        NestedFieldPlacement $placement,
        callable $callback,
        ModifyOptions $options,
        ModifyResult $result,
    ): void {
        $hostLayoutUid = $placement->hostLayoutUid;
        $sql = $this->_db->getQueryBuilder()->jsonExtract('content', [$hostLayoutUid]);

        $query = (new Query())
            ->select(['content', 'id', 'elementId', 'siteId'])
            ->from('{{%elements_sites}}')
            ->where([
                'and',
                ['not', ['content' => null]],
                $sql . ' IS NOT NULL',
            ]);

        $this->_applyContentQueryFilters($query, $options);

        foreach (self::eachRowById($query, $this->_db) as $row) {
            if (!Json::isJsonObject($row['content'])) {
                continue;
            }

            $elementContent = Json::decode($row['content']) ?? [];
            $hostStored = &$elementContent[$hostLayoutUid];

            if ($hostStored === null || $hostStored === '') {
                continue;
            }

            $hostWasEncoded = is_string($hostStored);

            if ($hostWasEncoded) {
                $hostValue = self::decodeStored($hostStored);

                if (!is_array($hostValue)) {
                    continue;
                }

                $hostStored = $hostValue;
            } else {
                $hostValue = &$hostStored;
            }

            $locations = $placement->locator->locateInHostValue(
                $hostValue,
                $placement->targetFieldHandle,
                $hostLayoutUid,
            );

            if (!$locations) {
                continue;
            }

            $rowChanged = false;

            foreach ($locations as $location) {
                $result->matched++;

                $ref = new ContentRef(
                    rowId: (int)$row['id'],
                    elementId: (int)$row['elementId'],
                    siteId: (int)$row['siteId'],
                    layoutUid: $hostLayoutUid,
                    jsonPath: $location->jsonPath,
                    value: $location->value,
                    parentContent: $elementContent,
                    hasDurableOwner: !($placement->locator instanceof VizyNestedFieldLocator),
                );

                $changed = $callback($ref, $options, $result);

                if (!$changed) {
                    continue;
                }

                if ($options->dryRun) {
                    $result->wouldModify++;

                    continue;
                }

                $rowChanged = true;
            }

            if (!$rowChanged) {
                continue;
            }

            // Preserve the host field storage contract (Vizy stores an encoded string).
            $originalHost = Json::decode($row['content'])[$hostLayoutUid];
            $elementContent[$hostLayoutUid] = $hostWasEncoded ? RawJson::encode(RawJson::preserve($originalHost, $hostValue)) : $hostValue;
            $this->saveRow((int)$row['id'], $elementContent, $row['content']);
            $result->modified++;
        }
    }

    private function _applyContentQueryFilters(Query $query, ModifyOptions $options): void
    {
        if ($options->elementIds !== null) {
            $query->andWhere(['elementId' => $options->elementIds]);
        }

        if ($options->contentContains !== null && $options->contentContains !== '') {
            $query->andWhere([
                'like',
                new Expression('CAST([[content]] AS ' . ($this->_db->getDriverName() === 'pgsql' ? 'TEXT' : 'CHAR') . ')'),
                $options->contentContains,
            ]);
        }
    }

    private function _excludeNestedElements(Query $query, FieldInterface $field): void
    {
        if (!$field instanceof HyperField) {
            return;
        }

        // Matrix entries and Neo and Super Table blocks are elements with their own content,
        // so their values are found alongside top-level ones. Skip those owned by such a field.
        $hostFieldIds = [];

        foreach ((new NestedFieldPlacementFinder($this))->findPlacements($field) as $placement) {
            $table = match (true) {
                $placement->locator instanceof MatrixNestedFieldLocator => '{{%entries}}',
                $placement->locator instanceof NeoNestedFieldLocator => '{{%neoblocks}}',
                $placement->locator instanceof SuperTableNestedFieldLocator => '{{%supertableblocks}}',
                default => null,
            };

            if ($table) {
                $hostFieldIds[$table][] = $placement->hostField->id;
            }
        }

        $joinIndex = 0;

        foreach ($hostFieldIds as $table => $fieldIds) {
            if ($this->_db->getTableSchema($table) === null) {
                continue;
            }

            // An anti-join checks each row by primary key. A `NOT IN` subquery would be rebuilt for every page of
            // the scan, reading all of the host fields' nested entries or blocks each time. The joined table only
            // exposes `nestedId`, so the scan's unqualified column names stay unambiguous.
            $alias = 'nested' . $joinIndex++;

            $query
                ->leftJoin([$alias => (new Query())
                    ->select(['nestedId' => 'id'])
                    ->from($table)
                    ->where(['fieldId' => array_values(array_unique($fieldIds))]),
                ], "[[$alias.nestedId]] = {{%elements_sites}}.[[elementId]]")
                ->andWhere(["$alias.nestedId" => null]);
        }
    }

    private function _jsonKeyExistsSql(string $key): string
    {
        $column = $this->_db->quoteColumnName('content');

        // Unlike Craft's jsonExtract(), these operators keep a JSON null as a JSON value.
        if ($this->_db->getDriverName() === 'pgsql') {
            return sprintf('(%s #> %s) IS NOT NULL', $column, $this->_db->quoteValue(sprintf('{"%s"}', $key)));
        }

        return sprintf('JSON_EXTRACT(%s, %s) IS NOT NULL', $column, $this->_db->quoteValue(sprintf('$."%s"', $key)));
    }

    private function _withExpandedElementIds(FieldInterface $field, ModifyOptions $options): ModifyOptions
    {
        if (!$options->elementIds || !$options->includeNested || !$field instanceof HyperField) {
            return $options;
        }

        // Matrix entries, Neo blocks and Content Blocks record their owner in Craft's `elements_owners`
        // table on every site. Follow it level by level, so rows nested in other rows and rows that
        // only exist on another site are included, until a level adds nothing new. Drafts, revisions
        // and trashed rows stay out, as the previous Matrix-only expansion left them out.
        $expanded = array_fill_keys(array_map('intval', $options->elementIds), true);
        $ownerIds = array_keys($expanded);
        $added = false;

        while ($ownerIds) {
            $nestedIds = (new Query())
                ->select(['owners.elementId'])
                ->distinct()
                ->from(['owners' => Table::ELEMENTS_OWNERS])
                ->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[owners.elementId]]')
                ->where([
                    'owners.ownerId' => $ownerIds,
                    'elements.draftId' => null,
                    'elements.revisionId' => null,
                    'elements.dateDeleted' => null,
                ])
                ->column($this->_db);
            $ownerIds = [];

            foreach ($nestedIds as $nestedId) {
                $nestedId = (int)$nestedId;

                if (!isset($expanded[$nestedId])) {
                    $expanded[$nestedId] = true;
                    $ownerIds[] = $nestedId;
                    $added = true;
                }
            }
        }

        if (!$added) {
            return $options;
        }

        $expandedOptions = clone $options;
        $expandedOptions->elementIds = array_keys($expanded);

        return $expandedOptions;
    }
}
