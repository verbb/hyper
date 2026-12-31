<?php
namespace verbb\hyper\fields;

use verbb\hyper\Hyper;
use verbb\hyper\base\ElementLink;
use verbb\hyper\base\Link;
use verbb\hyper\base\LinkInterface;
use verbb\hyper\base\LinkTypeSettings;
use verbb\hyper\gql\interfaces\LinkInterface as GqlLinkInterface;
use verbb\hyper\gql\resolvers\LinkedElement;
use verbb\hyper\helpers\CpInputContext;
use verbb\hyper\helpers\Plugin;
use verbb\hyper\helpers\StringHelper;
use verbb\hyper\integrations\HyperFieldMcp;
use verbb\hyper\integrations\McpInputSchemaFieldInterface;
use verbb\hyper\integrations\McpOutputFieldInterface;
use verbb\hyper\links as linkTypes;
use verbb\hyper\models\LinkCollection;
use verbb\hyper\models\LinkInstance;
use verbb\hyper\models\LinkTypeDefinition;
use verbb\hyper\records\LinkRelation;
use verbb\hyper\services\LinkFieldLifecycle;
use verbb\hyper\services\Links;
use verbb\hyper\services\LinkTypeConfigs;

use Craft;
use craft\base\EagerLoadingFieldInterface;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\base\Field;
use craft\base\FieldInterface;
use craft\base\MergeableFieldInterface;
use craft\base\PreviewableFieldInterface;
use craft\base\ThumbableFieldInterface;
use craft\db\Query;
use craft\db\QueryParam;
use craft\elements\db\ElementQueryInterface;
use craft\fields\conditions\EmptyFieldConditionRule;
use craft\fields\Matrix;
use craft\helpers\App;
use craft\helpers\ArrayHelper;
use craft\helpers\Cp;
use craft\helpers\Db;
use craft\helpers\Gql;
use craft\helpers\Html;
use craft\helpers\Json;
use craft\helpers\ProjectConfig;
use craft\mcp\McpOutputContext;
use craft\models\FieldLayout;
use craft\validators\ArrayValidator;
use craft\web\View;

use yii\db\ExpressionInterface;
use yii\db\Schema;

use Exception;
use Throwable;

use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;

class HyperField extends Field implements ThumbableFieldInterface, MergeableFieldInterface, PreviewableFieldInterface, EagerLoadingFieldInterface, McpOutputFieldInterface, McpInputSchemaFieldInterface
{
    // Static Methods
    // =========================================================================

    public static function displayName(): string
    {
        return Craft::t('hyper', 'Hyper');
    }

    public static function icon(): string
    {
        return '@verbb/hyper/icon-mask.svg';
    }

    public static function phpType(): string
    {
        return sprintf('\\%s|null', LinkCollection::class);
    }

    public static function normalizeViewMode(?string $mode): string
    {
        return match ($mode) {
            self::VIEW_MODE_CARDS => self::VIEW_MODE_CARDS,
            default => self::VIEW_MODE_BLOCKS,
        };
    }

    public static function normalizeEditorMode(?string $mode): string
    {
        // Deprecated in 3.0.0
        Craft::$app->getDeprecator()->log(static::class . '::normalizeEditorMode', 'Field `normalizeEditorMode()` has been deprecated. Use `normalizeViewMode()` instead.');

        return self::normalizeViewMode($mode);
    }

    public static function queryCondition(array $instances, mixed $value, array &$params): array|string|ExpressionInterface|false|null
    {
        $condition = parent::queryCondition($instances, $value, $params);
        $isEmptyParam = self::_parseEmptyQueryParam($value);

        if ($isEmptyParam === null || !is_array($condition)) {
            return $condition;
        }

        // A field cleared after its first save for a site stores `[]`, which Craft's default `:empty:` check (NULL or '') never matches.
        // Treat it as empty, like `isValueEmpty()` and Craft's relation fields, so queries and the empty condition rule agree.
        $valueSql = static::valueSql($instances);

        if ($isEmptyParam) {
            return ['or', $condition, [$valueSql => '[]']];
        }

        return ['and', $condition, ['not', [$valueSql => '[]']]];
    }

    private static function _preserveScalarLinkValues(array $values): array
    {
        foreach ($values as $key => $linkValues) {
            if (!is_array($linkValues)) {
                continue;
            }

            $type = $linkValues['type'] ?? null;

            if (!in_array($type, [linkTypes\Phone::class, linkTypes\Email::class], true)) {
                continue;
            }

            if (!array_key_exists('linkValue', $linkValues)) {
                continue;
            }

            $linkValue = $linkValues['linkValue'];

            if ($linkValue !== null && $linkValue !== '' && is_scalar($linkValue)) {
                $values[$key]['linkValue'] = (string)$linkValue;
            }
        }

        return $values;
    }

    /**
     * Returns the stored values an editor would search for. Element links store IDs and
     * Site links a site UID, so they have none.
     */
    private static function _linkValueKeywords(Link $link): array
    {
        if ($link->isElement() || $link instanceof linkTypes\Site) {
            return [];
        }

        $linkValue = $link->linkValue;

        // Embeds store their fetched provider data. Keep the entered URL and the title editors see on the card.
        if ($link instanceof linkTypes\Embed) {
            return is_array($linkValue) ? [$linkValue['url'] ?? null, $linkValue['title'] ?? null] : [$linkValue];
        }

        return [$linkValue];
    }

    /**
     * Returns true for an `:empty:` query param, false for `:notempty:` or `not :empty:`, and null for any other value, which keeps Craft's default handling.
     */
    private static function _parseEmptyQueryParam(mixed $value): ?bool
    {
        if (is_array($value) && isset($value['value'])) {
            $value = $value['value'];
        }

        $param = QueryParam::parse($value);

        if (count($param->values) !== 1 || !is_string($param->values[0])) {
            return null;
        }

        $isEmpty = match (strtolower(trim($param->values[0]))) {
            ':empty:' => true,
            ':notempty:', 'not :empty:' => false,
            default => null,
        };

        if ($isEmpty === null || $param->operator !== QueryParam::NOT) {
            return $isEmpty;
        }

        return !$isEmpty;
    }


    // Constants
    // =========================================================================

    public const VIEW_MODE_BLOCKS = 'blocks';
    public const VIEW_MODE_CARDS = 'cards';
    public const EDITOR_MODE_EXPANDED = self::VIEW_MODE_BLOCKS;
    public const EDITOR_MODE_CARDS = self::VIEW_MODE_CARDS;

    private const DEFERRED_INPUT_NAMESPACE = '__HYPER_INPUT_NAMESPACE__';


    // Properties
    // =========================================================================

    public ?string $defaultLinkType = 'url';
    public bool $newWindow = true;
    public bool $defaultNewWindow = false;
    public bool $multipleLinks = false;
    public ?int $minLinks = null;
    public ?int $maxLinks = null;
    public bool $enableBulkAdd = false;
    public bool $syncLinksAcrossSites = false;
    public ?int $fieldLayoutId = null;
    public array $migrationData = [];
    public string $viewMode = self::VIEW_MODE_BLOCKS;
    public string $linkTypeConfig = LinkTypeConfigs::DEFAULT_HANDLE;

    private bool $_isStatic = false;
    private array $_linkTypes = [];
    private array $_serializedLinkTypes = [];
    private ?array $_linkTypeFields = null;


    // Public Methods
    // =========================================================================

    public function __construct($config = [])
    {
        if (isset($config['linkTypes']) && $config['linkTypes'] === '') {
            $config['linkTypes'] = [];
        }

        // Legacy/malformed POST payloads may still send `types` instead of `linkTypes`.
        if (isset($config['types']) && !isset($config['linkTypes'])) {
            $config['linkTypes'] = $config['types'];
        }

        // Canonicalize stock handles from early v3 project config while preserving
        // author-owned custom handles. Keep defaultLinkType pointed at the renamed type.
        if (isset($config['linkTypes']) && is_array($config['linkTypes'])) {
            $originalLinkTypes = $config['linkTypes'];
            $config['linkTypes'] = LinkTypeConfigs::normalizeLegacyStockHandles($originalLinkTypes);

            foreach ($originalLinkTypes as $key => $original) {
                $normalized = $config['linkTypes'][$key] ?? null;

                if (
                    is_array($original) &&
                    is_array($normalized) &&
                    ($config['defaultLinkType'] ?? null) === ($original['handle'] ?? null) &&
                    isset($normalized['handle'])
                ) {
                    $config['defaultLinkType'] = $normalized['handle'];

                    break;
                }
            }
        }

        // Rename editorMode → viewMode (expanded → blocks).
        if (array_key_exists('editorMode', $config) && !array_key_exists('viewMode', $config)) {
            $config['viewMode'] = $config['editorMode'];
        }

        unset($config['columnType'], $config['types'], $config['applyPresetUid'], $config['editorMode']);

        if (array_key_exists('viewMode', $config)) {
            $config['viewMode'] = self::normalizeViewMode(
                is_string($config['viewMode']) ? $config['viewMode'] : null,
            );
        }

        // Fold the short-lived lightswitch settings into the single config selector.
        if (!array_key_exists('linkTypeConfig', $config)) {
            $isCustom = array_key_exists('customLinkTypes', $config)
                ? (bool)$config['customLinkTypes']
                : (array_key_exists('usePluginLinkTypes', $config)
                    ? !((bool)$config['usePluginLinkTypes'])
                    : !empty($config['linkTypes'] ?? []));

            $config['linkTypeConfig'] = $isCustom
                ? LinkTypeConfigs::CUSTOM_HANDLE
                : LinkTypeConfigs::DEFAULT_HANDLE;
        }

        unset($config['customLinkTypes'], $config['usePluginLinkTypes']);

        parent::__construct($config);
    }

