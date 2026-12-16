<?php
namespace verbb\hyper\base;

use verbb\hyper\Hyper;
use verbb\hyper\elements\conditions\ElementLinkCondition;
use verbb\hyper\fields\HyperField;
use verbb\hyper\fieldlayoutelements\LinkField;
use verbb\hyper\links\Entry as EntryLink;
use verbb\hyper\models\LinkInstance;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\base\conditions\ConditionInterface;
use craft\elements\Asset;
use craft\elements\Category;
use craft\elements\Entry;
use craft\elements\conditions\ElementConditionInterface;
use craft\elements\db\ElementQueryInterface;
use craft\helpers\Cp;
use craft\helpers\ElementHelper;
use craft\helpers\StringHelper;

use ReflectionMethod;

abstract class ElementLink extends Link implements ElementLinkInterface
{
    // Static Methods
    // =========================================================================

    public static function defaultSelectionLabel(): string
    {
        return Craft::t('app', 'Choose');
    }

    public static function supportsBulkCreation(): bool
    {
        return true;
    }

    public static function bulkCreationMode(): ?string
    {
        return 'elements';
    }

    public static function supportsUriSelectorCriteria(): bool
    {
        return true;
    }

    public static function supportsSourceUriFiltering(): bool
    {
        return false;
    }

    public static function limitSourcesLabel(): string
    {
        return Craft::t('hyper', 'Limit Sources with URIs');
    }

    public static function createCondition(): ElementConditionInterface
    {
        return Craft::createObject(ElementLinkCondition::class, [
            static::class,
            ['targetElementType' => static::elementType()],
        ]);
    }

    /**
     * Whether this link type finds its destination with Hyper's own query and status rules, which don't
     * depend on the link. A custom type that overrides modifyElementQuery() or normalizeElementStatus() can
     * read its own values or allow statuses Hyper's check rejects, so each of its links keeps its own lookup.
     *
     * @internal
     */
    public static function usesHyperElementQuery(): bool
    {
        if (!isset(self::$_hyperElementQueries[static::class])) {
            self::$_hyperElementQueries[static::class] = true;

            foreach (['modifyElementQuery', 'normalizeElementStatus'] as $method) {
                $declaringClass = (new ReflectionMethod(static::class, $method))->getDeclaringClass()->getName();

                if (!in_array($declaringClass, [self::class, EntryLink::class], true)) {
                    self::$_hyperElementQueries[static::class] = false;
                }
            }
        }

        return self::$_hyperElementQueries[static::class];
    }


    // Abstract Methods
    // =========================================================================

    abstract public static function elementType(): string;


    // Properties
    // =========================================================================

    public ?int $linkSiteId = null;
    public string|array|null $sources = '*';
    public ?string $selectionLabel = null;
    public bool $showSiteMenu = true;
    public bool $allowElementsWithoutUri = false;
    public bool $limitSourcesToSectionsWithUri = false;

    private ?ElementInterface $_element = null;
    private ?string $_unresolvedKey = null;
    private array|null|ElementConditionInterface $_selectionCondition = null;
    private static array $_hyperElementQueries = [];


    // Public Methods
    // =========================================================================

    public function __construct($config = [])
    {
        // These were previously template-only variables, not saved link type settings.
        unset($config['applyUriCriteria'], $config['showAllowElementsWithoutUri']);

        parent::__construct($config);
    }

    public function count(): int|bool
    {
        return $this->isEmpty() ? false : true;
    }

    public function toInstance(): LinkInstance
    {
        $instance = parent::toInstance();
        $instance->linkSiteId = $this->linkSiteId;

        return $instance;
    }

    public function clearContentState(): void
    {
        parent::clearContentState();

        $this->linkSiteId = null;
        $this->_element = null;
        $this->_unresolvedKey = null;
    }

