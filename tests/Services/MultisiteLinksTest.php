<?php

declare(strict_types=1);

use craft\db\Table;
use craft\elements\Entry;
use craft\base\Field;
use craft\helpers\Db;
use Tests\Support\Fixtures\HyperFixtureFactory;
use Tests\Support\Performance\QueryProfiler;
use verbb\hyper\Hyper;
use verbb\hyper\links\Entry as EntryLink;
use verbb\hyper\links\Url;

it('localizes category links during owner propagation and structure updates', function(bool $multiple) {
    [$primary, $secondary] = HyperFixtureFactory::ensureSites(2);
    $field = HyperFixtureFactory::hyperField([
        'multipleLinks' => $multiple,
        'syncLinksAcrossSites' => true,
        'translationMethod' => Field::TRANSLATION_METHOD_SITE,
        'linkTypes' => [\verbb\hyper\links\Category::class],
    ]);
    $section = HyperFixtureFactory::translatableEntrySection($field, 2);
    $group = new \craft\models\CategoryGroup([
        'name' => 'Hyper category localization', 'handle' => HyperFixtureFactory::handle('hyperTestCategoryGroup'),
    ]);
    $group->setSiteSettings(array_map(fn($site) => new \craft\models\CategoryGroup_SiteSettings([
        'siteId' => $site->id, 'hasUrls' => true, 'uriFormat' => 'test-categories/{slug}', 'template' => '_hyper-test/entry',
    ]), Craft::$app->sites->getAllSites()));
    expect(Craft::$app->categories->saveGroup($group))->toBeTrue();
    try {
        $category = new \craft\elements\Category([
            'groupId' => $group->id, 'siteId' => $primary->id, 'title' => 'Category',
            'slug' => HyperFixtureFactory::handle('test-category'),
        ]);
        expect(Craft::$app->elements->saveElement($category))->toBeTrue();
        $payload = ['handle' => 'category', 'linkValue' => [$category->id], 'linkSiteId' => $primary->id];
        $owner = HyperFixtureFactory::plainEntry($section, 'Owner', [$field->handle => [$payload]], $primary);
        $check = function(int $count) use ($owner, $field, $category, $secondary) {
            Hyper::$plugin->linkRelations->resetRequestState();
            $localized = Entry::find()->id($owner->id)->siteId($secondary->id)->one();
            $links = $localized->getFieldValue($field->handle)->getLinks();
            $target = \craft\elements\Category::find()->id($category->id)->siteId($secondary->id)->one();
            expect($target)->not->toBeNull();
            expect($links)->toHaveCount($count);
            foreach ($links as $link) {
                expect($link->linkSiteId)->toBe($secondary->id);
                expect($link->getElement()?->siteId)->toBe($secondary->id);
                expect($link->getUrl())->toBe($target->getUrl());
            }
            $sites = (new \craft\db\Query())->select('targetSiteId')->from('{{%hyper_links}}')
                ->where(['ownerId' => $owner->id, 'ownerSiteId' => $secondary->id, 'fieldId' => $field->id])->column();
            expect(array_map('intval', $sites))->toBe(array_fill(0, $count, $secondary->id));
        };
        $check(1);
        if ($multiple) {
            $owner = Entry::find()->id($owner->id)->siteId($primary->id)->one();
            $links = $owner->getFieldValue($field->handle);
            $owner->setFieldValue($field->handle, $links->withLinks([
                ...$links->getLinks(), Hyper::$plugin->links->createLinkFromSerialized($field, $payload),
            ]));
            expect(Craft::$app->elements->saveElement($owner))->toBeTrue();
            $check(2);
        }
    } finally {
        Craft::$app->categories->deleteGroup($group);
    }
})->with([false, true]);

