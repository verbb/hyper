<?php

use craft\db\Query;
use craft\elements\Entry;
use Tests\Support\Fixtures\HyperFixtureFactory as F;
use verbb\hyper\Hyper;
use verbb\hyper\migrations\MigrateCraftLinkContent;
use verbb\hyper\migrations\MigrateCraftLinkField;

it('preserves native link IDs relations and downloads through migration and resave', function() {
    $source = new craft\fields\Link([
        'name' => 'Native advanced link', 'handle' => F::handle('nativeAdvanced'), 'types' => ['url'],
        'showLabelField' => true, 'advancedFields' => ['id', 'rel', 'download'],
    ]);
    expect(Craft::$app->fields->saveField($source))->toBeTrue();
    $section = F::entrySectionWithField($source);
    $owners = [];
    foreach ([[true, null], [true, 'report.pdf'], [false, 'unused.pdf']] as [$download, $filename]) {
        $owner = F::plainEntry($section, 'Native download', [$source->handle => [
            'type' => 'url', 'value' => 'https://example.test/file', 'label' => 'Download',
            'id' => 'resource', 'rel' => 'nofollow', 'download' => $download, 'filename' => $filename,
        ]]);
        expect($owner->getFieldValue($source->handle)->getAttributes()['id'])->toBe('resource');
        $owners[$owner->id] = $download ? ($filename ?? true) : null;
    }
    $read = fn() => (new Query())->select(['elementId', 'content'])->from('{{%elements_sites}}')->where(['elementId' => array_keys($owners)])->orderBy('elementId')->all();
    $fieldResult = Hyper::$plugin->createMigrator(MigrateCraftLinkField::class)->run();
    expect($fieldResult->ok)->toBeTrue();
    $before = $read();
    expect(Hyper::$plugin->createMigrator(MigrateCraftLinkContent::class, ['dryRun' => true])->run()->ok)->toBeTrue();
    expect($read())->toBe($before);
    expect(Hyper::$plugin->createMigrator(MigrateCraftLinkContent::class)->run()->ok)->toBeTrue();
    $converted = $read();
    expect(Hyper::$plugin->createMigrator(MigrateCraftLinkContent::class)->run()->ok)->toBeTrue();
    expect($read())->toBe($converted);
    // Migration steps and subsequent editing normally run in separate requests.
    // Reload Craft's actual field/layout service so old native layouts are not cached.
    Craft::$app->set('fields', new \craft\services\Fields());
    Craft::$app->set('entries', new \craft\services\Entries());
    foreach ($owners as $id => $download) {
        $owner = Entry::find()->id($id)->one();
        for ($pass = 0; $pass < 2; $pass++) {
            $link = $owner->getFieldValue($source->handle)->first();
            $attributes = $link->getLinkAttributes();
            expect($attributes['id'] ?? null)->toBe('resource');
            expect($attributes['rel'] ?? null)->toBe('nofollow');
            expect($attributes['download'] ?? null)->toBe($download);
            $dom = new DOMDocument();
            @$dom->loadHTML((string)$link->getLink());
            expect($dom->getElementsByTagName('a')[0]->hasAttribute('download'))->toBe($download !== null);
            // Submit the values emitted by Craft's real editable-table controls.
            $input = new DOMDocument();
            @$input->loadHTML($link->getFieldLayout()->getField('customAttributes')->inputHtml($link));
            $posted = [];
            foreach ((new DOMXPath($input))->query('//textarea[@name] | //input[@name]') as $cell) {
                $value = $cell->tagName === 'textarea' ? $cell->textContent : $cell->getAttribute('value');
                $posted[] = urlencode($cell->getAttribute('name')) . '=' . urlencode($value);
            }
            parse_str(implode('&', $posted), $data);
            expect($data)->toHaveKey('customAttributes');
            $link->customAttributes = $data['customAttributes'];
            $owner->setFieldValue($source->handle, $owner->getFieldValue($source->handle));
            expect(Craft::$app->elements->saveElement($owner))->toBeTrue();
            $owner = Entry::find()->id($id)->one();
        }
    }
});

