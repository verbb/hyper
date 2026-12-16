<?php

use craft\elements\Entry;
use craft\elements\User;
use craft\errors\InvalidElementException;
use craft\helpers\Json;
use Tests\Support\Fixtures\HyperFixtureFactory as F;
use verbb\hyper\Hyper;
use verbb\hyper\links\Email;
use verbb\hyper\links\Url;
use verbb\hyper\services\DraftConflicts;

function hyperLegacyConcurrentFixture(string $type = Url::class): array
{
    $field = F::hyperField(['linkTypes' => [$type], 'multipleLinks' => true]);
    $owner = F::plainEntry(F::entrySection($field), 'Legacy concurrent owner');
    $field = $owner->getFieldLayout()->getFieldByHandle($field->handle);
    $payload = [[
        'type' => $type,
        'handle' => 'default-' . ($type === Url::class ? 'verbb-hyper-links-url' : 'verbb-hyper-links-entry'),
        'newWindow' => false,
        'linkValue' => $type === Url::class ? '/legacy' : [$owner->id],
        ...($type === Url::class ? [] : ['linkSiteId' => $owner->siteId]),
    ]];
    // Seed the stored v2 shape directly: saving through v3 would already persist a UID.
    Craft::$app->db->createCommand()->update('{{%elements_sites}}', [
        'content' => new \yii\db\JsonExpression([$field->layoutElement->uid => $payload]),
    ], ['elementId' => $owner->id, 'siteId' => $owner->siteId])->execute();

    return [Entry::find()->id($owner->id)->one(), $field];
}

it('allows an immediate canonical edit of stored v2 links without a resave', function(string $type) {
    [$owner, $field] = hyperLegacyConcurrentFixture($type);
    $token = DraftConflicts::inputToken($field, $owner);
    $posted = $field->serializeValueForDb($owner->getFieldValue($field->handle), $owner);
    $posted[0]['linkText'] = 'Edited legacy link';
    $fresh = Entry::find()->id($owner->id)->one();
    $fresh->setFieldValue($field->handle, $posted);

    \Tests\Support\CpActionRequest::asUser(User::find()->admin()->one(), function() use ($fresh, $field, $token) {
        Craft::$app->request->setBodyParams(['fields' => [$field->handle . '__hyperDraftBaseline' => $token]]);
        expect(Craft::$app->elements->saveElement($fresh))->toBeTrue();
    });
    $saved = Entry::find()->id($owner->id)->one()->getFieldValue($field->handle)->getLinks()[0];
    expect($saved->linkText)->toBe('Edited legacy link')->and($saved->uid)->toBe($posted[0]['uid']);
})->with([Url::class, \verbb\hyper\links\Entry::class]);

it('publishes a draft of stored v2 content while retaining real conflict protection', function() {
    [$owner, $field] = hyperLegacyConcurrentFixture();
    $admin = User::find()->admin()->one();
    $a = Craft::$app->drafts->createDraft($owner, $admin->id, 'Legacy A');
    $b = Craft::$app->drafts->createDraft(Entry::find()->id($owner->id)->one(), $admin->id, 'Legacy B');
    $a = hyperConcurrentEdit($a, $field->handle, [0 => '/legacy-a']);
    $b = hyperConcurrentEdit($b, $field->handle, [0 => '/legacy-b']);
    Craft::$app->drafts->applyDraft($a);

    expect(fn() => Craft::$app->drafts->applyDraft($b))->toThrow(InvalidElementException::class, 'Your draft is saved');
    expect(Entry::find()->id($owner->id)->one()->getFieldValue($field->handle)->getUrl())->toBe('/legacy-a')
        ->and(Entry::find()->id($b->id)->drafts(true)->status(null)->one()->getFieldValue($field->handle)->getUrl())->toBe('/legacy-b');
});

it('allows a legacy draft after a content-preserving resave persists canonical link IDs', function() {
    [$owner, $field] = hyperLegacyConcurrentFixture();
    $draft = Craft::$app->drafts->createDraft($owner, User::find()->admin()->one()->id, 'Before resave');
    $current = Entry::find()->id($owner->id)->one();
    $current->setFieldValue($field->handle, $current->getFieldValue($field->handle));
    expect(Craft::$app->elements->saveElement($current))->toBeTrue();
    $draft = hyperConcurrentEdit($draft, $field->handle, [0 => '/after-resave']);
    Craft::$app->drafts->applyDraft($draft);

    expect(Entry::find()->id($owner->id)->one()->getFieldValue($field->handle)->getUrl())->toBe('/after-resave');
});

it('keeps draft baselines captured before link IDs were excluded compatible', function() {
    [$owner, $field, , $draft] = hyperConcurrentFixture();
    $layoutField = $owner->getFieldLayout()->getFieldByHandle($field->handle);
    $sort = function($value) use (&$sort) {
        if (!is_array($value)) {
            return $value;
        }

        if (!array_is_list($value)) {
            ksort($value);
        }

        return array_map($sort, $value);
    };
    $oldBaseline = hash('sha256', \craft\helpers\Json::encode($sort($layoutField->serializeValueForDb($owner->getFieldValue($field->handle), $owner))));
    Craft::$app->db->createCommand()->update('{{%hyper_draft_baselines}}', ['baseline' => $oldBaseline], [
        'draftId' => $draft->id, 'layoutUid' => $layoutField->layoutElement->uid,
    ])->execute();
    $draft = hyperConcurrentEdit($draft, $field->handle, [0 => '/old-baseline']);
    Craft::$app->drafts->applyDraft($draft);

    expect(Entry::find()->id($owner->id)->one()->getFieldValue($field->handle)->getUrl())->toBe('/old-baseline');
});