it('preserves cleared translated text when a sibling adds another link', function(?string $cleared) {
    [$primary, $secondary] = HyperFixtureFactory::ensureSites(2);
    $field = HyperFixtureFactory::hyperField([
        'multipleLinks' => true, 'syncLinksAcrossSites' => true, 'translationMethod' => Field::TRANSLATION_METHOD_SITE, 'linkTypes' => [Url::class],
    ]);
    $section = HyperFixtureFactory::translatableEntrySection($field, 2);
    $owner = HyperFixtureFactory::plainEntry($section, 'Owner', [
        $field->handle => [HyperFixtureFactory::urlLinkPayload('https://example.test', 'Source label')],
    ], $primary);
    $localized = HyperFixtureFactory::localizedEntryForSite($owner, $secondary);
    $links = $localized->getFieldValue($field->handle);
    expect($links->getLinks()[0]->getCustomLinkText())->toBe('Source label');
    $uid = $links->getLinks()[0]->uid;
    $links->getLinks()[0]->linkText = $cleared;
    $localized->setFieldValue($field->handle, $links);
    expect(Craft::$app->elements->saveElement($localized))->toBeTrue();
    $reload = fn($site) => Entry::find()->id($owner->id)->siteId($site->id)->one();
    expect($reload($secondary)->getFieldValue($field->handle)->getLinks()[0]->getCustomLinkText())->toBeNull();
    $source = $reload($primary);
    $links = $source->getFieldValue($field->handle);
    $new = Hyper::$plugin->links->createLinkFromSerialized($field, HyperFixtureFactory::urlLinkPayload('https://example.test/new', 'New label'));
    $source->setFieldValue($field->handle, $links->withLinks([...$links->getLinks(), $new]));
    expect(Craft::$app->elements->saveElement($source))->toBeTrue();
    $translated = $reload($secondary)->getFieldValue($field->handle)->getLinks();
    expect($translated)->toHaveCount(2);
    expect($translated[0]->uid)->toBe($uid);
    expect($translated[0]->getCustomLinkText())->toBeNull();
    expect($translated[1]->getCustomLinkText())->toBe('New label');
})->with([null, '']);

it('keeps an empty translated custom-field bag when a sibling adds a link', function() {
    [$primary, $secondary] = HyperFixtureFactory::ensureSites(2);
    $caption = new \craft\fields\PlainText(['name' => 'Translated caption', 'handle' => HyperFixtureFactory::handle('hyperCaption')]);
    expect(Craft::$app->fields->saveField($caption))->toBeTrue();
    $url = new Url();
    $layout = Url::getDefaultFieldLayout();
    $tab = $layout->getTabs()[0];
    $tab->setElements([...$tab->getElements(), new \craft\fieldlayoutelements\CustomField($caption)]);
    $url->setFieldLayout($layout);
    $field = HyperFixtureFactory::hyperFieldWithLinkTypes([HyperFixtureFactory::linkTypeConfig($url)], [
        'multipleLinks' => true, 'syncLinksAcrossSites' => true, 'translationMethod' => Field::TRANSLATION_METHOD_SITE,
    ]);
    $section = HyperFixtureFactory::translatableEntrySection($field, 2);
    $payload = HyperFixtureFactory::urlLinkPayload('https://example.test', 'Source label') + ['fields' => [$caption->handle => 'Source caption']];
    $owner = HyperFixtureFactory::plainEntry($section, 'Owner', [$field->handle => [$payload]], $primary);
    $reload = fn($site) => Entry::find()->id($owner->id)->siteId($site->id)->one();
    $localized = $reload($secondary);
    $translated = $field->serializeValue($localized->getFieldValue($field->handle));
    $translated[0]['fields'] = [];
    $localized->setFieldValue($field->handle, $translated);
    expect(Craft::$app->elements->saveElement($localized))->toBeTrue();
    expect($reload($secondary)->getFieldValue($field->handle)->first()->getFieldValue($caption->handle))->toBeNull();

    $source = $reload($primary);
    $links = $source->getFieldValue($field->handle);
    expect($links->first()->getFieldValue($caption->handle))->toBe('Source caption');
    $new = Hyper::$plugin->links->createLinkFromSerialized($field, $payload);
    $source->setFieldValue($field->handle, $links->withLinks([...$links->getLinks(), $new]));
    expect(Craft::$app->elements->saveElement($source))->toBeTrue();
    $translated = $reload($secondary)->getFieldValue($field->handle)->getLinks();
    expect($translated)->toHaveCount(2);
    expect($translated[0]->getFieldValue($caption->handle))->toBeNull();
    expect($translated[1]->getFieldValue($caption->handle))->toBe('Source caption');
});

