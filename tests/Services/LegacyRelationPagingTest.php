<?php

declare(strict_types=1);

use craft\db\Migration;
use craft\db\Query;
use craft\helpers\Json;
use Tests\Support\Fixtures\HyperFixtureFactory as F;
use Tests\Support\Performance\QueryProfiler;
use verbb\hyper\migrations\LegacyContentRelationRebuilder;
use verbb\hyper\records\LinkRelation;

it('rebuilds legacy rows across pages as row-by-row indexing did', function() {
    $field = F::hyperField();
    $section = F::entrySection($field);
    $targets = [F::plainEntry($section, 'Paged target one'), F::plainEntry($section, 'Paged target two'), F::plainEntry($section, 'Paged target three')];
    $first = F::plainEntry($section, 'Paged owner one');
    $second = F::plainEntry($section, 'Paged owner two');
    $skipped = F::plainEntry($section, 'Paged owner skipped');
    $table = '{{%hyper_test_legacy_paged}}';
    $column = sprintf('field_%s%s', $field->handle, $field->columnSuffix ? '_' . $field->columnSuffix : '');
    $migration = new class () extends Migration {
        public function safeUp(): bool
        {
            return true;
        }

        public function safeDown(): bool
        {
            return true;
        }
    };
    $value = fn(int $index) => Json::encode([F::entryLinkPayload($targets[$index], 'Paged ' . $index)]);
    $relation = fn(int $ownerId, int $siteId, int $sortOrder) => [
        'fieldId' => $field->id,
        'ownerId' => $ownerId,
        'ownerSiteId' => $siteId,
        'sortOrder' => $sortOrder,
        'linkTypeHandle' => 'stale',
        'targetId' => $targets[0]->id,
        'targetSiteId' => $siteId,
        'targetType' => get_class($targets[0]),
    ];

    $migration->createTable($table, [
        'id' => $migration->primaryKey(),
        'elementId' => $migration->integer()->notNull(),
        'siteId' => $migration->integer()->notNull(),
        $column => $migration->text(),
    ]);
    Craft::$app->db->getSchema()->refresh();

    try {
        $db = Craft::$app->db;
        // Stale rows: the first owner's is replaced; the skipped owner's stays, since its legacy value isn't an array.
        $db->createCommand()->insert(LinkRelation::tableName(), $relation($first->id, $first->siteId, 5))->execute();
        $db->createCommand()->insert(LinkRelation::tableName(), $relation($skipped->id, $skipped->siteId, 7))->execute();

        // Page one: both owners, then rows whose owners don't exist.
        $rows = [[$first->id, $first->siteId, $value(0)], [$second->id, $second->siteId, $value(0)]];

        for ($i = 0; $i < 98; $i++) {
            $rows[] = [2000000000 + $i, $first->siteId, $value(1)];
        }

        // Page two: a later row for each owner wins, within the page and across pages.
        $rows[] = [$first->id, $first->siteId, $value(2)];
        $rows[] = [$second->id, $second->siteId, $value(0)];
        $rows[] = [$second->id, $second->siteId, $value(1)];
        $rows[] = [$skipped->id, $skipped->siteId, Json::encode('not links')];
        $db->createCommand()->batchInsert($table, ['elementId', 'siteId', $column], $rows)->execute();

        // Warm the schema so the profile counts only the rebuild's own statements.
        $db->getSchema()->getTableSchemas();
        $synced = null;
        $profile = QueryProfiler::profile(function() use ($field, &$synced): int {
            return $synced = (new LegacyContentRelationRebuilder())->rebuild($field);
        });
        $count = static fn(string $pattern): int => array_sum(array_filter(
            $profile['patterns'],
            static fn(string $sql): bool => (bool)preg_match($pattern, $sql),
            ARRAY_FILTER_USE_KEY,
        ));

        // Each page checks its owners and writes its relations once, whatever the page's row count.
        expect($synced)->toBe(5)
            ->and($count('/^DELETE FROM \S*hyper_links/i'))->toBe(2)
            ->and($profile['queries'])->toBeLessThan(30);

        $read = fn(int $ownerId) => (new Query())
            ->select(['sortOrder', 'linkTypeHandle', 'targetId'])
            ->from(LinkRelation::tableName())
            ->where(['fieldId' => $field->id, 'ownerId' => $ownerId])
            ->orderBy(['sortOrder' => SORT_ASC])
            ->all();

        expect(array_map(fn(array $row) => (int)$row['targetId'], $read($first->id)))->toBe([$targets[2]->id])
            ->and(array_map(fn(array $row) => (int)$row['targetId'], $read($second->id)))->toBe([$targets[1]->id])
            ->and($read($skipped->id))->toHaveCount(1)
            ->and($read($skipped->id)[0]['linkTypeHandle'])->toBe('stale');
    } finally {
        $migration->dropTableIfExists($table);
        Craft::$app->db->getSchema()->refresh();
    }
});
