<?php

use craft\db\Query;
use craft\elements\Entry;
use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\helpers\StringHelper;
use craft\models\EntryType;
use craft\models\Section;
use Tests\Support\Fixtures\HyperFixtureFactory as F;
use verbb\hyper\content\ModifyOptions;
use verbb\hyper\fields\HyperField;
use verbb\hyper\Hyper;

// Craft drops an owner's relations for fields that left its layout (craftcms/cms#13956). Hyper's
// rows should go when a save moves the owner to another layout, and `sync-relations` should remove
// rows left behind otherwise, such as after a field is removed from a layout, within the run's scope.
function absentFieldFixture(): array
{
    [$primary, $secondary] = F::ensureSites(2);
    $field = F::hyperField(['multipleLinks' => true]);
    $section = F::entrySection($field, null, true);
    $target = F::plainEntry($section, 'Absent field target');
    $owner = F::plainEntry($section, 'Absent field owner', [$field->handle => [F::entryLinkPayload($target)]]);
    $keeper = F::plainEntry($section, 'Absent field keeper', [$field->handle => [F::entryLinkPayload($target)]]);

    $rows = fn(Entry $entry): array => (new Query())
        ->select(['ownerSiteId'])
        ->from('{{%hyper_links}}')
        ->where(['fieldId' => $field->id, 'ownerId' => $entry->id])
        ->orderBy(['ownerSiteId' => SORT_ASC])
        ->column();
    $related = fn(string $site): array => Hyper::$plugin->getLinkRelations()->getRelatedElementsQuery([
        'relatedTo' => ['field' => $field->handle, 'targetElement' => $target],
        'site' => $site,
    ])->status(null)->ids();

    return compact('primary', 'secondary', 'field', 'section', 'target', 'owner', 'keeper', 'rows', 'related');
}

function absentFieldAddPlainType(Section $section): EntryType
{
    $entries = Craft::$app->getEntries();
    $handle = F::handle('absentFieldPlain');
    $plainType = new EntryType(['name' => StringHelper::titleize($handle), 'handle' => $handle, 'hasTitleField' => true]);
    expect($entries->saveEntryType($plainType))->toBeTrue();

    $section->setEntryTypes([...$entries->getEntryTypesBySectionId($section->id), $plainType]);
    expect($entries->saveSection($section))->toBeTrue();

    return $plainType;
}

// Rows an earlier version left in place when the owner moved to a layout without the field.
function absentFieldRestoreRows(array $rows): void
{
    foreach ($rows as $row) {
        unset($row['id']);
        Craft::$app->getDb()->createCommand()->insert('{{%hyper_links}}', $row)->execute();
    }
}

function absentFieldSwitchType(array $f): void
{
    $plainType = absentFieldAddPlainType($f['section']);
    $owner = Craft::$app->getEntries()->getEntryById($f['owner']->id);
    $owner->setTypeId($plainType->id);
    expect(Craft::$app->getElements()->saveElement($owner))->toBeTrue();
}

function absentFieldRemoveFromLayout(Section $section, HyperField $field): void
{
    $entryType = Craft::$app->getEntries()->getEntryTypesBySectionId($section->id)[0];
    $layout = $entryType->getFieldLayout();

    foreach ($layout->getTabs() as $tab) {
        $tab->setElements(array_values(array_filter(
            $tab->getElements(),
            static fn($element): bool => !$element instanceof CustomField || (int)$element->getField()->id !== (int)$field->id,
        )));
    }

    $entryType->setFieldLayout($layout);
    expect(Craft::$app->getEntries()->saveEntryType($entryType))->toBeTrue();
}

it('relation reconciliation removes rows for owners whose layout no longer has the field', function(string $change) {
    $f = absentFieldFixture();
    $bothSites = [$f['primary']->id, $f['secondary']->id];

    if ($change === 'type switch') {
        $staleRows = (new Query())->from('{{%hyper_links}}')->where(['fieldId' => $f['field']->id, 'ownerId' => $f['owner']->id])->all();
        absentFieldSwitchType($f);
        absentFieldRestoreRows($staleRows);
    } else {
        // Removing the field from a layout doesn't resave its owners.
        absentFieldRemoveFromLayout($f['section'], $f['field']);
    }

    expect(($f['rows'])($f['owner']))->toBe($bothSites);

    $reconcile = fn(bool $dryRun, array $elementIds): int => Hyper::$plugin->getContent()->reconcileRelations(
        $f['field'],
        new ModifyOptions(dryRun: $dryRun, syncRelations: !$dryRun, elementIds: $elementIds),
    );

    // Scoping to another owner leaves this one alone.
    $reconcile(false, [$f['keeper']->id]);
    expect(($f['rows'])($f['owner']))->toBe($bothSites);

    // One owner on each site.
    expect($reconcile(true, [$f['owner']->id]))->toBe(2)
        ->and(($f['rows'])($f['owner']))->toBe($bothSites);

    expect($reconcile(false, [$f['owner']->id]))->toBe(2)
        ->and(($f['rows'])($f['owner']))->toBe([])
        ->and(($f['related'])('*'))->not->toContain($f['owner']->id);

    // The keeper still has the field after a type switch, but not after the layout lost it.
    expect(($f['rows'])($f['keeper']))->toBe($change === 'type switch' ? $bothSites : []);
})->with(['type switch', 'layout removal']);

it('removes relation rows when a save moves the owner to a layout without the field', function() {
    $f = absentFieldFixture();
    $bothSites = [$f['primary']->id, $f['secondary']->id];
    expect(($f['rows'])($f['owner']))->toBe($bothSites);

    absentFieldSwitchType($f);

    // The propagated save to the second site clears that site's rows too.
    expect(($f['rows'])($f['owner']))->toBe([])
        ->and(($f['related'])($f['primary']->handle))->not->toContain($f['owner']->id)
        ->and(($f['related'])($f['secondary']->handle))->not->toContain($f['owner']->id)
        ->and(($f['rows'])($f['keeper']))->toBe($bothSites);
});