    public function init(): void
    {
        parent::init();

        $this->viewMode = self::normalizeViewMode($this->viewMode);

        // Named configs are stored by UID; dual-read legacy handle refs on load.
        if ($this->linkTypeConfig && $this->linkTypeConfig !== LinkTypeConfigs::CUSTOM_HANDLE) {
            try {
                $this->linkTypeConfig = Hyper::$plugin->getLinkTypeConfigs()
                    ->normalizeFieldConfigRef($this->linkTypeConfig);
            } catch (\Throwable) {
                // Plugin/service not ready during early construction — leave as-is.
            }
        }
    }

    public function getSettings(): array
    {
        $settings = parent::getSettings();

        $settings['viewMode'] = self::normalizeViewMode(
            isset($settings['viewMode']) && is_string($settings['viewMode'])
                ? $settings['viewMode']
                : (isset($settings['editorMode']) && is_string($settings['editorMode'])
                    ? $settings['editorMode']
                    : null),
        );
        unset($settings['editorMode']);

        // Persist durable UID for named configs (handles remain dual-readable on load).
        if ($this->hasCustomLinkTypes()) {
            $settings['linkTypeConfig'] = LinkTypeConfigs::CUSTOM_HANDLE;
        } else {
            try {
                $settings['linkTypeConfig'] = Hyper::$plugin->getLinkTypeConfigs()
                    ->normalizeFieldConfigRef($this->linkTypeConfig ?: LinkTypeConfigs::DEFAULT_HANDLE);
            } catch (\Throwable) {
                $settings['linkTypeConfig'] = $this->linkTypeConfig ?: LinkTypeConfigs::DEFAULT_HANDLE;
            }
        }

        unset($settings['customLinkTypes'], $settings['usePluginLinkTypes']);

        // Shared config: store no private link types — the named config is the source of truth.
        if (!$this->hasCustomLinkTypes()) {
            $settings['linkTypes'] = [];

            return $settings;
        }

        // Serialize the link types as arrays instead of arrays of Link classes
        $settings['linkTypes'] = array_map(function($linkType) {
            return $linkType->getSettingsConfigForDb();
        }, $this->getLinkTypes());

        // Override this behaviour when using the field merge tools so that it can effectively compare Hyper field
        // due to their field layouts for link types not returning as the same.
        if (Craft::$app->getRequest()->getIsConsoleRequest()) {
            $route = Craft::$app->getRequest()->getParams()[0] ?? null;

            if ($route === 'fields/auto-merge' || $route === 'fields/merge') {
                foreach ($settings['linkTypes'] as $linkTypeKey => &$linkType) {
                    unset($linkType['layoutUid']);

                    if (isset($linkType['layoutConfig']['tabs']) && is_array($linkType['layoutConfig']['tabs'])) {
                        foreach ($linkType['layoutConfig']['tabs'] as $layoutTabKey => &$layoutTab) {
                            unset($layoutTab['uid']);

                            if (isset($layoutTab['elements']) && is_array($layoutTab['elements'])) {
                                foreach ($layoutTab['elements'] as $layoutElementKey => &$layoutElement) {
                                    unset($layoutElement['uid']);
                                }
                            }
                        }
                    }
                }
            }
        }

        return $settings;
    }

    public function validateLinkTypes(): void
    {
        $linkTypes = $this->getLinkTypes();

        // Ensure there is at least one enabled link type
        if (!array_filter(ArrayHelper::getColumn($linkTypes, 'enabled'))) {
            $this->addError('linkTypes', Craft::t('hyper', 'You must enable at least one link type.'));
        }

        // Handles are the link type's public identity (GraphQL type names, programmatic
        // content payloads, `getLinkTypeByHandle()`), so they must be unique within the
        // field. The client keeps row keys unique, but this is the authoritative guard.
        $seen = [];
        $gqlHandles = [];

        foreach ($linkTypes as $linkType) {
            $handle = (string)$linkType->handle;

            if ($handle === '') {
                continue;
            }

            if (isset($seen[$handle])) {
                $this->addError('linkTypes', Craft::t('hyper', 'Two link types have the same handle “{handle}”. Handles must be unique.', [
                    'handle' => $handle,
                ]));
            }

            $seen[$handle] = true;

            $gqlHandle = StringHelper::toPascalCase($handle);

            if (isset($gqlHandles[$gqlHandle]) && $gqlHandles[$gqlHandle] !== $handle) {
                $this->addError('linkTypes', Craft::t('hyper', 'Link type handles “{first}” and “{second}” produce the same GraphQL type name. Choose distinct handles.', [
                    'first' => $gqlHandles[$gqlHandle],
                    'second' => $handle,
                ]));
            }

            $gqlHandles[$gqlHandle] = $handle;
        }
    }

    /**
     * @internal Validates persisted type identities for fields and shared configs.
     */
    public function validateLinkTypeHandles(array $savedLinkTypes): bool
    {
        $valid = true;
        $savedLinkTypes = ProjectConfig::unpackAssociativeArrays($savedLinkTypes);
        $savedHandles = array_column(LinkTypeConfigs::normalizeLegacyStockHandles($savedLinkTypes), 'handle', 'layoutUid');

        foreach ($this->getLinkTypes() as $linkType) {
            $savedHandle = $savedHandles[$linkType->layoutUid ?? ''] ?? null;

            if ($savedHandle !== null && $savedHandle !== $linkType->handle) {
                $valid = false;
                $this->addError('linkTypes', Craft::t('hyper', 'The saved link type handle “{handle}” cannot be changed because existing links use it. Change its label instead.', [
                    'handle' => $savedHandle,
                ]));
            }
        }

        return $valid;
    }

    public function isValueEmpty(mixed $value, ElementInterface $element): bool
    {
        if (!$value instanceof LinkCollection) {
            return parent::isValueEmpty($value, $element);
        }

        // Craft also uses this check to skip content on first save/propagation.
        // Template emptiness must never erase labels, fields or unavailable types.
        $links = Hyper::$plugin->getLinks();

        foreach ($value->getLinks() as $link) {
            // A synced list keeps cleared links, so emptiness there is still judged on the link alone.
            if ($link instanceof linkTypes\MissingLink || (!$link::isInstanceEmpty($link->toInstance()) && !$links->isLinkCleared($this, $link))) {
                return false;
            }
        }

        return true;
    }

    public function getSettingsHtml(): ?string
    {
        $view = Craft::$app->getView();

        $inputNamePrefix = $view->getNamespace();
        $inputIdPrefix = Html::id($inputNamePrefix);

        // Register Hyper CP assets; vanilla TS auto-mount via hyper.ts.
        Plugin::registerFieldAssets();

        // Craft Matrix view-mode icons (blocks.svg / cards.svg).
        $cpBundle = $view->registerAssetBundle(\craft\web\assets\cp\CpAsset::class);

        // Get the link type settings (plugin defaults when attached; field-owned when detached)
        $linkTypes = $this->_getLinkTypeSettings();

        // Return a list of all registered link types for adding new ones
        $registeredLinkTypes = array_map(function($linkTypeClass) {
            return [
                'label' => $linkTypeClass::displayName(),
                'value' => $linkTypeClass,
            ];
        }, Hyper::$plugin->getLinks()->getAllLinkTypes());

        return $view->renderTemplate('hyper/field/settings', [
            'field' => $this,
            'inputNamePrefix' => $inputNamePrefix,
            'inputIdPrefix' => $inputIdPrefix,
            'namespacedName' => $view->namespaceInputName('__PREFIX__'),
            'linkTypes' => $linkTypes,
            'registeredLinkTypes' => $registeredLinkTypes,
            'linkTypeConfigs' => Hyper::$plugin->getLinkTypeConfigs()->getAllConfigs(),
            'baseIconsUrl' => $cpBundle->baseUrl . '/images/view-modes',
            'settingsConfig' => [
                'fieldId' => $this->id,
                'registeredLinkTypes' => $registeredLinkTypes,
                'namespacedName' => $view->namespaceInputName('__PREFIX__'),
                'namespacedId' => $view->namespaceInputId('__PREFIX__'),
                'linkTypeTemplates' => array_map(static function(array $linkType): array {
                    return [
                        'type' => $linkType['type'],
                        'displayName' => $linkType['displayName'] ?? null,
                        'htmlTemplate' => $linkType['htmlTemplate'] ?? null,
                        'jsTemplate' => $linkType['jsTemplate'] ?? null,
                        'layoutConfig' => $linkType['layoutConfig'] ?? null,
                        'layoutUid' => $linkType['layoutUid'] ?? null,
                    ];
                }, $linkTypes),
            ],

            // Required placeholder to work with nested namespace (Matrix)
            'namespacedName' => $view->namespaceInputName('__PREFIX__'),
            'namespacedId' => $view->namespaceInputId('__PREFIX__'),
        ]);
    }

    public function getPreviewHtml(mixed $value, ElementInterface $element): string
    {
        if (!($value instanceof LinkCollection) || $value->getLinks() === []) {
            return '';
        }

        $links = $value->getLinks();
        // CP previews describe authored records, independently of a template selection.
        $first = reset($links);

        if (!$first) {
            return '';
        }

        $label = $first->getText();

        if ($label === null || $label === '') {
            $label = $first->getUrl() ?? Craft::t('hyper', 'Link');
        }

        $html = Html::encode((string)$label);

        // Multi-link Matrix/card preview: show first label plus remaining count.
        $extra = count($links) - 1;

        if ($extra > 0) {
            $html .= ' ' . Html::tag('span', Craft::t('hyper', 'and {count} other {count, plural, =1{link} other{links}}', [
                'count' => $extra,
            ]), ['class' => 'light']);
        }

        return $html;
    }

