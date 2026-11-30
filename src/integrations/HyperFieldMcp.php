<?php
namespace verbb\hyper\integrations;

use verbb\hyper\base\ElementLink;
use verbb\hyper\base\Link;
use verbb\hyper\fields\HyperField;
use verbb\hyper\links\Custom;
use verbb\hyper\links\Email;
use verbb\hyper\links\Embed;
use verbb\hyper\links\MissingLink;
use verbb\hyper\links\Phone;
use verbb\hyper\links\Site;
use verbb\hyper\links\Url;
use verbb\hyper\models\LinkCollection;

use craft\base\ElementContainerFieldInterface;
use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\base\InputSchemaFieldInterface;
use craft\base\McpOutputFieldInterface;
use craft\elements\ElementCollection;
use craft\elements\db\ElementQueryInterface;
use craft\fields\Json;
use craft\gql\GqlInputSchema;
use craft\mcp\McpOutputContext;

use Throwable;

use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\ListOfType;
use GraphQL\Type\Definition\NonNull;

/**
 * Reads and describes Hyper field values for Craft's MCP tools (Craft 5.12+).
 *
 * A link is read and written with the same keys, so a client can read a field, change it and write it
 * back. Writing replaces the field's links, as setting the field value in PHP does.
 */
class HyperFieldMcp
{
    // Static Methods
    // =========================================================================

    public static function getValue(HyperField $field, mixed $value, ElementInterface $element, McpOutputContext $context): array
    {
        $links = $value instanceof LinkCollection ? $value : $field->normalizeValue($value, $element);
        $data = [];

        // Every stored link, including unfinished ones, as a write replaces them all.
        foreach ($links->getLinks() as $link) {
            if ($link instanceof Link) {
                $data[] = self::_linkValue($link, $context);
            }
        }

        return $data;
    }

    public static function getInputSchema(HyperField $field): array
    {
        $handles = [];
        $typeDescriptions = [];
        $unwritable = [];
        $rules = [];
        $nestedFields = [];

        foreach ($field->getLinkTypes() as $linkType) {
            // Disabled types only keep existing links, so new links can't use them.
            if (!$linkType instanceof Link || $linkType instanceof MissingLink || !$linkType->enabled || !$linkType->handle) {
                continue;
            }

            $link = $field->getLinkTypeByHandle($linkType->handle);

            if (!$link instanceof Link) {
                continue;
            }

            $fieldSchemas = self::_customFieldSchemas($link);

            if ($fieldSchemas === null) {
                $unwritable[] = "`{$link->handle}`";

                continue;
            }

            $handles[] = $link->handle;
            $typeDescriptions[] = sprintf('`%s` (%s): %s', $link->handle, $link->label ?: $link::displayName(), self::_linkValueDescription($link));
            $nestedFields += $fieldSchemas;
            $rules[] = [
                'if' => ['properties' => ['linkTypeHandle' => ['const' => $link->handle]], 'required' => ['linkTypeHandle']],
                'then' => ['properties' => self::_typeProperties($link, $fieldSchemas)],
            ];
        }

        $description = 'Links in this field, in order. Writing replaces all of the field’s links, so include the existing links you want to keep, with their `uid`.';

        if (!$field->multipleLinks) {
            $description .= ' This field holds one link.';
        }

        if ($unwritable) {
            $description .= sprintf(' Links of the %s types have custom fields that can’t be written through MCP, so they can only be edited in the control panel.', implode(', ', $unwritable));
        }

        if (!$handles) {
            return [
                'type' => 'array',
                'description' => $description . ' No link types can be written through MCP.',
                'maxItems' => 0,
            ];
        }

        $schema = [
            'type' => 'array',
            'description' => $description,
            'items' => [
                'type' => 'object',
                'properties' => self::_linkProperties($handles, $typeDescriptions, $nestedFields),
                'required' => ['linkTypeHandle'],
                'additionalProperties' => false,
                'allOf' => $rules,
            ],
        ];

        if (!$field->multipleLinks) {
            $schema['maxItems'] = 1;
        } elseif ($field->maxLinks) {
            $schema['maxItems'] = $field->maxLinks;
        }

        return $schema;
    }

    private static function _linkValue(Link $link, McpOutputContext $context): array
    {
        $layout = $link->getFieldLayout();
        $isElement = $link instanceof ElementLink;

        $data = [
            'linkTypeHandle' => $link->handle,
            'uid' => $link->uid,
            'linkValue' => $isElement ? self::_elementId($link) : $link->linkValue,
            'linkSiteId' => $isElement ? $link->linkSiteId : null,
        ];

        foreach (['linkText', 'linkTitle', 'ariaLabel', 'urlSuffix', 'classes', 'customAttributes'] as $attribute) {
            if ($layout?->isFieldIncluded($attribute)) {
                $data[$attribute] = $link->$attribute;
            }
        }

        // The stored choice, which can predate a layout change. `target` has the result.
        $data['newWindow'] = $link->newWindow;

        // Read-only values, as a template would render the link.
        $data['url'] = $link->getUrl();
        $data['text'] = $link->getText();
        $data['target'] = $link->getTarget();

        // Craft's serializer expands, summarizes or omits the element, and drops the whole link
        // when the user can't view it. Unpublished destinations are included for editors.
        $data['element'] = $isElement ? $link->getElement(null) : null;
        $data['fields'] = self::_fieldValues($link, $context);

        return array_filter($data, static fn(mixed $value): bool => $value !== null && $value !== '' && $value !== []);
    }

