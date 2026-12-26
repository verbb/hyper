<?php

use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\models\GqlSchema;
use craft\base\ElementInterface;
use craft\elements\Asset;
use craft\elements\db\ElementQuery;
use craft\elements\Entry;
use craft\elements\User;
use craft\events\PopulateElementEvent;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Assets;
use craft\fields\Users;
use craft\models\Section;
use Tests\Support\CpActionRequest;
use Tests\Support\Fixtures\HyperFixtureFactory as F;
use Tests\Support\Fixtures\VizyFixtureFactory as V;
use verbb\hyper\fields\HyperField;
use verbb\hyper\links\Entry as EntryLink;
use verbb\hyper\helpers\CpInputContext;
use verbb\hyper\links\Url;
use yii\base\Event;
use yii\web\ForbiddenHttpException;

beforeEach(function() {
    if (!class_exists(verbb\vizy\document\VizyDocument::class)) {
        $this->markTestSkipped('Needs Vizy 4. See tests/README.md.');
    }
});

// Stands in for a later version of Vizy, whose content Hyper has never seen.
class HyperUnknownVizyContent
{
    public function __construct(public readonly mixed $data)
    {
    }
}

/** Makes every entry loaded during the callback hold Vizy content Hyper doesn't recognise. */
function vizyLinksWithUnknownContent(string $vizyHandle, callable $callback): mixed
{
    $replace = function(ElementInterface $element) use (&$replace, $vizyHandle): void {
        foreach ($element->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            $value = $element->getFieldValue($field->handle);

            if ($field->handle === $vizyHandle && $value instanceof verbb\vizy\document\VizyDocument) {
                $element->getBehavior('customFields')->$vizyHandle = new HyperUnknownVizyContent($value->toArray());
            } elseif ($field instanceof HyperField) {
                array_map($replace, $value->getLinks());
            }
        }
    };
    $populated = static fn(PopulateElementEvent $event) => $replace($event->element);
    Event::on(ElementQuery::class, ElementQuery::EVENT_AFTER_POPULATE_ELEMENT, $populated);

    try {
        return $callback($replace);
    } finally {
        Event::off(ElementQuery::class, ElementQuery::EVENT_AFTER_POPULATE_ELEMENT, $populated);
    }
}

/** Returns a user who can edit the section's entries, but can't view other sections. */
function vizyLinksEditor(Section $section, array $permissions = []): User
{
    // Craft caches its permission tree, and new sections need a fresh one.
    Craft::$app->set('userPermissions', new craft\services\UserPermissions());
    $handle = F::handle('hyperVizyEditor');
    $user = new User(['username' => $handle, 'email' => $handle . '@example.test', 'pending' => false]);
    expect(Craft::$app->elements->saveElement($user))->toBeTrue();
    expect(Craft::$app->userPermissions->saveUserPermissions($user->id, [
        'accessCp',
        'editSite:' . Craft::$app->sites->getPrimarySite()->uid,
        ...array_map(static fn(string $name): string => $name . ':' . $section->uid, ['viewEntries', 'viewPeerEntries', 'saveEntries', 'savePeerEntries']),
        ...$permissions,
    ]))->toBeTrue();

    return User::find()->id($user->id)->status(null)->one();
}

function vizyLinksUrlType(array $fields): array
{
    $url = new Url();
    $layout = Url::getDefaultFieldLayout();
    $tab = $layout->getTabs()[0];
    $tab->setElements([...$tab->getElements(), ...array_map(static fn($field) => new CustomField($field), $fields)]);
    $url->setFieldLayout($layout);

    return F::linkTypeConfig($url);
}