    public function getThumbHtml(mixed $value, ElementInterface $element, int $size): ?string
    {
        return $value ? $this->_renderLink($value) : '';
    }

    public function previewPlaceholderHtml(mixed $value, ?ElementInterface $element): string
    {
        return Html::tag('a', Craft::t('app', 'link/to/something'), [
            'href' => '#',
            'rel' => 'noopener',
            'target' => '_blank',
            'class' => 'go',
            'title' => Craft::t('app', 'Visit webpage'),
        ]);
    }

    public function normalizeValue(mixed $value, ?ElementInterface $element = null): mixed
    {
        if ($value instanceof LinkCollection) {
            // Craft copies normalized collections when creating a site's first version.
            // Localize before returning, just as for serialized field values below.
            if ($element && Hyper::$plugin->getMultisiteLinks()->shouldLocalizePropagatedValue($this, $element)) {
                return Hyper::$plugin->getMultisiteLinks()->localizeLinkCollection($this, $value, $element);
            }

            return $value->withFieldContext($this, $element);
        }

        if (is_string($value) && !empty($value)) {
            $value = Json::decodeIfJson($value);
        }

        if (!is_array($value)) {
            $value = [];
        }

        $collection = new LinkCollection($this, $value, $element);

        if ($element && Hyper::$plugin->getMultisiteLinks()->shouldLocalizePropagatedValue($this, $element)) {
            $collection = Hyper::$plugin->getMultisiteLinks()->localizeLinkCollection($this, $collection, $element);
        }

        return $collection;
    }

    public function propagateValue(ElementInterface $from, ElementInterface $to): void
    {
        $value = $from->getFieldValue($this->handle);

        if ($value instanceof LinkCollection) {
            $value = Hyper::$plugin->getMultisiteLinks()->localizeLinkCollection(
                $this,
                $value,
                $to,
                $from->siteId,
            );
        }

        $to->setFieldValue($this->handle, $value);
    }

    public function serializeValue(mixed $value, ?ElementInterface $element = null): mixed
    {
        if ($value instanceof LinkCollection) {
            if ($element) {
                $value = Hyper::$plugin->getMultisiteLinks()->localizeEmbeddedValue($this, $value, $element);
            }

            $value = $value->serializeValues($element);
            $value = self::_preserveScalarLinkValues($value);

            return Json::decode(Json::encode($value));
        }

        return $value;
    }

    public function serializeValueForDb(mixed $value, ElementInterface $element): mixed
    {
        $value = $this->normalizeValue($value, $element);
        $serialized = $this->serializeValue($value, $element);
        $storedFields = null;
        $links = Hyper::$plugin->getLinks();

        foreach (array_values($value->getLinks()) as $index => $link) {
            $stored = null;

            // Editors only post the Matrix and Neo rows they can read. Rows and values that a renamed handle made
            // unreadable are kept from the saved content, or from the link itself when nothing is saved for it yet.
            if ($link->uid && $this->_hasNestedRows($link)) {
                $storedFields ??= $this->_storedLinkFields($element);
                $stored = $storedFields[$link->uid] ?? null;
            }

            $fields = \verbb\hyper\services\EmbeddedFields::serialize($link, $stored);

            // Store nothing for a link the editor cleared, as Craft's Link field does, unless it keeps unreadable rows.
            if ($links->isLinkCleared($this, $link) && !array_filter($fields, static fn(mixed $field): bool => $field !== null && $field !== '' && $field !== [])) {
                unset($serialized[$index]);

                continue;
            }

            if ($fields !== []) {
                $serialized[$index]['fields'] = [...($serialized[$index]['fields'] ?? []), ...$fields];
            }
        }

        return array_values($serialized);
    }

    public function getElementConditionRuleType(): array|string|null
    {
        return EmptyFieldConditionRule::class;
    }

    public function getStaticHtml(mixed $value, ElementInterface $element): string
    {
        $wasStatic = $this->_isStatic;
        $this->setIsStatic();

        try {
            return $this->getInputHtml($value, $element);
        } finally {
            // Field instances can be reused by editable layouts in the same request.
            $this->_isStatic = $wasStatic;
        }
    }

    public function setIsStatic(): void
    {
        $this->_isStatic = true;
    }

    public function beforeSave(bool $isNew): bool
    {
        // Custom rows are posted with the field; programmatic switches get stock defaults as a fallback.
        if ($this->hasCustomLinkTypes() && empty($this->_serializedLinkTypes)) {
            $this->setLinkTypes(Hyper::$plugin->getLinkTypeConfigs()->createDetachedCopy());
        }

        // Use config: drop private link types — named config is authoritative.
        if (!$this->hasCustomLinkTypes()) {
            $this->setLinkTypes([]);
        }

        if (!$this->linkTypeConfig) {
            $this->linkTypeConfig = LinkTypeConfigs::DEFAULT_HANDLE;
        }

        if (!parent::beforeSave($isNew)) {
            return false;
        }

        $hasErrors = false;

        // Read persisted settings, since Craft may cache the edited field instance.
        if (!$isNew && $this->id && $this->hasCustomLinkTypes()) {
            $savedSettings = (new Query())->select('settings')->from('{{%fields}}')->where(['id' => $this->id])->scalar();
            $savedSettings = Json::decodeIfJson($savedSettings);
            $hasErrors = !$this->validateLinkTypeHandles($savedSettings['linkTypes'] ?? []);
        }

        // Save each link type correctly and validate
        foreach ($this->getLinkTypes() as $linkType) {
            // Set the correct scenario for the link type (an "element") to validate only field settings rules
            $linkType->setScenario(Link::SCENARIO_SETTINGS);

            if (!$linkType->validate()) {
                $hasErrors = true;

                foreach ($linkType->getErrorSummary(true) as $error) {
                    $this->addError('linkTypes', Craft::t('hyper', '{label}: {error}', [
                        'label' => $linkType->label,
                        'error' => $error,
                    ]));
                }
            }
        }

        if ($hasErrors) {
            return false;
        }

        return true;
    }

    public function afterSave(bool $isNew): void
    {
        parent::afterSave($isNew);

        // Non-global fields have no project-config listener; persist only after the owner has saved.
        if ($this->hasCustomLinkTypes() && $this->context !== 'global') {
            Hyper::$plugin->getService()->saveField(
                array_map(static fn(LinkTypeDefinition $definition): array => $definition->toSettingsArray(), $this->getLinkTypeDefinitions())
            );
        }
    }

    public function beforeElementSave(ElementInterface $element, bool $isNew): bool
    {
        if (!\verbb\hyper\services\DraftConflicts::validateCanonicalSave($this, $element)) {
            return false;
        }

        \verbb\hyper\services\DraftConflicts::rememberEdit($this, $element);

        if (!$element->propagating && !$element->getIsRevision()) {
            $value = $element->getFieldValue($this->handle);

            if ($value instanceof LinkCollection) {
                // Selections the element (or its canonical or source element) already stores can be
                // kept by editors who can't view them. Only added or changed selections are checked.
                $isStored = CpInputContext::storedSelections($this, $element);

                foreach ($value->getLinks() as $link) {
                    if ($link instanceof Link && !$link->uid) {
                        $link->uid = StringHelper::UUID();
                    }

                    CpInputContext::assertVisibleSelections($link, $isStored);
                }

                LinkFieldLifecycle::validateUploads($value, $element);
            }
        }

        return parent::beforeElementSave($element, $isNew);
    }

    public function afterElementSave(ElementInterface $element, bool $isNew): void
    {
        $value = $element->getFieldValue($this->handle);

        if ($value instanceof LinkCollection) {
            foreach ($value->getLinks() as $link) {
                \verbb\hyper\services\EmbeddedFields::afterSave($link);
            }

            LinkFieldLifecycle::finalizeUploads($value, $element);
            Hyper::$plugin->getLinkRelations()->syncFromLinkCollection($this, $element, $value);
            Hyper::$plugin->getMultisiteLinks()->propagateLinkStructure($this, $element, $value);
        }

        parent::afterElementSave($element, $isNew);
    }

    public function canMergeInto(FieldInterface $persistingField, ?string &$reason): bool
    {
        // Craft compares column types by default, and Hyper's inherited text type would let it merge with
        // Plain Text, Email or Dropdown fields, which can't read Hyper's stored links.
        if (!$persistingField instanceof self) {
            $reason = Craft::t('hyper', 'Hyper fields can only be merged into other Hyper fields.');

            return false;
        }

        return parent::canMergeInto($persistingField, $reason);
    }

    public function canMergeFrom(FieldInterface $outgoingField, ?string &$reason): bool
    {
        if (!$outgoingField instanceof self) {
            $reason = Craft::t('hyper', 'Only Hyper fields can be merged into Hyper fields.');

            return false;
        }

        return parent::canMergeFrom($outgoingField, $reason);
    }

    public function afterMergeFrom(FieldInterface $outgoingField): void
    {
        // Merged layouts keep their content but now point at this field. Move Hyper's own indexes too,
        // as Craft does for its relations, so reverse relations and draft baselines survive the outgoing
        // field being deleted. Owners are re-indexed in full the next time they're saved.
        Db::update(LinkRelation::tableName(), ['fieldId' => $this->id], ['fieldId' => $outgoingField->id]);
        Db::update('{{%hyper_draft_baselines}}', ['fieldId' => $this->id], ['fieldId' => $outgoingField->id], updateTimestamp: false);

        parent::afterMergeFrom($outgoingField);
    }

