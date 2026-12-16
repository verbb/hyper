<?php

use benf\neo\elements\Block as NeoBlock;
use benf\neo\Field as NeoField;
use benf\neo\helpers\Memoize;
use benf\neo\models\BlockType as NeoBlockType;
use craft\db\Query;
use craft\elements\Entry;
use craft\enums\PropagationMethod;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Matrix;
use craft\helpers\StringHelper;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use Tests\Support\Fixtures\HyperFixtureFactory as F;
use verbb\hyper\content\ModifyOptions;
use verbb\hyper\fields\HyperField;
use verbb\hyper\Hyper;
use verbb\hyper\models\LinkCollection;

// Scoping a content write or relation sync to an owner should reach every value of the field
// under that owner, as an unscoped run does, not only its first-level Matrix rows on the
// primary site.
function ownerScopedNeoField(HyperField $hyperField): NeoField
{
    $layout = new FieldLayout(['type' => NeoBlock::class]);
    $layout->setTabs([new FieldLayoutTab(['name' => 'Content', 'layout' => $layout, 'elements' => [new CustomField($hyperField)]])]);
    $type = new NeoBlockType(['name' => 'Links', 'handle' => 'links', 'sortOrder' => 1]);
    $type->setFieldLayout($layout);
    $neo = new NeoField(['name' => 'Neo', 'handle' => F::handle('ownerScopedNeo')]);
    $neo->setBlockTypes([$type]);
    expect(Craft::$app->getFields()->saveField($neo))->toBeTrue();
    // Neo memoizes the unsaved block type while the field is created.
    unset(Memoize::$blockTypesByFieldId[$neo->id]);

    return Craft::$app->getFields()->getFieldById($neo->id);
}

function ownerScopedMatrix(EntryType $entryType, ?PropagationMethod $propagation = null): Matrix
{
    $matrix = new Matrix(['name' => 'Rows', 'handle' => F::handle('ownerScopedRows')]);
    $matrix->setEntryTypes([$entryType]);

    if ($propagation) {
        $matrix->propagationMethod = $propagation;
    }

    expect(Craft::$app->getFields()->saveField($matrix))->toBeTrue();

    return Craft::$app->getFields()->getFieldById($matrix->id);
}

function ownerScopedSection(\craft\base\FieldInterface $field): Section
{
    $handle = F::handle('ownerScoped');
    $section = new Section([
        'name' => StringHelper::titleize($handle),
        'handle' => $handle,
        'type' => Section::TYPE_CHANNEL,
        // Revisions would add their own copies of each nested value to an unscoped run.
        'enableVersioning' => false,
    ]);
    $section->setEntryTypes([ownerScopedEntryType($field)]);
    $section->setSiteSettings(array_map(static fn($site): Section_SiteSettings => new Section_SiteSettings([
        'siteId' => $site->id,
        'enabledByDefault' => true,
        'hasUrls' => false,
    ]), Craft::$app->getSites()->getAllSites()));
    expect(Craft::$app->getEntries()->saveSection($section))->toBeTrue();

    return Craft::$app->getEntries()->getSectionById($section->id);
}

function ownerScopedOwner(Section $section, string $title, array $fieldValues): Entry
{
    $owner = F::plainEntry($section, $title);
    $owner->setFieldValues($fieldValues);
    expect(Craft::$app->getElements()->saveElement($owner))->toBeTrue();

    return $owner;
}

function ownerScopedEntryType(\craft\base\FieldInterface $field): EntryType
{
    $handle = F::handle('ownerScopedType');
    $entryType = new EntryType(['name' => StringHelper::titleize($handle), 'handle' => $handle, 'hasTitleField' => true]);
    expect(Craft::$app->getEntries()->saveEntryType($entryType))->toBeTrue();
    F::attachFieldToEntryType($entryType, $field);

    return Craft::$app->getEntries()->getEntryTypeById($entryType->id);
}

it('reaches every nested value under an owner when a content run is scoped to it', function(string $placement) {
    [, $secondary] = F::ensureSites(2);
    $hyperField = F::hyperField();
    $target = F::plainEntry(F::entrySection(), 'Scoped target');
    $links = [F::entryLinkPayload($target, 'Scoped link')];

    // Each placement holds the field only below the owner, so a scoped run that misses it matches nothing.
    if ($placement === 'neo block') {
        $neo = ownerScopedNeoField($hyperField);
        $section = ownerScopedSection($neo);
        $makeOwner = fn(): Entry => ownerScopedOwner($section, 'Neo owner', [$neo->handle => ['new1' => [
            'type' => 'links',
            'enabled' => true,
            'level' => 1,
            'fields' => [$hyperField->handle => $links],
        ]]]);
    } elseif ($placement === 'matrix in matrix') {
        $innerType = ownerScopedEntryType($hyperField);
        $inner = ownerScopedMatrix($innerType);
        $outerType = ownerScopedEntryType($inner);
        $outer = ownerScopedMatrix($outerType);
        $section = ownerScopedSection($outer);
        $makeOwner = fn(): Entry => ownerScopedOwner($section, 'Nested Matrix owner', [$outer->handle => [
            'entries' => ['new1' => ['type' => $outerType->handle, 'fields' => [$inner->handle => [
                'entries' => ['new2' => ['type' => $innerType->handle, 'fields' => [$hyperField->handle => $links]]],
                'sortOrder' => ['new2'],
            ]]]],
            'sortOrder' => ['new1'],
        ]]);
    } else {
        $rowType = ownerScopedEntryType($hyperField);
        $matrix = ownerScopedMatrix($rowType, PropagationMethod::None);
        $section = ownerScopedSection($matrix);
        $makeOwner = function() use ($section, $matrix, $rowType, $hyperField, $links, $secondary): Entry {
            $owner = F::plainEntry($section, 'Other-site row owner');

            // The row only exists on the second site.
            $localized = F::localizedEntryForSite($owner, $secondary);
            $localized->setFieldValue($matrix->handle, [
                'entries' => ['new1' => ['type' => $rowType->handle, 'fields' => [$hyperField->handle => $links]]],
                'sortOrder' => ['new1'],
            ]);
            expect(Craft::$app->getElements()->saveElement($localized))->toBeTrue();

            return $owner;
        };
    }

    $owner = $makeOwner();
    $other = $makeOwner();
    $content = Hyper::$plugin->getContent();
    $matched = fn(?array $elementIds): int => $content->modify(
        $hyperField,
        fn(LinkCollection $collection): LinkCollection => $collection,
        new ModifyOptions(dryRun: true, elementIds: $elementIds),
    )->matched;

    $all = $matched(null);
    expect($all)->toBeGreaterThan(0)->toBeLessThanOrEqual(4)
        ->and($all % 2)->toBe(0);

    // Each owner holds the same structure, so scoping to one matches half of an unscoped run.
    expect($matched([$owner->id]))->toBe($all / 2)
        ->and($matched([$other->id]))->toBe($all / 2);

    // A scoped relation sync rebuilds the owner's nested rows, and leaves the other owner's alone.
    $rowsUnder = fn(): int => (int)(new Query())->from('{{%hyper_links}}')->where(['fieldId' => $hyperField->id])->count();
    expect($rowsUnder())->toBe($all);
    Craft::$app->getDb()->createCommand()->delete('{{%hyper_links}}', ['fieldId' => $hyperField->id])->execute();

    expect($content->reconcileRelations($hyperField, new ModifyOptions(elementIds: [$owner->id])))->toBe($all / 2)
        ->and($rowsUnder())->toBe($all / 2);
})->with(['neo block', 'matrix in matrix', 'other-site matrix row']);