    public function setAttributes($values, $safeOnly = true): void
    {
        // Protect against invalid values for some link types. This can happen due to migrations gone wrong
        // https://github.com/verbb/hyper/issues/10
        // Omitted selections are unchanged during a partial label/attribute update.
        if (array_key_exists('linkValue', $values)) {
            $linkValue = $values['linkValue'];

            // Element selects submit an array even though a link has one target.
            if (!is_array($linkValue)) {
                $linkValue = [$linkValue];
            }

            foreach ($linkValue as $key => $value) {
                if (is_string($value)) {
                    $linkValue[$key] = (int)$value ?: null;
                }
            }

            $linkValue = array_values(array_filter($linkValue, static fn(mixed $value): bool => $value !== null && $value !== ''));
            $values['linkValue'] = $linkValue === [] ? null : $linkValue;
        }

        $previousTargetId = $this->_getLinkTargetId();

        parent::setAttributes($values, $safeOnly);

        if ($this->_getLinkTargetId() !== $previousTargetId) {
            $this->_element = null;
        }
    }

    public function getInputConfig(): array
    {
        $values = parent::getInputConfig();
        $values['linkSiteId'] = $this->linkSiteId;

        return $values;
    }

    public function getSettingsConfig(): array
    {
        $values = parent::getSettingsConfig();
        $values['sources'] = $this->sources;
        $values['selectionLabel'] = $this->selectionLabel;
        $values['showSiteMenu'] = $this->showSiteMenu;
        $values['allowElementsWithoutUri'] = $this->allowElementsWithoutUri;
        $values['limitSourcesToSectionsWithUri'] = $this->limitSourcesToSectionsWithUri;

        // Persist only when rules exist — empty builders stay out of project config.
        if ($selectionCondition = $this->getSelectionCondition()) {
            $values['selectionCondition'] = $selectionCondition->getConfig();
        }

        return $values;
    }

    public function getSerializedValues(): array
    {
        $values = parent::getSerializedValues();
        $values['linkSiteId'] = $this->linkSiteId;

        return $values;
    }

    public function getSettingsHtmlVariables(): array
    {
        $variables = parent::getSettingsHtmlVariables();

        /** @var ElementInterface|string $elementType */
        $elementType = static::elementType();
        $variables['lowerElementType'] = $elementType::lowerDisplayName();
        $variables['pluralElementType'] = $elementType::pluralLowerDisplayName();
        $variables['showAllowElementsWithoutUri'] = static::supportsUriSelectorCriteria();
        $variables['showLimitSourcesToSectionsWithUri'] = static::supportsSourceUriFiltering();
        $variables['selectionCondition'] = $this->getSelectionConditionBuilderHtml();

        return $variables;
    }

    public function getSelectionCondition(): ?ElementConditionInterface
    {
        if ($this->_selectionCondition !== null && !$this->_selectionCondition instanceof ConditionInterface) {
            $condition = Craft::$app->getConditions()->createCondition($this->_selectionCondition);

            if (!empty($condition->getConditionRules())) {
                $this->_selectionCondition = $condition;
            } else {
                $this->_selectionCondition = null;
            }
        }

        return $this->_selectionCondition;
    }

    public function setSelectionCondition(mixed $condition): void
    {
        if ($condition instanceof ConditionInterface && !$condition->getConditionRules()) {
            $condition = null;
        }

        // Defer instantiation until getSelectionCondition() — same as BaseRelationField.
        $this->_selectionCondition = $condition;
    }

    public function supportsSelectionCondition(): bool
    {
        return $this->createSelectionCondition() !== null;
    }

    public function getSelectionConditionConfig(): ?array
    {
        $condition = $this->getSelectionCondition();

        return $condition ? $condition->getConfig() : null;
    }

    /**
     * Returns the element that dynamic selectable condition rules such as `{{ authorId }}` are
     * rendered against, like the reference element Craft's relation fields pass to their modal.
     */
    public function getSelectionReferenceElement(): ?ElementInterface
    {
        $owner = $this->getOwner();

        // Nested links are transient, so Craft's element index can't load them by ID.
        while ($owner instanceof Link) {
            $owner = $owner->getOwner();
        }

        return $owner;
    }