it('propagates multi-link structure to sibling sites while preserving translated link text', function() {
    $sites = HyperFixtureFactory::ensureSites(2);
    $field = HyperFixtureFactory::hyperField([
        'multipleLinks' => true,
        'syncLinksAcrossSites' => true,
        'linkTypes' => [Url::class, EntryLink::class],
        'translationMethod' => Field::TRANSLATION_METHOD_SITE,
    ]);
    $section = HyperFixtureFactory::translatableEntrySection($field, 2);
    $targets = HyperFixtureFactory::localizedEntryPair($section, $sites[0], $sites[1], 'Nav target');

    $ownerSiteA = HyperFixtureFactory::plainEntry(
        $section,
        'Nav owner A',
        [
            $field->handle => [
                HyperFixtureFactory::urlLinkPayload('https://example.test/home', 'Home'),
                HyperFixtureFactory::entryLinkPayload($targets['primary'], 'About'),
            ],
        ],
        $sites[0],
    );

    $ownerSiteB = HyperFixtureFactory::localizedEntryForSite($ownerSiteA, $sites[1]);

    /** @var \verbb\hyper\models\LinkCollection $linksB */
    $linksB = $ownerSiteB->getFieldValue($field->handle);
    expect($linksB->getLinks())->toHaveCount(2);
    expect($linksB->getLinks()[0]->getCustomLinkText())->toBe('Home');
    expect($linksB->getLinks()[1]->getCustomLinkText())->toBe('About');

    $linksB->getLinks()[0]->linkText = 'Accueil';
    $ownerSiteB->setFieldValue($field->handle, $linksB);
    Craft::$app->getElements()->saveElement($ownerSiteB);

    $ownerSiteA = Entry::find()->id($ownerSiteA->id)->siteId($sites[0]->id)->status(null)->one();
    $linksA = $ownerSiteA->getFieldValue($field->handle);
    $ownerSiteA->setFieldValue($field->handle, $linksA->withLinks([
        ...$linksA->getLinks(),
        Hyper::$plugin->getLinks()->createLinkFromSerialized($field, HyperFixtureFactory::urlLinkPayload('https://example.test/contact', 'Contact')),
    ]));
    Craft::$app->getElements()->saveElement($ownerSiteA);

    $ownerSiteB = Entry::find()->id($ownerSiteB->id)->siteId($sites[1]->id)->status(null)->one();
    $linksB = $ownerSiteB->getFieldValue($field->handle);

    expect($linksB->getLinks())->toHaveCount(3);
    expect($linksB->getLinks()[0]->getCustomLinkText())->toBe('Accueil');
    expect($linksB->getLinks()[1]->getElement()?->id)->toBe($targets['secondary']->id);
    expect($linksB->getLinks()[2]->getCustomLinkText())->toBe('Contact');
});

it('keeps each site’s multi-link list independent unless syncing is enabled', function() {
    [$primary, $secondary] = HyperFixtureFactory::ensureSites(2);
    $field = HyperFixtureFactory::hyperField([
        'multipleLinks' => true,
        'linkTypes' => [Url::class],
        'translationMethod' => Field::TRANSLATION_METHOD_SITE,
    ]);
    expect($field->syncLinksAcrossSites)->toBeFalse();
    $section = HyperFixtureFactory::translatableEntrySection($field, 2);
    $owner = HyperFixtureFactory::plainEntry($section, 'Independent nav', [
        $field->handle => [
            HyperFixtureFactory::urlLinkPayload('https://example.test/home', 'Home'),
            HyperFixtureFactory::urlLinkPayload('https://example.test/about', 'About'),
        ],
    ], $primary);
    $reload = fn($site) => Entry::find()->id($owner->id)->siteId($site->id)->status(null)->one();
    $urls = fn($site) => array_map(fn($link) => $link->getUrl(), $reload($site)->getFieldValue($field->handle)->getLinks());

    // A new site still receives the initial value through Craft's propagation.
    expect($urls($secondary))->toBe(['https://example.test/home', 'https://example.test/about']);

    $localized = $reload($secondary);
    $links = $localized->getFieldValue($field->handle);
    $links->getLinks()[0]->linkValue = 'https://example.test/fr/accueil';
    $localized->setFieldValue($field->handle, $links->withLinks([
        ...$links->getLinks(),
        Hyper::$plugin->links->createLinkFromSerialized($field, HyperFixtureFactory::urlLinkPayload('https://example.test/fr/only', 'Seulement')),
    ]));
    expect(Craft::$app->elements->saveElement($localized))->toBeTrue();

    $source = $reload($primary);
    $links = $source->getFieldValue($field->handle);
    $source->setFieldValue($field->handle, $links->withLinks([
        ...$links->getLinks(),
        Hyper::$plugin->links->createLinkFromSerialized($field, HyperFixtureFactory::urlLinkPayload('https://example.test/contact', 'Contact')),
    ]));
    expect(Craft::$app->elements->saveElement($source))->toBeTrue();

    expect($urls($primary))->toBe(['https://example.test/home', 'https://example.test/about', 'https://example.test/contact']);
    expect($urls($secondary))->toBe(['https://example.test/fr/accueil', 'https://example.test/about', 'https://example.test/fr/only']);
});

