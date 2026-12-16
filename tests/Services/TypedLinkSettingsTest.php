<?php

use craft\db\Query;
use craft\fields\PlainText;
use Tests\Support\Fixtures\HyperFixtureFactory as F;
use verbb\hyper\console\controllers\TypedLinkLegacyController;
use verbb\hyper\fieldlayoutelements\LinkTextField;
use verbb\hyper\fields\HyperField;
use verbb\hyper\migrations\MigrateTypedLinkField;

it('preserves Typed Link custom-text visibility and requiredness', function(bool $visible, bool $required) {
    $source = new PlainText(['name' => 'Typed settings', 'handle' => F::handle('hyperTestTypedSettings')]);
    expect(Craft::$app->fields->saveField($source))->toBeTrue();
    $row = (new Query())->from('{{%fields}}')->where(['id' => $source->id])->one();
    $row['settings'] = json_encode([
        'allowCustomText' => $visible,
        'customTextRequired' => $required,
        'enableAllLinkTypes' => false,
        'typeSettings' => ['url' => ['enabled' => true]],
    ]);
    $migration = new MigrateTypedLinkField();
    $migration->fields = [$row];
    $migration->processFieldSettings();
    Craft::$app->fields->refreshFields();
    $field = Craft::$app->fields->getFieldById($source->id);
    $text = [];
    foreach ($field->getLinkTypeByHandle('url')->getFieldLayout()->getTabs() as $tab) {
        foreach ($tab->getElements() as $element) {
            if ($element instanceof LinkTextField) $text[] = $element;
        }
    }
    expect($text)->toHaveCount($visible ? 1 : 0);
    if ($visible) expect($text[0]->required)->toBe($required);
})->with([[true, true], [true, false], [false, true]]);

it('keeps the Typed Link 1.x allowed link types when updating legacy settings', function(array $legacy, array $expected) {
    // A Typed Link 1.0.x field saved in the CP stores settings for every type.
    $typeSettings = [
        'asset' => ['sources' => '*'],
        'category' => ['sources' => '*'],
        'custom' => [],
        'email' => [],
        'entry' => ['sources' => '*'],
        'site' => ['sites' => '*'],
        'tel' => [],
        'url' => [],
        'user' => ['sources' => '*'],
    ];

    $source = new PlainText(['name' => 'Typed legacy', 'handle' => F::handle('hyperTestTypedLegacy')]);
    expect(Craft::$app->fields->saveField($source))->toBeTrue();
    $row = (new Query())->from('{{%fields}}')->where(['id' => $source->id])->one();
    $row['settings'] = TypedLinkLegacyController::updateSettings(json_encode($legacy + ['typeSettings' => $typeSettings]));
    $migration = new MigrateTypedLinkField();
    $migration->fields = [$row];
    $migration->processFieldSettings();
    Craft::$app->fields->refreshFields();
    $field = Craft::$app->fields->getFieldById($source->id);
    expect($field)->toBeInstanceOf(HyperField::class);

    $enabled = [];
    foreach ($field->getLinkTypes() as $linkType) {
        if ($linkType->enabled) {
            $enabled[] = $linkType::typeKey();
        }
    }
    sort($enabled);
    expect($enabled)->toBe($expected);
})->with([
    'explicit list' => [['allowedLinkNames' => ['url', 'entry']], ['entry', 'url']],
    'all types' => [['allowedLinkNames' => '*'], ['asset', 'category', 'custom', 'email', 'entry', 'phone', 'site', 'url', 'user']],
    'current format (#206)' => [['enableAllLinkTypes' => true], ['asset', 'category', 'custom', 'email', 'entry', 'phone', 'site', 'url', 'user']],
]);
