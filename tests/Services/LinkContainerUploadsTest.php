<?php

use benf\neo\elements\Block;
use benf\neo\Field as NeoField;
use benf\neo\helpers\Memoize;
use benf\neo\models\BlockType;
use craft\elements\Asset;
use craft\elements\ContentBlock as ContentBlockElement;
use craft\elements\Entry;
use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Assets;
use craft\fields\ContentBlock as ContentBlockField;
use craft\fields\Matrix;
use craft\models\EntryType;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use Tests\Support\CpActionRequest;
use Tests\Support\Fixtures\HyperFixtureFactory as F;
use verbb\hyper\links\Url;
use yii\web\ForbiddenHttpException;

beforeEach(function() {
    $handle = F::handle('hyperContainerFs');
    $path = sys_get_temp_dir() . '/' . $handle;
    $fs = new craft\fs\Local(['name' => $handle, 'handle' => $handle, 'path' => $path]);
    expect(Craft::$app->fs->saveFilesystem($fs))->toBeTrue();
    $volume = new craft\models\Volume(['name' => $handle, 'handle' => $handle, 'fsHandle' => $handle]);
    expect(Craft::$app->volumes->saveVolume($volume))->toBeTrue();
    // A dynamic subpath can't resolve while uploading into an unsaved link, so Craft
    // sends the file to the user's temporary folder until the owner is saved.
    $assetField = new Assets([
        'name' => 'Upload',
        'handle' => F::handle('hyperContainerUpload'),
        'defaultUploadLocationSource' => 'volume:' . $volume->uid,
        'defaultUploadLocationSubpath' => 'uploads/{uid}',
    ]);
    expect(Craft::$app->fields->saveField($assetField))->toBeTrue();
    $this->containerUploads = ['fs' => $fs, 'volume' => $volume, 'assetField' => $assetField, 'path' => $path, 'assets' => [], 'files' => []];
});

afterEach(function() {
    $f = $this->containerUploads;
    foreach ($f['assets'] as $asset) {
        if (Asset::find()->id($asset->id)->status(null)->one()) {
            Craft::$app->elements->deleteElementById($asset->id, Asset::class, hardDelete: true);
        }
    }
    Craft::$app->volumes->deleteVolume($f['volume']);
    Craft::$app->fs->removeFilesystem($f['fs']);
    foreach ($f['files'] as $file) {
        @unlink($file);
    }
});

function linkContainerField(string $container, Assets $assetField): array
{
    if ($container === 'contentBlock') {
        return [linkContainerContentBlock([$assetField]), fn(array $ids) => ['fields' => [$assetField->handle => $ids]]];
    }

    expect(Craft::$app->plugins->isPluginEnabled('neo'))->toBeTrue();
    $layout = new FieldLayout(['type' => Block::class]);
    $layout->setTabs([new FieldLayoutTab(['name' => 'Content', 'layout' => $layout, 'elements' => [new CustomField($assetField)]])]);
    $type = new BlockType(['name' => 'Upload', 'handle' => 'upload', 'sortOrder' => 1]);
    $type->setFieldLayout($layout);
    $field = new NeoField(['name' => 'Neo', 'handle' => F::handle('hyperContainerNeo')]);
    $field->setBlockTypes([$type]);
    expect(Craft::$app->fields->saveField($field))->toBeTrue();
    // Neo memoizes the unsaved block type while the field is created.
    unset(Memoize::$blockTypesByFieldId[$field->id]);
    $field = Craft::$app->fields->getFieldById($field->id);

    return [$field, fn(array $ids) => ['new1' => [
        'type' => 'upload',
        'enabled' => true,
        'level' => 1,
        'fields' => [$assetField->handle => $ids],
    ]]];
}

function linkContainerContentBlock(array $fields): ContentBlockField
{
    $layout = new FieldLayout(['type' => ContentBlockElement::class]);
    $layout->setTabs([new FieldLayoutTab(['name' => 'Content', 'layout' => $layout, 'elements' => array_map(fn($field) => new CustomField($field), $fields)])]);
    $field = new ContentBlockField(['name' => 'Content Block', 'handle' => F::handle('hyperContainerBlock')]);
    $field->setFieldLayout($layout);
    expect(Craft::$app->fields->saveField($field))->toBeTrue();

    return $field;
}

