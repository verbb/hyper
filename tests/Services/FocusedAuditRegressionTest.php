<?php

use craft\base\Element;
use craft\db\Query;
use craft\elements\db\ElementQueryInterface;
use craft\elements\Entry;
use craft\fields\PlainText;
use Tests\Support\Fixtures\HyperFixtureFactory as F;
use verbb\hyper\Hyper;
use verbb\hyper\fields\HyperField;
use verbb\hyper\links\Entry as EntryLink;
use verbb\hyper\links\Url;
use verbb\hyper\migrations\MigrateCraftLinkContent;
use verbb\hyper\migrations\MigrateLinkitContent;
use verbb\hyper\migrations\MigrateLinkitField;
use verbb\hyper\migrations\MigrateTypedLinkContent;
use verbb\hyper\models\LinkCollection;

it('keeps cached entry publication status consistent with uncached resolution', function(string $status, bool $visible) {
    $field = F::hyperField(['linkTypes' => [EntryLink::class]]);
    $section = F::entrySection($field);
    $target = F::plainEntry($section, 'Publication target');
    $target->postDate = new DateTime($status === 'pending' ? '+1 day' : '-2 days');
    $target->expiryDate = $status === 'expired' ? new DateTime('-1 day') : null;
    $target->enabled = $status !== 'disabled';
    $target->setEnabledForSite($status !== 'site-disabled');
    expect(Craft::$app->elements->saveElement($target))->toBeTrue();
    $owner = F::plainEntry($section, 'Owner', [$field->handle => [F::entryLinkPayload($target)]]);

    Hyper::$plugin->linkRelations->resetRequestState();
    $cold = Hyper::$plugin->links->createLinkFromSerialized($field, F::entryLinkPayload($target));
    expect($cold->getElement()?->id)->toBe($visible ? $target->id : null);

    Hyper::$plugin->linkRelations->resetRequestState();
    $queried = Entry::find()->id($owner->id)->siteId($owner->siteId)->one();
    $link = $queried->getFieldValue($field->handle)->getLinks()[0];
    expect($link->getElement()?->id)->toBe($visible ? $target->id : null);
    expect($link->getUrl() !== null)->toBe($visible);
    expect($link->isEmpty())->toBe(!$visible);
    expect($link->getElement(null)?->id)->toBe($target->id);
    // An unrestricted lookup must not make the next default lookup unrestricted.
    expect($link->getElement()?->id)->toBe($visible ? $target->id : null);
})->with([
    ['pending', false], ['expired', false], ['disabled', false], ['site-disabled', false], ['live', true],
]);

it('keeps destinations a custom link type allows through modifyElementQuery() when the request primed them', function(string $status) {
    $section = F::entrySection();
    $target = F::plainEntry($section, 'Widened target');
    $target->postDate = new DateTime($status === 'pending' ? '+1 day' : '-2 days');
    $target->expiryDate = $status === 'expired' ? new DateTime('-1 day') : null;
    $target->enabled = $status !== 'disabled';
    expect(Craft::$app->elements->saveElement($target))->toBeTrue();

    // A custom Entry link type that also resolves disabled and scheduled entries.
    $widened = new class extends EntryLink {
        public function modifyElementQuery(ElementQueryInterface $query, mixed $status = Element::STATUS_ENABLED): void
        {
            $query->status(null);
        }
    };

    foreach ([false, true] as $primed) {
        $relations = Hyper::$plugin->linkRelations;
        $relations->resetRequestState();
        $link = clone $widened;
        $link->linkValue = [$target->id];
        $link->ownerSiteId = $target->siteId;

        if ($primed) {
            // As a front-end request's batch, or `with(['field.linkedElements'])`, loads it.
            $relations->primeElementsForRelationRows([['targetId' => $target->id, 'targetSiteId' => $target->siteId, 'targetType' => Entry::class]]);
            expect($relations->getPrimedElement($target->id, $target->siteId)?->id)->toBe($target->id);
        }

        // Read twice, as a template checking `.url` and then `.first()` does.
        $link->getElement();
        expect($link->getElement()?->id)->toBe($target->id, $primed ? 'primed' : 'per link');
    }
})->with(['disabled', 'pending', 'expired']);

