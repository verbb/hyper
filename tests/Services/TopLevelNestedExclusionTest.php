<?php

declare(strict_types=1);

use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use Tests\Support\Fixtures\HyperFixtureFactory as F;
use Tests\Support\Performance\QueryProfiler;
use verbb\hyper\content\ContentRef;
use verbb\hyper\content\ElementContentStore;
use verbb\hyper\content\ModifyOptions;

it('leaves nested entries out of a paged top-level scan without rebuilding a subquery for each page', function() {
    // The field is placed at the top level of the section and inside a Matrix field, and the owner uses both.
    $field = F::hyperField();
    $matrix = F::matrixFieldWithHyper($field);
    $section = F::entrySection($field);
    F::attachFieldToSection($section, $matrix['matrix']);
    $owner = F::plainEntry($section, 'Nested exclusion owner', [
        $field->handle => [F::urlLinkPayload('https://example.test/top', 'Top')],
        $matrix['matrix']->handle => [
            'entries' => [
                'new1' => [
                    'type' => $matrix['blockEntryType']->handle,
                    'fields' => [$matrix['hyperField']->handle => [F::urlLinkPayload('https://example.test/nested', 'Nested')]],
                ],
            ],
            'sortOrder' => ['new1'],
        ],
    ]);

    $db = Craft::$app->getDb();
    $nestedIds = array_map('intval', (new Query())->select('id')->from(Table::ENTRIES)->where(['fieldId' => $matrix['matrix']->id])->column());
    $layoutUids = (new ElementContentStore())->findLayoutUids($field);

    expect($nestedIds)->not->toBeEmpty()
        ->and(count($layoutUids))->toBe(2);

    // Copy the owner's and the nested entry's rows onto bare elements, so the scan spans several pages
    // and the nested rows' values are found under both layout UIDs.
    $now = Db::prepareDateForDb(new DateTime());
    $templates = (new Query())->select(['elementId', 'siteId', 'content'])->from(Table::ELEMENTS_SITES)
        ->where(['elementId' => [$owner->id, $nestedIds[0]]])->all();
    $content = [];

    foreach ($templates as $template) {
        $content = [...$content, ...Json::decode($template['content'])];
    }

    foreach (range(1, 150) as $i) {
        $db->createCommand()->insert(Table::ELEMENTS, ['type' => Entry::class, 'enabled' => true, 'archived' => false,
            'dateCreated' => $now, 'dateUpdated' => $now, 'uid' => StringHelper::UUID()])->execute();
        $db->createCommand()->insert(Table::ELEMENTS_SITES, ['elementId' => (int)$db->getLastInsertID(), 'siteId' => $owner->siteId,
            'content' => $content, 'enabled' => true, 'dateCreated' => $now, 'dateUpdated' => $now, 'uid' => StringHelper::UUID()])->execute();
    }

    // Every stored row with either placement's key, less those owned by the Matrix field, in row order.
    $expected = [];

    foreach ((new Query())->select(['id', 'elementId', 'content'])->from(Table::ELEMENTS_SITES)->orderBy(['id' => SORT_ASC])->all() as $row) {
        $stored = $row['content'] ? Json::decode($row['content']) : [];

        foreach ($layoutUids as $layoutUid) {
            if (isset($stored[$layoutUid]) && !in_array((int)$row['elementId'], $nestedIds, true)) {
                $expected[$layoutUid][] = (int)$row['id'];
            }
        }
    }

    $visited = [];
    $profile = QueryProfiler::profile(function() use ($field, &$visited) {
        return (new ElementContentStore())->eachTopLevelValue($field, function(ContentRef $ref) use (&$visited): bool {
            $visited[$ref->layoutUid][] = $ref->rowId;

            return false;
        }, new ModifyOptions(dryRun: true, includeNested: false));
    });

    foreach ($layoutUids as $layoutUid) {
        expect($visited[$layoutUid] ?? [])->toBe($expected[$layoutUid] ?? []);
    }

    expect(count($expected[$layoutUids[0]] ?? []) + count($expected[$layoutUids[1]] ?? []))->toBeGreaterThan(200);

    // Each page reads by primary key. A NOT IN or NOT EXISTS subquery would read every nested entry of the Matrix field per page.
    $pages = array_filter(array_keys($profile['patterns']), fn(string $sql): bool => str_contains($sql, 'elements_sites') && str_contains($sql, 'LIMIT'));

    expect($pages)->not->toBeEmpty();

    foreach ($pages as $sql) {
        expect($sql)->not->toMatch('/NOT (IN|EXISTS) \(SELECT/i');
    }
});