it('localizes entry links to sibling sites on initial entry creation', function() {
    $sites = HyperFixtureFactory::ensureSites(2);
    $field = HyperFixtureFactory::hyperField([
        'translationMethod' => Field::TRANSLATION_METHOD_SITE,
    ]);
    $section = HyperFixtureFactory::translatableEntrySection($field, 2);
    $targets = HyperFixtureFactory::localizedEntryPair($section, $sites[0], $sites[1], 'Linked page');

    $ownerSiteA = HyperFixtureFactory::plainEntry(
        $section,
        'Owner on site A',
        [
            $field->handle => [
                HyperFixtureFactory::entryLinkPayload($targets['primary'], 'Read more'),
            ],
        ],
        $sites[0],
    );

    $ownerSiteB = HyperFixtureFactory::localizedEntryForSite($ownerSiteA, $sites[1]);

    Hyper::$plugin->getLinkRelations()->resetRequestState();

    $linkB = $ownerSiteB->getFieldValue($field->handle)->getLinks()[0];
    expect($linkB->linkValue)->toContain($targets['primary']->id);
    expect($linkB->getElement()?->id)->toBe($targets['secondary']->id);
    expect($linkB->getElement()?->siteId)->toBe($sites[1]->id);
    expect($linkB->getCustomLinkText())->toBe('Read more');
});

it('resolves entry links to the localized target for the current site', function() {
    $sites = HyperFixtureFactory::ensureSites(2);
    $field = HyperFixtureFactory::hyperField([
        'multipleLinks' => true,
        'translationMethod' => Field::TRANSLATION_METHOD_SITE,
    ]);
    $section = HyperFixtureFactory::translatableEntrySection($field, 2);
    $targets = HyperFixtureFactory::localizedEntryPair($section, $sites[0], $sites[1], 'Linked page');

    $owner = HyperFixtureFactory::plainEntry(
        $section,
        'Owner on site B',
        [
            $field->handle => [
                HyperFixtureFactory::entryLinkPayload($targets['primary'], 'Read more'),
            ],
        ],
        $sites[1],
    );

    Hyper::$plugin->getLinkRelations()->resetRequestState();

    $link = $owner->getFieldValue($field->handle)->getLinks()[0];
    expect($link->linkValue)->toContain($targets['primary']->id);
    expect($link->getElement()?->id)->toBe($targets['secondary']->id);
    expect($link->getElement()?->siteId)->toBe($sites[1]->id);
});

it('does not sync multi-link structure when the field was not edited', function() {
    $sites = HyperFixtureFactory::ensureSites(2);
    $field = HyperFixtureFactory::hyperField([
        'multipleLinks' => true,
        'syncLinksAcrossSites' => true,
        'linkTypes' => [Url::class],
        'translationMethod' => Field::TRANSLATION_METHOD_SITE,
    ]);
    $section = HyperFixtureFactory::translatableEntrySection($field, 2);

    $ownerSiteA = HyperFixtureFactory::plainEntry(
        $section,
        'Nav owner A',
        [
            $field->handle => [
                HyperFixtureFactory::urlLinkPayload('https://example.test/home', 'Home'),
                HyperFixtureFactory::urlLinkPayload('https://example.test/about', 'About'),
            ],
        ],
        $sites[0],
    );

    $ownerSiteB = HyperFixtureFactory::localizedEntryForSite($ownerSiteA, $sites[1]);

    $linksB = $ownerSiteB->getFieldValue($field->handle);
    $linksB->getLinks()[0]->linkText = 'Accueil';
    $ownerSiteB->setFieldValue($field->handle, $linksB);
    Craft::$app->getElements()->saveElement($ownerSiteB);

    $ownerSiteA = Entry::find()->id($ownerSiteA->id)->siteId($sites[0]->id)->status(null)->one();
    $ownerSiteA->title = 'Nav owner A updated';
    Craft::$app->getElements()->saveElement($ownerSiteA);

    $ownerSiteB = Entry::find()->id($ownerSiteB->id)->siteId($sites[1]->id)->status(null)->one();
    $linksB = $ownerSiteB->getFieldValue($field->handle);

    expect($linksB->getLinks())->toHaveCount(2);
    expect($linksB->getLinks()[0]->getCustomLinkText())->toBe('Accueil');
    expect($linksB->getLinks()[1]->getCustomLinkText())->toBe('About');
});