it('compares nested legacy Hyper content without dropping custom UID values or link order', function() {
    $inner = F::hyperField(['linkTypes' => [Url::class], 'multipleLinks' => true]);
    $url = new Url();
    $layout = Url::getDefaultFieldLayout();
    $tab = $layout->getTabs()[0];
    $tab->setElements([...$tab->getElements(), new \craft\fieldlayoutelements\CustomField($inner)]);
    $url->setFieldLayout($layout);
    $field = F::hyperFieldWithLinkTypes([F::linkTypeConfig($url)]);
    $owner = F::plainEntry(F::entrySection($field), 'Nested legacy owner');
    $field = $owner->getFieldLayout()->getFieldByHandle($field->handle);
    $childPlacement = $field->getLinkTypeByHandle('url')->getFieldLayout()->getFieldByHandle($inner->handle)->layoutElement->uid;
    $payload = [[
        ...F::urlLinkPayload('/parent'),
        'uid' => \craft\helpers\StringHelper::UUID(),
        'customAttributes' => ['uid' => 'custom-a'],
        'fields' => [$childPlacement => [F::urlLinkPayload('/child-a'), F::urlLinkPayload('/child-b')]],
    ]];
    Craft::$app->db->createCommand()->update('{{%elements_sites}}', [
        'content' => new \yii\db\JsonExpression([$field->layoutElement->uid => $payload]),
    ], ['elementId' => $owner->id, 'siteId' => $owner->siteId])->execute();
    $owner = Entry::find()->id($owner->id)->one();
    $baseline = DraftConflicts::inputToken($field, $owner);
    $fresh = Entry::find()->id($owner->id)->one();
    expect(DraftConflicts::inputToken($field, $fresh))->toBe($baseline);

    $parent = $fresh->getFieldValue($field->handle)->getLinks()[0];
    $children = $parent->getFieldValue($inner->handle)->getLinks();
    $parent->setFieldValue($inner->handle, array_reverse($children));
    expect(DraftConflicts::inputToken($field, $fresh))->not->toBe($baseline);
    $parent->setFieldValue($inner->handle, $children);
    expect(DraftConflicts::inputToken($field, $fresh))->toBe($baseline);
    $parent->customAttributes['uid'] = 'custom-b';
    expect(DraftConflicts::inputToken($field, $fresh))->not->toBe($baseline);
});

function hyperDisabledTypeDraftFixture(): array
{
    $field = F::hyperFieldWithLinkTypes([
        F::linkTypeConfig(\verbb\hyper\links\Entry::class),
        F::linkTypeConfig(Url::class, false),
    ], ['multipleLinks' => true]);
    $owner = F::plainEntry(F::entrySection($field), 'Disabled type owner');
    $field = $owner->getFieldLayout()->getFieldByHandle($field->handle);
    $payload = array_map(fn(string $url) => [
        'type' => Url::class, 'handle' => 'default-verbb-hyper-links-url', 'linkValue' => $url,
    ], ['/a', '/b']);
    Craft::$app->db->createCommand()->update('{{%elements_sites}}', [
        'content' => new \yii\db\JsonExpression([$field->layoutElement->uid => $payload]),
    ], ['elementId' => $owner->id, 'siteId' => $owner->siteId])->execute();
    $owner = Entry::find()->id($owner->id)->one();
    // 3.0.0–3.0.7 recorded the draft baseline with these links as unsupported.
    $draft = \verbb\hyper\Hyper::$plugin->getLinks()->withDisabledTypesUnsupported(
        fn() => Craft::$app->drafts->createDraft($owner, User::find()->admin()->one()->id, 'Before update'),
    );

    // Later requests load the draft fresh, with the current hydration.
    return [$owner, $field, Entry::find()->id($draft->id)->drafts(true)->status(null)->one()];
}

it('applies a draft started before disabled-type links resolved as their own type', function() {
    [$owner, $field, $draft] = hyperDisabledTypeDraftFixture();
    $draft = hyperConcurrentEdit($draft, $field->handle, [0 => '/draft']);
    Craft::$app->drafts->applyDraft($draft);

    $links = Entry::find()->id($owner->id)->one()->getFieldValue($field->handle)->getLinks();
    expect(array_map(fn($link) => $link->linkValue, $links))->toBe(['/draft', '/b'])
        ->and($links[0])->toBeInstanceOf(Url::class);
});

it('still blocks a draft started before the update when the current entry changed since', function() {
    [$owner, $field, $draft] = hyperDisabledTypeDraftFixture();
    $current = Entry::find()->id($owner->id)->one();
    $links = $current->getFieldValue($field->handle)->getLinks();
    $links[1]->linkValue = '/published';
    $current->setFieldValue($field->handle, $links);
    expect(Craft::$app->elements->saveElement($current))->toBeTrue();
    $draft = hyperConcurrentEdit($draft, $field->handle, [0 => '/draft']);

    expect(fn() => Craft::$app->drafts->applyDraft($draft))->toThrow(InvalidElementException::class, 'Your draft is saved');
    expect(array_map(fn($link) => $link->linkValue, Entry::find()->id($owner->id)->one()->getFieldValue($field->handle)->getLinks()))->toBe(['/a', '/published']);
});

function hyperCustomTypeFirstRows(\verbb\hyper\fields\HyperField $field, Entry $owner, string $handle): void
{
    $payload = array_map(fn(string $url) => ['type' => Url::class, 'handle' => $handle, 'linkValue' => $url], ['/a', '/b']);
    Craft::$app->db->createCommand()->update('{{%elements_sites}}', [
        'content' => new \yii\db\JsonExpression([$field->layoutElement->uid => $payload]),
    ], ['elementId' => $owner->id, 'siteId' => $owner->siteId])->execute();
    Craft::$app->getElements()->invalidateCachesForElementType(Entry::class);
}

function hyperCustomTypeFirstFixture(bool $builtInDisabled, callable $beforeUpdate): array
{
    // A custom Url type sorted above the built-in one. Releases up to 3.1.0 resolved the stored
    // Hyper 2 handle `default-verbb-hyper-links-url` to the custom type.
    $campaign = F::linkTypeConfig(Url::class);
    $campaign['handle'] = 'q7HcX2mLp9';
    $campaign['label'] = 'Campaign URL';
    $campaign['isCustom'] = true;
    $field = F::hyperFieldWithLinkTypes([$campaign, F::linkTypeConfig(Url::class, !$builtInDisabled)], ['multipleLinks' => true]);
    $owner = F::plainEntry(F::entrySection($field), 'Custom type first owner');
    $field = $owner->getFieldLayout()->getFieldByHandle($field->handle);

    // Record the draft baseline or editor snapshot as those releases did, by storing the custom handle
    // they resolved to, then restore the Hyper 2 rows the current entry still holds.
    hyperCustomTypeFirstRows($field, $owner, 'q7HcX2mLp9');
    $result = $beforeUpdate(Entry::find()->id($owner->id)->one(), $field);
    hyperCustomTypeFirstRows($field, $owner, 'default-verbb-hyper-links-url');

    return [Entry::find()->id($owner->id)->one(), $field, $result];
}