    /**
     * Returns the site the element modal opens on. Without it Craft falls back to the CP page's
     * site, which differs from the owner's site in a slideout switched to another site.
     */
    public function getSelectionSiteId(): int
    {
        return $this->ownerSiteId ?? $this->getOwner()?->siteId ?? Craft::$app->getSites()->getCurrentSite()->id;
    }

    public function getInputHtmlVariables(LinkField $layoutField, HyperField $field): array
    {
        $variables = parent::getInputHtmlVariables($layoutField, $field);

        /** @var ElementInterface|string $elementType */
        $elementType = static::elementType();
        $variables['lowerElementType'] = $elementType::lowerDisplayName();
        $variables['pluralElementType'] = $elementType::pluralLowerDisplayName();
        $variables['applyUriCriteria'] = !$this->allowElementsWithoutUri && static::supportsUriSelectorCriteria();

        return $variables;
    }

    public function getSourceOptions(): array
    {
        $options = [];

        $sources = Craft::$app->getElementSources()->getSources(static::elementType(), 'modal');

        foreach ($sources as $source) {
            if (isset($source['heading'])) {
                continue;
            }

            if ($this->shouldLimitSourcesToElementsWithUri() && !$this->_sourceKeyHasElementUris($source['key'])) {
                continue;
            }

            $options[] = [
                'label' => $source['label'],
                'value' => $source['key'],
            ];
        }

        // Sort alphabetically by label
        usort($options, function($a, $b) {
            return strcmp($a['label'], $b['label']);
        });

        return $options;
    }

    public function getAvailableSources(): string|array|null
    {
        $sources = $this->sources;

        if ($this->shouldLimitSourcesToElementsWithUri()) {
            if ($sources === '*') {
                $sources = array_column($this->getSourceOptions(), 'value') ?: ['-1'];
            } elseif (is_array($sources)) {
                $sources = array_values(array_filter($sources, fn(string $key): bool => $this->_sourceKeyHasElementUris($key))) ?: ['-1'];
            }
        }

        // Modal sources are unrestricted in Craft. Use the viewable index sources
        // without changing the selector's modal context or its configured sources.
        if ($this->_hasViewableQuery() && !Craft::$app->getRequest()->getIsConsoleRequest()) {
            $elementType = static::elementType();

            if ($sources === '*' || $sources === null) {
                $sources = array_column(Craft::$app->getElementSources()->getSources($elementType, 'index'), 'key');
            } else {
                $sources = array_values(array_filter((array)$sources, fn(string $key): bool => ElementHelper::findSource($elementType, $key, 'index') !== null));
            }

            return $sources ?: ['-1'];
        }

        return $sources;
    }

    public function getInputCriteria(): array
    {
        // Craft's element index uses this site when the modal has no site menu, and
        // `modalSettings.defaultSiteId` when it does, like Craft's relation fields.
        $criteria = ['status' => null, 'siteId' => $this->getSelectionSiteId()];

        if (!$this->allowElementsWithoutUri && static::supportsUriSelectorCriteria()) {
            $criteria['uri'] = ':notempty:';
        }

        // Craft calls this criterion "editable", but it enforces view permissions,
        // including peer entries/assets within an otherwise viewable source.
        if ($this->_hasViewableQuery()) {
            $criteria['editable'] = true;
        }

        return $criteria;
    }

    public function shouldLimitSourcesToElementsWithUri(): bool
    {
        if ($this->allowElementsWithoutUri || !static::supportsUriSelectorCriteria() || !static::supportsSourceUriFiltering()) {
            return false;
        }

        return $this->limitSourcesToSectionsWithUri;
    }

    public function getElements(): array
    {
        // The editor must show the same locale as rendering, including disabled
        // selections, without rewriting the stored array-shaped target value.
        $element = $this->getElement(null);

        return $element ? [$element] : [];
    }

