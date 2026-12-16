<?php

use craft\elements\User;
use Tests\Support\CpActionRequest;
use Tests\Support\Fixtures\HyperFixtureFactory as F;
use verbb\hyper\controllers\PluginController;
use verbb\hyper\Hyper;
use verbb\hyper\links\Url;
use verbb\hyper\models\LinkTypeConfig;
use verbb\hyper\services\LinkTypeConfigs;
use yii\web\ForbiddenHttpException;

it('rejects contradictory link limits without replacing saved field settings', function() {
    $field = F::hyperField(['linkTypes' => [Url::class], 'multipleLinks' => true]);
    $field->minLinks = 2;
    $field->maxLinks = 3;
    expect(Craft::$app->fields->saveField($field))->toBeTrue();

    $field->minLinks = 4;
    expect(Craft::$app->fields->saveField($field))->toBeFalse();
    expect($field->getErrors('maxLinks'))->not->toBeEmpty();
    Craft::$app->fields->refreshFields();
    $saved = Craft::$app->fields->getFieldById($field->id);
    expect($saved->minLinks)->toBe(2)->and($saved->maxLinks)->toBe(3);
});

it('accepts compatible and inactive link limits', function(bool $multiple, ?int $min, ?int $max) {
    $field = new \verbb\hyper\fields\HyperField([
        'multipleLinks' => $multiple,
        'minLinks' => $min,
        'maxLinks' => $max,
    ]);
    expect($field->validate(['minLinks', 'maxLinks']))->toBeTrue();
})->with([
    'equal bounds' => [true, 3, 3],
    'ordered bounds' => [true, 2, 3],
    'unlimited zero' => [true, 4, 0],
    'unlimited blank' => [true, 4, null],
    'no minimum' => [true, null, 3],
    'zero minimum' => [true, 0, 3],
    'inactive single-link limits' => [false, 4, 3],
]);

it('keeps default config creation out of plugin bootstrap and config reads', function() {
    $pluginSource = file_get_contents(dirname(__DIR__, 2) . '/src/Hyper.php');
    $serviceSource = file_get_contents(dirname(__DIR__, 2) . '/src/services/LinkTypeConfigs.php');
    $defaultMethod = strstr($serviceSource, 'public function getDefaultConfig(): LinkTypeConfig');
    $defaultMethod = strstr($defaultMethod, 'public function normalizeFieldConfigRef', true);

    expect($pluginSource)->not->toContain('ensureConfigsExist()')
        ->and($defaultMethod)->not->toContain('ensureConfigsExist()');
});

it('restricts the link type configuration editor to administrators', function() {
    $name = F::handle('hyperConfigEditor');
    $editor = new User(['username' => $name, 'email' => $name . '@example.test', 'pending' => false]);
    expect(Craft::$app->elements->saveElement($editor))->toBeTrue();
    Craft::$app->userPermissions->saveUserPermissions($editor->id, ['accessCp']);
    $editor = User::find()->id($editor->id)->status(null)->one();
    $config = Hyper::$plugin->linkTypeConfigs->getDefaultConfig();
    try {
        expect(fn() => CpActionRequest::run('edit-link-type-config', $editor, ['uid' => $config->uid], controllerClass: PluginController::class))
            ->toThrow(ForbiddenHttpException::class);
        $response = CpActionRequest::run('edit-link-type-config', User::find()->admin()->one(), ['uid' => $config->uid], controllerClass: PluginController::class);
        expect($response->statusCode)->toBe(200);
    } finally {
        Craft::$app->elements->deleteElement($editor, true);
    }
});