it('treats links with attributes but no target as non-empty for propagation checks', function() {
    $sites = HyperFixtureFactory::ensureSites(2);
    $field = HyperFixtureFactory::hyperField([
        'multipleLinks' => true,
        'translationMethod' => Field::TRANSLATION_METHOD_SITE,
    ]);
    $section = HyperFixtureFactory::translatableEntrySection($field, 2);

    $ownerSiteA = HyperFixtureFactory::plainEntry(
        $section,
        'Owner A',
        [
            $field->handle => [
                HyperFixtureFactory::urlLinkPayload('', 'Label only'),
            ],
        ],
        $sites[0],
    );

    $ownerSiteB = HyperFixtureFactory::localizedEntryForSite($ownerSiteA, $sites[1]);

    $linksB = $ownerSiteB->getFieldValue($field->handle);
    expect($field->isValueEmpty($linksB, $ownerSiteB))->toBeFalse();
    expect($linksB->isEmpty())->toBeTrue();
    expect($linksB->getLinks()[0]->getCustomLinkText())->toBe('Label only');
});

it('localizes element links when propagateValue is called for shared fields', function() {
    $sites = HyperFixtureFactory::ensureSites(2);
    $field = HyperFixtureFactory::hyperField([
        'translationMethod' => Field::TRANSLATION_METHOD_NONE,
    ]);
    $section = HyperFixtureFactory::translatableEntrySection($field, 2);
    $targets = HyperFixtureFactory::localizedEntryPair($section, $sites[0], $sites[1], 'Shared target');

    $ownerSiteA = HyperFixtureFactory::plainEntry(
        $section,
        'Shared owner A',
        [
            $field->handle => [
                HyperFixtureFactory::entryLinkPayload($targets['primary'], 'Shared link'),
            ],
        ],
        $sites[0],
    );

    $ownerSiteB = HyperFixtureFactory::localizedEntryForSite($ownerSiteA, $sites[1]);

    $field->propagateValue($ownerSiteA, $ownerSiteB);

    Hyper::$plugin->getLinkRelations()->resetRequestState();

    $linkB = $ownerSiteB->getFieldValue($field->handle)->getLinks()[0];
    expect($linkB->getElement()?->id)->toBe($targets['secondary']->id);
    expect($linkB->getElement()?->siteId)->toBe($sites[1]->id);
});

it('localizes a shared field’s element links when an entry is first saved with the site recorded', function(bool $multiple) {
    [$primary, $secondary] = HyperFixtureFactory::ensureSites(2);
    $field = HyperFixtureFactory::hyperField(['multipleLinks' => $multiple, 'translationMethod' => Field::TRANSLATION_METHOD_NONE]);
    $section = HyperFixtureFactory::translatableEntrySection($field, 2);
    $targets = HyperFixtureFactory::localizedEntryPair($section, $primary, $secondary, 'Shared target');

    // Created in one save, as in the docs' programmatic example, so Craft copies the value to the new site
    // without calling propagateValue().
    $owner = HyperFixtureFactory::plainEntry($section, 'Owner', [
        $field->handle => [HyperFixtureFactory::entryLinkPayload($targets['primary']) + ['linkSiteId' => $primary->id]],
    ], $primary);

    Hyper::$plugin->getLinkRelations()->resetRequestState();
    $reload = fn($site) => Entry::find()->id($owner->id)->siteId($site->id)->status(null)->one();
    $link = $reload($secondary)->getFieldValue($field->handle)->getLinks()[0];
    expect($link->linkSiteId)->toBe($secondary->id);
    expect($link->getElement()?->siteId)->toBe($secondary->id);
    expect($link->getUrl())->toBe($targets['secondary']->getUrl());
    expect($reload($primary)->getFieldValue($field->handle)->getLinks()[0]->linkSiteId)->toBe($primary->id);
    $indexed = (new \craft\db\Query())->select('targetSiteId')->from('{{%hyper_links}}')
        ->where(['ownerId' => $owner->id, 'ownerSiteId' => $secondary->id, 'fieldId' => $field->id])->column();
    expect(array_map('intval', $indexed))->toBe([$secondary->id]);
})->with(['single link' => false, 'multiple links' => true]);