    public function getLinkTypeByHandle(?string $handle): ?LinkInterface
    {
        if (!$handle) {
            $prototype = $this->getLinkTypes()[0] ?? null;
        } else {
            $prototype = ArrayHelper::firstWhere($this->getLinkTypes(), 'handle', $handle);

            // Back-compat: content saved before short type keys used the verbose
            // `default-<kebab-fqcn>` handle (e.g. `default-verbb-hyper-links-url`). Map any
            // such stored handle onto the matching built-in type so existing links still resolve.
            if (!$prototype && str_starts_with($handle, 'default-')) {
                $prototype = LinkTypeConfigs::findLegacyStockLinkType($this->getLinkTypes(), $handle);
            }
        }

        if (!$prototype) {
            return null;
        }

        $link = clone $prototype;
        $link->field = $this;

        return $link;
    }

    public function getLinkTypeDefinitions(): array
    {
        if (!$this->hasCustomLinkTypes()) {
            return Hyper::$plugin->getLinkTypeConfigs()->getLinkTypeDefinitions($this->linkTypeConfig);
        }

        $definitions = [];

        foreach ($this->_serializedLinkTypes as $config) {
            if ($config instanceof LinkInterface) {
                $definitions[] = LinkTypeDefinition::fromLinkType($config);

                continue;
            }

            if (is_array($config)) {
                $definitions[] = LinkTypeDefinition::fromSettingsArray($config);
            }
        }

        if ($definitions) {
            return $definitions;
        }

        foreach ($this->getLinkTypes() as $linkType) {
            $definitions[] = LinkTypeDefinition::fromLinkType($linkType);
        }

        return $definitions;
    }

    public function getLinkTypeSettingsOwners(): array
    {
        return array_map(
            static fn(LinkTypeDefinition $definition): LinkTypeSettings => LinkTypeSettings::fromDefinition($definition),
            $this->getLinkTypeDefinitions(),
        );
    }

    public function getLinkTypeDefinitionByHandle(?string $handle): ?LinkTypeDefinition
    {
        if (!$handle) {
            return null;
        }

        foreach ($this->getLinkTypeDefinitions() as $definition) {
            if ($definition->handle === $handle) {
                return $definition;
            }
        }

        return null;
    }

    public function hasCustomLinkTypes(): bool
    {
        return $this->linkTypeConfig === LinkTypeConfigs::CUSTOM_HANDLE;
    }

    public function enableCustomLinkTypes(): void
    {
        $sourceHandle = $this->hasCustomLinkTypes()
            ? LinkTypeConfigs::DEFAULT_HANDLE
            : $this->linkTypeConfig;

        $this->setLinkTypes(Hyper::$plugin->getLinkTypeConfigs()->createDetachedCopy($sourceHandle));
        $this->linkTypeConfig = LinkTypeConfigs::CUSTOM_HANDLE;
    }

    public function useLinkTypeConfig(?string $handle = null): void
    {
        if (!$handle || $handle === LinkTypeConfigs::CUSTOM_HANDLE) {
            $this->linkTypeConfig = LinkTypeConfigs::DEFAULT_HANDLE;
        } else {
            try {
                $this->linkTypeConfig = Hyper::$plugin->getLinkTypeConfigs()
                    ->normalizeFieldConfigRef($handle);
            } catch (\Throwable) {
                $this->linkTypeConfig = $handle;
            }
        }

        // Rewrite default handle → uid when the stock config exists.
        if ($this->linkTypeConfig === LinkTypeConfigs::DEFAULT_HANDLE) {
            try {
                $this->linkTypeConfig = Hyper::$plugin->getLinkTypeConfigs()
                    ->normalizeFieldConfigRef(LinkTypeConfigs::DEFAULT_HANDLE);
            } catch (\Throwable) {
                // leave handle
            }
        }

        $this->setLinkTypes([]);
    }

    public function usePluginLinkTypeDefaults(): void
    {
        // Deprecated in 3.0.0
        Craft::$app->getDeprecator()->log(static::class . '::usePluginLinkTypeDefaults', 'Field `usePluginLinkTypeDefaults()` has been deprecated. Use `useLinkTypeConfig()` instead.');

        $this->useLinkTypeConfig();
    }

    public function detachFromPluginLinkTypes(): void
    {
        // Deprecated in 3.0.0
        Craft::$app->getDeprecator()->log(static::class . '::detachFromPluginLinkTypes', 'Field `detachFromPluginLinkTypes()` has been deprecated. Use `enableCustomLinkTypes()` instead.');

        $this->enableCustomLinkTypes();
    }

    public function attachToPluginLinkTypes(): void
    {
        // Deprecated in 3.0.0
        Craft::$app->getDeprecator()->log(static::class . '::attachToPluginLinkTypes', 'Field `attachToPluginLinkTypes()` has been deprecated. Use `useLinkTypeConfig()` instead.');

        $this->useLinkTypeConfig();
    }

    public function modifyElementsQuery(ElementQueryInterface $query, mixed $value): void
    {
        Hyper::$plugin->getLinkedElementEagerLoader()->parseWithPaths($query);
    }

    public function getEagerLoadingMap(array $sourceElements): array|null|false
    {
        // Linked targets hydrate via LinkRelations batch priming, not Craft-native maps.
        return null;
    }

    public function getEagerLoadingGqlConditions(): ?array
    {
        // Craft treats `null` as "deny all", and matches plans by global handle, so a nested field using this handle would load nothing.
        return [];
    }

    public function getContentGqlType(): Type|array
    {
        return [
            'name' => $this->handle,
            'type' => Type::nonNull(Type::listOf(GqlLinkInterface::getType($this))),
            // Links and their targets load in one batch per request, so score them like Craft's eager-loaded fields.
            'complexity' => Gql::eagerLoadComplexity(),
            'args' => [
                'empty' => [
                    'type' => Type::boolean(),
                    'defaultValue' => false,
                    'description' => 'Select links without a destination (true), with a destination (false), or either (null).',
                ],
            ],
            'resolve' => function(ElementInterface $source, array $arguments, mixed $_context, ResolveInfo $resolveInfo): array {
                $links = $source->getFieldValue($this->handle);
                $empty = array_key_exists('empty', $arguments) ? $arguments['empty'] : false;

                if (!$links instanceof LinkCollection) {
                    return [];
                }

                return array_map(
                    static fn(Link $link): ?Link => LinkedElement::isLinkAllowed($link, $resolveInfo) ? $link : null,
                    $links->empty($empty)->all(),
                );
            },
        ];
    }

    /**
     * Craft 5.12.1+ calls this for MCP tools. On earlier Craft versions it's an ordinary unused method.
     */
    public function getMcpValue(mixed $value, ElementInterface $element, McpOutputContext $context): mixed
    {
        return HyperFieldMcp::getValue($this, $value, $element, $context);
    }

    /**
     * Craft 5.12+ calls this to describe the values MCP tools can write.
     */
    public function getInputSchema(): array
    {
        return HyperFieldMcp::getInputSchema($this);
    }

    public function getElementValidationRules(): array
    {
        return [
            [
                'validateBlocks',
                'on' => [Element::SCENARIO_ESSENTIALS, Element::SCENARIO_DEFAULT, Element::SCENARIO_LIVE],
                'skipOnEmpty' => false,
            ],
        ];
    }

    public function validateBlocks(ElementInterface $element): void
    {
        $scenario = $element->getScenario();

        if ($scenario !== Element::SCENARIO_LIVE) {
            return;
        }

        $links = $element->getFieldValue($this->handle);
        $kept = [];

        foreach ($links->getLinks() as $i => $link) {
            // Saving drops cleared links, so only the links it keeps are validated and counted.
            if (Hyper::$plugin->getLinks()->isLinkCleared($this, $link)) {
                continue;
            }

            $kept[] = $link;
            $link->setScenario($scenario);

            // Set a flag whether the Hyper field itself is required
            $link->isFieldRequired = $this->required;

            if (!$link->validate()) {
                $element->addModelErrors($link, "{$this->handle}[{$i}]");
            }
        }

        if ($this->multipleLinks && ($this->minLinks || $this->maxLinks)) {
            $arrayValidator = new ArrayValidator([
                'min' => $this->minLinks ?: null,
                'max' => $this->maxLinks ?: null,
                'tooFew' => $this->minLinks ? Craft::t('app', '{attribute} should contain at least {min, number} {min, plural, one{link} other{links}}.', [
                    'attribute' => Craft::t('site', $this->name),
                    'min' => $this->minLinks, // Need to pass this in now
                ]) : null,
                'tooMany' => $this->maxLinks ? Craft::t('app', '{attribute} should contain at most {max, number} {max, plural, one{link} other{links}}.', [
                    'attribute' => Craft::t('site', $this->name),
                    'max' => $this->maxLinks, // Need to pass this in now
                ]) : null,
                'skipOnEmpty' => false,
            ]);

            if (!$arrayValidator->validate($kept, $error)) {
                $element->addError($this->handle, $error);
            }
        }
    }