function hyperCustomTypeFirstDraft(bool $builtInDisabled): array
{
    [$owner, $field, $draft] = hyperCustomTypeFirstFixture($builtInDisabled, fn(Entry $owner) => Craft::$app->drafts->createDraft($owner, User::find()->admin()->one()->id, 'Before update'));

    return [$owner, $field, Entry::find()->id($draft->id)->drafts(true)->status(null)->one()];
}

it('applies a draft started before legacy handles resolved to the built-in type over a custom type sorted first', function(bool $builtInDisabled) {
    [$owner, $field, $draft] = hyperCustomTypeFirstDraft($builtInDisabled);
    $draft = hyperConcurrentEdit($draft, $field->handle, [0 => '/draft']);
    Craft::$app->drafts->applyDraft($draft);

    expect(array_map(fn($link) => $link->linkValue, Entry::find()->id($owner->id)->one()->getFieldValue($field->handle)->getLinks()))->toBe(['/draft', '/b']);
})->with(['built-in enabled' => false, 'built-in disabled' => true]);

it('still blocks a draft started before legacy handles resolved to the built-in type when the current entry changed since', function(bool $builtInDisabled) {
    [$owner, $field, $draft] = hyperCustomTypeFirstDraft($builtInDisabled);
    $current = Entry::find()->id($owner->id)->one();
    $links = $current->getFieldValue($field->handle)->getLinks();
    $links[1]->linkValue = '/published';
    $current->setFieldValue($field->handle, $links);
    expect(Craft::$app->elements->saveElement($current))->toBeTrue();
    $draft = hyperConcurrentEdit($draft, $field->handle, [0 => '/draft']);

    expect(fn() => Craft::$app->drafts->applyDraft($draft))->toThrow(InvalidElementException::class, 'This field changed in the current entry');
    expect(array_map(fn($link) => $link->linkValue, Entry::find()->id($owner->id)->one()->getFieldValue($field->handle)->getLinks()))->toBe(['/a', '/published']);
})->with(['built-in enabled' => false, 'built-in disabled' => true]);

it('saves an editor form opened before legacy handles resolved to the built-in type over a custom type sorted first', function(bool $builtInDisabled) {
    [$owner, $field, [$token, $posted]] = hyperCustomTypeFirstFixture($builtInDisabled, fn(Entry $owner, $field) => [
        DraftConflicts::inputToken($field, $owner),
        $field->serializeValueForDb($owner->getFieldValue($field->handle), $owner),
    ]);
    $posted[0]['linkValue'] = '/form';
    $fresh = Entry::find()->id($owner->id)->one();
    $fresh->setFieldValue($field->handle, $posted);

    \Tests\Support\CpActionRequest::asUser(User::find()->admin()->one(), function() use ($fresh, $field, $token) {
        Craft::$app->request->setBodyParams(['fields' => [$field->handle . '__hyperDraftBaseline' => $token]]);
        expect(Craft::$app->elements->saveElement($fresh))->toBeTrue();
    });

    expect(array_map(fn($link) => $link->linkValue, Entry::find()->id($owner->id)->one()->getFieldValue($field->handle)->getLinks()))->toBe(['/form', '/b']);
})->with(['built-in enabled' => false, 'built-in disabled' => true]);

function hyperCustomTypeFirstWithDisabledTypeDraft(): array
{
    // A custom Url type sorted first, the built-in Url type and a disabled Email type with a saved
    // link. Releases 3.0.0 to 3.0.7 recorded draft baselines with both legacy resolutions at once.
    $campaign = F::linkTypeConfig(Url::class);
    $campaign['handle'] = 'q7HcX2mLp9';
    $campaign['label'] = 'Campaign URL';
    $campaign['isCustom'] = true;
    $field = F::hyperFieldWithLinkTypes([$campaign, F::linkTypeConfig(Url::class), F::linkTypeConfig(Email::class, false)], ['multipleLinks' => true]);
    $owner = F::plainEntry(F::entrySection($field), 'Custom type first with disabled type owner');
    $field = $owner->getFieldLayout()->getFieldByHandle($field->handle);
    Craft::$app->db->createCommand()->update('{{%elements_sites}}', [
        'content' => new \yii\db\JsonExpression([$field->layoutElement->uid => [
            ['type' => Url::class, 'handle' => 'default-verbb-hyper-links-url', 'linkValue' => '/a'],
            ['type' => Url::class, 'handle' => 'default-verbb-hyper-links-url', 'linkValue' => '/b'],
            ['type' => Email::class, 'handle' => 'default-verbb-hyper-links-email', 'linkValue' => 'a@example.test'],
        ]]),
    ], ['elementId' => $owner->id, 'siteId' => $owner->siteId])->execute();
    Craft::$app->getElements()->invalidateCachesForElementType(Entry::class);
    $owner = Entry::find()->id($owner->id)->one();
    $links = Hyper::$plugin->getLinks();
    $draft = $links->withFirstOfClassLegacyHandles(fn() => $links->withDisabledTypesUnsupported(
        fn() => Craft::$app->drafts->createDraft($owner, User::find()->admin()->one()->id, 'Before update'),
    ));

    return [$owner, $field, Entry::find()->id($draft->id)->drafts(true)->status(null)->one()];
}

it('applies a draft started before both legacy resolutions changed', function() {
    [$owner, $field, $draft] = hyperCustomTypeFirstWithDisabledTypeDraft();
    $draft = hyperConcurrentEdit($draft, $field->handle, [0 => '/draft']);
    Craft::$app->drafts->applyDraft($draft);

    expect(Entry::find()->id($owner->id)->one()->getFieldValue($field->handle)->getLinks()[0]->linkValue)->toBe('/draft');
});

it('still blocks a draft started before both legacy resolutions changed when the current entry changed since', function() {
    [$owner, $field, $draft] = hyperCustomTypeFirstWithDisabledTypeDraft();
    $current = Entry::find()->id($owner->id)->one();
    $links = $current->getFieldValue($field->handle)->getLinks();
    $links[1]->linkValue = '/published';
    $current->setFieldValue($field->handle, $links);
    expect(Craft::$app->elements->saveElement($current))->toBeTrue();
    $draft = hyperConcurrentEdit($draft, $field->handle, [0 => '/draft']);

    expect(fn() => Craft::$app->drafts->applyDraft($draft))->toThrow(InvalidElementException::class, 'This field changed in the current entry');
    expect(Entry::find()->id($owner->id)->one()->getFieldValue($field->handle)->getLinks()[1]->linkValue)->toBe('/published');
});

