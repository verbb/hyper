<?php
namespace verbb\hyper\integrations\feedme\fields;

use verbb\hyper\fields\HyperField;
use verbb\hyper\links as linkTypes;

use craft\base\ElementInterface;
use craft\base\FieldInterface as CraftFieldInterface;
use craft\fields\Matrix;
use craft\helpers\StringHelper;

use Throwable;

use yii\base\Event;

use craft\feedme\base\Field;
use craft\feedme\base\FieldInterface;
use craft\feedme\events\CompareContentEvent;
use craft\feedme\helpers\BaseHelper;
use craft\feedme\helpers\DataHelper;
use craft\feedme\services\Process;

use Cake\Utility\Hash;

class Hyper extends Field implements FieldInterface
{
    // Static Methods
    // =========================================================================

    public static function registerContentComparison(string $processClass = Process::class): void
    {
        // Feed Me added this event in 6.9.0, and earlier 6.x releases are still supported. Without it,
        // Feed Me saves every matched row, as before.
        if (!defined($processClass . '::EVENT_COMPARE_CONTENT')) {
            return;
        }

        Event::on($processClass, constant($processClass . '::EVENT_COMPARE_CONTENT'), function(CompareContentEvent $event) {
            self::prepareContentForComparison($event);
        });
    }

    /**
     * Feed Me skips a row when its parsed content matches the element's serialized field values. Parsed
     * Hyper values use import keys and carry no link uids, so they never matched and every unchanged row
     * was saved again. Serialize the parsed value through the field and ignore link uids on both sides.
     * Hyper fields inside Matrix or Neo are compared under the outer field's handle, so walk those too.
     *
     * Feed Me compares top-level values loosely, where "1" equals "01", so decide strictly here. Only hand
     * Feed Me a matching pair when the values really are the same, and otherwise leave the originals,
     * which never match, so the row is saved.
     */
    public static function prepareContentForComparison(CompareContentEvent $event): void
    {
        $field = $event->element->getFieldLayout()?->getFieldByHandle($event->handle);

        // Leave attributes to Feed Me's own comparison.
        if (!$field) {
            return;
        }

        try {
            // Leave fields without nested layouts to Feed Me too. Matrix, Neo and Vizy fields are compared
            // here even when they hold no Hyper field, which gives the same result as Feed Me's comparison.
            // A third-party getBlockTypes() can differ from Neo's, so look the layouts up inside the try.
            if (!$field instanceof HyperField && !self::_getNestedFieldLayouts($field)) {
                return;
            }

            $existingValue = self::_prepareValueForComparison($field, $event->existingValue, false);
            $newValue = self::_prepareValueForComparison($field, $event->newValue, true, $event->element);
        } catch (Throwable) {
            // Leave the values as they were, so Feed Me saves the row as it would have anyway.
            return;
        }

        if (!is_array($existingValue) || !is_array($newValue) || !self::_valuesMatch(array_values($existingValue), array_values($newValue))) {
            return;
        }

        $event->existingValue = $existingValue;
        $event->newValue = $existingValue;
    }

    private static function _prepareValueForComparison(CraftFieldInterface $field, mixed $value, bool $isParsed, ?ElementInterface $element = null): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        if ($field instanceof HyperField) {
            if ($isParsed) {
                $value = $field->serializeValue($field->normalizeValue($value, $element), $element);
            }

            // Saved links keep their uid, but parsed links mint a new one each time.
            foreach ($value as $key => $link) {
                if (is_array($link)) {
                    unset($value[$key]['uid']);
                }
            }

            return $value;
        }

        $layouts = self::_getNestedFieldLayouts($field);

        if (!$layouts) {
            return $value;
        }

        // Matrix and Neo values are keyed by entry or block, each with its type handle and field values.
        foreach ($value as $key => $block) {
            $layout = $layouts[$block['type'] ?? null] ?? null;

            if (!$layout || !is_array($block['fields'] ?? null)) {
                continue;
            }

            foreach ($block['fields'] as $handle => $nestedValue) {
                $nestedField = $layout->getFieldByHandle($handle);

                if ($nestedField) {
                    $value[$key]['fields'][$handle] = self::_prepareValueForComparison($nestedField, $nestedValue, $isParsed);
                }
            }
        }

