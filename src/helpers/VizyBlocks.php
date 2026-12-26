<?php
namespace verbb\hyper\helpers;

use craft\base\ElementInterface;
use craft\base\FieldInterface;

class VizyBlocks
{
    // Static Methods
    // =========================================================================

    public static function isVizyField(FieldInterface $field): bool
    {
        return class_exists(\verbb\vizy\fields\VizyField::class) && $field instanceof \verbb\vizy\fields\VizyField;
    }

    /**
     * Whether Hyper can find the Blocks in a Vizy field's value. Anything else must be treated as content
     * that can't be checked, and never as content with no Blocks.
     */
    public static function isReadable(mixed $value): bool
    {
        return $value === null || $value instanceof \verbb\vizy\models\NodeCollection || $value instanceof \verbb\vizy\document\VizyDocument;
    }

    /**
     * Returns an element for every Block in a Vizy 4 document, including disabled ones and those inside
     * layouts, in document order. Vizy fields inside a Block have documents of their own. Blocks whose type
     * no longer exists have no fields to read, so they're left out, or `null` with `$keepUnresolved`.
     *
     * @return array<ElementInterface|null>
     */
    public static function getBlockElements(\verbb\vizy\document\VizyDocument $document, bool $keepUnresolved = false): array
    {
        $elements = [];

        foreach ($document->content()->blocks(true, null) as $block) {
            if ($block->isResolved()) {
                $elements[] = $document->blockElement($block);
            } elseif ($keepUnresolved) {
                $elements[] = null;
            }
        }

        return $elements;
    }
}