it('localizes a shared field’s element links when a section is enabled for another site', function() {
    [$primary, $secondary] = HyperFixtureFactory::ensureSites(2);
    $field = HyperFixtureFactory::hyperField(['translationMethod' => Field::TRANSLATION_METHOD_NONE]);
    $targets = HyperFixtureFactory::localizedEntryPair(HyperFixtureFactory::entrySection(null, null, true), $primary, $secondary, 'Shared target');
    $section = HyperFixtureFactory::entrySection($field);
    $owner = HyperFixtureFactory::plainEntry($section, 'Owner', [
        $field->handle => [HyperFixtureFactory::entryLinkPayload($targets['primary']) + ['linkSiteId' => $primary->id]],
    ], $primary);

    $siteSettings = $section->getSiteSettings();
    $siteSettings[$secondary->id] = new \craft\models\Section_SiteSettings([
        'siteId' => $secondary->id, 'enabledByDefault' => true, 'hasUrls' => true, 'uriFormat' => $section->handle . '/{slug}', 'template' => '_hyper-test/entry',
    ]);
    $section->setSiteSettings($siteSettings);
    expect(Craft::$app->getEntries()->saveSection($section))->toBeTrue();

    // Copy the entry to the new site, as `resave/entries --propagate-to` does. The queued resave is left
    // unrun, because a later resave of the shared field would localize it through propagateValue().
    Craft::$app->getElements()->propagateElements(Entry::find()->id($owner->id)->siteId($primary->id)->status(null), $secondary->id);

    Hyper::$plugin->getLinkRelations()->resetRequestState();
    $link = Entry::find()->id($owner->id)->siteId($secondary->id)->status(null)->one()?->getFieldValue($field->handle)->getLinks()[0];
    expect($link?->linkSiteId)->toBe($secondary->id);
    expect($link?->getElement()?->siteId)->toBe($secondary->id);
});

it('stores the sync setting and treats fields saved without it as not syncing', function() {
    $field = HyperFixtureFactory::hyperField(['multipleLinks' => true, 'syncLinksAcrossSites' => true, 'translationMethod' => Field::TRANSLATION_METHOD_SITE]);
    expect($field->syncLinksAcrossSites)->toBeTrue();
    expect($field->getSettings()['syncLinksAcrossSites'])->toBeTrue();

    $settings = $field->getSettings();
    unset($settings['syncLinksAcrossSites']);
    expect((new \verbb\hyper\fields\HyperField($settings))->syncLinksAcrossSites)->toBeFalse();
});

it('does not sync when the field is single-link or uses another translation method', function(bool $multiple, string $method) {
    [$primary, $secondary] = HyperFixtureFactory::ensureSites(2);
    $field = HyperFixtureFactory::hyperField([
        'multipleLinks' => $multiple, 'syncLinksAcrossSites' => true, 'translationMethod' => Field::TRANSLATION_METHOD_SITE, 'linkTypes' => [Url::class],
    ]);

    // A per-site custom key gives each site its own value without the sync.
    if ($method === Field::TRANSLATION_METHOD_CUSTOM) {
        $field->translationMethod = $method;
        $field->translationKeyFormat = '{site.handle}';
        expect(Craft::$app->fields->saveField($field))->toBeTrue();
    }
    $section = HyperFixtureFactory::translatableEntrySection($field, 2);
    $owner = HyperFixtureFactory::plainEntry($section, 'Owner', [
        $field->handle => [HyperFixtureFactory::urlLinkPayload('https://example.test/one', 'One')],
    ], $primary);
    $reload = fn($site) => Entry::find()->id($owner->id)->siteId($site->id)->status(null)->one();
    $localized = $reload($secondary);
    $localized->setFieldValue($field->handle, [HyperFixtureFactory::urlLinkPayload('https://example.test/fr', 'Un')]);
    expect(Craft::$app->elements->saveElement($localized))->toBeTrue();

    $source = $reload($primary);
    $source->setFieldValue($field->handle, [HyperFixtureFactory::urlLinkPayload('https://example.test/two', 'Two')]);
    expect(Craft::$app->elements->saveElement($source))->toBeTrue();

    expect(array_map(fn($link) => $link->getUrl(), $reload($secondary)->getFieldValue($field->handle)->getLinks()))->toBe(['https://example.test/fr']);
})->with([
    'single link' => [false, Field::TRANSLATION_METHOD_SITE],
    'custom per-site key' => [true, Field::TRANSLATION_METHOD_CUSTOM],
]);