    /**
     * Mirrors Craft's element serializer for the custom fields in a link's layout.
     */
    private static function _fieldValues(Link $link, McpOutputContext $context): array
    {
        $layout = $link->getFieldLayout();

        if (!$layout) {
            return [];
        }

        $values = [];
        $fields = $context->public ? $layout->getCustomFields() : $layout->getVisibleCustomFields($link);

        foreach ($fields as $field) {
            $value = $link->getFieldValue($field->handle);

            if ($field instanceof McpOutputFieldInterface) {
                $values[$field->handle] = $field->getMcpValue($value, $link, $context);
            } elseif ($field instanceof ElementContainerFieldInterface && self::_isNestedValue($value)) {
                // Nested entries are left for the serializer to expand, summarize or omit.
                $values[$field->handle] = $value;
            } else {
                $values[$field->handle] = $field->serializeValue($value, $link);
            }
        }

        return $values;
    }

    private static function _linkProperties(array $handles, array $typeDescriptions, array $nestedFields): array
    {
        $string = static fn(string $description): array => ['type' => ['string', 'null'], 'description' => $description];
        $readOnly = ['description' => 'Read-only. Ignored when saving.'];

        return [
            'linkTypeHandle' => [
                'type' => 'string',
                'enum' => $handles,
                'description' => "The link type, which decides what `linkValue` holds.\n\n" . implode("\n", $typeDescriptions),
            ],
            'uid' => ['type' => 'string', 'description' => 'The link’s UID. Keep it when writing back an existing link, and omit it for a new link.'],
            'linkValue' => ['description' => 'The link’s destination, in the format its link type describes.'],
            'linkSiteId' => ['type' => ['integer', 'null'], 'description' => 'For element links, the site to link to the element in. Defaults to the site of the element that owns the field.'],
            'linkText' => $string('Custom text for the link. Leave blank for the default text, such as a linked entry’s title.'),
            'linkTitle' => $string('The link’s `title` attribute.'),
            'ariaLabel' => $string('The link’s `aria-label` attribute.'),
            'urlSuffix' => $string('Text appended to the URL, such as `#contact` or `?ref=footer`.'),
            'classes' => $string('CSS classes for the link, separated by spaces.'),
            'customAttributes' => [
                'type' => 'array',
                'description' => 'Extra HTML attributes for the link.',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'attribute' => ['type' => 'string', 'description' => 'Attribute name, such as `data-track`.'],
                        'value' => ['type' => ['string', 'null'], 'description' => 'Attribute value.'],
                    ],
                    'required' => ['attribute'],
                    'additionalProperties' => false,
                ],
            ],
            'newWindow' => ['type' => ['boolean', 'null'], 'description' => 'Whether the link opens in a new window. Leave blank to use the field’s default. Fields that don’t allow new windows always save false.'],
            'fields' => array_filter([
                'type' => 'object',
                'description' => 'Values for the custom fields in the link type’s layout, keyed by field handle.',
                'properties' => $nestedFields ?: null,
            ]),
            'url' => $readOnly,
            'text' => $readOnly,
            'target' => $readOnly,
            'element' => $readOnly,
        ];
    }

    /**
     * The properties one link type accepts, applied when a link uses it. Attributes missing from the
     * type's layout are rejected, as editors can't see or change them.
     */
    private static function _typeProperties(Link $link, array $fieldSchemas): array
    {
        $layout = $link->getFieldLayout();
        $properties = [];

        $properties['linkValue'] = $layout?->isFieldIncluded('linkValue') ? self::_linkValueSchema($link) : false;

        foreach (['linkText', 'linkTitle', 'ariaLabel', 'urlSuffix', 'classes', 'customAttributes'] as $attribute) {
            if (!$layout?->isFieldIncluded($attribute)) {
                $properties[$attribute] = false;
            }
        }

        if (!$link instanceof ElementLink) {
            $properties['linkSiteId'] = false;
        }

        $properties['fields'] = [
            'properties' => $fieldSchemas ?: null,
            'additionalProperties' => false,
        ];

        return array_map(static fn(mixed $schema): mixed => is_array($schema) ? array_filter($schema, static fn(mixed $value): bool => $value !== null) : $schema, $properties);
    }

    private static function _linkValueSchema(Link $link): array
    {
        $description = self::_linkValueDescription($link);

        if ($link instanceof ElementLink) {
            return ['type' => 'integer', 'description' => $description];
        }

        if ($link instanceof Embed) {
            return [
                'anyOf' => [
                    ['type' => 'string'],
                    ['type' => 'object', 'properties' => ['url' => ['type' => 'string']], 'required' => ['url']],
                ],
                'description' => $description,
            ];
        }

        if ($link instanceof Site) {
            $siteUids = array_values(array_filter(array_column($link->getSiteOptions(), 'value')));

            return ['type' => 'string', 'enum' => $siteUids ?: [''], 'description' => $description];
        }

        if ($link instanceof Url || $link instanceof Custom || $link instanceof Email || $link instanceof Phone) {
            return ['type' => 'string', 'description' => $description];
        }

        // Link types from other plugins can store any value their own input submits.
        return ['description' => $description];
    }

    private static function _linkValueDescription(Link $link): string
    {
        if (!$link->getFieldLayout()?->isFieldIncluded('linkValue')) {
            return 'No destination, so omit `linkValue`.';
        }

        if ($link instanceof ElementLink) {
            $elementType = $link::elementType();

            return sprintf('`linkValue` is the ID of the linked %s.', $elementType::lowerDisplayName());
        }

        if ($link instanceof Embed) {
            return '`linkValue` is the URL to embed. Hyper fetches its embed code when the link is refreshed in the control panel or with the `hyper/content/refresh-embeds` command. Write an existing link’s object back unchanged to keep its fetched data.';
        }

        if ($link instanceof Site) {
            $sites = array_map(
                static fn(array $option): string => "{$option['value']} ({$option['label']})",
                array_values(array_filter($link->getSiteOptions(), static fn(array $option): bool => $option['value'] !== '')),
            );

            return '`linkValue` is the UID of the linked site: ' . ($sites ? implode(', ', $sites) : 'none are available') . '.';
        }

        if ($link instanceof Url && $link->fixedLinkValue && $link->defaultLinkValue !== null && $link->defaultLinkValue !== '') {
            return sprintf('`linkValue` is always `%s` for this link type, whatever you write.', $link->defaultLinkValue);
        }

        return match (true) {
            $link instanceof Url => '`linkValue` is a URL, such as `https://example.com` or `/contact`.',
            $link instanceof Custom => '`linkValue` is a complete URI, such as `mailto:sales@example.com?subject=Hello`.',
            $link instanceof Email => '`linkValue` is an email address.',
            $link instanceof Phone => '`linkValue` is a phone number.',
            default => '`linkValue` is the destination, as the link type’s control panel input stores it.',
        };
    }

    /**
     * Returns the schemas of the custom fields in a link's layout, or null when one of them can't be
     * written through MCP.
     */
    private static function _customFieldSchemas(Link $link): ?array
    {
        $schemas = [];

        foreach ($link->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            if (!$field->handle) {
                continue;
            }

            $schema = self::_customFieldSchema($field);

            if ($schema === null) {
                return null;
            }

            $schemas[$field->handle] = $schema;
        }

        return $schemas;
    }

    /**
     * Describes a custom field as Craft does for an element's own fields.
     */
    private static function _customFieldSchema(FieldInterface $field): ?array
    {
        if (!$field instanceof InputSchemaFieldInterface && !$field instanceof Json && self::_needsGqlNormalization($field)) {
            return null;
        }

        // A field whose schema can't be built accepts anything, as in Craft's own field schemas.
        try {
            $schema = match (true) {
                $field instanceof InputSchemaFieldInterface => $field->getInputSchema(),
                $field instanceof Json => [],
                default => GqlInputSchema::fromType($field->getContentGqlMutationArgumentType()),
            };
        } catch (Throwable) {
            $schema = [];
        }

        $schema = GqlInputSchema::withNull($schema);
        $schema['title'] = $field->name;

        if ($field->instructions !== null && $field->instructions !== '') {
            $schema['description'] = isset($schema['description']) && $schema['description'] !== ''
                ? "{$schema['description']}\n\n{$field->instructions}"
                : $field->instructions;
        }

        return array_filter($schema, static fn(mixed $value): bool => $value !== null && $value !== '');
    }

    /**
     * Craft converts GraphQL-shaped input, such as Matrix entries, before setting an element's own
     * fields. A link's fields receive their values as given, so those fields can't be written.
     */
    private static function _needsGqlNormalization(FieldInterface $field): bool
    {
        try {
            $definition = $field->getContentGqlMutationArgumentType();
        } catch (Throwable) {
            return false;
        }

        if (is_array($definition) && isset($definition['normalizeValue'])) {
            return true;
        }

        $type = is_array($definition) ? ($definition['type'] ?? null) : $definition;

        while ($type instanceof NonNull || $type instanceof ListOfType) {
            $type = $type->getWrappedType();
        }

        return $type instanceof InputObjectType;
    }

    private static function _elementId(ElementLink $link): ?int
    {
        $linkValue = is_array($link->linkValue) ? ($link->linkValue[0] ?? null) : $link->linkValue;

        return (int)$linkValue ?: null;
    }

    private static function _isNestedValue(mixed $value): bool
    {
        return $value instanceof ElementInterface || $value instanceof ElementQueryInterface || $value instanceof ElementCollection;
    }
}
