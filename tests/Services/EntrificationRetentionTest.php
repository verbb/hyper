<?php

use Tests\Support\Fixtures\HyperFixtureFactory as F;
use verbb\hyper\links\Category;
use verbb\hyper\links\Entry;
use verbb\hyper\migrations\MigrateEntrifyCategories;

it('retains category custom data through entrification and an ordinary owner save', function(bool $legacyArray) {
    $field = F::hyperField(['linkTypes' => [Category::class, Entry::class]]);
    $section = F::entrySection($field);
    // Craft entrification has already retained this ID as an Entry.
    $target = F::plainEntry($section, 'Entrified destination');
    $raw = [[
        'linkTypeHandle' => 'category',
        'linkValue' => $legacyArray ? [$target->id] : $target->id,
        'linkText' => 'Keep my label',
        'fields' => ['historicalNote' => '00123 & café'],
    ]];
    $migration = new MigrateEntrifyCategories();
    $converted = $migration->convertModel($field, $raw);
    expect($converted[0]['fields'] ?? null)->toBe($raw[0]['fields']);
    expect($converted[0]['linkValue'])->toBe($target->id);
    $owner = F::plainEntry($section, 'Owner', [$field->handle => $converted]);
    $owner = craft\elements\Entry::find()->id($owner->id)->one();
    $link = $owner->getFieldValue($field->handle)->getLinks()[0];
    expect($link)->toBeInstanceOf(Entry::class);
    expect($link->getUrl())->toBe($target->getUrl());
    expect($link->getSerializedValues()['fields']['historicalNote'] ?? null)->toBe('00123 & café');
    expect($migration->convertModel($field, $field->serializeValue($owner->getFieldValue($field->handle), $owner)))->toBeNull();
})->with([false, true]);

it('leaves category content unchanged when no Entry link type is enabled', function() {
    $field = F::hyperField(['linkTypes' => [Category::class]]);
    $raw = [['linkTypeHandle' => 'category', 'linkValue' => 123, 'fields' => ['note' => 'Keep']]];
    expect((new MigrateEntrifyCategories())->convertModel($field, $raw))->toBeNull();
    expect($raw[0]['fields'])->toBe(['note' => 'Keep']);
});

it('only converts links whose target Craft entrified when other category groups were kept', function() {
    $field = F::hyperField(['multipleLinks' => true, 'linkTypes' => [Category::class, Entry::class]]);
    $section = F::entrySection($field);
    $owner = F::plainEntry($section, 'Owner');
    // Craft entrifies one group per run, so this group is kept as categories.
    $group = new craft\models\CategoryGroup(['name' => 'Kept categories', 'handle' => F::handle('keptCategories')]);
    $group->setSiteSettings(array_map(fn($site) => new craft\models\CategoryGroup_SiteSettings([
        'siteId' => $site->id, 'hasUrls' => true, 'uriFormat' => 'kept-categories/{slug}', 'template' => '_hyper-test/entry',
    ]), Craft::$app->sites->getAllSites()));
    expect(Craft::$app->categories->saveGroup($group))->toBeTrue();

    try {
        $kept = new craft\elements\Category(['groupId' => $group->id, 'title' => 'Kept', 'slug' => F::handle('kept')]);
        expect(Craft::$app->elements->saveElement($kept))->toBeTrue();
        // An entrified category keeps its ID as an Entry.
        $entrified = F::plainEntry(F::entrySection(), 'Entrified');
        $rows = [
            ['linkTypeHandle' => 'category', 'linkValue' => [$kept->id], 'linkText' => 'Kept'],
            ['linkTypeHandle' => 'category', 'linkValue' => [$entrified->id], 'linkText' => 'Entrified'],
        ];
        $uid = $owner->getFieldLayout()->getFieldByHandle($field->handle)->layoutElement->uid;
        $where = ['elementId' => $owner->id, 'siteId' => $owner->siteId];
        Craft::$app->db->createCommand()->update('{{%elements_sites}}', ['content' => new yii\db\JsonExpression([$uid => $rows])], $where)->execute();

        $migration = new MigrateEntrifyCategories();
        $migration->fields = [(new craft\db\Query())->from('{{%fields}}')->where(['id' => $field->id])->one()];
        $migration->processFieldContent();

        $stored = craft\helpers\Json::decode((new craft\db\Query())->select('content')->from('{{%elements_sites}}')->where($where)->scalar())[$uid];
        expect($stored[0])->toEqual($rows[0]);
        expect($stored[1]['linkTypeHandle'])->toBe('entry');
        expect($stored[1]['linkValue'])->toBe($entrified->id);

        $links = craft\elements\Entry::find()->id($owner->id)->one()->getFieldValue($field->handle)->getLinks();
        expect($links[0])->toBeInstanceOf(Category::class);
        expect($links[0]->getUrl())->toBe($kept->getUrl());
        expect($links[1])->toBeInstanceOf(Entry::class);
        expect($links[1]->getUrl())->toBe($entrified->getUrl());
        $targets = (new craft\db\Query())->select('targetId')->from('{{%hyper_links}}')
            ->where(['ownerId' => $owner->id, 'ownerSiteId' => $owner->siteId, 'fieldId' => $field->id])->orderBy('sortOrder')->column();
        expect(array_map('intval', $targets))->toBe([$kept->id, $entrified->id]);
    } finally {
        Craft::$app->categories->deleteGroup($group);
    }
});