it('keeps links to the entry being previewed when its status would hide it', function(string $status) {
    $section = F::entrySection();
    $target = F::plainEntry($section, 'Previewed target');
    $target->postDate = new DateTime($status === 'pending' ? '+1 day' : '-2 days');
    $target->expiryDate = $status === 'expired' ? new DateTime('-1 day') : null;
    $target->enabled = $status !== 'disabled';
    expect(Craft::$app->elements->saveElement($target))->toBeTrue();

    $elements = Craft::$app->getElements();

    try {
        // Craft's preview registers the previewed entry as a placeholder, which passes any status filter.
        $elements->setPlaceholderElement($target);

        foreach ([false, true] as $primed) {
            $relations = Hyper::$plugin->linkRelations;
            $relations->resetRequestState();
            $link = new EntryLink();
            $link->linkValue = [$target->id];
            $link->ownerSiteId = $target->siteId;

            if ($primed) {
                $relations->primeElementsForRelationRows([['targetId' => $target->id, 'targetSiteId' => $target->siteId, 'targetType' => Entry::class]]);
            }

            expect($link->getElement()?->id)->toBe($target->id, $primed ? 'primed' : 'per link');
        }
    } finally {
        // Craft has no public way to clear placeholders, so reset them for later tests.
        (new ReflectionProperty($elements, '_placeholderElements'))->setValue($elements, null);
    }
})->with(['disabled', 'pending', 'expired']);

it('uses the owner site for cached links regardless of earlier mixed-site queries', function() {
    [$primary, $secondary] = F::ensureSites(2);
    $previousSite = Craft::$app->sites->getCurrentSite();
    Craft::$app->sites->setCurrentSite($primary);
    try {
        $field = F::hyperField(['linkTypes' => [EntryLink::class]]);
        $section = F::entrySection($field);
        $target = F::plainEntry($section, 'Primary-only target');
        $ownerSection = F::translatableEntrySection($field, 2);
        $primaryOwner = F::plainEntry($section, 'Primary owner', [$field->handle => [F::entryLinkPayload($target)]], $primary);
        $secondaryOwner = F::plainEntry($ownerSection, 'Secondary owner', [$field->handle => [F::entryLinkPayload($target)]], $secondary);

        Hyper::$plugin->linkRelations->resetRequestState();
        $coldOwner = Entry::find()->id($secondaryOwner->id)->siteId($secondary->id)->one();
        expect($coldOwner->getFieldValue($field->handle)->getLinks()[0]->getElement())->toBeNull();
        Hyper::$plugin->linkRelations->resetRequestState();
        Entry::find()->id($primaryOwner->id)->siteId($primary->id)->one();
        $warmOwner = Entry::find()->id($secondaryOwner->id)->siteId($secondary->id)->one();
        $link = $warmOwner->getFieldValue($field->handle)->getLinks()[0];
        expect($link->linkSiteId)->toBeNull();
        expect($link->getElement())->toBeNull();
        $link->linkSiteId = $primary->id;
        expect($link->getElement()?->siteId)->toBe($primary->id);
        $link->linkSiteId = null;
        expect($link->getElement())->toBeNull();
    } finally {
        Craft::$app->sites->setCurrentSite($previousSite);
    }
});

it('preserves migrated destination sites through rendering and relation indexing', function(string $kind, bool $explicit) {
    [$ownerSite, $targetSite] = F::ensureSites(2);
    $field = F::hyperField(['linkTypes' => [EntryLink::class]]);
    $section = F::translatableEntrySection($field, 2);
    $targets = F::localizedEntryPair($section, $ownerSite, $targetSite, 'Destination');
    $owner = F::plainEntry($section, 'Owner', [], $ownerSite);
    $migration = $kind === 'native' ? new MigrateCraftLinkContent() : new MigrateTypedLinkContent();
    (new ReflectionProperty($migration, 'contentSiteId'))->setValue($migration, $ownerSite->id);
    $input = $kind === 'native'
        ? ['type' => 'entry', 'value' => '{entry:' . $targets['primary']->id . ($explicit ? '@' . $targetSite->id : '') . ':url}']
        : ['type' => 'entry', 'linkedId' => $targets['primary']->id, 'linkedSiteId' => $explicit ? $targetSite->id : null];
    $converted = $migration->convertModel($field, $input);
    $expectedSite = $explicit ? $targetSite : $ownerSite;
    expect($converted[0]['linkSiteId'])->toBe($expectedSite->id);
    $collection = new LinkCollection($field, $converted, $owner);
    expect($collection->getLinks()[0]->getElement()?->siteId)->toBe($expectedSite->id);
    expect($collection->getLinks()[0]->getUrl())->toBe(($explicit ? $targets['secondary'] : $targets['primary'])->getUrl());
    Hyper::$plugin->linkRelations->syncFromLinkCollection($field, $owner, $collection);
    $row = (new Query())->from('{{%hyper_links}}')->where(['ownerId' => $owner->id, 'ownerSiteId' => $ownerSite->id, 'fieldId' => $field->id])->one();
    expect((int)$row['targetSiteId'])->toBe($expectedSite->id);
})->with([['native', true], ['native', false], ['typed', true], ['typed', false]]);