        return $value;
    }

    private static function _valuesMatch(mixed $first, mixed $second): bool
    {
        if (!is_array($first) || !is_array($second)) {
            return $first === $second;
        }

        // Match Feed Me's own nested comparison, which ignores empty values and key order.
        $isSet = static fn(mixed $value): bool => $value !== null && $value !== '' && $value !== [];
        $first = array_filter($first, $isSet);
        $second = array_filter($second, $isSet);

        if (count($first) !== count($second) || array_diff_key($first, $second)) {
            return false;
        }

        foreach ($first as $key => $value) {
            if (!self::_valuesMatch($value, $second[$key])) {
                return false;
            }
        }

        return true;
    }

    private static function _getNestedFieldLayouts(CraftFieldInterface $field): array
    {
        // Neo is optional, so recognise its field by its block types rather than its class.
        $types = match (true) {
            $field instanceof Matrix => $field->getEntryTypes(),
            method_exists($field, 'getBlockTypes') => $field->getBlockTypes(),
            default => [],
        };

        $layouts = [];

        foreach ($types as $type) {
            $layouts[$type->handle] = $type->getFieldLayout();
        }

        return $layouts;
    }


    // Properties
    // =========================================================================

    public static $name = 'HyperField';
    public static $class = HyperField::class;


    // Templates
    // =========================================================================

    public function getMappingTemplate(): string
    {
        return 'hyper/_integrations/feed-me/field';
    }


    // Public Methods
    // =========================================================================

    public function parseField(): ?array
    {
        $multipleLinks = Hash::get($this->field, 'settings.multipleLinks');

        $preppedData = [];
        $fieldData = [];
        $complexFields = [];

        $fields = Hash::get($this->fieldInfo, 'fields');

        if (!$fields) {
            return null;
        }

        $linkPath = $this->_getLinkPath($fields);

        foreach ($this->feedData as $nodePath => $value) {
            foreach ($this->_getFieldMappingsForNodePath($nodePath, $fields) as $fieldInfo) {
                $subFieldHandle = $fieldInfo['subFieldHandle'];
                $subFieldInfo = $fieldInfo['subFieldInfo'];
                $isComplexField = $fieldInfo['isComplexField'];

                if ($multipleLinks) {
                    $nodePathSegments = explode('/', $nodePath);


                    $blockIndex = 0;
                    $path = [];

                    // Parent importers retain their indexes. Stop at this link's
                    // mapped parent, before any arrays in its custom fields.
                    foreach ($nodePathSegments as $segment) {
                        if (is_numeric($segment)) {
                            $blockIndex = $segment;

                            if (!$linkPath) {
                                break;
                            }
                        } else {
                            $path[] = $segment;

                            if ($path !== array_slice($linkPath, 0, count($path))) {
                                break;
                            }
                        }
                    }

                    $key = $blockIndex . '.' . $subFieldHandle;
                } else {
                    $key = $subFieldHandle;
                }

                // Check for complex fields (think Table, Super Table, etc), essentially anything that has
                // sub-fields, and doesn't have data directly mapped to the field itself. It needs to be
                // accumulated here (so its in the right order), but grouped based on the field and block
                // its in. A little bit annoying, but no better ideas...
                if ($isComplexField) {
                    $complexFields[$key]['info'] = $subFieldInfo;
                    $complexFields[$key]['data'][$nodePath] = $value;

                    continue;
                }

                // Swap out the node-path stored in the field-mapping info, because
                // it'll be generic MatrixBlock/Images not MatrixBlock/0/Images/0 like we need
                $subFieldInfo['node'] = $nodePath;

                // Parse each field via their own fieldtype service
                $parsedValue = $this->_parseSubField($this->feedData, $subFieldHandle, $subFieldInfo);

                // Finish up with the content, also sort out cases where there's array content
                if (isset($fieldData[$key]) && is_array($fieldData[$key])) {
                    $fieldData[$key] = array_merge_recursive($fieldData[$key], $parsedValue);
                } else {
                    $fieldData[$key] = $parsedValue;
                }
            }
        }

        // Handle some complex fields that don't directly have nodes, but instead have nested properties mapped.
        // They have their mapping setup on sub-fields, and need to be processed all together, which we've already prepared.
        // Additionally, we only want to supply each field with a sub-set of data related to that specific block and field
        // otherwise, we get the field class processing all blocks in one go - not what we want.
        foreach ($complexFields as $key => $complexInfo) {
            $parts = explode('.', $key);
            $subFieldHandle = $multipleLinks ? $parts[1] : $parts[0];

            $subFieldInfo = Hash::get($complexInfo, 'info');
            $nodePaths = Hash::get($complexInfo, 'data');

            $parsedValue = $this->_parseSubField($nodePaths, $subFieldHandle, $subFieldInfo);

            if (isset($fieldData[$key])) {
                $fieldData[$key] = array_merge_recursive($fieldData[$key], $parsedValue);
            } else {
                $fieldData[$key] = $parsedValue;
            }
        }

        ksort($fieldData, SORT_NUMERIC);

        // check if all values in fieldData are empty strings
        $allEmpty = true;
        $hasValue = static fn(mixed $value): bool => $value !== null && $value !== false && $value !== '' && $value !== [];

        $customFieldHandles = Hash::extract($this->field->getLinkTypeFields(), '{n}.handle');

        // New, we've got a collection of prepared data, but its formatted a little rough, due to catering for
        // sub-field data that could be arrays or single values. Let's build our Matrix-ready data
        foreach ($fieldData as $blockSubFieldHandle => $value) {
            if ($multipleLinks) {
                $handles = explode('.', $blockSubFieldHandle);
                $blockIndex = 'new' . ($handles[0] + 1);
                $subFieldHandle = $handles[1];

                $blockPrefix = $blockIndex . '.';
            } else {
                $subFieldHandle = $blockSubFieldHandle;
                $blockPrefix = '';
            }

            if (in_array($subFieldHandle, $customFieldHandles)) {
                $preppedData[$blockPrefix . 'fields.' . $subFieldHandle] = $value;
            } else {
                $preppedData[$blockPrefix . $subFieldHandle] = $value;
            }

            if ((is_scalar($value) && $hasValue($value)) || (is_array($value) && array_filter($value, $hasValue))) {
                $allEmpty = false;
            }
        }

        // if there's nothing in the prepped data, return null, as if mapping doesn't exist
        if (empty($preppedData)) {
            return null;
        }

        // if everything in the $preppedData[][fields] is empty - return empty array
        if ($allEmpty === true) {
            return [];
        }

        if ($multipleLinks) {
            $results = Hash::expand($preppedData);
        } else {
            $results = [Hash::expand($preppedData)];
        }

        $fullResults = [];

        foreach ($results as $result) {
            foreach ($fields as $handle => $info) {
                if (in_array($handle, $customFieldHandles, true)) {
                    if (!isset($result['fields'][$handle])) {
                        $result['fields'][$handle] = $info['default'] ?? '';
                    }

                    continue;
                }

                if (!isset($result[$handle])) {
                    $result[$handle] = $info['default'] ?? '';
                }

                // New Window maps as a lightswitch, so parse values such as "false" or "no" the same
                // way Feed Me's Lightswitch field does, rather than letting PHP cast them to true.
                if ($handle === 'newWindow' && is_scalar($result[$handle]) && $result[$handle] !== '') {
                    $result[$handle] = BaseHelper::parseBoolean($result[$handle]);
                }

                if ($handle == 'type') {
                    // Convert the link type to handle
                    $typeMap = [
                        'asset' => linkTypes\Asset::class,
                        'category' => linkTypes\Category::class,
                        'custom' => linkTypes\Custom::class,
                        'email' => linkTypes\Email::class,
                        'entry' => linkTypes\Entry::class,
                        'site' => linkTypes\Site::class,
                        'tel' => linkTypes\Phone::class,
                        'url' => linkTypes\Url::class,
                        'user' => linkTypes\User::class,
                    ];

                    $type = $result[$handle] ?? null;
                    $linkTypeClass = $typeMap[$type] ?? null;

                    if ($linkTypeClass) {
                        $linkTypeHandle = $linkTypeClass::typeKey();
                    } else {
                        $linkTypeHandle = $type;
                    }

                    $result['handle'] = $linkTypeHandle;
                    unset($result[$handle]);
                }
            }

            $fullResults[] = $result;
        }

        return $fullResults;
    }

    // Private Methods
    // =========================================================================

    private function _getLinkPath(array $fields): array
    {
        foreach (['linkValue', 'linkText', 'type', ...array_keys($fields)] as $handle) {
            $node = $fields[$handle]['node'] ?? null;

            if (is_string($node) && $node !== '' && $node !== 'usedefault') {
                $path = explode('/', $node);
                array_pop($path);

                return $path;
            }
        }

        return [];
    }

    private function _getFieldMappingsForNodePath($nodePath, $fields): iterable
    {
        $feedPath = preg_replace('/(\/\d+\/)/', '/', $nodePath);
        $feedPath = preg_replace('/^(\d+\/)|(\/\d+)/', '', $feedPath);

        foreach ($fields as $subFieldHandle => $subFieldInfo) {
            $node = Hash::get($subFieldInfo, 'node');

            $nestedFieldNodes = Hash::extract($subFieldInfo, 'fields.{*}.node');

            $isComplexField = in_array($feedPath, $nestedFieldNodes);

            if ($isComplexField || $feedPath == $node) {
                yield [
                    'subFieldHandle' => $subFieldHandle,
                    'subFieldInfo' => $subFieldInfo,
                    'isComplexField' => $isComplexField,
                ];
            }
        }
    }

    private function _parseSubField($feedData, $subFieldHandle, $subFieldInfo): mixed
    {
        $subFieldClassHandle = Hash::get($subFieldInfo, 'field');

        if (!isset($subFieldClassHandle)) {
            return DataHelper::fetchValue($this->feedData, $subFieldInfo, $this->feed);
        }

        $subField = Hash::extract($this->field->getLinkTypeFields(), '{n}[handle=' . $subFieldHandle . ']')[0] ?? null;

        if (!$subField instanceof $subFieldClassHandle) {
            $subFieldClassHandle = \craft\fields\Entries::class;
        }

        $class = \craft\feedme\Plugin::$plugin->fields->getRegisteredField($subFieldClassHandle);
        $class->feedData = $feedData;
        $class->fieldHandle = $subFieldHandle;
        $class->fieldInfo = $subFieldInfo;
        $class->field = $subField;
        $class->element = $this->element;
        $class->feed = $this->feed;

        // Get our content, parsed by this fields service function
        return $class->parseField();
    }
}