function hyperTimeZoneDateDraftFixture(): array
{
    // A Show Time Zone Date in the link layout and in a Matrix row inside the link, holding a DateTime set
    // in code. Releases up to 3.3.2 stored both as ISO 8601 strings and fingerprinted them as given, with the
    // Matrix row's date read in the system time zone.
    $fields = Craft::$app->getFields();
    $date = new \craft\fields\Date(['name' => 'Starts', 'handle' => F::handle('starts'), 'showDate' => true, 'showTime' => true, 'showTimeZone' => true]);
    expect($fields->saveField($date))->toBeTrue();
    $rowLayout = new \craft\models\FieldLayout(['type' => Entry::class]);
    $rowLayout->setTabs([new \craft\models\FieldLayoutTab(['name' => 'Content', 'layout' => $rowLayout, 'elements' => [new \craft\fieldlayoutelements\CustomField($date)]])]);
    $rowType = new \craft\models\EntryType(['name' => 'Row', 'handle' => F::handle('row'), 'hasTitleField' => false]);
    $rowType->setFieldLayout($rowLayout);
    expect(Craft::$app->getEntries()->saveEntryType($rowType))->toBeTrue();
    $matrix = new \craft\fields\Matrix(['name' => 'Rows', 'handle' => F::handle('rows')]);
    $matrix->setEntryTypes([$rowType]);
    expect($fields->saveField($matrix))->toBeTrue();

    $url = new Url();
    $layout = Url::getDefaultFieldLayout();
    $tab = $layout->getTabs()[0];
    $tab->setElements([...$tab->getElements(), new \craft\fieldlayoutelements\CustomField($date), new \craft\fieldlayoutelements\CustomField($matrix)]);
    $url->setFieldLayout($layout);
    $field = F::hyperFieldWithLinkTypes([F::linkTypeConfig($url)], ['multipleLinks' => true]);
    $value = fn() => new DateTime('2026-11-20 11:00', new DateTimeZone('America/New_York'));
    $owner = F::plainEntry(F::entrySection($field), 'Time zone date owner', [$field->handle => [
        [...F::urlLinkPayload('/a'), 'fields' => [
            $date->handle => $value(),
            $matrix->handle => ['new1' => ['type' => $rowType->handle, 'enabled' => true, 'fields' => [$date->handle => $value()]]],
        ]],
        F::urlLinkPayload('/b'),
    ]]);
    $field = $owner->getFieldLayout()->getFieldByHandle($field->handle);

    // Seed the stored form of those releases.
    $iso = '2026-11-20T11:00:00-05:00';
    $content = Json::decode((new \craft\db\Query())->select('content')->from('{{%elements_sites}}')->where(['elementId' => $owner->id, 'siteId' => $owner->siteId])->scalar());
    $legacy = function(mixed $value) use (&$legacy, $iso): mixed {
        if (is_array($value) && array_key_exists('date', $value) && array_key_exists('tz', $value)) {
            return $iso;
        }

        return is_array($value) ? array_map($legacy, $value) : $value;
    };
    $content[$field->layoutElement->uid] = $legacy($content[$field->layoutElement->uid]);
    Craft::$app->db->createCommand()->update('{{%elements_sites}}', ['content' => new \yii\db\JsonExpression($content)], ['elementId' => $owner->id, 'siteId' => $owner->siteId])->execute();
    Craft::$app->getElements()->invalidateCachesForElementType(Entry::class);
    $owner = Entry::find()->id($owner->id)->one();
    $draft = Craft::$app->drafts->createDraft($owner, User::find()->admin()->one()->id, 'Before update');

    // Record the fingerprint those releases took for the draft.
    $link = $owner->getFieldValue($field->handle)->first();
    $dateUid = $link->getFieldLayout()->getFieldByHandle($date->handle)->layoutElement->uid;
    $matrixUid = $link->getFieldLayout()->getFieldByHandle($matrix->handle)->layoutElement->uid;
    $fingerprint = $field->serializeValueForDb($field->normalizeValue($content[$field->layoutElement->uid], $owner), $owner);
    $fingerprint[0]['fields'][$dateUid] = $iso;

    foreach (array_keys($fingerprint[0]['fields'][$matrixUid]) as $key) {
        $fingerprint[0]['fields'][$matrixUid][$key]['fields'][$date->handle] = (new DateTime($iso))->setTimezone(new DateTimeZone(Craft::$app->getTimeZone()))->format(DATE_ATOM);
    }

    foreach (array_keys($fingerprint) as $index) {
        unset($fingerprint[$index]['uid']);
    }

    $sortKeys = new ReflectionMethod(DraftConflicts::class, '_sortKeys');
    Craft::$app->db->createCommand()->update('{{%hyper_draft_baselines}}', ['baseline' => hash('sha256', Json::encode($sortKeys->invoke(null, $fingerprint)))], [
        'draftId' => $draft->id, 'layoutUid' => $field->layoutElement->uid,
    ])->execute();

    return [$owner, $field, Entry::find()->id($draft->id)->drafts(true)->status(null)->one()];
}

it('applies a draft started before Show Time Zone dates in links kept their time zone', function() {
    [$owner, $field, $draft] = hyperTimeZoneDateDraftFixture();
    $draft = hyperConcurrentEdit($draft, $field->handle, [0 => '/draft']);
    Craft::$app->drafts->applyDraft($draft);

    expect(array_map(fn($link) => $link->linkValue, Entry::find()->id($owner->id)->one()->getFieldValue($field->handle)->getLinks()))->toBe(['/draft', '/b']);
});

it('still blocks a draft started before Show Time Zone dates in links kept their time zone when the current entry changed since', function() {
    [$owner, $field, $draft] = hyperTimeZoneDateDraftFixture();
    $current = Entry::find()->id($owner->id)->one();
    $links = $current->getFieldValue($field->handle)->getLinks();
    $links[1]->linkValue = '/published';
    $current->setFieldValue($field->handle, $links);
    expect(Craft::$app->elements->saveElement($current))->toBeTrue();
    $draft = hyperConcurrentEdit($draft, $field->handle, [0 => '/draft']);

    expect(fn() => Craft::$app->drafts->applyDraft($draft))->toThrow(InvalidElementException::class, 'This field changed in the current entry');
    expect(array_map(fn($link) => $link->linkValue, Entry::find()->id($owner->id)->one()->getFieldValue($field->handle)->getLinks()))->toBe(['/a', '/published']);
});

