<?php
namespace Tests\Support\Fixtures;

use Craft;
use craft\base\FieldInterface;
use craft\fieldlayoutelements\CustomField;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use RuntimeException;
use verbb\vizy\elements\Block;
use verbb\vizy\fields\VizyField;
use verbb\vizy\models\BlockType;
use verbb\vizy\Vizy;

/** Builds Vizy 4 fields and content. */
class VizyFixtureFactory
{
    /**
     * Creates a Vizy field whose Blocks hold the given fields.
     *
     * @param FieldInterface[] $fields
     */
    public static function field(array $fields, string $class = VizyField::class): object
    {
        if (!Craft::$app->plugins->isPluginInstalled('vizy')) {
            Craft::$app->plugins->installPlugin('vizy');
        }

        $placements = [];

        foreach ($fields as $field) {
            $placements[$field->handle] = new CustomField($field, ['uid' => StringHelper::UUID()]);
        }

        $layout = new FieldLayout(['uid' => StringHelper::UUID(), 'type' => Block::class]);
        $layout->setTabs([new FieldLayoutTab(['layout' => $layout, 'name' => 'Content', 'elements' => array_values($placements)])]);
        $blockType = new BlockType(['uid' => StringHelper::UUID(), 'name' => 'Links', 'handle' => HyperFixtureFactory::handle('hyperTestBlock')]);
        $blockType->setFieldLayout($layout);

        if (!Vizy::$plugin->getBlockTypes()->saveBlockType($blockType)) {
            throw new RuntimeException('Failed creating Vizy block type fixture: ' . json_encode($blockType->getErrors()));
        }

        $field = new $class([
            'name' => 'Vizy',
            'handle' => HyperFixtureFactory::handle('hyperTestVizy'),
            'editorConfig' => 'standard',
            'blockTypePickerGroups' => [['name' => 'Content', 'blockTypeUids' => [$blockType->uid]]],
        ]);

        if (!Craft::$app->fields->saveField($field)) {
            throw new RuntimeException('Failed creating Vizy field fixture: ' . json_encode($field->getErrors()));
        }

        $uids = array_map(static fn(CustomField $placement): string => $placement->uid, $placements);

        return new class ($field, $blockType, $uids) {
            public function __construct(public readonly VizyField $field, public readonly BlockType $blockType, public readonly array $uids)
            {
            }

            /** Returns a Block node, with its values keyed by field handle. */
            public function block(array $values, bool $enabled = true, ?string $uid = null): array
            {
                $slots = [];

                foreach ($values as $handle => $value) {
                    $slots[$this->uids[$handle]] = $value;
                }

                return ['type' => 'vizyBlock', 'attrs' => [
                    'blockUid' => $uid ?? StringHelper::UUID(),
                    'blockTypeUid' => $this->blockType->uid,
                    'enabled' => $enabled,
                    'fieldSlots' => $slots,
                ]];
            }
        };
    }

    public static function document(array $nodes): array
    {
        return ['type' => 'doc', 'attrs' => ['schemaVersion' => 2], 'content' => $nodes];
    }
}