    public function getLinkTypes(): array
    {
        if ($this->_linkTypes) {
            return $this->_linkTypes;
        }

        // Live-share selected config when not custom (clones prevent shared-cache mutation).
        if (!$this->hasCustomLinkTypes()) {
            foreach (Hyper::$plugin->getLinkTypeConfigs()->getLinkTypes($this->linkTypeConfig) as $sortOrder => $linkType) {
                $clone = clone $linkType;

                if ($clone instanceof Link) {
                    $clone->clearContentState();
                    $clone->setScenario(Link::SCENARIO_SETTINGS);
                }

                $this->_linkTypes[$sortOrder] = $clone;
            }

            return $this->_linkTypes;
        }

        $registeredLinkTypes = Hyper::$plugin->getLinks()->getAllLinkTypes();

        foreach (Links::sortLinkTypeSettings($this->_serializedLinkTypes) as $config) {
            // Unregistered classes become MissingLink prototypes so settings still round-trip
            // instead of silently dropping the type (Astra H3-A07 settings half).
            if ($registeredLinkTypes && is_array($config) && !in_array($config['type'] ?? null, $registeredLinkTypes, true)) {
                $linkType = Hyper::$plugin->getLinks()->createSettingsPrototype($config);
                $this->_linkTypes[] = $linkType;

                continue;
            }

            if ($config instanceof LinkInterface) {
                $linkType = $config;

                if ($linkType instanceof Link) {
                    $linkType->clearContentState();
                    $linkType->setScenario(Link::SCENARIO_SETTINGS);
                }
            } else {
                // Some extra handling here when setting from the POST.
                $config['layoutConfig'] = $this->_normalizeLayoutConfig($config);
                $linkType = Hyper::$plugin->getLinks()->createSettingsPrototype($config);
            }

            // Set up the field layout config - it'll be saved later
            if (!$linkType->layoutConfig) {
                $linkType->layoutConfig = $linkType::getDefaultFieldLayout()->getConfig();
            }

            // Generate a layout UID if not already set
            if (!$linkType->layoutUid) {
                $linkType->layoutUid = StringHelper::UUID();
            }

            $this->_linkTypes[] = $linkType;
        }

        return $this->_linkTypes;
    }

    public function getLinkTypeFields(?array $typeHandles = null): array
    {
        if (!isset($this->_linkTypeFields)) {
            $this->_linkTypeFields = [];

            if (!empty($linkTypes = $this->getLinkTypes())) {

                $fieldColumnPrefix = 'field_';

                foreach ($linkTypes as $linkType) {
                    $fields = $linkType->getCustomFields();

                    foreach ($fields as $field) {
                        $this->_linkTypeFields[$linkType->handle][] = $field;
                    }
                }
            }
        }

        $fields = [];

        foreach ($this->_linkTypeFields as $linkTypeHandle => $linkTypeFields) {
            if ($typeHandles === null || in_array($linkTypeHandle, $typeHandles)) {
                array_push($fields, ...$linkTypeFields);
            }
        }

        $fields = array_unique($fields, SORT_REGULAR);

        return $fields;
    }

    public function setLinkTypes(array $linkTypes): void
    {
        // Set the raw, serialized link types, which are created as objects later. Doing that too early
        // leads to a whole ream of issues, so do the work in the getter.
        $this->_serializedLinkTypes = $linkTypes;
        $this->_linkTypes = [];
        $this->_linkTypeFields = null;
    }

    public function getBulkLinkBlocks(string $handle, array $seeds, ?ElementInterface $element = null): array
    {
        return $this->getHydratedLinkBlocks($handle, $seeds, $element, requireBulkSupport: true);
    }

    /**
     * Server-render fully populated link blocks from content seeds (bulk add + clipboard paste).
     * When $requireBulkSupport is false, any enabled type can hydrate (paste path).
     */
    public function getHydratedLinkBlocks(
        string $handle,
        array $seeds,
        ?ElementInterface $element = null,
        bool $requireBulkSupport = true,
    ): array {
        $prototype = $this->getLinkTypeByHandle($handle);

        if (!$prototype || !$prototype->enabled) {
            return [];
        }

        if ($requireBulkSupport && !$prototype::supportsBulkCreation()) {
            return [];
        }

        $view = Craft::$app->getView();
        $oldNamespace = $view->getNamespace();

        $isDeltaRegistrationActive = $view->getIsDeltaRegistrationActive();
        $view->setIsDeltaRegistrationActive(false);

        $placeholderKey = Hyper::$plugin->getCache()->getOrSet($this->_getCacheKey('placeholderKey'), function() {
            return StringHelper::randomString(10);
        });

        $ownerSiteId = $element?->siteId ?? Craft::$app->getSites()->getCurrentSite()->id;

        $tabLabels = $prototype->getTabLabels() ?? [];
        $newWindowInLayout = (bool)($prototype->getFieldLayout()?->isFieldIncluded('newWindow'));
        $showHeaderNewWindow = $this->newWindow && !$newWindowInLayout;

        $links = [];

        foreach ($seeds as $seed) {
            if (!is_array($seed)) {
                continue;
            }

            $seed['linkTypeHandle'] = $handle;
            $instance = LinkInstance::fromSerialized($seed, $this);

            if ($instance->newWindow === null) {
                $instance->newWindow = $this->defaultNewWindow;
            }

            $link = Hyper::$plugin->getLinks()->createLinkFromInstance($this, $instance);

            if (!$link) {
                continue;
            }

            $link->isNew = true;
            $link->id = rand();
            $link->setOwner($element);
            // A selected destination can use another site; layout fields still
            // belong to the owner, including when hydrating a pasted block.
            $link->siteId = $ownerSiteId;
            $link->ownerSiteId = $ownerSiteId;
            $links[] = $link;
        }

        // Load every selected destination together for the view checks and chips below.
        Hyper::$plugin->getLinkRelations()->primeLinkTargets($links);

        $blocks = [];

        foreach ($links as $link) {
            CpInputContext::assertVisibleSelections($link);

            $view->startJsBuffer();
            $view->startScriptBuffer();

            $view->setNamespace('hyperData[__HYPER_BLOCK_' . $placeholderKey . '__]');

            $html = $this->_getBlockHtml($view, $link);

            $js = $view->clearJsBuffer(false);
            $scripts = $view->clearScriptBuffer();
            $deferredJs = $this->_composeDeferredJs($js, $scripts, $placeholderKey);

            $blocks[] = [
                'handle' => $handle,
                'typeHandle' => $prototype->handle,
                'label' => Craft::t('hyper', (string)$prototype->label),
                'tabCount' => count($tabLabels) ?: $prototype->getTabCount(),
                'tabLabels' => $tabLabels,
                'showHeaderNewWindow' => $showHeaderNewWindow,
                'newWindow' => (bool)($link->newWindow ?? $this->defaultNewWindow),
                'placeholder' => '__HYPER_BLOCK_' . $placeholderKey . '__',
                'html' => $html,
                'js' => $this->_namespaceDeferredFieldPayload($deferredJs),
                'serialized' => $link->getSerializedValues(),
                'input' => $link->getInputConfig(),
            ];
        }

        $view->setNamespace($oldNamespace);
        $view->setIsDeltaRegistrationActive($isDeltaRegistrationActive);

        return $blocks;
    }

    public function getBulkElementSelectHtml(string $handle, ?int $limit = null, ?ElementInterface $element = null): string
    {
        $linkType = $this->getLinkTypeByHandle($handle);

        if (!($linkType instanceof ElementLink) || !$linkType->enabled || !$linkType::supportsBulkCreation()) {
            return '';
        }

        // The picker needs the owner context without changing the field's shared link type.
        $linkType = clone $linkType;
        $linkType->setOwner($element);

        return Cp::elementSelectHtml([
            // Unique id so re-opening / switching types never collides with a prior mount.
            'id' => 'hyper-bulk-' . StringHelper::randomString(10),
            'name' => 'bulkElements',
            'elementType' => $linkType::elementType(),
            'limit' => $limit,
            'sources' => $linkType->getAvailableSources(),
            'showSiteMenu' => $linkType->showSiteMenu,
            'storageKey' => 'hyper.bulk.' . $this->handle . '.' . $handle,
            'selectionLabel' => $linkType->selectionLabel ?: $linkType::defaultSelectionLabel(),
            'criteria' => $linkType->getInputCriteria(),
            'condition' => $linkType->getSelectionCondition(),
            'referenceElement' => $linkType->getSelectionReferenceElement(),
            'modalSettings' => [
                'defaultSiteId' => $linkType->getSelectionSiteId(),
            ],
        ]);
    }

    public function getLinkTypeSettingsForHtml(): array
    {
        return $this->_getLinkTypeSettings();
    }


    // Protected Methods
    // =========================================================================

    protected function defineRules(): array
    {
        $rules = parent::defineRules();

        $rules[] = [['minLinks', 'maxLinks'], 'integer', 'min' => 0];
        // Zero and null mean unlimited; single-link mode retains unused limits.
        $rules[] = ['maxLinks', 'compare', 'compareAttribute' => 'minLinks', 'operator' => '>=', 'type' => 'number',
            'when' => fn() => $this->multipleLinks && $this->minLinks > 0 && $this->maxLinks > 0,
        ];
        $rules[] = [['enableBulkAdd', 'syncLinksAcrossSites'], 'boolean'];
        $rules[] = ['linkTypes', 'validateLinkTypes'];
        $rules[] = [['viewMode'], 'in', 'range' => [
            self::VIEW_MODE_BLOCKS,
            self::VIEW_MODE_CARDS,
        ]];

        return $rules;
    }

