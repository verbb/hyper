<?php

declare(strict_types=1);

use Tests\Support\Fixtures\HyperFixtureFactory;
use verbb\hyper\fields\HyperField;
use verbb\hyper\Hyper;
use verbb\hyper\links\Category;
use verbb\hyper\links\Email;
use verbb\hyper\links\Entry;
use verbb\hyper\links\Url;
use verbb\hyper\migrations\MigrateEntrifyCategories;
use verbb\hyper\migrations\MigrateLinkContent;
use verbb\hyper\migrations\MigrateTypedLinkContent;

it('registers oembed in the migrations registry', function() {
    $sources = Hyper::$plugin->getMigrations()->getSources();

    expect($sources)->toHaveKey('oembed');
    expect($sources['oembed']['consoleCommand'])->toBe('hyper/migrate/oembed');
});

it('converts typed link vizy-shaped payloads with value keys', function() {
    $field = HyperFixtureFactory::hyperField(['linkTypes' => [Entry::class, Url::class]]);
    $migrator = new MigrateTypedLinkContent();

    $converted = $migrator->convertModel($field, [
        'type' => 'entry',
        'value' => '67',
        'customText' => 'Button',
        'target' => '_blank',
        'customQuery' => '?utm=1',
    ]);

    expect($converted)->toBeArray()->not->toBeEmpty();
    expect($converted[0]['linkValue'] ?? null)->toBe(67);
    expect($converted[0]['linkText'] ?? null)->toBe('Button');
    expect($converted[0]['newWindow'] ?? null)->toBeTrue();
});

it('converts typed link classic linkedUrl payloads', function() {
    $field = HyperFixtureFactory::hyperField(['linkTypes' => [Url::class]]);
    $migrator = new MigrateTypedLinkContent();

    $converted = $migrator->convertModel($field, [
        'type' => 'url',
        'linkedUrl' => 'https://example.com/?region=au&foo=1',
        'payload' => json_encode(['customText' => 'Go', 'target' => '']),
    ]);

    expect($converted)->toBeArray()->not->toBeEmpty();
    expect($converted[0]['linkValue'] ?? null)->toBe('https://example.com/?region=au&foo=1');
});

it('restores corrupted region query strings from html entity decode', function() {
    $migrator = new MigrateTypedLinkContent();
    $method = new ReflectionMethod($migrator, 'preserveUrlEncoding');
    $method->setAccessible(true);

    expect($method->invoke($migrator, 'https://example.com/?®ion=au'))
        ->toBe('https://example.com/?region=au');
    expect($method->invoke($migrator, 'https://example.com/?foo=1®ion=au'))
        ->toBe('https://example.com/?foo=1&region=au');
});

it('remaps category links to entries for entrification', function() {
    $field = HyperFixtureFactory::hyperField(['linkTypes' => [Category::class, Entry::class]]);
    $categoryHandle = null;
    $entryHandle = null;

    foreach ($field->getLinkTypes() as $lt) {
        if ($lt instanceof Category) {
            $categoryHandle = $lt->handle;
        }
        if ($lt instanceof Entry) {
            $entryHandle = $lt->handle;
        }
    }

    $migrator = new MigrateEntrifyCategories();
    // Craft entrify keeps the same ID, so the target is now an entry.
    $target = HyperFixtureFactory::plainEntry(HyperFixtureFactory::entrySection(), 'Entrified category');

    $converted = $migrator->convertModel($field, [[
        'linkTypeHandle' => $categoryHandle,
        'handle' => $categoryHandle,
        'type' => Category::class,
        'linkValue' => $target->id,
        'linkSiteId' => 1,
    ]]);

    expect($converted)->toBeArray();
    expect($converted[0]['linkValue'])->toBe($target->id);
    expect($converted[0]['linkTypeHandle'])->toBe($entryHandle);
    expect($converted[0]['type'])->toBe(Entry::class);
});

it('converts flipbox content via migrationData identifier map (#253)', function() {
    $field = HyperFixtureFactory::hyperField(['linkTypes' => [Url::class, Entry::class]]);
    $urlHandle = null;

    foreach ($field->getLinkTypes() as $lt) {
        if ($lt instanceof Url) {
            $urlHandle = $lt->handle;
            break;
        }
    }

    $field->migrationData = [
        'urlTypeKey' => [
            'handle' => $urlHandle,
            'class' => Url::class,
        ],
    ];

    $migrator = new MigrateLinkContent();

    $converted = $migrator->convertModel($field, [
        'identifier' => 'urlTypeKey',
        'url' => 'https://example.com/nested',
        'overrideText' => 'Go',
        'target' => '_blank',
    ]);

    expect($converted)->toBeArray()->not->toBeEmpty();
    expect($converted[0]['linkValue'] ?? null)->toBe('https://example.com/nested');
    expect($converted[0]['linkText'] ?? null)->toBe('Go');
    expect($converted[0]['newWindow'] ?? null)->toBeTrue();
    expect($converted[0]['linkTypeHandle'] ?? null)->toBe($urlHandle);
});