function linkContainerHyperField(\craft\base\FieldInterface $container): \verbb\hyper\fields\HyperField
{
    $url = new Url();
    $layout = Url::getDefaultFieldLayout();
    $tab = $layout->getTabs()[0];
    $tab->setElements([...$tab->getElements(), new CustomField($container, ['uid' => StringHelper::UUID()])]);
    $url->setFieldLayout($layout);

    return F::hyperFieldWithLinkTypes([F::linkTypeConfig($url)]);
}

function linkContainerTemporaryUpload(object $test, User $user): Asset
{
    $path = tempnam(sys_get_temp_dir(), 'hyper-container-upload-');
    file_put_contents($path, 'Synthetic container upload');
    $test->containerUploads['files'][] = $path;
    $asset = new Asset([
        'tempFilePath' => $path,
        'filename' => F::handle('upload') . '.txt',
        'newFolderId' => Craft::$app->assets->getUserTemporaryUploadFolder($user)->id,
        'uploaderId' => $user->id,
    ]);
    $asset->setScenario(Asset::SCENARIO_CREATE);
    expect(Craft::$app->elements->saveElement($asset))->toBeTrue();
    expect($asset->volumeId)->toBeNull();
    $test->containerUploads['assets'][] = $asset;

    return $asset;
}

it('finalizes an upload inside a container field in a Hyper link', function(string $container) {
    ['volume' => $volume, 'assetField' => $assetField] = $this->containerUploads;
    [$containerField, $value] = linkContainerField($container, $assetField);
    $field = linkContainerHyperField($containerField);
    $asset = linkContainerTemporaryUpload($this, User::find()->admin()->one());

    $owner = F::plainEntry(F::entrySection($field), 'Upload owner', [$field->handle => [[
        'handle' => 'url',
        'linkValue' => 'https://example.test/upload',
        'fields' => [$containerField->handle => $value([$asset->id])],
    ]]]);

    $moved = Asset::find()->id($asset->id)->one();
    expect($moved->volumeId)->toBe($volume->id)
        ->and($moved->getFolder()->path)->toMatch('#^uploads/[0-9a-f-]{36}/$#');

    // Later saves keep the finalized file where it is.
    $reload = Entry::find()->id($owner->id)->one();
    expect(Craft::$app->elements->saveElement($reload))->toBeTrue();
    expect(Asset::find()->id($asset->id)->one()->folderId)->toBe($moved->folderId);
})->with(['contentBlock', 'neo']);

it('checks upload permissions for uploads inside a container field in a Hyper link', function(string $container) {
    ['volume' => $volume, 'assetField' => $assetField] = $this->containerUploads;
    [$containerField, $value] = linkContainerField($container, $assetField);
    $field = linkContainerHyperField($containerField);
    $section = F::entrySection($field);
    $owner = F::plainEntry($section, 'Upload owner');

    $originalPermissions = Craft::$app->userPermissions;
    Craft::$app->set('userPermissions', new craft\services\UserPermissions());
    $handle = F::handle('hyperContainerEditor');
    $editor = new User(['username' => $handle, 'email' => $handle . '@example.test', 'pending' => false]);
    expect(Craft::$app->elements->saveElement($editor))->toBeTrue();

    try {
        $permissions = ['accessCp', 'editSite:' . Craft::$app->sites->getPrimarySite()->uid, 'viewAssets:' . $volume->uid];
        foreach (['viewEntries', 'viewPeerEntries', 'saveEntries', 'savePeerEntries'] as $permission) {
            $permissions[] = $permission . ':' . $section->uid;
        }
        Craft::$app->userPermissions->saveUserPermissions($editor->id, $permissions);
        $editor = User::find()->id($editor->id)->one();
        $asset = linkContainerTemporaryUpload($this, $editor);

        $owner = Entry::find()->id($owner->id)->one();
        $owner->setFieldValue($field->handle, [[
            'handle' => 'url',
            'linkValue' => 'https://example.test/upload',
            'fields' => [$containerField->handle => $value([$asset->id])],
        ]]);
        expect(fn() => CpActionRequest::asUser($editor, fn() => Craft::$app->elements->saveElement($owner, false)))
            ->toThrow(ForbiddenHttpException::class, 'User is not authorized to save an asset to the resolved upload location.');
        expect(Asset::find()->id($asset->id)->one()->volumeId)->toBeNull();

        Craft::$app->userPermissions->saveUserPermissions($editor->id, [...$permissions, 'saveAssets:' . $volume->uid]);
        $editor = User::find()->id($editor->id)->one();
        $owner = Entry::find()->id($owner->id)->one();
        $owner->setFieldValue($field->handle, [[
            'handle' => 'url',
            'linkValue' => 'https://example.test/upload',
            'fields' => [$containerField->handle => $value([$asset->id])],
        ]]);
        expect(CpActionRequest::asUser($editor, fn() => Craft::$app->elements->saveElement($owner, false)))->toBeTrue();
        expect(Asset::find()->id($asset->id)->one()->volumeId)->toBe($volume->id);
    } finally {
        Craft::$app->set('userPermissions', $originalPermissions);
        Craft::$app->elements->deleteElement($editor, true);
    }
})->with(['contentBlock', 'neo']);

