<?php
namespace verbb\hyper\migrations;

use verbb\hyper\fields\HyperField;
use verbb\hyper\links as linkTypes;

use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry as EntryElement;
use craft\helpers\Console;

class MigrateEntrifyCategories extends PluginContentMigration
{
    // Properties
    // =========================================================================

    public string $oldFieldTypeClass = HyperField::class;

    private array $_elementTypes = [];
    private array $_keptIds = [];


    // Public Methods
    // =========================================================================

    public function convertModel(HyperField $field, array $oldSettings): bool|array|null
    {
        if (!array_is_list($oldSettings)) {
            return null;
        }

        $entryHandle = $this->_resolveEntryHandle($field);

        if ($entryHandle === null) {
            $this->stdout('    > Field has no enabled Entry link type — cannot entrify Category links.', Console::FG_YELLOW);

            return null;
        }

        $changed = false;
        $links = [];

        foreach ($oldSettings as $row) {
            if (!is_array($row)) {
                continue;
            }

            if (!$this->_isCategoryLink($field, $row)) {
                $links[] = $row;

                continue;
            }

            // Hyper 2 stored element selections as singleton arrays.
            $value = $row['linkValue'] ?? null;
            $elementId = (int)(is_array($value) ? ($value[0] ?? 0) : $value);

            if (!$elementId) {
                $links[] = $row;

                continue;
            }

            // Craft entrifies one category group per run, so a site can keep other groups as categories.
            // Only links whose target is now an entry can change type.
            if (!$this->_isEntry($elementId)) {
                // Report each kept category once, rather than once per link on every owner and site.
                if (!isset($this->_keptIds[$elementId])) {
                    $this->_keptIds[$elementId] = true;
                    $this->stdout("    > Kept links to category #{$elementId} because it isn’t an entry.", Console::FG_YELLOW);
                }

                $links[] = $row;

                continue;
            }

            // Same ID after Craft entrify — only the link type changes
            $row['linkTypeHandle'] = $entryHandle;
            $row['handle'] = $entryHandle;
            $row['type'] = linkTypes\Entry::class;
            $row['linkValue'] = $elementId;
            // Preserve authored custom data even when the destination layout omits it.

            $links[] = $row;
            $changed = true;
        }

        return $changed ? $links : null;
    }


    // Private Methods
    // =========================================================================

    private function _isCategoryLink(HyperField $field, array $row): bool
    {
        $type = $row['type'] ?? '';

        if (is_string($type) && (
            $type === linkTypes\Category::class ||
            str_ends_with($type, '\\Category')
        )) {
            return true;
        }

        $handle = $row['linkTypeHandle'] ?? $row['handle'] ?? null;

        if (!$handle) {
            return false;
        }

        foreach ($field->getLinkTypes() as $lt) {
            if ($lt instanceof linkTypes\Category && $lt->handle === $handle) {
                return true;
            }
        }

        return false;
    }

    private function _isEntry(int $elementId): bool
    {
        // Links on every owner and site can share a target, so look each ID up once.
        if (!array_key_exists($elementId, $this->_elementTypes)) {
            $this->_elementTypes[$elementId] = (new Query())
                ->select(['type'])
                ->from(Table::ELEMENTS)
                ->where(['id' => $elementId])
                ->scalar($this->db);
        }

        return $this->_elementTypes[$elementId] === EntryElement::class;
    }

    private function _resolveEntryHandle(HyperField $field): ?string
    {
        foreach ($field->getLinkTypes() as $lt) {
            if ($lt instanceof linkTypes\Entry && $lt->enabled) {
                return $lt->handle;
            }
        }

        return null;
    }
}