    protected function inputHtml(mixed $value, ?ElementInterface $element, bool $inline): string
    {
        $view = Craft::$app->getView();
        $id = Html::id($this->handle);

        // Ensure that a valid default link type is set, just in case. Otherwise select the first.
        $enabledLinkTypes = array_values(ArrayHelper::where($this->getLinkTypes(), 'enabled'));
        $defaultLinkTypeObject = ArrayHelper::where($enabledLinkTypes, 'handle', $this->defaultLinkType);

        if (!$defaultLinkTypeObject) {
            $this->defaultLinkType = $enabledLinkTypes[0]->handle ?? null;
        }

        // Cache the placeholder key for the fields' JS. Because we're caching the block type HTML/JS
        // we also need to cache the placeholder key to match that cached data.
        $placeholderKey = Hyper::$plugin->getCache()->getOrSet($this->_getCacheKey('placeholderKey'), function() {
            return StringHelper::randomString(10);
        });

        $settings = [
            'fieldId' => $this->id,
            'handle' => $this->handle,
            // Deferred Craft widgets mount after the field reaches its final owner namespace.
            'inputNamePrefix' => $view->getNamespace(),
            'inputIdPrefix' => Html::id($view->getNamespace()),
            // CP Advanced-tab relation pickers need the owner site.
            'siteId' => $element?->siteId ?? Craft::$app->getSites()->getCurrentSite()->id,
            // Owner element id for FieldsController canSave checks (when already saved).
            'elementId' => $element instanceof LinkInterface ? null : $element?->id,
            'inputContext' => CpInputContext::create($this, $element),
            'defaultLinkType' => $this->defaultLinkType,
            'defaultNewWindow' => $this->defaultNewWindow,
            'newWindow' => $this->newWindow,
            'multipleLinks' => $this->multipleLinks,
            'minLinks' => $this->minLinks,
            'maxLinks' => $this->maxLinks,
            'viewMode' => self::normalizeViewMode($this->viewMode),
            'namespacedName' => $view->namespaceInputName($this->handle),
            'namespacedId' => $view->namespaceInputId($this->handle),
            'isStatic' => $this->_isStatic,
            'placeholderKey' => $placeholderKey,
        ];

        // Prepare the link types and HTML for fields
        $linkTypeInfo = $this->_getLinkTypeInfoForInput($element, $placeholderKey);
        $settings['linkTypes'] = $linkTypeInfo['linkTypes'] ?? [];
        $settings['js'] = $linkTypeInfo['js'] ?? [];

        // Prepare the link element values for the field, including pre-rendered HTML
        $value = $this->_getLinksForInput($value, $placeholderKey, $element);

        $linksForTwig = [];
        $storeValue = [];
        $initialValue = [];

        foreach ($value as $index => $linkData) {
            $handle = $linkData['handle'];
            $linkId = (string)$linkData['id'];
            $html = $linkData['html'][$handle] ?? '';
            $js = $linkData['js'][$handle] ?? '';
            $serialized = $linkData['serialized'] ?? [];

            unset($linkData['html'], $linkData['js'], $linkData['serialized']);

            // Hidden store uses persist shape only; initialValue keeps link id for portal matching.
            $storeValue[] = $serialized;
            $initial = array_merge(['id' => $linkId], $serialized);
            // Portal inputs use field handles, while persistence uses layout UIDs.
            $initial['fields'] = $linkData['fields'] ?? [];

            if (isset($linkData['unsupportedPayload'])) {
                $initial['unsupportedPayload'] = $linkData['unsupportedPayload'];
            }

            $initialValue[] = $initial;

            $linkType = $this->getLinkTypeByHandle($handle);
            $tabLabels = $linkType?->getTabLabels() ?? [];
            $tabCount = count($tabLabels) ?: ($linkType?->getTabCount() ?? 0);
            // Header icon when field enables new window and this type’s layout does not own it.
            $newWindowInLayout = (bool)($linkType?->getFieldLayout()?->isFieldIncluded('newWindow'));

            // Unsupported / missing types keep opaque data — flag for CP warning chrome.
            $isUnsupported = ($linkData['type'] ?? '') === linkTypes\MissingLink::class;
            $unsupportedSummary = null;

            if ($isUnsupported) {
                $text = trim((string)($linkData['linkText'] ?? ''));
                $value = $linkData['linkValue'] ?? null;

                if (is_array($value)) {
                    $value = $value['url'] ?? null;
                }

                $value = is_string($value) ? trim($value) : '';
                $unsupportedSummary = $text !== '' ? $text : ($value !== '' ? $value : null);
            }

            $linksForTwig[] = [
                'id' => $linkId,
                // Persist the canonical resolved handle (legacy aliases rewrite on hydrate/save).
                'handle' => $linkType?->handle ?? $handle,
                // Resolved canonical handle + display label for the CP header/type dropdown.
                'typeHandle' => $linkType?->handle ?? $handle,
                'label' => $isUnsupported
                    ? Craft::t('hyper', 'Unsupported link type')
                    : ($linkType ? Craft::t('hyper', (string)$linkType->label) : $handle),
                'newWindow' => !empty($linkData['newWindow']),
                'showHeaderNewWindow' => $this->newWindow && !$newWindowInLayout && !$isUnsupported,
                'unsupported' => $isUnsupported,
                'unsupportedHandle' => $isUnsupported ? $handle : null,
                'unsupportedSummary' => $unsupportedSummary,
                'bodyHtml' => $this->_parseBlockPlaceholder($html, $linkId, $placeholderKey),
                'js' => $this->_namespaceDeferredFieldPayload(
                    $this->_parseBlockPlaceholder($js, $linkId, $placeholderKey),
                ),
                'tabCount' => $tabCount,
                'tabLabels' => $tabLabels,
                'index' => $index,
            ];
        }

        $linkTypeTemplates = [];

        foreach ($settings['linkTypes'] as $linkType) {
            $handle = $linkType['handle'];
            $resolved = $this->getLinkTypeByHandle($handle);
            $tabLabels = $resolved?->getTabLabels() ?? [];
            $newWindowInLayout = (bool)($resolved?->getFieldLayout()?->isFieldIncluded('newWindow'));

            $linkTypeTemplates[] = [
                'handle' => $handle,
                'label' => $linkType['label'],
                'tabCount' => count($tabLabels) ?: ($linkType['tabCount'] ?? 0),
                'tabLabels' => $tabLabels,
                'showHeaderNewWindow' => $this->newWindow && !$newWindowInLayout,
                // Nested Hyper templates must keep their own placeholders until their rows are added.
                'placeholder' => '__HYPER_BLOCK_' . $placeholderKey . '__',
                'html' => $linkType['html'] ?? '',
                'js' => $this->_namespaceDeferredFieldPayload($linkType['js'] ?? ''),
            ];
        }

        // Bulk Add is only offered on multi-link fields once explicitly enabled. The
        // per-type `bulk` descriptor below still tells JS *how* a type collects values.
        $bulkAddEnabled = $this->multipleLinks && $this->enableBulkAdd;

        // Enrich the JS link-type config with clipboard paste + bulk-add metadata.
        $bulkLinkTypes = [];

        // At least one enabled type opted into bulk creation — gates the Bulk Add UI.
        $hasBulkAddType = false;

        foreach ($this->getLinkTypes() as $linkType) {
            if (!$linkType->enabled) {
                continue;
            }

            $meta = [
                'handle' => $linkType->handle,
                'label' => Craft::t('hyper', $linkType->label),
                'tabCount' => $linkType->getTabCount(),
                // FQCN for clipboard paste type matching.
                'type' => get_class($linkType),
            ];

            // Type-level opt-in decides whether the type appears in the Bulk Add flow.
            // The JS chooser reads `bulk.mode` to launch the element modal or textarea.
            if ($bulkAddEnabled && $linkType::supportsBulkCreation()) {
                // JS only needs `mode` to decide the dialog body: a one-per-line textarea (text)
                // or a server-rendered native element select (elements). Element types render the
                // real Craft picker via getBulkElementSelectHtml() so source/criteria/condition
                // live server-side and match the per-link picker exactl.
                $meta['bulk'] = [
                    'mode' => $linkType::bulkCreationMode(),
                ];

                $hasBulkAddType = true;
            }

            $bulkLinkTypes[] = $meta;
        }

        // Expose the resolved gate to both the Twig chrome and the JS config.
        $settings['enableBulkAdd'] = $bulkAddEnabled && $hasBulkAddType;

        $inputSettings = $settings;
        $inputSettings['linkTypes'] = $bulkLinkTypes;
        unset($inputSettings['js']);

        Plugin::registerFieldAssets();

        return $view->renderTemplate('hyper/field/input', [
            'id' => $id,
            'name' => $this->handle,
            'field' => $this,
            'element' => $element,
            'isDebug' => Plugin::isDebug(),
            'settings' => $settings,
            'links' => $linksForTwig,
            'linkTypeTemplates' => $linkTypeTemplates,
            'storeValueJson' => Json::encode($storeValue),
            'draftBaseline' => $this->_isStatic ? null : \verbb\hyper\services\DraftConflicts::inputToken($this, $element),
            'inputConfig' => [
                'initialValue' => $initialValue,
                'settings' => $inputSettings,
            ],
        ]);
    }

    protected function searchKeywords(mixed $value, ElementInterface $element): string
    {
        if (!$value instanceof LinkCollection) {
            return parent::searchKeywords($value, $element);
        }

        $keywords = [];

        // Index what editors entered or see, not the stored payload. Stored links are read
        // directly so destinations aren't resolved for keywords that never use them.
        foreach ($value->getLinks() as $link) {
            if (!$link instanceof Link) {
                continue;
            }

            $keywords[] = $link->linkText;
            $keywords[] = $link->ariaLabel;
            $keywords[] = $link->linkTitle;
            array_push($keywords, ...self::_linkValueKeywords($link));

            // Follow Craft's nested fields: only searchable layout fields add keywords.
            foreach ($link->getCustomFields() as $layoutField) {
                if ($layoutField->searchable) {
                    $keywords[] = $layoutField->getSearchKeywords($link->getFieldValue($layoutField->handle), $link);
                }
            }
        }

        $keywords = array_filter($keywords, fn($keyword) => is_scalar($keyword) && !is_bool($keyword) && (string)$keyword !== '');

        return trim(StringHelper::toString($keywords, ' '));
    }