it('syncs links on nested Matrix entries only when the setting is on', function(bool $sync) {
    [$primary, $secondary] = HyperFixtureFactory::ensureSites(2);
    $field = HyperFixtureFactory::hyperField([
        'multipleLinks' => true, 'syncLinksAcrossSites' => $sync, 'translationMethod' => Field::TRANSLATION_METHOD_SITE, 'linkTypes' => [Url::class],
    ]);
    $fixture = HyperFixtureFactory::matrixFieldWithHyper($field);
    $section = HyperFixtureFactory::translatableEntrySection($field, 2);
    HyperFixtureFactory::attachFieldToEntryType($section->getEntryTypes()[0], $fixture['matrix']);
    $owner = HyperFixtureFactory::plainEntry($section, 'Matrix owner', [], $primary);
    $nested = new Entry([
        'fieldId' => $fixture['matrix']->id, 'ownerId' => $owner->id, 'typeId' => $fixture['blockEntryType']->id, 'siteId' => $primary->id, 'title' => 'Nested',
    ]);
    $nested->setFieldValue($field->handle, [HyperFixtureFactory::urlLinkPayload('https://example.test/one', 'One')]);
    expect(Craft::$app->elements->saveElement($nested))->toBeTrue();
    $reload = fn($site) => Entry::find()->id($nested->id)->siteId($site->id)->status(null)->one();

    $localized = $reload($secondary);
    $links = $localized->getFieldValue($field->handle);
    $links->getLinks()[0]->linkText = 'Un';
    $localized->setFieldValue($field->handle, $links);
    expect(Craft::$app->elements->saveElement($localized))->toBeTrue();

    $source = $reload($primary);
    $links = $source->getFieldValue($field->handle);
    $source->setFieldValue($field->handle, $links->withLinks([
        ...$links->getLinks(),
        Hyper::$plugin->links->createLinkFromSerialized($field, HyperFixtureFactory::urlLinkPayload('https://example.test/two', 'Two')),
    ]));
    expect(Craft::$app->elements->saveElement($source))->toBeTrue();

    $texts = array_map(fn($link) => $link->getCustomLinkText(), $reload($secondary)->getFieldValue($field->handle)->getLinks());
    expect($texts)->toBe($sync ? ['Un', 'Two'] : ['Un']);
})->with([true, false]);

it('localizes shared links to targets that are scheduled, expired or switched off everywhere', function(string $state, bool $localized) {
    [$primary, $secondary] = HyperFixtureFactory::ensureSites(2);
    $field = HyperFixtureFactory::hyperField(['translationMethod' => Field::TRANSLATION_METHOD_NONE]);
    $section = HyperFixtureFactory::translatableEntrySection($field, 2);
    $target = HyperFixtureFactory::localizedEntryPair($section, $primary, $secondary, 'Unpublished target')['primary'];
    $reload = fn(int $id, $site) => Entry::find()->id($id)->siteId($site->id)->status(null)->one();

    // Publication dates and the overall Enabled setting are shared by every site.
    $target = $reload($target->id, $primary);
    match ($state) {
        'pending' => $target->postDate = new DateTime('+30 days'),
        'expired' => [$target->postDate = new DateTime('-2 days'), $target->expiryDate = new DateTime('-1 day')],
        'disabled' => $target->enabled = false,
        'disabled for the destination site' => $target->setEnabledForSite([$primary->id => true, $secondary->id => false]),
    };
    expect(Craft::$app->elements->saveElement($target))->toBeTrue();

    // Linked from an existing owner, as in the control panel, which records the selected site.
    $owner = HyperFixtureFactory::plainEntry($section, 'Owner', [], $primary);
    $owner->setFieldValue($field->handle, [HyperFixtureFactory::entryLinkPayload($target) + ['linkSiteId' => $primary->id]]);
    expect(Craft::$app->elements->saveElement($owner))->toBeTrue();

    $expectedSiteId = $localized ? $secondary->id : $primary->id;
    $link = $reload($owner->id, $secondary)->getFieldValue($field->handle)->getLinks()[0];
    expect($link->linkSiteId)->toBe($expectedSiteId);
    $indexed = (new \craft\db\Query())->select('targetSiteId')->from('{{%hyper_links}}')
        ->where(['ownerId' => $owner->id, 'ownerSiteId' => $secondary->id, 'fieldId' => $field->id])->column();
    expect(array_map('intval', $indexed))->toBe([$expectedSiteId]);

    // Once the target is published, the destination site links to its own copy.
    $target = $reload($target->id, $primary);
    $target->postDate = new DateTime('-1 hour');
    $target->expiryDate = null;
    $target->enabled = true;
    expect(Craft::$app->elements->saveElement($target))->toBeTrue();
    Hyper::$plugin->getLinkRelations()->resetRequestState();
    $link = $reload($owner->id, $secondary)->getFieldValue($field->handle)->getLinks()[0];
    expect($link->getElement()?->siteId)->toBe($expectedSiteId);
})->with([
    'pending' => ['pending', true],
    'expired' => ['expired', true],
    'disabled' => ['disabled', true],
    // A copy switched off for one site keeps the documented fallback to the source reference.
    'disabled for the destination site' => ['disabled for the destination site', false],
]);