it('falls back to content shape when flipbox migrationData misses identifier (#253)', function() {
    $field = HyperFixtureFactory::hyperField(['linkTypes' => [Url::class, Entry::class, Email::class]]);
    $field->migrationData = []; // nested field lost map

    $migrator = new MigrateLinkContent();

    $converted = $migrator->convertModel($field, [
        'identifier' => 'orphan-key',
        'url' => 'https://example.com/fallback',
        'overrideText' => 'Fallback',
        'target' => '',
    ]);

    expect($converted)->toBeArray()->not->toBeEmpty();
    expect($converted[0]['linkValue'] ?? null)->toBe('https://example.com/fallback');
    expect($converted[0]['linkText'] ?? null)->toBe('Fallback');
});

it('describes why flipbox content could not be converted', function(array $content, string $expected) {
    $field = HyperFixtureFactory::hyperField(['linkTypes' => [Url::class]]);
    $field->migrationData = ['urlTypeKey' => ['handle' => 'url', 'class' => Url::class]];

    $migrator = new class() extends MigrateLinkContent {
        public function describe($field, array $raw): string
        {
            return $this->describeConvertFailure($field, $raw);
        }
    };

    expect($migrator->convertModel($field, $content))->toBeFalse();
    expect($migrator->describe($field, $content))->toBe($expected);
})->with([
    'unknown identifier' => [
        ['identifier' => 'orphanKey', 'value' => 'x'],
        ' — no migrationData for identifier `orphanKey`; content keys [identifier, value]; migrationData keys [urlTypeKey]',
    ],
    'missing identifier' => [
        ['value' => 'x', 'label' => 'Go'],
        ' — missing flipbox `identifier` in content; content keys [value, label]; migrationData keys [urlTypeKey]',
    ],
]);

it('skips already-migrated Hyper collections for flipbox content (#253)', function() {
    $field = HyperFixtureFactory::hyperField(['linkTypes' => [Url::class]]);
    $migrator = new MigrateLinkContent();

    $converted = $migrator->convertModel($field, [[
        'linkTypeHandle' => 'url',
        'linkValue' => 'https://example.com',
    ]]);

    expect($converted)->toBeNull();
});

it('preserves an empty typed link field as an empty collection', function() {
    $field = HyperFixtureFactory::hyperField(['linkTypes' => [Url::class]]);
    expect((new MigrateTypedLinkContent())->convertModel($field, [
        'type' => 'url', 'linkedUrl' => null, 'linkedId' => null,
    ]))->toBe([]);
});

it('removes native Craft email and phone schemes before Hyper rendering', function(string $type, string $value, string $expected) {
    $field = HyperFixtureFactory::hyperField(['linkTypes' => [Email::class, \verbb\hyper\links\Phone::class]]);
    $converted = (new \verbb\hyper\migrations\MigrateCraftLinkContent())->convertModel($field, ['type' => $type, 'value' => $value]);
    expect($converted[0]['linkValue'])->toBe($expected);
})->with([
    ['email', 'mailto:hello@example.test', 'hello@example.test'],
    ['tel', 'tel:+61312345678', '+61312345678'],
    ['email', 'hello@example.test', 'hello@example.test'],
]);

it('converts explicitly empty legacy oEmbed values to an empty collection', function(array $source) {
    $field = HyperFixtureFactory::hyperField(['linkTypes' => [\verbb\hyper\links\Embed::class]]);
    $migration = new \verbb\hyper\migrations\MigrateOembedContent();
    expect($migration->convertModel($field, $source))->toBe([]);
    $existing = [['linkTypeHandle' => 'embed', 'linkValue' => ['url' => 'https://example.test/video']]];
    expect($migration->convertModel($field, $existing))->toBeNull();
})->with([
    [['url' => '']],
    [['url' => '   ']],
    [['']],
]);

it('retains zero-valued metadata when converting native Craft links', function() {
    $field = HyperFixtureFactory::hyperField(['linkTypes' => [Url::class]]);
    $migrator = new \verbb\hyper\migrations\MigrateCraftLinkContent();
    $converted = $migrator->convertModel($field, [
        'type' => 'url', 'value' => 'https://example.test/path/',
        'label' => '0', 'urlSuffix' => '0', 'title' => '0', 'class' => '0', 'ariaLabel' => '0',
        'id' => '0', 'rel' => '0', 'download' => true, 'filename' => '0',
    ]);
    $link = $field->normalizeValue($converted)->first();

    expect($link->getUrl())->toBe('https://example.test/path/0');
    expect($link->getText())->toBe('0');
    expect($link->getTitle())->toBe('0');
    expect($link->getClasses())->toBe('0');
    expect($link->getAriaLabel())->toBe('0');
    expect($link->getLinkAttributes()['id'])->toBe('0');
    expect($link->getLinkAttributes()['rel'])->toBe('0');
    expect($link->getLinkAttributes()['download'])->toBe('0');
});