    // Private Methods
    // =========================================================================

    private function _hasNestedRows(ElementInterface $link): bool
    {
        foreach ($link->getFieldLayout()?->getCustomFieldElements() ?? [] as $placement) {
            if ($placement->getField() instanceof Matrix || is_a($placement->getField(), 'benf\\neo\\Field')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the saved `fields` map of each link in this field, by link UID, for the element's site.
     */
    private function _storedLinkFields(ElementInterface $element): array
    {
        $placementUid = $this->layoutElement?->uid;

        if (!$placementUid || !$element->id || !$element->siteId || $element instanceof LinkInterface) {
            return [];
        }

        $content = (new Query())
            ->select(['content'])
            ->from('{{%elements_sites}}')
            ->where(['elementId' => $element->id, 'siteId' => $element->siteId])
            ->scalar();
        $content = \verbb\hyper\content\ElementContentStore::decodeStored($content === false ? null : $content);
        $links = is_array($content) ? \verbb\hyper\content\ElementContentStore::decodeStored($content[$placementUid] ?? null) : null;
        $fields = [];
        $shared = [];

        foreach (is_array($links) ? $links : [] as $link) {
            if (is_array($link) && is_string($link['uid'] ?? null) && is_array($link['fields'] ?? null)) {
                // Links sharing a UID can't be told apart, so each falls back to its own payload.
                if (array_key_exists($link['uid'], $fields)) {
                    $shared[$link['uid']] = true;
                }

                $fields[$link['uid']] = $link['fields'];
            }
        }

        return array_diff_key($fields, $shared);
    }

    private function _getLinkTypeInfoForInput(?ElementInterface $element, string $placeholderKey): array
    {
        $linkTypeInfo = [];

        $view = Craft::$app->getView();
        $oldNamespace = $view->getNamespace();

        // Disable deltas while we render our fields
        $isDeltaRegistrationActive = $view->getIsDeltaRegistrationActive();
        $view->setIsDeltaRegistrationActive(false);

        $ownerSiteId = $element?->siteId ?? Craft::$app->getSites()->getCurrentSite()->id;

        foreach ($this->getLinkTypes() as $linkType) {
            if (!$linkType->enabled) {
                continue;
            }

            $linkType = clone $linkType;
            $linkType->field = $this;

            $view->startJsBuffer();
            $view->startScriptBuffer();

            // Create a fake link ID so that some fields like Matrix will work with this fake element
            $linkType->id = rand();
            $linkType->setOwner($element);
            // Relation fields on the layout resolve site from the Link element.
            $linkType->siteId = $ownerSiteId;

            // New links prefill the URL default, matching `Links::createDefaultContentLink()`. The input
            // template only shows the stored value, so saved links without a URL stay blank.
            if ($linkType instanceof linkTypes\Url && $linkType->defaultLinkValue !== null && $linkType->defaultLinkValue !== '') {
                $linkType->linkValue = $linkType->defaultLinkValue;
            }

            // Disregard the namespace of parent fields, or even using `fields`. This keeps our field data separate to Craft
            $view->setNamespace('hyperData[__HYPER_BLOCK_' . $placeholderKey . '__]');

            // Render the fields' HTML and JS to be injected in Vue, along with the config for a new link
            $linkTypeSettings = [
                'type' => get_class($linkType),
                'label' => Craft::t('hyper', $linkType->label),
                'handle' => $linkType->handle,
                'tabCount' => $linkType->getTabCount(),
                'html' => $this->_getBlockHtml($view, $linkType),
            ];

            $js = $view->clearJsBuffer(false);
            $scripts = $view->clearScriptBuffer();
            $linkTypeSettings['js'] = $this->_composeDeferredJs($js, $scripts, $placeholderKey);

            $linkTypeInfo['linkTypes'][] = $linkTypeSettings;
        }

        $view->setNamespace($oldNamespace);
        $view->setIsDeltaRegistrationActive($isDeltaRegistrationActive);

        return $linkTypeInfo;
    }

    private function _getLinksForInput(LinkCollection $links, string $placeholderKey, ?ElementInterface $element = null): array
    {
        $preppedValues = [];

        // Do not auto-seed a blank single-link row — empty fields show an Add CTA.
        // Still honour minLinks for multi-link fields.
        if ($this->multipleLinks && $this->minLinks) {
            // Seed min links server-side so client init does not mutate the hidden store JSON.
            $linkList = $links->getLinks();
            $toCreate = $this->minLinks - count($linkList);

            for ($i = 0; $i < $toCreate; $i++) {
                $link = Hyper::$plugin->getLinks()->createDefaultContentLink($this, $this->defaultLinkType);

                if ($link) {
                    $linkList[] = $link;
                }
            }

            if ($toCreate > 0) {
                $links->setLinks($linkList);
            }
        }

        $view = Craft::$app->getView();
        $oldNamespace = $view->getNamespace();

        // Disable deltas while we render our fields
        $isDeltaRegistrationActive = $view->getIsDeltaRegistrationActive();
        $view->setIsDeltaRegistrationActive(false);

        $ownerSiteId = $element?->siteId ?? Craft::$app->getSites()->getCurrentSite()->id;

        // Control panel requests don't prime links, so load the destinations every
        // element link input shows together rather than one query per link.
        Hyper::$plugin->getLinkRelations()->primeLinkTargets($links->getLinks());

        // For each Link element, render the fields and convert to an array
        foreach ($links->getLinks() as $key => $link) {
            $view->startJsBuffer();
            $view->startScriptBuffer();

            // Create a fake link ID so that some fields like Matrix will work with this fake element
            $link->id = rand();
            $link->setOwner($element);
            $link->siteId = $ownerSiteId;

            // Disregard the namespace of parent fields, or even using `fields`. This keeps our field data separate to Craft
            $view->setNamespace('hyperData[__HYPER_BLOCK_' . $placeholderKey . '__]');

            $preppedValues[$key] = $link->getInputConfig();
            $preppedValues[$key]['id'] = $link->id;
            $preppedValues[$key]['serialized'] = $link->getSerializedValues();
            $preppedValues[$key]['html'][$link->handle] = $this->_getBlockHtml($view, $link);

            $js = $view->clearJsBuffer(false);
            $scripts = $view->clearScriptBuffer();
            $preppedValues[$key]['js'][$link->handle] = $this->_composeDeferredJs($js, $scripts, $placeholderKey);
        }

        $view->setNamespace($oldNamespace);
        $view->setIsDeltaRegistrationActive($isDeltaRegistrationActive);

        return $preppedValues;
    }

    private function _parseBlockPlaceholder(string $html, string $linkId, string $placeholderKey): string
    {
        if ($html === '') {
            return '';
        }

        return str_replace('__HYPER_BLOCK_' . $placeholderKey . '__', $linkId, $html);
    }

    private function _namespaceDeferredFieldPayload(string $payload): string
    {
        if ($payload === '') {
            return '';
        }

        // The final owner namespace can change when Matrix inserts a fresh entry, and is
        // resolved by the mounted Hyper input immediately before this payload executes.
        $namespace = self::DEFERRED_INPUT_NAMESPACE;
        $normalized = Html::id($namespace);

        $payload = Html::namespaceAttributes($payload, $namespace);
        $payload = Html::namespaceInputs($payload, $namespace);

        // Craft CP input constructors pass element ids in JSON (e.g. EntrySelectInput).
        $payload = preg_replace(
            '/"id"\s*:\s*"(hyperData-[^"]+)"/',
            '"id":"' . $normalized . '-$1"',
            $payload,
        ) ?? $payload;

        // Constructors also take bare IDs (MatrixInput) and quoted #selectors.
        // All HTML IDs received the fields prefix, so these strings must match.
        $payload = preg_replace_callback(
            '/([\'"])(#?)(hyperData-[^\'"]+)\\1/',
            static fn($m) => $m[1] . $m[2] . $normalized . '-' . $m[3] . $m[1],
            $payload,
        ) ?? $payload;

        // Native Matrix uses namespace/baseInputName, not just a property named name.
        $payload = preg_replace(
            '/"hyperData(\\[[^" ]+)"/',
            '"' . $namespace . '[hyperData]$1"',
            $payload,
        ) ?? $payload;

        // Twig's JS escaping writes dashes and brackets as Unicode escapes in table constructors.
        $payload = preg_replace_callback(
            '/([\'"])(#?)hyperData(\\\\u002[dD])/',
            static fn($m) => $m[1] . $m[2] . $normalized . '-hyperData' . $m[3],
            $payload,
        ) ?? $payload;

        $payload = preg_replace_callback(
            '/([\'"])hyperData(\\\\u005[bB])/',
            static fn($m) => $m[1] . $namespace . '[hyperData]' . $m[2],
            $payload,
        ) ?? $payload;

        // Matrix and Neo inputs inside a link keep their rows in its JSON, not as elements.
        $payload = str_replace('new Craft.MatrixInput(', 'new Craft.Hyper.MatrixInput(', $payload);
        $payload = str_replace('Neo.createInput(', 'Craft.Hyper.NeoInput(', $payload);
        // Content Blocks inside a link aren't saved, so Craft's editor can't refresh their conditional fields.
        $payload = str_replace('new Craft.ContentBlockEditor(', 'new Craft.Hyper.ContentBlockEditor(', $payload);

        return $payload;
    }

    private function _getBlockHtml(View $view, LinkInterface $link): string
    {
        if ($link instanceof linkTypes\MissingLink) {
            // The surrounding block owns the unavailable-type warning and recovery controls.
            return '';
        }

        try {
            $linkFieldLayout = $link->getFieldLayout();

            if (!$linkFieldLayout) {
                return $this->_getBlockStatePanelHtml(
                    Craft::t('hyper', 'Link fields unavailable'),
                    Craft::t('hyper', 'Hyper could not render this link’s fields. Resave the field settings or reload the page.'),
                    Craft::t('hyper', 'No field layout was returned for this link type.'),
                );
            }

            $form = \verbb\hyper\helpers\LinkLayout::createForm($this, $link, $this->_isStatic);
            $state = [
                'conditional' => \verbb\hyper\helpers\LinkLayout::hasElementConditions($link),
                'tabs' => array_map(static fn($tab) => ['uid' => $tab->getUid(), 'label' => $tab->getName()], $form->tabs),
            ];

            return $view->namespaceInputs($form->render()) . Html::tag('template', Html::encode(Json::encode($state)), ['data-hyper-layout-state' => true]);
        } catch (Throwable $e) {
            $details = Craft::t('hyper', 'Unable to render field - {message} {file}:{line}', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            Hyper::error($details);

            return $this->_getBlockStatePanelHtml(
                Craft::t('hyper', 'Link fields unavailable'),
                Craft::t('hyper', 'Hyper could not render this link’s fields. Reload the page, then check the field settings if the problem continues.'),
                $details,
            );
        }
    }

    private function _getBlockStatePanelHtml(string $heading, string $message, ?string $details = null): string
    {
        $content = Html::tag('p', Html::encode($message));

        if ($details) {
            $content .= Html::tag('pre', Html::encode($details), ['slot' => 'details']);
        }

        return Html::tag('pk-state-panel', $content, [
            'variant' => 'error',
            'size' => 'sm',
            'heading' => $heading,
            'announce' => 'polite',
            'details-label' => Craft::t('hyper', 'Technical details'),
            'copy-label' => Craft::t('hyper', 'Copy details'),
            'copied-label' => Craft::t('hyper', 'Details copied.'),
            'copyable' => (bool)$details,
        ]);
    }

    private function _getLinkTypeSettings(): array
    {
        $linkTypes = [];

        $linksService = Hyper::$plugin->getLinks();

        // Shared fields render a hidden custom editor seeded from their selected config.
        if (!$this->hasCustomLinkTypes()) {
            $shell = new self([
                'linkTypeConfig' => LinkTypeConfigs::CUSTOM_HANDLE,
                'linkTypes' => Hyper::$plugin->getLinkTypeConfigs()->createDetachedCopy($this->linkTypeConfig),
            ]);

            return $shell->_getLinkTypeSettings();
        }

        // For any already-saved link type settings, prep them
        foreach ($this->getLinkTypes() as $linkType) {
            $linkTypes[] = $this->_getLinkTypeSettingsConfig($linkType);
        }

        $registeredLinkTypes = $linksService->getAllLinkTypes();

        // Sort alphabetically by label
        sort($registeredLinkTypes);

        // Then, ensure that we always have at least one instance of a registered link type
        foreach ($registeredLinkTypes as $linkTypeClass) {
            $hasLinkType = ArrayHelper::firstWhere($linkTypes, 'type', $linkTypeClass);

            if ($hasLinkType) {
                continue;
            }

            $linkType = Hyper::$plugin->getLinks()->createSettingsPrototype($linkTypeClass);
            $linkTypes[] = $this->_getLinkTypeSettingsConfig($linkType);
        }

        foreach ($linkTypes as $key => $linkType) {
            // Encode the `layoutConfig` as we require it to be a JSON-string in Vue templates
            if (is_array($linkType['layoutConfig'])) {
                $linkTypes[$key]['layoutConfig'] = Json::encode($linkType['layoutConfig']);
            }
        }

        return $linkTypes;
    }

    private function _composeDeferredJs(string|false $js, array|false $scripts, string $placeholderKey): string
    {
        $payload = '';

        if (is_string($js) && $js !== '') {
            // Keep registerJs() output deferred with a stable script ID.
            $payload .= '<script id="hyper-__HYPER_BLOCK_' . $placeholderKey . '__-script">' . $js . '</script>';
        }

        if (is_array($scripts)) {
            // registerScriptWithVars() output (e.g. CKEditor module scripts) is already full <script> tags.
            $scriptHtml = $this->_flattenScriptBuffer($scripts);

            if ($scriptHtml !== '') {
                $payload .= $scriptHtml;
            }
        }

        return $payload;
    }

    private function _flattenScriptBuffer(array $scripts): string
    {
        $output = '';
        $positions = [View::POS_HEAD, View::POS_BEGIN, View::POS_END];

        foreach ($positions as $position) {
            if (!empty($scripts[$position]) && is_array($scripts[$position])) {
                $output .= implode("\n", $scripts[$position]) . "\n";
                unset($scripts[$position]);
            }
        }

        // Include any unexpected positions to avoid dropping registered scripts.
        foreach ($scripts as $positionScripts) {
            if (is_array($positionScripts) && $positionScripts) {
                $output .= implode("\n", $positionScripts) . "\n";
            }
        }

        return $output;
    }

    private function _getLinkTypeSettingsConfig(LinkInterface $linkType): array
    {
        $view = Craft::$app->getView();
        $linkTypeClass = get_class($linkType);

        // Setup defaults. Built-in single instances default to the short, author-owned
        // type key (e.g. `url`) so handles and GraphQL names stay clean and guessable.
        $linkType->label = $linkType->label ?? $linkType::displayName();
        $linkType->handle = $linkType->handle ?? $linkTypeClass::typeKey();

        // Twig already namespaces inputs via the field settings wrapper and `linkTypes[…]` block.
        // Running namespaceInputs() here would double-prefix names (types[…][types][…]) and break saves.
        $view->startJsBuffer();
        $html = $view->renderTemplate('hyper/field/_link-type-settings', [
            'field' => $this,
            'linkType' => $linkType,
            // `isCustom` is now a real stored flag — no longer inferred from the handle string.
            'isCustom' => $linkType->isCustom,
        ]);
        $html = str_replace('__LINK_TYPE__', $linkType->handle, $html);
        $js = $view->clearJsBuffer();

        // Render the template again, but with no field context for the template for new links
        $newLink = new $linkTypeClass();
        $newLink->label = 'New ' . $linkType::displayName();
        $newLink->isNew = true;

        $view->startJsBuffer();
        $htmlTemplate = $view->renderTemplate('hyper/field/_link-type-settings', [
            'field' => new HyperField(),
            'linkType' => $newLink,
            'isCustom' => true,
        ]);
        $jsTemplate = $view->clearJsBuffer();

        // The template travels as JSON, which Craft's outer namespacing never reaches. Apply the
        // active namespace here so new link types post with the field settings and their IDs
        // match the already-namespaced JS. This is a no-op on the Link Type Config page.
        $htmlTemplate = $view->namespaceInputs($htmlTemplate);

        return array_merge($linkType->getSettingsConfig(), [
            'displayName' => $linkType::displayName(),
            'hasErrors' => $linkType->hasErrors(),
            'handle' => $linkType->handle,
            'html' => $html,
            'js' => $js,
            'htmlTemplate' => $htmlTemplate,
            'jsTemplate' => $jsTemplate,
        ]);
    }

    private function _normalizeLayoutConfig(array $config = []): array
    {
        // This is supremely stupid. When settings for the field layout come through when editing the field
        // they'll contain extra info. Project Config, for some bizarre reason, strips this out - which is fine -
        // but doesn't re-index the array. So we end up with inconsistent `__assoc__` content in project config!
        // The way to get around this is to pass it all through the PC helpers before setting on the link.
        $layoutConfig = $config['layoutConfig'] ?? [];

        if (is_string($layoutConfig)) {
            $layoutConfig = Json::decode($layoutConfig);
        }

        // Ensure we remove `uid` from the `layoutConfig` - we don't want it
        ArrayHelper::remove($layoutConfig, 'uid');

        if (!is_array($layoutConfig)) {
            return [];
        }

        $firstTab = $layoutConfig['tabs'][0] ?? [];

        // We only need to run this when the field layout config is not already transformed. As this is called each `setLinkTypes()`
        // it'll be run even when reading from the database or project config, where it's already "correct". We're checking on `userCondition`
        // purely because that's a value we know is stripped out by project config's saving mechanism for a field layout.
        if (array_key_exists('userCondition', $firstTab)) {
            $newLayout = FieldLayout::createFromConfig($layoutConfig);
            $fieldLayoutConfig = $newLayout->getConfig();

            $fieldLayoutConfig = ProjectConfig::packAssociativeArrays($fieldLayoutConfig);
            $fieldLayoutConfig = ProjectConfig::cleanupConfig($fieldLayoutConfig);

            return ProjectConfig::unpackAssociativeArrays($fieldLayoutConfig);
        }

        // Fix potential Craft 5.8+ issue
        if (isset($layoutConfig['cardThumbAlignment']) && is_array($layoutConfig['cardThumbAlignment'])) {
            $layoutConfig['cardThumbAlignment'] = reset($layoutConfig['cardThumbAlignment']);
        }

        return $layoutConfig;
    }

    private function _getCacheKey(string $key): string
    {
        return $this->id . '-' . $this->handle . '-' . $key;
    }

    private function _renderLink(mixed $value): string
    {
        if (!($value instanceof LinkCollection)) {
            return '';
        }

        if (!$value->getUrl()) {
            return '';
        }

        return Html::tag('a', Html::encode((string)$value->getText()), [
            'href' => $value->getUrl(),
            'rel' => 'noopener',
            'target' => '_blank',
            'class' => 'go',
            'title' => Craft::t('app', 'Visit webpage'),
        ]);
    }
}