function hyperConcurrentFixture(): array
{
    $first = F::hyperField(['linkTypes' => [Url::class], 'multipleLinks' => true]);
    $second = F::hyperField(['linkTypes' => [Url::class]]);
    $section = F::entrySection($first);
    F::attachHyperFieldToSection($section, $second);
    $type = Craft::$app->entries->getEntryTypesBySectionId($section->id)[0];
    $layout = $type->getFieldLayout();
    $tab = $layout->getTabs()[0];
    $tab->setElements([new \craft\fieldlayoutelements\entries\EntryTitleField(), ...$tab->getElements()]);
    $type->setFieldLayout($layout);
    expect(Craft::$app->entries->saveEntryType($type))->toBeTrue();
    $owner = F::plainEntry($section, 'Concurrent owner', [
        $first->handle => [F::urlLinkPayload('/a'), F::urlLinkPayload('/b')],
        $second->handle => [F::urlLinkPayload('/separate')],
    ]);
    $user = User::find()->admin()->one();
    $a = Craft::$app->drafts->createDraft($owner, $user->id, 'Editor A');
    $b = Craft::$app->drafts->createDraft($owner, $user->id, 'Editor B');

    return [$owner, $first, $second, $a, $b];
}

function hyperConcurrentEdit(Entry $draft, string $handle, array $urls): Entry
{
    $links = $draft->getFieldValue($handle)->getLinks();

    foreach ($urls as $index => $url) {
        $links[$index]->linkValue = $url;
    }

    $draft->setFieldValue($handle, $links);
    expect(Craft::$app->elements->saveElement($draft))->toBeTrue();

    return Entry::find()->id($draft->id)->drafts(true)->status(null)->one();
}

it('blocks different link edits in the same field and retains the losing draft through reload and merge', function() {
    [$owner, $field, , $a, $b] = hyperConcurrentFixture();
    $a = hyperConcurrentEdit($a, $field->handle, [0 => '/admin-a']);
    $b = hyperConcurrentEdit($b, $field->handle, [1 => '/reviewer-b']);
    Craft::$app->drafts->applyDraft($a);
    Craft::$app->elements->mergeCanonicalChanges($b);
    $b = Entry::find()->id($b->id)->drafts(true)->status(null)->one();
    expect(fn() => Craft::$app->drafts->applyDraft($b))->toThrow(InvalidElementException::class, 'Your draft is saved');
    $published = Entry::find()->id($owner->id)->one();
    expect(array_map(fn($link) => $link->linkValue, $published->getFieldValue($field->handle)->getLinks()))->toBe(['/admin-a', '/b']);
    $retained = Entry::find()->id($b->id)->drafts(true)->status(null)->one();
    expect(array_map(fn($link) => $link->linkValue, $retained->getFieldValue($field->handle)->getLinks()))->toBe(['/a', '/reviewer-b']);
    expect($b->getErrors($field->handle))->not->toBeEmpty();
});

it('allows concurrent changes to separate Hyper fields', function() {
    [$owner, $first, $second, $a, $b] = hyperConcurrentFixture();
    $a = hyperConcurrentEdit($a, $first->handle, [0 => '/admin-a']);
    $b = hyperConcurrentEdit($b, $second->handle, [0 => '/reviewer-other']);
    Craft::$app->drafts->applyDraft($a);
    Craft::$app->drafts->applyDraft($b);
    $published = Entry::find()->id($owner->id)->one();
    expect($published->getFieldValue($first->handle)->getUrl())->toBe('/admin-a')
        ->and($published->getFieldValue($second->handle)->getUrl())->toBe('/reviewer-other');
});

it('allows the same final field value from both editors', function() {
    [$owner, $field, , $a, $b] = hyperConcurrentFixture();
    $a = hyperConcurrentEdit($a, $field->handle, [0 => '/same']);
    $b = hyperConcurrentEdit($b, $field->handle, [0 => '/same']);
    Craft::$app->drafts->applyDraft($a);
    Craft::$app->drafts->applyDraft($b);
    expect(Entry::find()->id($owner->id)->one()->getFieldValue($field->handle)->getUrl())->toBe('/same');
});

it('blocks deleting links that another editor has changed', function() {
    [$owner, $field, , $a, $b] = hyperConcurrentFixture();
    $a = hyperConcurrentEdit($a, $field->handle, [0 => '/admin-a']);
    $b->setFieldValue($field->handle, []);
    expect(Craft::$app->elements->saveElement($b))->toBeTrue();
    Craft::$app->drafts->applyDraft($a);
    $b = Entry::find()->id($b->id)->drafts(true)->status(null)->one();
    expect(fn() => Craft::$app->drafts->applyDraft($b))->toThrow(InvalidElementException::class);
    expect(Entry::find()->id($owner->id)->one()->getFieldValue($field->handle)->getUrl())->toBe('/admin-a');
});

it('uses the rendered baseline when the first edit happens after another editor publishes', function() {
    [$owner, $field, , $a] = hyperConcurrentFixture();
    $layoutField = $owner->getFieldLayout()->getFieldByHandle($field->handle);
    $token = \verbb\hyper\services\DraftConflicts::inputToken($layoutField, $owner);
    $a = hyperConcurrentEdit($a, $field->handle, [0 => '/admin-a']);
    Craft::$app->drafts->applyDraft($a);
    $current = Entry::find()->id($owner->id)->one();
    $late = Craft::$app->drafts->createDraft($current, User::find()->admin()->one()->id, 'Late first edit');
    $originalRequest = Craft::$app->request;
    $request = new \craft\web\Request(['isConsoleRequest' => false, 'isCpRequest' => false]);
    $request->setBodyParams(['fields' => [$field->handle . '__hyperDraftBaseline' => $token]]);
    Craft::$app->set('request', $request);

    try {
        // The stale browser still posts the original first link with its edited second link.
        $late = hyperConcurrentEdit($late, $field->handle, [0 => '/a', 1 => '/late-b']);
    } finally {
        Craft::$app->set('request', $originalRequest);
    }

    expect(fn() => Craft::$app->drafts->applyDraft($late))->toThrow(InvalidElementException::class);
    expect(Entry::find()->id($owner->id)->one()->getFieldValue($field->handle)->getUrl())->toBe('/admin-a');
});