it('restricts the plugin settings pages to administrators, including through front-end action URLs', function(string $action) {
    $users = [];

    foreach (['front' => [], 'cp' => ['accessCp']] as $role => $permissions) {
        $name = F::handle('hyperSettings' . ucfirst($role));
        $user = new User(['username' => $name, 'email' => $name . '@example.test', 'pending' => false]);
        expect(Craft::$app->elements->saveElement($user))->toBeTrue();
        Craft::$app->userPermissions->saveUserPermissions($user->id, $permissions);
        $users[$role] = User::find()->id($user->id)->status(null)->one();
    }

    try {
        // A logged-in front-end user used to get a 500 from the CP-only asset or template lookup.
        expect(fn() => CpActionRequest::run($action, $users['front'], [], controllerClass: PluginController::class, cpRequest: false))
            ->toThrow(ForbiddenHttpException::class);
        expect(fn() => CpActionRequest::run($action, $users['cp'], [], controllerClass: PluginController::class))
            ->toThrow(ForbiddenHttpException::class);
        $response = CpActionRequest::run($action, User::find()->admin()->one(), [], controllerClass: PluginController::class);
        expect($response->statusCode)->toBe(200);
    } finally {
        foreach ($users as $user) {
            Craft::$app->elements->deleteElement($user, true);
        }
    }
})->with(['settings', 'link-type-configs']);

it('rejects a field configuration with no enabled link type', function() {
    $field = F::hyperField(['linkTypes' => [Url::class]]);
    $field->setLinkTypes([F::linkTypeConfig(Url::class, false)]);
    expect(Craft::$app->fields->saveField($field))->toBeFalse();
    expect($field->getErrors('linkTypes'))->not->toBeEmpty();
    Craft::$app->fields->refreshFields();
    expect(Craft::$app->fields->getFieldById($field->id)->getLinkTypes()[0]->enabled)->toBeTrue();
});

it('rejects invalid shared link types without replacing the saved configuration', function(string $invalid) {
    $service = Hyper::$plugin->linkTypeConfigs;
    $config = new LinkTypeConfig(['name' => 'Validated shared config', 'handle' => F::handle('hyperConfig'), 'linkTypes' => [F::linkTypeConfig(Url::class)]]);
    expect($service->saveConfig($config))->toBeTrue();
    $path = LinkTypeConfigs::PROJECT_CONFIG_PATH . '.' . $config->uid;
    $original = Craft::$app->projectConfig->get($path);
    try {
        if ($invalid === 'duplicate') {
            $config->linkTypes[] = F::linkTypeConfig(Url::class);
        } elseif ($invalid === 'disabled') {
            $config->linkTypes[0]['enabled'] = false;
        } elseif ($invalid === 'missing label') {
            $config->linkTypes[0]['label'] = '';
        } elseif ($invalid === 'colliding handles') {
            $config->linkTypes = array_map(fn($handle) => F::linkTypeConfig(new Url(['handle' => $handle, 'isCustom' => true])), ['promo-link', 'promoLink']);
        } else {
            $config->linkTypes = [F::linkTypeConfig(new \verbb\hyper\links\Site(['sites' => []]))];
        }
        expect($service->saveConfig($config))->toBeFalse();
        expect($config->getErrors())->not->toBeEmpty();
        expect(Craft::$app->projectConfig->get($path))->toBe($original);
    } finally {
        $service->deleteConfig($config->uid);
    }
})->with(['duplicate', 'disabled', 'missing label', 'missing sites', 'colliding handles']);

it('validates type-specific settings when saving a field-owned configuration', function() {
    $field = F::hyperField(['linkTypes' => [Url::class]]);
    $field->setLinkTypes([F::linkTypeConfig(new \verbb\hyper\links\Site(['sites' => []]))]);
    expect(Craft::$app->fields->saveField($field))->toBeFalse();
    expect($field->getLinkTypes()[0]->getErrors('sites'))->not->toBeEmpty();
});

it('rejects distinct handles that would share a GraphQL type', function() {
    $field = F::hyperField(['linkTypes' => [Url::class]]);
    $field->setLinkTypes(array_map(fn($handle) => F::linkTypeConfig(new Url(['handle' => $handle, 'isCustom' => true])), ['promo-link', 'promoLink']));
    $first = $field->getLinkTypeByHandle('promo-link');
    $second = $field->getLinkTypeByHandle('promoLink');
    expect($first->getGqlTypeName())->toBe($second->getGqlTypeName());
    expect(Craft::$app->fields->saveField($field))->toBeFalse();
    expect($field->getErrors('linkTypes'))->not->toBeEmpty();
});