    public function getElement(mixed $status = Element::STATUS_ENABLED): ?ElementInterface
    {
        $targetId = $this->_getLinkTargetId();

        if (!$targetId) {
            $this->_element = null;

            return null;
        }

        // A disabled or missing destination can become available after this fragment is cached.
        $elements = Craft::$app->getElements();
        $elements->collectCacheTags(["element::$targetId"]);

        if ($this->_element !== null && (int)$this->_element->id === $targetId) {
            // Recheck site + status on every hit — never trust a stale locale cache (A04).
            $wantedSiteId = $this->linkSiteId
                ?? $this->ownerSiteId
                ?? Craft::$app->getSites()->getCurrentSite()->id;

            if (
                (int)$this->_element->siteId === (int)$wantedSiteId
                && $this->_matchesElementStatus($this->_element, $status)
            ) {
                $elements->collectCacheInfoForElement($this->_element);

                return $this->_element;
            }

            $this->_element = null;
        }

        $this->_element = null;

        $resolutionSiteId = $this->linkSiteId
            ?? $this->ownerSiteId
            ?? Craft::$app->getSites()->getCurrentSite()->id;

        // Collections check isEmpty() on every first(), count() and url read. Remember a
        // disabled, expired or deleted destination so each read doesn't query again.
        $unresolvedKey = $targetId . ':' . $resolutionSiteId . ':' . json_encode($this->normalizeElementStatus($status));

        if ($this->_unresolvedKey === $unresolvedKey) {
            return null;
        }

        if ($element = $this->_getPrimedElement()) {
            if ($this->_matchesElementStatus($element, $status)) {
                $elements->collectCacheInfoForElement($element);

                return $this->_element = $element;
            }

            // The batch loads destinations for this site without a status filter, so a copy that
            // fails the status check is unavailable here, such as an expired, pending or disabled
            // entry. Querying for it again can't find it. Collections are cloned on every template
            // read, and the primed copy answers those reads too. Only the default status is answered
            // this way, because an explicit status can be worded differently by getStatus(). An element
            // being previewed passes Craft's status filter whatever its status, so it keeps the full lookup.
            if (
                $status === Element::STATUS_ENABLED
                && static::usesHyperElementQuery()
                && !$elements->getPlaceholderElement($targetId, (int)$element->siteId)
            ) {
                $this->_unresolvedKey = $unresolvedKey;

                return null;
            }
        }

        $element = Hyper::$plugin->getMultisiteLinks()->resolveElement(
            static::elementType(),
            $targetId,
            $resolutionSiteId ? (int)$resolutionSiteId : null,
            $status,
            fn(ElementQueryInterface $query, mixed $queryStatus) => $this->modifyElementQuery($query, $queryStatus),
        );

        if ($element) {
            $elements->collectCacheInfoForElement($element);
        } else {
            $this->_unresolvedKey = $unresolvedKey;
        }

        return $this->_element = $element;
    }

    public function hasElement(mixed $status = Element::STATUS_ENABLED): bool
    {
        return (bool)$this->getElement($status);
    }

    public function modifyElementQuery(ElementQueryInterface $query, mixed $status = Element::STATUS_ENABLED): void
    {

    }

    public function getLinkUrl(): ?string
    {
        if ($element = $this->getElement()) {
            return $element->getUrl();
        }

        return null;
    }

    public function getLinkText(): ?string
    {
        if ($this->linkText !== null && $this->linkText !== '') {
            return $this->linkText;
        }

        // Layout default (e.g. "Learn More") wins over element title when set.
        if (($default = $this->getLinkTextLayoutDefault()) !== null) {
            return $default;
        }

        if ($element = $this->getElement()) {
            return (string)$element;
        }

        return null;
    }


    public function getSelectionConditionBuilderHtml(): ?string
    {
        $selectionCondition = $this->getSelectionCondition() ?? $this->createSelectionCondition();

        if (!$selectionCondition) {
            return null;
        }

        /** @var ElementInterface|string $elementType */
        $elementType = static::elementType();

        // Unique id per link-type row — Hyper fields can have multiple Entry types.
        $handle = $this->handle ?: 'new';
        $selectionCondition->mainTag = 'div';
        $selectionCondition->id = 'selection-condition-' . StringHelper::toKebabCase($handle);
        $selectionCondition->name = 'selectionCondition';
        $selectionCondition->forProjectConfig = true;
        $selectionCondition->queryParams[] = 'site';

        return Cp::fieldHtml($selectionCondition->getBuilderHtml(), [
            'label' => Craft::t('app', 'Selectable {type} Condition', [
                'type' => $elementType::pluralDisplayName(),
            ]),
            'instructions' => StringHelper::upperCaseFirst(Craft::t('app', 'Only allow {type} to be selected if they match the following rules:', [
                'type' => $elementType::pluralLowerDisplayName(),
            ])),
        ]);
    }