it('checks links a limited user selects however deep they are in Vizy content', function(string $shape) {
    $links = F::hyperField(['linkTypes' => [EntryLink::class]]);
    $vizy = V::field([$links]);
    $block = fn(Entry $target, bool $enabled = true, ?string $uid = null): array => $vizy->block([$links->handle => [F::entryLinkPayload($target)]], $enabled, $uid);
    $field = $vizy->field;
    $content = null;

    switch ($shape) {
        case 'disabled block':
            $content = fn(Entry $target) => V::document([$block($target, false)]);

            break;
        case 'second block':
            $allowed = null;
            $content = function(Entry $target) use ($block, &$allowed) {
                return V::document([['type' => 'paragraph'], $block($allowed), $block($target)]);
            };

            break;
        case 'layout column':
            $content = fn(Entry $target) => V::document([['type' => 'layout', 'attrs' => ['layoutUid' => StringHelper::UUID()], 'content' => [
                ['type' => 'column', 'attrs' => ['columnUid' => StringHelper::UUID(), 'span' => 6], 'content' => [['type' => 'paragraph']]],
                ['type' => 'column', 'attrs' => ['columnUid' => StringHelper::UUID(), 'span' => 6], 'content' => [$block($target)]],
            ]]]);

            break;
        case 'three blocks deep':
            $middle = V::field([$field]);
            $outer = V::field([$middle->field]);
            $inner = $field;
            $field = $outer->field;
            $content = fn(Entry $target) => V::document([$outer->block([$middle->field->handle => V::document([
                $middle->block([$inner->handle => V::document([$block($target)])]),
            ])])]);

            break;
        case 'link inside a link':
            $parent = F::hyperFieldWithLinkTypes([vizyLinksUrlType([$links])]);
            $outer = V::field([$parent]);
            $field = $outer->field;
            $content = fn(Entry $target) => V::document([$outer->block([$parent->handle => [
                ['handle' => 'url', 'linkValue' => 'https://example.test', 'fields' => [$links->handle => [F::entryLinkPayload($target)]]],
            ]])]);

            break;
        case 'Vizy field in a link':
            $vizyField = $field;
            $field = F::hyperFieldWithLinkTypes([vizyLinksUrlType([$vizyField])]);
            $content = fn(Entry $target) => [
                ['handle' => 'url', 'linkValue' => 'https://example.test', 'fields' => [$vizyField->handle => V::document([$block($target)])]],
            ];

            break;
    }

    $section = F::entrySectionWithField($field);
    $owner = F::plainEntry($section, 'Owner');
    $allowed = F::plainEntry($section, 'Allowed');
    $privateSection = F::entrySection();
    $private = F::plainEntry($privateSection, 'Private');
    $otherPrivate = F::plainEntry($privateSection, 'Other private');
    $editor = vizyLinksEditor($section);
    $load = fn() => Entry::find()->id($owner->id)->status(null)->one();
    $isStored = function(Entry $target) use ($load, $field): bool {
        // Content inside other content is encoded again, so ignore the slashes that adds.
        $json = str_replace('\\', '', Json::encode($field->serializeValue($load()->getFieldValue($field->handle), $load())));

        return str_contains($json, '"linkValue":[' . $target->id . ']');
    };
    $save = function(array $value, ?User $user) use ($load, $field): bool {
        $entry = $load();
        $entry->setFieldValue($field->handle, $value);
        $run = fn() => Craft::$app->elements->saveElement($entry, false);

        return $user ? CpActionRequest::asUser($user, $run) : $run();
    };
    $denied = [ForbiddenHttpException::class, 'User is not authorized to view a selected element.'];
    expect(CpActionRequest::asUser($editor, fn() => Craft::$app->elements->canView($private)))->toBeFalse();

    expect(fn() => $save($content($private), $editor))->toThrow(...$denied);
    expect($save($content($allowed), $editor))->toBeTrue();
    expect($isStored($allowed))->toBeTrue()->and($isStored($private))->toBeFalse();

    // Someone else's stored selection is kept, but it can't be swapped for another.
    expect($save($content($private), null))->toBeTrue();
    expect($save($content($private), $editor))->toBeTrue();
    expect(fn() => $save($content($otherPrivate), $editor))->toThrow(...$denied);
    expect($isStored($private))->toBeTrue()->and($isStored($otherPrivate))->toBeFalse();
})->with(['disabled block', 'second block', 'layout column', 'three blocks deep', 'link inside a link', 'Vizy field in a link']);

it('refuses changed Vizy content it can’t read, but keeps what is already stored', function(bool $inLink) {
    $links = F::hyperField();
    $vizy = V::field([$links]);
    $field = $inLink ? F::hyperFieldWithLinkTypes([vizyLinksUrlType([$vizy->field])]) : $vizy->field;
    $section = F::entrySectionWithField($field);
    $editor = vizyLinksEditor($section);
    $admin = User::find()->admin()->one();
    [$blockUid, $linkUid] = [StringHelper::UUID(), StringHelper::UUID()];
    $content = function(string $text) use ($vizy, $links, $inLink, $blockUid, $linkUid): array {
        $document = V::document([$vizy->block([$links->handle => [['uid' => $linkUid] + F::urlLinkPayload('https://example.test', $text)]], true, $blockUid)]);

        return $inLink
            ? [['uid' => $linkUid, 'handle' => 'url', 'linkValue' => 'https://example.test', 'fields' => [$vizy->field->handle => $document]]]
            : $document;
    };
    $owner = F::plainEntry($section, 'Owner', [$field->handle => $content('Stored')]);

    vizyLinksWithUnknownContent($vizy->field->handle, function(callable $replace) use ($owner, $field, $inLink, $content, $editor, $admin): void {
        // Runs the checks a save makes.
        $check = function(?string $text, User $user) use ($owner, $field, $inLink, $content, $replace): void {
            $entry = Entry::find()->id($owner->id)->status(null)->one();

            if ($text !== null) {
                $entry->setFieldValue($field->handle, $content($text));
            }

            $replace($entry);
            CpActionRequest::asUser($user, function() use ($entry, $field, $inLink): void {
                if (!$inLink) {
                    CpInputContext::assertVisibleVizySelections($entry);

                    return;
                }

                foreach ($entry->getFieldValue($field->handle)->getLinks() as $link) {
                    CpInputContext::assertVisibleSelections($link, CpInputContext::storedSelections($field, $entry));
                }
            });
        };

        expect(fn() => $check('Changed', $editor))->toThrow(ForbiddenHttpException::class, 'Hyper can’t check the links in it');
        // Neither of these throws.
        $check(null, $editor);
        $check('Changed', $admin);
    });
})->with(['Vizy field' => [false], 'Vizy field in a link' => [true]]);