it('finalizes an upload inside a Content Block nested in a link container', function(string $parent) {
    ['volume' => $volume, 'assetField' => $assetField] = $this->containerUploads;
    $block = linkContainerContentBlock([$assetField]);

    if ($parent === 'matrix') {
        $rowLayout = new FieldLayout(['type' => Entry::class]);
        $rowLayout->setTabs([new FieldLayoutTab(['name' => 'Content', 'layout' => $rowLayout, 'elements' => [new CustomField($block)]])]);
        $rowType = new EntryType(['name' => 'Row', 'handle' => F::handle('hyperContainerRow'), 'hasTitleField' => false]);
        $rowType->setFieldLayout($rowLayout);
        expect(Craft::$app->entries->saveEntryType($rowType))->toBeTrue();
        $container = new Matrix(['name' => 'Rows', 'handle' => F::handle('hyperContainerRows')]);
        $container->setEntryTypes([$rowType]);
        expect(Craft::$app->fields->saveField($container))->toBeTrue();
        $container = Craft::$app->fields->getFieldById($container->id);
        $value = fn(array $ids) => ['new1' => ['type' => $rowType->handle, 'enabled' => true, 'fields' => [
            $block->handle => ['fields' => [$assetField->handle => $ids]],
        ]]];
    } else {
        $container = linkContainerContentBlock([$block]);
        $value = fn(array $ids) => ['fields' => [$block->handle => ['fields' => [$assetField->handle => $ids]]]];
    }

    $field = linkContainerHyperField($container);
    $asset = linkContainerTemporaryUpload($this, User::find()->admin()->one());

    // The inner Content Block has no UID of its own, so `{uid}` resolves against the row or link above it.
    F::plainEntry(F::entrySection($field), 'Upload owner', [$field->handle => [[
        'handle' => 'url',
        'linkValue' => 'https://example.test/upload',
        'fields' => [$container->handle => $value([$asset->id])],
    ]]]);

    $moved = Asset::find()->id($asset->id)->one();
    expect($moved->volumeId)->toBe($volume->id)
        ->and($moved->getFolder()->path)->toMatch('#^uploads/[0-9a-f-]{36}/$#');
})->with(['matrix', 'contentBlock']);