it('preserves native URL and SMS link choices in either field order', function(array $types) {
    $source = new craft\fields\Link(['name' => 'Contact', 'handle' => F::handle('contact'), 'types' => $types]);
    expect(Craft::$app->fields->saveField($source))->toBeTrue();
    $section = F::entrySectionWithField($source);
    $owners = [];
    foreach (['sms' => 'sms:+15550100000', 'url' => 'https://example.test/contact'] as $kind => $url) {
        $owners[$kind] = F::plainEntry($section, $kind, [$source->handle => ['type' => $kind, 'value' => $url]])->id;
    }
    expect(Hyper::$plugin->createMigrator(MigrateCraftLinkField::class)->run()->ok)->toBeTrue();
    expect(Hyper::$plugin->createMigrator(MigrateCraftLinkContent::class)->run()->ok)->toBeTrue();
    Craft::$app->set('fields', new \craft\services\Fields());
    Craft::$app->set('entries', new \craft\services\Entries());
    foreach ($owners as $kind => $id) {
        $link = Entry::find()->id($id)->one()->getFieldValue($source->handle)->first();
        expect($link->handle)->toBe($kind);
    }
})->with([[['sms', 'url']], [['url', 'sms']]]);

it('resolves still-native rows against previously saved field settings', function(array $choices, array $expected) {
    $config = [];
    foreach ($choices as $handle => $label) {
        $choice = new \verbb\hyper\links\Url(['handle' => $handle, 'label' => $label, 'isCustom' => $handle !== 'url']);
        $config[] = F::linkTypeConfig($choice);
    }
    $field = F::hyperFieldWithLinkTypes($config);
    $step = new MigrateCraftLinkContent();
    foreach (['sms' => 'sms:+15550100000', 'url' => 'https://example.test/contact'] as $kind => $url) {
        $rows = $step->convertModel($field, ['type' => $kind, 'value' => $url]);
        expect($rows[0]['linkTypeHandle'])->toBe($expected[$kind]);
    }
})->with([
    [['url' => 'SMS', 'oldRandom' => 'URL'], ['sms' => 'url', 'url' => 'oldRandom']],
    [['url' => 'URL', 'oldRandom' => 'SMS'], ['sms' => 'oldRandom', 'url' => 'url']],
    [['third' => 'Other', 'url' => 'SMS', 'sms' => 'Text message'], ['sms' => 'sms', 'url' => 'url']],
]);

it('moves native email query strings into the URL suffix so migrated links still save', function() {
    $source = new craft\fields\Link([
        'name' => 'Native email link', 'handle' => F::handle('nativeEmail'), 'types' => ['email'], 'advancedFields' => ['urlSuffix'],
    ]);
    expect(Craft::$app->fields->saveField($source))->toBeTrue();
    $section = F::entrySectionWithField($source);
    $cases = [
        // Craft's Email type accepts a query after the address.
        [['value' => 'mailto:query@example.test?subject=Hi'], 'query@example.test', '?subject=Hi'],
        // Craft's own URL Suffix still follows the moved query.
        [['value' => 'mailto:query@example.test?subject=Hi', 'urlSuffix' => '#top'], 'query@example.test', '?subject=Hi#top'],
        // `?` is valid in the local part, so only a `?` after the domain starts the query.
        [['value' => 'mailto:first?last@example.test?subject=Hi'], 'first?last@example.test', '?subject=Hi'],
        [['value' => 'mailto:plain@example.test'], 'plain@example.test', null],
    ];
    $owners = [];
    foreach ($cases as [$value, $linkValue, $urlSuffix]) {
        $owner = F::plainEntry($section, 'Native email', [$source->handle => ['type' => 'email'] + $value]);
        $owners[$owner->id] = [$owner->getFieldValue($source->handle)->getUrl(), $linkValue, $urlSuffix];
    }
    expect(Hyper::$plugin->createMigrator(MigrateCraftLinkField::class)->run()->ok)->toBeTrue();
    expect(Hyper::$plugin->createMigrator(MigrateCraftLinkContent::class)->run()->ok)->toBeTrue();
    // Migration steps and subsequent editing normally run in separate requests.
    Craft::$app->set('fields', new \craft\services\Fields());
    Craft::$app->set('entries', new \craft\services\Entries());
    foreach ($owners as $id => [$url, $linkValue, $urlSuffix]) {
        $owner = Entry::find()->id($id)->one();
        $link = $owner->getFieldValue($source->handle)->first();
        expect($link->linkValue)->toBe($linkValue);
        expect($link->urlSuffix)->toBe($urlSuffix);
        // The rendered href matches what Craft rendered before migration.
        expect($link->getUrl())->toBe($url);
        $owner->setFieldValue($source->handle, $owner->getFieldValue($source->handle));
        expect(Craft::$app->elements->saveElement($owner))->toBeTrue(json_encode($owner->getErrors()));
    }
});
