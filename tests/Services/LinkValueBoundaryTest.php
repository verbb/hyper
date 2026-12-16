<?php

use Tests\Support\Fixtures\HyperFixtureFactory as F;
use verbb\hyper\Hyper;
use verbb\hyper\links\Embed;
use verbb\hyper\links\Passive;
use verbb\hyper\links\Url;

it('keeps a configured fixed URL through tampered content and ordinary owner saves', function() {
    $url = new Url(['defaultLinkValue' => 'https://example.test/fixed', 'fixedLinkValue' => true]);
    $field = F::hyperFieldWithLinkTypes([F::linkTypeConfig($url)]);
    $owner = F::entryWithLinks(F::entrySection($field), [[
        'linkTypeHandle' => 'url', 'linkValue' => 'https://example.test/changed', 'linkText' => 'Author label',
    ]]);
    $link = $owner->getFieldValue($field->handle)->first();
    expect($link->getUrl())->toBe('https://example.test/fixed');
    $link->linkValue = 'https://example.test/programmatic-change';
    expect($link->getUrl())->toBe('https://example.test/fixed');
    expect($link->getSerializedValues()['linkValue'])->toBe('https://example.test/fixed');
    expect($link->getText())->toBe('Author label');
    $reload = \craft\elements\Entry::find()->id($owner->id)->siteId($owner->siteId)->one();
    expect($reload->getFieldValue($field->handle)->first()->linkValue)->toBe('https://example.test/fixed');
});

it('preserves a zero label for URL element embed site and passive links', function() {
    $field = F::hyperFieldWithLinkTypes(array_map(fn($class) => F::linkTypeConfig($class), [
        Url::class, \verbb\hyper\links\Entry::class, Embed::class, \verbb\hyper\links\Site::class, Passive::class,
    ]));
    $target = F::plainEntry(F::entrySection(), 'Fallback title');
    $payloads = [
        ['linkTypeHandle' => 'url', 'linkValue' => 'https://example.test/zero'],
        ['linkTypeHandle' => 'entry', 'linkValue' => $target->id],
        ['linkTypeHandle' => 'embed', 'linkValue' => ['url' => 'https://example.test/zero', 'title' => 'Fallback title']],
        ['linkTypeHandle' => 'site', 'linkValue' => Craft::$app->sites->primarySite->uid],
        ['linkTypeHandle' => 'passive'],
    ];
    foreach ($payloads as $payload) {
        $link = Hyper::$plugin->links->createLinkFromSerialized($field, $payload + ['linkText' => '0']);
        expect($link->getText())->toBe('0');
        expect($link->isEmpty())->toBe($link instanceof Passive);
        expect($field->getPreviewHtml($field->normalizeValue([$link]), $target))->toBe('0');
    }
});

it('resolves a Site link value saved in the element-select list shape', function() {
    $site = Craft::$app->sites->primarySite;
    $field = F::hyperFieldWithLinkTypes([F::linkTypeConfig(\verbb\hyper\links\Site::class)]);
    // setFieldValue(), the CP's JSON input and GraphQL mutations all accept this shape.
    $owner = F::entryWithLinks(F::entrySection($field), [
        ['linkTypeHandle' => 'site', 'linkValue' => [$site->uid]],
        ['linkTypeHandle' => 'site', 'linkValue' => ['uid' => $site->uid]],
    ]);
    $links = \craft\elements\Entry::find()->id($owner->id)->siteId($owner->siteId)->one()->getFieldValue($field->handle);

    expect(count($links))->toBe(1);
    expect($links->getUrl())->toBe($site->getBaseUrl());
    expect($links->first()->getText())->toBe($site->name);
    expect((string)$links->first()->getLink())->toContain($site->getBaseUrl());
    expect($links->getLinks()[1]->getLinkSite())->toBeNull();
    expect($links->getLinks()[1]->isEmpty())->toBeTrue();
    expect($field->getSearchKeywords($links, $owner))->toBeString();

    // The editor's select shows the saved site, so re-saving the entry stores its plain UID.
    $view = Craft::$app->getView();
    $mode = $view->getTemplateMode();
    $view->setTemplateMode(craft\web\View::TEMPLATE_MODE_CP);

    try {
        $html = $view->renderTemplate('hyper/links/site/input', ['link' => $links->first()]);
    } finally {
        $view->setTemplateMode($mode);
    }

    expect($html)->toMatch('/<option value="' . preg_quote($site->uid, '/') . '" selected/');
});

it('ignores non-string Embed metadata instead of failing to validate or render', function(mixed $url) {
    $field = F::hyperFieldWithLinkTypes([F::linkTypeConfig(Embed::class)]);
    $link = Hyper::$plugin->links->createLinkFromSerialized($field, [
        'linkTypeHandle' => 'embed',
        'linkValue' => ['url' => $url, 'title' => ['Title'], 'description' => ['Description']],
    ]);
    $expectedUrl = is_string($url) ? $url : null;
    // The same link without the malformed metadata.
    $control = Hyper::$plugin->links->createLinkFromSerialized($field, [
        'linkTypeHandle' => 'embed',
        'linkValue' => ['url' => $expectedUrl],
    ]);

    expect($link->validate())->toBeTrue();
    expect($link->getLinkUrl())->toBe($expectedUrl);
    expect($link->getText())->toBe($control->getText());
    expect($link->getTitle())->toBeNull();
    expect($link->isEmpty())->toBe($expectedUrl === null);
    expect((string)$link->getLink())->toBe((string)$control->getLink());
})->with([
    'string URL' => 'https://example.test/video',
    'list URL' => [['https://example.test/video']],
]);