it('applies a schema’s field restrictions to Vizy content in a link’s GraphQL fields', function() {
    $links = F::hyperField();
    $users = new Users(['name' => 'Users', 'handle' => F::handle('hyperTestUsers'), 'sources' => '*']);
    expect(Craft::$app->fields->saveField($users))->toBeTrue();
    $inner = V::field([$users, $links]);
    $outer = V::field([$users, $links, $inner->field]);
    $field = F::hyperFieldWithLinkTypes([vizyLinksUrlType([$outer->field])]);
    $section = F::entrySection($field);
    $admin = User::find()->admin()->one();
    $values = fn(string $text): array => [$users->handle => [$admin->id], $links->handle => [F::urlLinkPayload('https://example.test', $text)]];
    $owner = F::plainEntry($section, 'Owner', [$field->handle => [
        ['handle' => 'url', 'linkValue' => 'https://example.test', 'fields' => [$outer->field->handle => V::document([
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Prose']]],
            $outer->block([...$values('First'), $inner->field->handle => V::document([$inner->block($values('Hosted'))])]),
            ['type' => 'layout', 'attrs' => ['layoutUid' => StringHelper::UUID()], 'content' => [
                ['type' => 'column', 'attrs' => ['columnUid' => StringHelper::UUID(), 'span' => 6], 'content' => [$outer->block($values('Column'))]],
                ['type' => 'column', 'attrs' => ['columnUid' => StringHelper::UUID(), 'span' => 6], 'content' => [['type' => 'paragraph']]],
            ]],
            $outer->block($values('Last')),
        ])]],
    ]]);
    $link = Entry::find()->id($owner->id)->one()->getFieldValue($field->handle)->getLinks()[0];
    $scope = ['sections.' . $section->uid . ':read', 'sites.' . $owner->getSite()->uid . ':read'];
    $read = function(array $scope) use ($link, $outer): array {
        $value = $link->getSerializedLayoutFields(new GqlSchema(['uid' => StringHelper::UUID(), 'name' => 'Schema', 'scope' => $scope]))[$outer->field->handle];

        return is_string($value) ? Json::decode($value) : $value;
    };
    $usersIn = fn(array $document): int => substr_count(str_replace('\\', '', Json::encode($document)), '":[' . $admin->id . ']');

    $public = $read($scope);
    expect($usersIn($public))->toBe(0);
    $slots = fn(array $document, int $index): array => $document['content'][$index]['attrs']['fieldSlots'];
    $text = fn(array $slots, object $vizy): string => $slots[$vizy->uids[$links->handle]][0]['linkText'];
    $hosted = $slots($public, 1)[$outer->uids[$inner->field->handle]];
    $hosted = is_string($hosted) ? Json::decode($hosted) : $hosted;

    // Everything the schema allows is still there, in its own place.
    expect($public['content'][0]['content'][0]['text'])->toBe('Prose')
        ->and($text($slots($public, 1), $outer))->toBe('First')
        ->and($text($slots($hosted, 0), $inner))->toBe('Hosted')
        ->and($text($slots($public['content'][2]['content'][0], 0), $outer))->toBe('Column')
        ->and($text($slots($public, 3), $outer))->toBe('Last');

    // The same content with a schema that can query users.
    expect($usersIn($read([...$scope, 'usergroups.everyone:read'])))->toBe(4);

    vizyLinksWithUnknownContent($outer->field->handle, function() use ($owner, $field, $outer, $scope): void {
        $link = Entry::find()->id($owner->id)->one()->getFieldValue($field->handle)->getLinks()[0];
        $schema = new GqlSchema(['uid' => StringHelper::UUID(), 'name' => 'Schema', 'scope' => $scope]);
        expect($link->getSerializedLayoutFields($schema))->toBe([$outer->field->handle => null]);
    });
});