it('does not overwrite published changes when the draft edit was reverted', function() {
    [$owner, $field, , $a, $b] = hyperConcurrentFixture();
    $a = hyperConcurrentEdit($a, $field->handle, [0 => '/admin-a']);
    $b = hyperConcurrentEdit($b, $field->handle, [0 => '/temporary']);
    $b = hyperConcurrentEdit($b, $field->handle, [0 => '/a']);
    Craft::$app->drafts->applyDraft($a);
    Craft::$app->drafts->applyDraft($b);
    expect(Entry::find()->id($owner->id)->one()->getFieldValue($field->handle)->getUrl())->toBe('/admin-a');
});

it('allows recovery by copying changes to a fresh draft after discarding the conflict', function() {
    [$owner, $field, , $a, $b] = hyperConcurrentFixture();
    $a = hyperConcurrentEdit($a, $field->handle, [0 => '/admin-a']);
    $b = hyperConcurrentEdit($b, $field->handle, [1 => '/reviewer-b']);
    Craft::$app->drafts->applyDraft($a);
    expect(fn() => Craft::$app->drafts->applyDraft($b))->toThrow(InvalidElementException::class);
    expect(Craft::$app->elements->deleteElement($b, true))->toBeTrue();
    $fresh = Craft::$app->drafts->createDraft(Entry::find()->id($owner->id)->one(), User::find()->admin()->one()->id, 'Recovered changes');
    $fresh = hyperConcurrentEdit($fresh, $field->handle, [1 => '/reviewer-b']);
    Craft::$app->drafts->applyDraft($fresh);
    $published = Entry::find()->id($owner->id)->one();
    expect(array_map(fn($link) => $link->linkValue, $published->getFieldValue($field->handle)->getLinks()))->toBe(['/admin-a', '/reviewer-b']);
});

it('protects nested Hyper edits as part of their parent field', function() {
    $inner = F::hyperField(['linkTypes' => [Url::class]]);
    $url = new Url();
    $layout = Url::getDefaultFieldLayout();
    $tab = $layout->getTabs()[0];
    $tab->setElements([...$tab->getElements(), new \craft\fieldlayoutelements\CustomField($inner)]);
    $url->setFieldLayout($layout);
    $field = F::hyperFieldWithLinkTypes([F::linkTypeConfig($url)]);
    $owner = F::plainEntry(F::entrySection($field), 'Nested concurrent owner', [$field->handle => [[
        ...F::urlLinkPayload('/parent'), 'fields' => [$inner->handle => [F::urlLinkPayload('/child')]],
    ]]]);
    $user = User::find()->admin()->one();
    $a = Craft::$app->drafts->createDraft($owner, $user->id, 'Parent editor');
    $b = Craft::$app->drafts->createDraft($owner, $user->id, 'Child editor');
    $a = hyperConcurrentEdit($a, $field->handle, [0 => '/parent-edited']);
    $parent = $b->getFieldValue($field->handle)->getLinks()[0];
    $parent->setFieldValue($inner->handle, [F::urlLinkPayload('/child-edited')]);
    $b->setFieldValue($field->handle, [$parent]);
    expect(Craft::$app->elements->saveElement($b))->toBeTrue();
    Craft::$app->drafts->applyDraft($a);
    $b = Entry::find()->id($b->id)->drafts(true)->status(null)->one();
    expect(fn() => Craft::$app->drafts->applyDraft($b))->toThrow(InvalidElementException::class);
    $published = Entry::find()->id($owner->id)->one()->getFieldValue($field->handle)->getLinks()[0];
    expect($published->linkValue)->toBe('/parent-edited')
        ->and($published->getFieldValue($inner->handle)->getUrl())->toBe('/child');
});

it('retains independent localized content and blocks conflicts on another site', function() {
    [$primary, $secondary] = F::ensureSites(2);
    $field = F::hyperField(['linkTypes' => [Url::class], 'translationMethod' => \craft\base\Field::TRANSLATION_METHOD_SITE]);
    $owner = F::plainEntry(F::translatableEntrySection($field, 2), 'Localized owner', [$field->handle => [F::urlLinkPayload('/original')]], $primary);
    $user = User::find()->admin()->one();
    $a = Craft::$app->drafts->createDraft($owner, $user->id, 'Primary');
    $b = Craft::$app->drafts->createDraft($owner, $user->id, 'Secondary');
    $a = hyperConcurrentEdit($a, $field->handle, [0 => '/primary']);
    $bSecondary = Entry::find()->id($b->id)->drafts(true)->siteId($secondary->id)->status(null)->one();
    $bSecondary->setFieldValue($field->handle, [F::urlLinkPayload('/secondary')]);
    expect(Craft::$app->elements->saveElement($bSecondary))->toBeTrue();
    Craft::$app->drafts->applyDraft($a);
    $b = Entry::find()->id($b->id)->drafts(true)->siteId($primary->id)->status(null)->one();
    Craft::$app->drafts->applyDraft($b);
    expect(Entry::find()->id($owner->id)->siteId($primary->id)->one()->getFieldValue($field->handle)->getUrl())->toBe('/primary')
        ->and(Entry::find()->id($owner->id)->siteId($secondary->id)->one()->getFieldValue($field->handle)->getUrl())->toBe('/secondary');

    $owner = Entry::find()->id($owner->id)->siteId($primary->id)->one();
    $c = Craft::$app->drafts->createDraft($owner, $user->id, 'Other site A');
    $d = Craft::$app->drafts->createDraft($owner, $user->id, 'Other site B');

    foreach ([[$c, '/third'], [$d, '/fourth']] as [$draft, $value]) {
        $other = Entry::find()->id($draft->id)->drafts(true)->siteId($secondary->id)->status(null)->one();
        $other->setFieldValue($field->handle, [F::urlLinkPayload($value)]);
        expect(Craft::$app->elements->saveElement($other))->toBeTrue();
    }

    Craft::$app->drafts->applyDraft(Entry::find()->id($c->id)->drafts(true)->siteId($primary->id)->status(null)->one());
    expect(fn() => Craft::$app->drafts->applyDraft(Entry::find()->id($d->id)->drafts(true)->siteId($primary->id)->status(null)->one()))->toThrow(InvalidElementException::class);
    expect(Entry::find()->id($owner->id)->siteId($secondary->id)->one()->getFieldValue($field->handle)->getUrl())->toBe('/third');
});