it('leaves stored temporary uploads in place when they cannot be finalized', function() {
    ['volume' => $volume, 'assetField' => $assetField] = $this->containerUploads;
    [$containerField, $value] = linkContainerField('contentBlock', $assetField);
    $field = linkContainerHyperField($containerField);
    $section = F::entrySection($field);

    $originalPermissions = Craft::$app->userPermissions;
    Craft::$app->set('userPermissions', new craft\services\UserPermissions());
    $users = [];

    try {
        foreach (['uploader', 'editor'] as $role) {
            $handle = F::handle('hyperContainer' . ucfirst($role));
            $user = new User(['username' => $handle, 'email' => $handle . '@example.test', 'pending' => false]);
            expect(Craft::$app->elements->saveElement($user))->toBeTrue();
            $permissions = ['accessCp', 'editSite:' . Craft::$app->sites->getPrimarySite()->uid, 'viewAssets:' . $volume->uid, 'saveAssets:' . $volume->uid];
            foreach (['viewEntries', 'viewPeerEntries', 'saveEntries', 'savePeerEntries'] as $permission) {
                $permissions[] = $permission . ':' . $section->uid;
            }
            Craft::$app->userPermissions->saveUserPermissions($user->id, $permissions);
            $users[$role] = User::find()->id($user->id)->one();
        }

        $asset = linkContainerTemporaryUpload($this, $users['uploader']);
        $temporaryFolder = Craft::$app->assets->getFolderById($asset->folderId);
        $owner = F::plainEntry($section, 'Upload owner', [$field->handle => [[
            'handle' => 'url',
            'linkValue' => 'https://example.test/upload',
            'fields' => [$containerField->handle => $value([$asset->id])],
        ]]]);

        // Content saved before nested uploads were finalized stores a file still in the uploader's temp folder.
        $restoreTemporaryUpload = function(bool $withFile) use ($asset, $temporaryFolder): void {
            Craft::$app->db->createCommand()->update('{{%assets}}', ['volumeId' => null, 'folderId' => $temporaryFolder->id], ['id' => $asset->id])->execute();
            if ($withFile) {
                // Re-read the filename, since a move that avoided a conflict may have renamed it.
                $filename = Asset::find()->id($asset->id)->one()->filename;
                Craft::$app->assets->getTempAssetUploadFs()->write($temporaryFolder->path . $filename, 'Synthetic container upload', []);
            }
            expect(Asset::find()->id($asset->id)->one()->volumeId)->toBeNull();
        };
        $save = fn(?User $user) => CpActionRequest::asUser($user, fn() => Craft::$app->elements->saveElement(Entry::find()->id($owner->id)->one(), false));
        $restoreTemporaryUpload(true);

        // Another editor's or an admin's save keeps the stored file where it is.
        expect($save($users['editor']))->toBeTrue()
            ->and($save(User::find()->admin()->one()))->toBeTrue()
            ->and(Asset::find()->id($asset->id)->one()->volumeId)->toBeNull();

        // A newly selected temporary file of another user is still rejected, even for an admin.
        $foreign = linkContainerTemporaryUpload($this, $users['uploader']);
        $changed = Entry::find()->id($owner->id)->one();
        $changed->setFieldValue($field->handle, [[
            'handle' => 'url',
            'linkValue' => 'https://example.test/upload',
            'fields' => [$containerField->handle => $value([$asset->id, $foreign->id])],
        ]]);
        expect(fn() => CpActionRequest::asUser(User::find()->admin()->one(), fn() => Craft::$app->elements->saveElement($changed, false)))
            ->toThrow(ForbiddenHttpException::class, 'User is not authorized to finalize a selected temporary asset.');

        // The uploader's save moves it.
        expect($save($users['uploader']))->toBeTrue()
            ->and(Asset::find()->id($asset->id)->one()->volumeId)->toBe($volume->id);

        // A console save doesn't fail when the temporary file is already gone.
        $restoreTemporaryUpload(false);
        expect(Craft::$app->elements->saveElement(Entry::find()->id($owner->id)->one(), false))->toBeTrue()
            ->and(Asset::find()->id($asset->id)->one()->volumeId)->toBeNull();

        // A console save moves a stored temporary file that is still there.
        $restoreTemporaryUpload(true);
        expect(Craft::$app->elements->saveElement(Entry::find()->id($owner->id)->one(), false))->toBeTrue()
            ->and(Asset::find()->id($asset->id)->one()->volumeId)->toBe($volume->id);

        // The uploader's own stored file stays in place when they can no longer save to the volume.
        $restoreTemporaryUpload(true);
        $permissions = array_values(array_filter(
            Craft::$app->userPermissions->getPermissionsByUserId($users['uploader']->id),
            fn(string $permission) => !str_starts_with($permission, 'saveassets:'),
        ));
        Craft::$app->userPermissions->saveUserPermissions($users['uploader']->id, $permissions);
        expect($save(User::find()->id($users['uploader']->id)->one()))->toBeTrue()
            ->and(Asset::find()->id($asset->id)->one()->volumeId)->toBeNull();
    } finally {
        Craft::$app->set('userPermissions', $originalPermissions);
        foreach ($users as $user) {
            Craft::$app->elements->deleteElement($user, true);
        }
    }
});