it('finishes uploads in Vizy blocks inside links', function() {
    $handle = F::handle('hyperVizyFs');
    $path = sys_get_temp_dir() . '/' . $handle;
    $fs = new craft\fs\Local(['name' => $handle, 'handle' => $handle, 'path' => $path]);
    expect(Craft::$app->fs->saveFilesystem($fs))->toBeTrue();
    $volume = new craft\models\Volume(['name' => $handle, 'handle' => $handle, 'fsHandle' => $handle]);
    expect(Craft::$app->volumes->saveVolume($volume))->toBeTrue();
    $assets = new Assets(['name' => 'Upload', 'handle' => F::handle('hyperVizyUpload'), 'defaultUploadLocationSource' => 'volume:' . $volume->uid]);
    expect(Craft::$app->fields->saveField($assets))->toBeTrue();
    $url = fn(object $field, mixed $value): array => [['handle' => 'url', 'linkValue' => 'https://example.test', 'fields' => [$field->handle => $value]]];

    $vizy = V::field([$assets]);
    $field = F::hyperFieldWithLinkTypes([vizyLinksUrlType([$vizy->field])]);
    $content = fn(int $id): array => $url($vizy->field, V::document([$vizy->block([$assets->handle => [$id]])]));

    $section = F::entrySectionWithField($field);
    $owner = F::plainEntry($section, 'Owner');
    $uploader = vizyLinksEditor($section, ['viewAssets:' . $volume->uid, 'saveAssets:' . $volume->uid]);
    $viewer = vizyLinksEditor($section);
    $upload = function(User $user) use ($handle): Asset {
        $file = tempnam(sys_get_temp_dir(), 'hyper-vizy-upload-');
        file_put_contents($file, 'Temporary upload');
        $asset = new Asset([
            'tempFilePath' => $file,
            'filename' => $handle . '-' . $user->id . '.txt',
            'newFolderId' => Craft::$app->assets->getUserTemporaryUploadFolder($user)->id,
            'uploaderId' => $user->id,
        ]);
        $asset->setScenario(Asset::SCENARIO_CREATE);
        expect(Craft::$app->elements->saveElement($asset))->toBeTrue(json_encode($asset->getErrors()));
        expect($asset->volumeId)->toBeNull();

        return $asset;
    };
    $save = function(Asset $asset, User $user) use ($owner, $field, $content): bool {
        $entry = Entry::find()->id($owner->id)->status(null)->one();
        $entry->setFieldValue($field->handle, $content($asset->id));

        return CpActionRequest::asUser($user, fn() => Craft::$app->elements->saveElement($entry, false));
    };

    try {
        $asset = $upload($uploader);
        expect($save($asset, $uploader))->toBeTrue();
        expect(Asset::find()->id($asset->id)->one()->volumeId)->toBe($volume->id);

        // A user who can't save to the volume can't move a file into it through a link.
        $asset = $upload($viewer);
        expect(fn() => $save($asset, $viewer))->toThrow(ForbiddenHttpException::class, 'User is not authorized to save an asset to the resolved upload location.');
        expect(Asset::find()->id($asset->id)->one()->volumeId)->toBeNull();

        // Another person's file that's already stored stays where it is, and doesn't stop the save.
        $asset = $upload($uploader);
        $entry = Entry::find()->id($owner->id)->status(null)->one();
        $entry->setFieldValue($field->handle, $content($asset->id));
        $row = ['content' => [$entry->getFieldLayout()->getFieldByHandle($field->handle)->layoutElement->uid => $field->serializeValue($entry->getFieldValue($field->handle), $entry)]];
        Craft::$app->db->createCommand()->update('{{%elements_sites}}', $row, ['elementId' => $owner->id])->execute();
        expect($save($asset, $viewer))->toBeTrue();
        expect(Asset::find()->id($asset->id)->one()->volumeId)->toBeNull();
        expect($save($asset, $uploader))->toBeTrue();
        expect(Asset::find()->id($asset->id)->one()->volumeId)->toBe($volume->id);
    } finally {
        foreach (Asset::find()->filename($handle . '*')->status(null)->all() as $file) {
            Craft::$app->elements->deleteElement($file, true);
        }

        Craft::$app->volumes->deleteVolume($volume);
        Craft::$app->fs->removeFilesystem($fs);
        craft\helpers\FileHelper::removeDirectory($path);
    }
});