it('localizes element links for another site with the same element queries for any number of links', function(string $scenario) {
    [$primary, $secondary] = HyperFixtureFactory::ensureSites(2);
    $field = HyperFixtureFactory::hyperField([
        'multipleLinks' => true,
        'syncLinksAcrossSites' => $scenario === 'synced per-site resave',
        'translationMethod' => $scenario === 'shared resave' ? Field::TRANSLATION_METHOD_NONE : Field::TRANSLATION_METHOD_SITE,
    ]);
    $section = HyperFixtureFactory::translatableEntrySection($field, 2);
    $targets = array_map(fn(int $i) => HyperFixtureFactory::localizedEntryPair($section, $primary, $secondary, "Target $i")['primary'], range(1, 10));
    $payloads = fn(int $count) => array_map(fn($target) => HyperFixtureFactory::entryLinkPayload($target) + ['linkSiteId' => $primary->id], array_slice($targets, 0, $count));
    $elementQueries = fn(array $profile) => array_sum(array_filter($profile['patterns'], fn(string $query) => str_starts_with($query, 'SELECT `elements`.`id`'), ARRAY_FILTER_USE_KEY));

    $save = function(int $count) use ($scenario, $section, $field, $primary, $secondary, $payloads, $elementQueries): array {
        if ($scenario === 'per-site create') {
            $owner = null;
            $profile = QueryProfiler::profile(function() use ($section, $field, $primary, $payloads, $count, &$owner): bool {
                $owner = HyperFixtureFactory::plainEntry($section, "Owner $count", [$field->handle => $payloads($count)], $primary);

                return true;
            });
        } else {
            // Resaves change an existing link list, so the other site already has its own copy.
            $owner = HyperFixtureFactory::plainEntry($section, "Owner $count", [$field->handle => $payloads(1)], $primary);
            // Craft skips the revision when a resave lands in the same second as the last one, which would add a
            // revision's queries to some saves and not others. Backdating the first revision makes every resave record one.
            $revisionIds = Entry::find()->revisionOf($owner->id)->siteId($primary->id)->status(null)->ids();
            expect($revisionIds)->toHaveCount(1);
            Db::update(Table::ELEMENTS, ['dateCreated' => Db::prepareDateForDb(new DateTime('-1 day'))], ['id' => $revisionIds]);
            $owner = Entry::find()->id($owner->id)->siteId($primary->id)->status(null)->one();
            $owner->setFieldValue($field->handle, $payloads($count));
            $profile = QueryProfiler::profile(fn() => Craft::$app->elements->saveElement($owner));
            expect((int)Entry::find()->revisionOf($owner->id)->siteId($primary->id)->status(null)->count())->toBe(2);
        }

        $links = Entry::find()->id($owner->id)->siteId($secondary->id)->status(null)->one()->getFieldValue($field->handle)->getLinks();
        expect($links)->toHaveCount($count);
        expect(array_map(fn($link) => $link->linkSiteId, $links))->toBe(array_fill(0, $count, $secondary->id));

        return ['queries' => $profile['queries'], 'elementQueries' => $elementQueries($profile)];
    };

    // The first save also warms Craft's caches, so it is left out of the comparison.
    $save(1);
    $few = $save(2);
    $many = $save(10);

    // Each other site resolves its translated destinations in one query, however many links there are.
    expect($many['elementQueries'])->toBe($few['elementQueries']);
})->with(['shared resave', 'per-site create', 'synced per-site resave']);