    // Protected Methods
    // =========================================================================

    protected function createSelectionCondition(): ?ElementConditionInterface
    {
        return null;
    }

    protected function normalizeElementStatus(mixed $status): mixed
    {
        return $status;
    }

    protected function defineRules(): array
    {
        $rules = parent::defineRules();

        $rules[] = [['sources'], 'required', 'when' => function($model) {
            return $model->enabled;
        }];

        $rules[] = [['allowElementsWithoutUri', 'limitSourcesToSectionsWithUri'], 'boolean'];
        $rules[] = [['selectionCondition'], 'safe'];

        return $rules;
    }

    /**
     * Whether the element query's "editable" criterion and index sources follow view permissions.
     * User queries have neither, so the User link limits its own picker.
     */
    private function _hasViewableQuery(): bool
    {
        foreach ([Entry::class, Asset::class, Category::class] as $elementType) {
            if (is_a(static::elementType(), $elementType, true)) {
                return true;
            }
        }

        return false;
    }

    private function _sourceKeyHasElementUris(string $sourceKey): bool
    {
        if ($sourceKey === 'singles') {
            return true;
        }

        if (str_starts_with($sourceKey, 'section:')) {
            $section = Craft::$app->getEntries()->getSectionByUid(substr($sourceKey, 8));

            return !$section || self::_sectionHasUris($section);
        }

        if (str_starts_with($sourceKey, 'group:')) {
            $group = Craft::$app->getCategories()->getGroupByUid(substr($sourceKey, 8));

            return !$group || self::_groupHasUris($group);
        }

        // Unknown/custom sources — keep them visible.
        return true;
    }

    private static function _sectionHasUris(\craft\models\Section $section): bool
    {
        foreach ($section->getSiteSettings() as $siteSettings) {
            if ($siteSettings->hasUrls && trim((string)$siteSettings->uriFormat) !== '') {
                return true;
            }
        }

        return false;
    }

    private static function _groupHasUris(\craft\models\CategoryGroup $group): bool
    {
        foreach ($group->getSiteSettings() as $siteSettings) {
            if ($siteSettings->hasUrls && trim((string)$siteSettings->uriFormat) !== '') {
                return true;
            }
        }

        return false;
    }


    // Private Methods
    // =========================================================================

    private function _getLinkTargetId(): ?int
    {
        $linkValue = $this->linkValue;

        if (is_array($linkValue)) {
            return (int)($linkValue[0] ?? 0) ?: null;
        }

        return (int)$linkValue ?: null;
    }

    private function _getPrimedElement(): ?ElementInterface
    {
        $targetId = $this->_getLinkTargetId();

        if (!$targetId) {
            return null;
        }

        // Cache lookup must use the same destination as an uncached query.
        $siteId = $this->linkSiteId
            ?? $this->ownerSiteId
            ?? Craft::$app->getSites()->getCurrentSite()->id;
        // Craft's eager loader populates nested owners without the query batch event.
        $relations = Hyper::$plugin->getLinkRelations();
        $relations->primePendingOwners();

        // A type with its own query conditions only reads copies primed for owners, as it always has. Copies
        // loaded for the field input or Bulk Add skipped its conditions, so it keeps its own lookup there.
        return $relations->getPrimedElement($targetId, (int)$siteId, !static::usesHyperElementQuery());
    }

    private function _matchesElementStatus(ElementInterface $element, mixed $status): bool
    {
        $status = $this->normalizeElementStatus($status);

        if ($status === null) {
            return true;
        }

        if ($status === Element::STATUS_ENABLED) {
            return $element->enabled && $element->getEnabledForSite();
        }

        return $element->getStatus() === $status;
    }

}