it('reports one recovery message per field when a shared edit conflicts on multiple sites', function() {
    [$primary, $secondary] = F::ensureSites(2);
    $field = F::hyperField(['linkTypes' => [Url::class], 'translationMethod' => \craft\base\Field::TRANSLATION_METHOD_NONE]);
    $owner = F::plainEntry(F::translatableEntrySection($field, 2), 'Shared conflict owner', [$field->handle => [F::urlLinkPayload('/original')]], $primary);
    $user = User::find()->admin()->one();
    $a = Craft::$app->drafts->createDraft($owner, $user->id, 'First shared edit');
    $b = Craft::$app->drafts->createDraft($owner, $user->id, 'Second shared edit');
    $a = hyperConcurrentEdit($a, $field->handle, [0 => '/published']);
    $b = hyperConcurrentEdit($b, $field->handle, [0 => '/retained']);
    Craft::$app->drafts->applyDraft($a);
    $b = Entry::find()->id($b->id)->drafts(true)->siteId($secondary->id)->status(null)->one();

    expect(fn() => Craft::$app->drafts->applyDraft($b))->toThrow(InvalidElementException::class, 'Your draft is saved');
    expect($b->getErrors($field->handle))->toHaveCount(1);

    foreach ([$primary, $secondary] as $site) {
        expect(Entry::find()->id($owner->id)->siteId($site->id)->one()->getFieldValue($field->handle)->getUrl())->toBe('/published');
        expect(Entry::find()->id($b->id)->drafts(true)->siteId($site->id)->status(null)->one()->getFieldValue($field->handle)->getUrl())->toBe('/retained');
    }
});

it('blocks unverified legacy draft edits without deleting their content', function() {
    [$owner, $field, , , $draft] = hyperConcurrentFixture();
    Craft::$app->db->createCommand()->delete('{{%hyper_draft_baselines}}', ['draftId' => $draft->id])->execute();
    $draft = hyperConcurrentEdit($draft, $field->handle, [0 => '/legacy-edit']);
    expect(fn() => Craft::$app->drafts->applyDraft($draft))->toThrow(InvalidElementException::class, 'could not be verified');
    expect(Entry::find()->id($draft->id)->drafts(true)->status(null)->one()->getFieldValue($field->handle)->getUrl())->toBe('/legacy-edit')
        ->and(Entry::find()->id($owner->id)->one()->getFieldValue($field->handle)->getUrl())->toBe('/a');
});

it('checks changes even when a caller cached modified fields before saving', function() {
    [$owner, $field, , $a, $b] = hyperConcurrentFixture();
    $b->getModifiedFields();
    $b->setFieldValue($field->handle, [F::urlLinkPayload('/cached-b')]);
    expect(Craft::$app->elements->saveElement($b))->toBeTrue();
    $a = hyperConcurrentEdit($a, $field->handle, [0 => '/admin-a']);
    Craft::$app->drafts->applyDraft($a);
    expect(fn() => Craft::$app->drafts->applyDraft($b))->toThrow(InvalidElementException::class);
    expect(Entry::find()->id($owner->id)->one()->getFieldValue($field->handle)->getUrl())->toBe('/admin-a');
});

it('uses published content as the baseline for a draft created with initial field values', function() {
    [$owner, $field] = hyperConcurrentFixture();
    $draft = Craft::$app->drafts->createDraft($owner, User::find()->admin()->one()->id, 'Initial edits', newAttributes: [
        'fieldValues' => [$field->handle => [F::urlLinkPayload('/initial-edit')]],
    ]);
    Craft::$app->drafts->applyDraft($draft);
    expect(Entry::find()->id($owner->id)->one()->getFieldValue($field->handle)->getUrl())->toBe('/initial-edit');
});

it('blocks an immediate canonical save and preserves all edits in a provisional draft', function() {
    [$owner, $field, $other, $a] = hyperConcurrentFixture();
    $layoutField = $owner->getFieldLayout()->getFieldByHandle($field->handle);
    $token = \verbb\hyper\services\DraftConflicts::inputToken($layoutField, $owner);
    $a = hyperConcurrentEdit($a, $field->handle, [0 => '/admin-a']);
    Craft::$app->drafts->applyDraft($a);
    $stale = Entry::find()->id($owner->id)->one();
    $links = $owner->getFieldValue($field->handle)->getLinks();
    $links[1]->linkValue = '/immediate-b';
    $stale->setFieldValue($field->handle, $links);
    $stale->setFieldValue($other->handle, [F::urlLinkPayload('/other-edit')]);
    $stale->title = 'Retained title edit';
    $stale->postDate = new DateTime('2025-01-02T12:00:00+00:00');
    $admin = User::find()->admin()->one();
    \Tests\Support\CpActionRequest::asUser($admin, function() use ($field, $token, $stale, $layoutField) {
        Craft::$app->request->setBodyParams(['postDate' => '2025-01-02T12:00:00+00:00', 'fields' => [$field->handle . '__hyperDraftBaseline' => $token]]);
        expect(Craft::$app->elements->saveElement($stale))->toBeFalse();
        expect($stale->getErrors($field->handle)[0])->toContain('Your draft is saved');
        expect(\verbb\hyper\services\DraftConflicts::inputToken($layoutField, $stale))->toBe($token);
    });
    $retained = Entry::find()->draftOf($owner->id)->provisionalDrafts(true)->draftCreator($admin->id)->status(null)->one();
    expect($retained)->not->toBeNull()
        ->and($retained->title)->toBe('Retained title edit')
        ->and($retained->postDate->format('Y-m-d H:i'))->toBe('2025-01-02 12:00')
        ->and($retained->getFieldValue($other->handle)->getUrl())->toBe('/other-edit')
        ->and($retained->getFieldValue($field->handle)->getLinks()[1]->linkValue)->toBe('/immediate-b')
        ->and(Entry::find()->id($owner->id)->one()->getFieldValue($field->handle)->getUrl())->toBe('/admin-a');
    expect(fn() => Craft::$app->drafts->applyDraft($retained))->toThrow(InvalidElementException::class);
});

