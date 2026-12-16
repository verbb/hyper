<?php

use craft\elements\User;
use craft\errors\MissingComponentException;
use craft\web\View;
use Tests\Support\CpActionRequest;
use Tests\Support\Fixtures\HyperFixtureFactory as F;
use verbb\hyper\Hyper;
use verbb\hyper\controllers\MigrateController;
use verbb\hyper\fields\HyperField;
use verbb\hyper\migrations\MigrateCraftLinkField;
use verbb\hyper\variables\HyperVariable;
use Twig\Error\RuntimeError;
use yii\web\ForbiddenHttpException;

it('keeps native Craft Link content migration discoverable after converting its fields', function() {
    $source = new craft\fields\Link([
        'name' => 'Native migration source',
        'handle' => F::handle('nativeMigration'),
        'types' => ['url'],
    ]);
    expect(Craft::$app->fields->saveField($source))->toBeTrue();
    $navigation = new HyperVariable();
    expect($navigation->getSettingsNavItems())->toHaveKey('migrate-craft-link');

    $result = Hyper::$plugin->createMigrator(MigrateCraftLinkField::class)->run();
    expect($result->ok)->toBeTrue();
    expect(Craft::$app->fields->getFieldById($source->id))->toBeInstanceOf(HyperField::class);
    expect(Hyper::$plugin->getMigrations()->getSource('craft-link')['fieldCount'])->toBe(0);
    expect($navigation->getSettingsNavItems())->toHaveKey('migrate-craft-link');
});

it('shows the Flipbox Link migration when its fields exist without the plugin', function(string $type) {
    $db = Craft::$app->getDb();
    $insert = function(string $fieldType, string $prefix) use ($db): int {
        $db->createCommand()->insert('{{%fields}}', [
            'name' => 'Uninstalled plugin field',
            'handle' => F::handle($prefix),
            'context' => 'global',
            'type' => $fieldType,
            'settings' => '{}',
            'dateCreated' => craft\helpers\Db::prepareDateForDb(new DateTime()),
            'dateUpdated' => craft\helpers\Db::prepareDateForDb(new DateTime()),
            'uid' => craft\helpers\StringHelper::UUID(),
        ])->execute();

        return (int)$db->getLastInsertID();
    };
    $navigation = new HyperVariable();
    expect(Craft::$app->getPlugins()->isPluginInstalled('link'))->toBeFalse();
    expect($navigation->getSettingsNavItems())->not->toHaveKey('migrate-link');
    $fieldIds = [];

    try {
        $fieldIds[] = $insert($type, 'flipboxLink');
        // Other plugin sources still need their plugin installed.
        $fieldIds[] = $insert('presseddigital\\linkit\\fields\\LinkitField', 'linkit');
        $items = $navigation->getSettingsNavItems();

        expect($items)->toHaveKey('migrate-link');
        expect($items['migrate-link']['url'])->toContain('hyper/settings/migrate/link');
        expect($items)->not->toHaveKey('migrate-linkit');
        expect(Hyper::$plugin->getMigrations()->getSource('linkit')['fieldCount'])->toBe(1);
    } finally {
        $db->createCommand()->delete('{{%fields}}', ['id' => $fieldIds])->execute();
    }

    expect($navigation->getSettingsNavItems())->not->toHaveKey('migrate-link');
})->with([
    'current namespace' => 'flipbox\\craft\\link\\fields\\Link',
    'pre-1.0 namespace' => 'flipbox\\link\\fields\\Link',
]);

it('opens the migration page and runs only content steps when admin changes are disallowed', function(bool $allowAdminChanges) {
    $admin = User::find()->admin()->one();
    $general = Craft::$app->getConfig()->getGeneral();
    $originalAllowAdminChanges = $general->allowAdminChanges;
    $originalController = Craft::$app->controller;
    // Controller actions read session flashes, so render their templates with the same variables instead.
    $renderPage = fn(string $template, array $variables) => CpActionRequest::asUser($admin, function() use ($admin, $template, $variables): ?string {
        // The layout's requireAdmin tag checks the controller handling the request.
        Craft::$app->controller = new MigrateController('migrate', Hyper::$plugin);
        $content = new ArrayObject();

        try {
            Craft::$app->getView()->renderString("{% extends '$template' %}{% block blockContent %}{% do content.append(parent()) %}{% endblock %}", [
                'content' => $content,
                // Twig globals may predate this simulated request, so pass the CP header's user directly.
                'currentUser' => $admin,
            ] + $variables, View::TEMPLATE_MODE_CP, escapeHtml: true);
        } catch (RuntimeError $e) {
            if ($e->getPrevious() instanceof ForbiddenHttpException) {
                return null;
            }

            // Craft's CP notifications need a session the console harness lacks. They render after
            // the page content, so the captured content is complete.
            if (!$e->getPrevious() instanceof MissingComponentException) {
                throw $e;
            }
        }

        return $content[0] ?? '';
    });
    $stepIsForbidden = function(string $stepId) use ($admin): bool {
        try {
            CpActionRequest::run('run', $admin, [
                'sourceId' => 'typed-link',
                'stepId' => $stepId,
                'dryRun' => '1',
                'createBackup' => '0',
            ], controllerClass: MigrateController::class);
        } catch (ForbiddenHttpException) {
            return true;
        } catch (MissingComponentException) {
            // The step ran. Only its result flash needs a session.
        }

        return false;
    };

    try {
        $general->allowAdminChanges = $allowAdminChanges;
        $html = $renderPage('hyper/settings/migrate/index', [
            'sourceId' => 'typed-link',
            'source' => Hyper::$plugin->getMigrations()->getSource('typed-link'),
            'selectedNavItem' => 'migrate-typed-link',
            'settings' => Hyper::$plugin->getSettings(),
        ]);
        expect($html)->not->toBeNull();
        $buttons = [];

        foreach (['legacy', 'field', 'content'] as $stepId) {
            preg_match('/<button[^>]*data-params="[^"]*' . $stepId . '[^"]*"[^>]*>/', $html, $match);
            expect($match)->not->toBeEmpty();
            $buttons[$stepId] = $match[0];
        }

        expect($buttons['content'])->not->toContain('disabled');
        expect(str_contains($buttons['legacy'], 'disabled'))->toBe(!$allowAdminChanges);
        expect(str_contains($buttons['field'], 'disabled'))->toBe(!$allowAdminChanges);
        expect($stepIsForbidden('content'))->toBeFalse();
        expect($stepIsForbidden('legacy'))->toBe(!$allowAdminChanges);
        expect($stepIsForbidden('field'))->toBe(!$allowAdminChanges);

        // Like Craft's own plugin settings, Hyper's settings pages still need admin changes.
        expect($renderPage('hyper/settings/index', ['settings' => Hyper::$plugin->getSettings()]) === null)->toBe(!$allowAdminChanges);
    } finally {
        $general->allowAdminChanges = $originalAllowAdminChanges;
        Craft::$app->controller = $originalController;
    }
})->with([
    'admin changes allowed' => true,
    'admin changes disallowed' => false,
]);
