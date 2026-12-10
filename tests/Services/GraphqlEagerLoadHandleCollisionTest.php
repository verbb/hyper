<?php

use craft\elements\Entry;
use craft\fieldlayoutelements\CustomField;
use craft\helpers\StringHelper;
use craft\models\FieldLayoutTab;
use craft\models\GqlSchema;
use Tests\Support\Fixtures\HyperFixtureFactory as F;

it('returns Matrix entries whose layout handle matches a Hyper field handle', function() {
    ['matrix' => $matrix, 'blockEntryType' => $blockType, 'hyperField' => $hyperField] = F::matrixFieldWithHyper();
    $section = F::entrySection();
    $entryType = Craft::$app->getEntries()->getEntryTypesBySectionId($section->id)[0];
    $layout = $entryType->getFieldLayout();
    $tab = new FieldLayoutTab(['name' => 'Content', 'layout' => $layout]);

    // The owner's Matrix field reuses the nested Hyper field's handle, as a layout override.
    $tab->setElements([new CustomField($matrix, ['uid' => StringHelper::UUID(), 'handle' => $hyperField->handle])]);
    $layout->setTabs([$tab]);
    $entryType->setFieldLayout($layout);
    expect(Craft::$app->getEntries()->saveEntryType($entryType))->toBeTrue();

    $owner = F::plainEntry($section, 'Handle collision owner');
    $owner->setFieldValue($hyperField->handle, [
        'entries' => ['new1' => ['type' => $blockType->handle, 'fields' => [
            $hyperField->handle => [F::urlLinkPayload('https://example.test/collision', 'Collision')],
        ]]],
        'sortOrder' => ['new1'],
    ]);
    expect(Craft::$app->getElements()->saveElement($owner))->toBeTrue();
    $owner = Entry::find()->id($owner->id)->status(null)->one();
    expect($owner->getFieldValue($hyperField->handle)->count())->toEqual(1);

    $schema = new GqlSchema(['uid' => StringHelper::UUID(), 'name' => 'Handle collision', 'scope' => [
        'sections.' . $section->uid . ':read',
        'nestedentryfields.' . $matrix->uid . ':read',
    ]]);
    $original = Craft::$app->gql;
    $original->flushCaches();
    $gql = new \craft\services\Gql();
    Craft::$app->set('gql', $gql);

    try {
        $handle = $hyperField->handle;
        $query = '{ entries(id: ' . $owner->id . ') { ... on ' . $entryType->handle . '_Entry { ' . $handle . ' { ... on ' . $blockType->handle . '_Entry { id ' . $handle . ' { url text } } } } } }';
        $result = $gql->executeQuery($schema, $query, debugMode: true);
        expect($result['errors'] ?? [])->toBe([], json_encode($result));

        $blocks = $result['data']['entries'][0][$handle];
        expect($blocks)->toHaveCount(1);
        expect($blocks[0][$handle])->toBe([['url' => 'https://example.test/collision', 'text' => 'Collision']]);
    } finally {
        $gql->flushCaches();
        Craft::$app->set('gql', $original);
        $original->flushCaches();
    }
});