function hyperEntryTypeChangeFixture(): array
{
    $field = F::hyperField(['linkTypes' => [Url::class]]);
    $section = F::entrySection();
    $hyperType = new \craft\models\EntryType(['name' => 'Hyper type', 'handle' => F::handle('hyperTypeChange'), 'hasTitleField' => true]);
    expect(Craft::$app->entries->saveEntryType($hyperType))->toBeTrue();
    F::attachFieldToEntryType($hyperType, $field);
    $section->setEntryTypes([...$section->getEntryTypes(), $hyperType]);
    expect(Craft::$app->entries->saveSection($section))->toBeTrue();

    return [F::plainEntry($section, 'Type change owner'), $field, $hyperType];
}

it('applies a draft that changes to an entry type with a Hyper field the current entry lacks', function() {
    [$owner, $field, $hyperType] = hyperEntryTypeChangeFixture();
    $draft = Craft::$app->drafts->createDraft($owner, User::find()->admin()->one()->id, 'Type change');
    $draft->setTypeId($hyperType->id);
    $draft->setFieldValue($field->handle, [F::urlLinkPayload('/type-change-draft')]);
    expect(Craft::$app->elements->saveElement($draft))->toBeTrue();
    Craft::$app->drafts->applyDraft(Entry::find()->id($draft->id)->drafts(true)->status(null)->one());

    $published = Entry::find()->id($owner->id)->one();
    expect($published->typeId)->toBe($hyperType->id)
        ->and($published->getFieldValue($field->handle)->getUrl())->toBe('/type-change-draft');
});

it('saves an entry directly after changing to an entry type with a Hyper field the current entry lacks', function() {
    [$owner, $field, $hyperType] = hyperEntryTypeChangeFixture();
    $entry = Entry::find()->id($owner->id)->one();
    $entry->setTypeId($hyperType->id);
    $entry->setFieldValue($field->handle, [F::urlLinkPayload('/type-change-save')]);
    $token = DraftConflicts::inputToken($entry->getFieldLayout()->getFieldByHandle($field->handle), $entry);

    \Tests\Support\CpActionRequest::asUser(User::find()->admin()->one(), function() use ($entry, $field, $token) {
        Craft::$app->request->setBodyParams(['fields' => [$field->handle . '__hyperDraftBaseline' => $token]]);
        expect(Craft::$app->elements->saveElement($entry))->toBeTrue();
    });

    $published = Entry::find()->id($owner->id)->one();
    expect($published->typeId)->toBe($hyperType->id)
        ->and($published->getFieldValue($field->handle)->getUrl())->toBe('/type-change-save');
});

function hyperFieldAddedAfterDraftFixture(): array
{
    $section = F::entrySection();
    $owner = F::plainEntry($section, 'Field added owner');
    $draft = Craft::$app->drafts->createDraft($owner, User::find()->admin()->one()->id, 'Before the field');
    $field = F::hyperField(['linkTypes' => [Url::class]]);
    // The layout designer adds the field to the same layout without resaving entries.
    F::attachFieldToEntryType(Craft::$app->entries->getEntryTypesBySectionId($section->id)[0], $field);

    return [$owner, $field, Entry::find()->id($draft->id)->drafts(true)->status(null)->one()];
}

it('applies a draft created before its entry type gained a Hyper field the current entry never stored', function() {
    [$owner, $field, $draft] = hyperFieldAddedAfterDraftFixture();
    $draft->setFieldValue($field->handle, [F::urlLinkPayload('/added-later')]);
    expect(Craft::$app->elements->saveElement($draft))->toBeTrue();
    Craft::$app->drafts->applyDraft(Entry::find()->id($draft->id)->drafts(true)->status(null)->one());
    expect(Entry::find()->id($owner->id)->one()->getFieldValue($field->handle)->getUrl())->toBe('/added-later');
});

it('blocks a draft created before its entry type gained a Hyper field once the current entry stored a value', function() {
    [$owner, $field, $draft] = hyperFieldAddedAfterDraftFixture();
    $current = Entry::find()->id($owner->id)->one();
    $current->setFieldValue($field->handle, [F::urlLinkPayload('/published-first')]);
    expect(Craft::$app->elements->saveElement($current))->toBeTrue();
    $draft->setFieldValue($field->handle, [F::urlLinkPayload('/draft-later')]);
    expect(Craft::$app->elements->saveElement($draft))->toBeTrue();
    $draft = Entry::find()->id($draft->id)->drafts(true)->status(null)->one();
    expect(fn() => Craft::$app->drafts->applyDraft($draft))->toThrow(InvalidElementException::class, 'Your draft is saved');
    expect(Entry::find()->id($owner->id)->one()->getFieldValue($field->handle)->getUrl())->toBe('/published-first')
        ->and(Entry::find()->id($draft->id)->drafts(true)->status(null)->one()->getFieldValue($field->handle)->getUrl())->toBe('/draft-later');
});

it('still blocks a draft that changes to another entry type sharing the Hyper field when the current entry changed since', function() {
    $field = F::hyperField(['linkTypes' => [Url::class]]);
    $section = F::entrySection($field);
    $typeB = new \craft\models\EntryType(['name' => 'Shared field type', 'handle' => F::handle('sharedFieldType'), 'hasTitleField' => true]);
    expect(Craft::$app->entries->saveEntryType($typeB))->toBeTrue();
    F::attachFieldToEntryType($typeB, $field);
    $section->setEntryTypes([...$section->getEntryTypes(), $typeB]);
    expect(Craft::$app->entries->saveSection($section))->toBeTrue();
    $owner = F::plainEntry($section, 'Type change', [$field->handle => [F::urlLinkPayload('/a')]]);

    // The other type's layout gives the field a different layout UID, under which the current entry stored nothing.
    $draft = Craft::$app->drafts->createDraft($owner, User::find()->admin()->one()->id, 'Type change');
    $draft->setTypeId($typeB->id);
    $draft->setFieldValue($field->handle, [F::urlLinkPayload('/draft-edit')]);
    expect(Craft::$app->elements->saveElement($draft))->toBeTrue();

    $current = Entry::find()->id($owner->id)->one();
    $current->setFieldValue($field->handle, [F::urlLinkPayload('/newer-published')]);
    expect(Craft::$app->elements->saveElement($current))->toBeTrue();

    expect(fn() => Craft::$app->drafts->applyDraft(Entry::find()->id($draft->id)->drafts(true)->status(null)->one()))->toThrow(InvalidElementException::class);
    expect(Entry::find()->id($owner->id)->one()->getFieldValue($field->handle)->getUrl())->toBe('/newer-published');
});