it('keeps Linkit social types associated with their migrated settings', function() {
    $legacy = new PlainText(['name' => 'Linkit migration', 'handle' => F::handle('hyperTestLinkit')]);
    expect(Craft::$app->fields->saveField($legacy))->toBeTrue();
    $prefix = 'presseddigital\\linkit\\models\\';
    $settings = ['types' => [
        $prefix . 'Url' => ['enabled' => false],
        $prefix . 'Twitter' => ['enabled' => true, 'customPlaceholder' => 'Twitter URL'],
        $prefix . 'Facebook' => ['enabled' => true, 'customPlaceholder' => 'Facebook URL'],
    ]];
    $row = (new Query())->from('{{%fields}}')->where(['id' => $legacy->id])->one();
    $row['settings'] = json_encode($settings);
    $migration = new MigrateLinkitField();
    $migration->fields = [$row];
    $migration->processFieldSettings();
    Craft::$app->fields->refreshFields();
    $field = Craft::$app->fields->getFieldById($legacy->id);
    expect($field)->toBeInstanceOf(HyperField::class);
    $handles = [];
    foreach (['Twitter', 'Facebook'] as $type) {
        $url = 'https://' . strtolower($type) . '.com/CraftCMS';
        $converted = (new MigrateLinkitContent())->convertModel($field, ['type' => $prefix . $type, 'value' => $url]);
        $link = (new LinkCollection($field, $converted))->getLinks()[0];
        expect($link)->toBeInstanceOf(Url::class);
        expect($link->getUrl())->toBe($url);
        expect($link->placeholder)->toBe($type . ' URL');
        expect((new MigrateLinkitContent())->convertModel($field, $converted))->toBeNull();
        $handles[] = $converted[0]['linkTypeHandle'];
    }
    expect(array_unique($handles))->toHaveCount(2);
    expect($handles)->not->toContain('url');
});

it('keeps Linkit custom labels and default text when migrating field settings', function() {
    $legacy = new PlainText(['name' => 'Linkit labels', 'handle' => F::handle('hyperTestLinkitLabels')]);
    expect(Craft::$app->fields->saveField($legacy))->toBeTrue();
    $prefix = 'presseddigital\\linkit\\models\\';
    $settings = ['defaultText' => 'Find out more', 'allowCustomText' => true, 'types' => [
        $prefix . 'Phone' => ['enabled' => true, 'customLabel' => 'Call us'],
        $prefix . 'Url' => ['enabled' => true, 'customLabel' => 'Website'],
        $prefix . 'Email' => ['enabled' => true, 'customLabel' => ''],
        $prefix . 'Entry' => ['enabled' => true, 'customLabel' => 'Page'],
    ]];
    $row = (new Query())->from('{{%fields}}')->where(['id' => $legacy->id])->one();
    $row['settings'] = json_encode($settings);
    $migration = new MigrateLinkitField();
    $migration->fields = [$row];
    $migration->processFieldSettings();
    Craft::$app->fields->refreshFields();
    $field = Craft::$app->fields->getFieldById($legacy->id);
    expect($field)->toBeInstanceOf(HyperField::class);

    // Linkit's Custom Label is the type's label, falling back to the class name like Linkit does.
    $labels = [];
    foreach ($field->getLinkTypes() as $linkType) {
        $labels[$linkType->handle] = $linkType->label;
    }
    expect($labels)->toMatchArray(['phone' => 'Call us', 'url' => 'Website', 'email' => 'Email', 'entry' => 'Page']);

    // Linkit renders Default Text before the value or element title, and custom text before both.
    $target = F::plainEntry(F::entrySection(), 'Linkit target');
    $cases = [
        [['type' => $prefix . 'Phone', 'value' => '+61400000000'], 'Find out more'],
        [['type' => $prefix . 'Url', 'value' => 'https://example.test/'], 'Find out more'],
        [['type' => $prefix . 'Entry', 'value' => $target->id], 'Find out more'],
        [['type' => $prefix . 'Entry', 'value' => $target->id, 'customText' => 'Custom'], 'Custom'],
    ];
    foreach ($cases as [$value, $text]) {
        $converted = (new MigrateLinkitContent())->convertModel($field, $value);
        $link = (new LinkCollection($field, $converted))->getLinks()[0];
        expect($link->getText())->toBe($text);
    }
});