it('keeps relation rows when a save leaves the owner on its layout', function() {
    $f = absentFieldFixture();
    $owner = Craft::$app->getEntries()->getEntryById($f['owner']->id);
    $owner->title = 'Absent field owner renamed';
    expect(Craft::$app->getElements()->saveElement($owner))->toBeTrue();

    expect(($f['rows'])($f['owner']))->toBe([$f['primary']->id, $f['secondary']->id]);
});

it('relation reconciliation leaves stale owners outside a content filter alone', function() {
    $f = absentFieldFixture();
    absentFieldRemoveFromLayout($f['section'], $f['field']);

    // The owner's content no longer holds the field, so no content filter can select it.
    foreach ([true, false] as $dryRun) {
        expect(Hyper::$plugin->getContent()->reconcileRelations($f['field'], new ModifyOptions(
            dryRun: $dryRun,
            syncRelations: !$dryRun,
            contentContains: 'Absent field',
        )))->toBe(0);
    }

    expect(($f['rows'])($f['owner']))->toBe([$f['primary']->id, $f['secondary']->id]);
});

it('relation reconciliation leaves stale nested owners alone without nested content', function() {
    $f = absentFieldFixture();
    ['matrix' => $matrix, 'blockEntryType' => $blockType, 'hyperField' => $blockField] = F::matrixFieldWithHyper();
    $host = F::entryWithMatrixHyperLink(F::entrySectionWithField($matrix), $matrix, $blockField, $blockType, [F::entryLinkPayload($f['target'])]);
    $row = $host->getFieldValue($matrix->handle)->status(null)->one();
    expect($row)->toBeInstanceOf(Entry::class);

    // A stale row for the tested field on a Matrix entry whose layout never had it.
    absentFieldRestoreRows([[
        'fieldId' => $f['field']->id,
        'ownerId' => $row->id,
        'ownerSiteId' => $row->siteId,
        'sortOrder' => 0,
        'linkTypeHandle' => 'entry',
        'targetId' => $f['target']->id,
        'targetSiteId' => $row->siteId,
        'targetType' => Entry::class,
    ]]);
    absentFieldRemoveFromLayout($f['section'], $f['field']);

    $rowsFor = fn(Entry $entry): int => (int)(new Query())->from('{{%hyper_links}}')
        ->where(['fieldId' => $f['field']->id, 'ownerId' => $entry->id])
        ->count();
    $reconcile = fn(bool $includeNested, ?array $elementIds = null): int => Hyper::$plugin->getContent()->reconcileRelations(
        $f['field'],
        new ModifyOptions(includeNested: $includeNested, elementIds: $elementIds),
    );

    // Without nested content, only top-level owners are cleaned, scoped or not.
    expect($reconcile(false, [$host->id]))->toBe(0)
        ->and($reconcile(false))->toBe(4)
        ->and($rowsFor($row))->toBe(1)
        ->and(($f['rows'])($f['owner']))->toBe([]);

    // With it, the Matrix entry is reached through its owner.
    expect($reconcile(true, [$host->id]))->toBe(1)
        ->and($rowsFor($row))->toBe(0);
});

it('removes relation rows when reverting to a revision from before a type change', function() {
    [$primary] = F::ensureSites(2);
    $field = F::hyperField(['multipleLinks' => true]);
    $section = F::entrySection($field, null, true);
    $target = F::plainEntry($section, 'Revert target');
    $entries = Craft::$app->getEntries();
    $hyperTypeId = $entries->getEntryTypesBySectionId($section->id)[0]->id;
    $handle = F::handle('revertPlain');
    $plain = new EntryType(['name' => StringHelper::titleize($handle), 'handle' => $handle, 'hasTitleField' => true]);
    expect($entries->saveEntryType($plain))->toBeTrue();
    $section->setEntryTypes([...$entries->getEntryTypesBySectionId($section->id), $plain]);
    expect($entries->saveSection($section))->toBeTrue();

    // The owner starts on a type without the field and gets a revision, then moves to the Hyper type.
    $owner = new Entry([
        'sectionId' => $section->id,
        'typeId' => $plain->id,
        'siteId' => $primary->id,
        'title' => 'Revert owner',
        'slug' => F::handle('revert-owner'),
        'postDate' => new DateTime(),
        'enabled' => true,
    ]);
    expect(Craft::$app->getElements()->saveElement($owner))->toBeTrue();
    $adminId = User::find()->admin()->status(null)->one()?->id;
    // `createRevision()` returns the revision's element ID.
    $revisionElementId = Craft::$app->getRevisions()->createRevision($owner, $adminId, force: true);
    $revision = Entry::find()->id($revisionElementId)->revisions()->status(null)->one();

    $owner = $entries->getEntryById($owner->id);
    $owner->setTypeId($hyperTypeId);
    $owner->setFieldValue($field->handle, [F::entryLinkPayload($target)]);
    expect(Craft::$app->getElements()->saveElement($owner))->toBeTrue();

    $rows = fn(): array => (new Query())->select(['ownerSiteId'])->from('{{%hyper_links}}')
        ->where(['fieldId' => $field->id, 'ownerId' => $owner->id])->column();
    expect($rows())->not->toBeEmpty()
        ->and($revision)->not->toBeNull();

    Craft::$app->getRevisions()->revertToRevision($revision, $adminId);

    expect($entries->getEntryById($owner->id)->typeId)->toBe($plain->id)
        ->and($rows())->toBe([]);
});
