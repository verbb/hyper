<?php

use craft\controllers\ElementIndexesController;
use craft\elements\Asset;
use craft\elements\Entry;
use craft\elements\User;
use craft\elements\conditions\TitleConditionRule;
use craft\elements\conditions\entries\AuthorConditionRule;
use Tests\Support\CpActionRequest;
use Tests\Support\Fixtures\HyperFixtureFactory as F;
use verbb\hyper\fieldlayoutelements\LinkField;
use verbb\hyper\links\Asset as AssetLink;
use verbb\hyper\links\Entry as EntryLink;
use verbb\hyper\links\Url;

it('passes saved conditions from ordinary and bulk pickers into Craft selection and persists the chosen link', function() {
    $link = new EntryLink();
    $condition = Entry::createCondition();
    $condition->setConditionRules([$condition->createConditionRule(['class' => TitleConditionRule::class, 'operator' => '**', 'value' => 'Selectable'])]);
    $link->setSelectionCondition($condition);
    $field = F::hyperFieldWithLinkTypes([F::linkTypeConfig($link)], ['multipleLinks' => true]);
    $field->enableBulkAdd = true;
    expect(Craft::$app->fields->saveField($field))->toBeTrue();
    $section = F::entrySection($field);
    $type = $section->getEntryTypes()[0];
    $layout = $type->getFieldLayout();
    $tabs = $layout->getTabs();
    $tabs[0]->setElements([new \craft\fieldlayoutelements\entries\EntryTitleField(), ...$tabs[0]->getElements()]);
    $layout->setTabs($tabs);
    $type->setFieldLayout($layout);
    expect(Craft::$app->entries->saveEntryType($type))->toBeTrue();
    $allowed = F::plainEntry($section, 'Selectable destination');
    $excluded = F::plainEntry($section, 'Excluded destination');
    $owner = F::plainEntry($section, 'Picker owner');
    expect(Entry::find()->id($allowed->id)->one()->title)->toBe('Selectable destination');
    expect(Entry::find()->sectionId($section->id)->title('*Selectable*')->ids())->toBe([$allowed->id]);
    $admin = User::find()->admin()->one();
    $body = ['fieldId' => $field->id, 'siteId' => $owner->siteId, 'elementId' => $owner->id, 'handle' => 'entry', 'mode' => 'seed', 'seeds' => [[]]];
    $normal = CpActionRequest::run('create-links', $admin, $body);
    $bulk = CpActionRequest::run('bulk-element-select', $admin, $body);
    $scripts = [$normal->data['blocks'][0]['js'], $bulk->data['bodyHtml']];
    foreach ($scripts as $script) {
        // Read the constructor settings emitted by the real Craft picker, not Hyper's config getter.
        preg_match_all('/new Craft\\.BaseElementSelectInput\\((\{[^\n]+?\})\\);/', $script, $matches);
        $settings = array_map(fn($json) => json_decode($json, true, flags: JSON_THROW_ON_ERROR), $matches[1]);
        $settings = array_values(array_filter($settings, fn($config) => ($config['elementType'] ?? null) === Entry::class));
        expect($settings)->toHaveCount(1, $script);
        $picker = $settings[0];
        expect($picker['condition']['conditionRules'][0]['value'])->toBe('Selectable');
        // Craft's BaseElementIndex sends source criteria together with the picker criteria.
        $request = ['elementType' => Entry::class, 'context' => 'modal', 'source' => 'section:' . $section->uid, 'siteId' => $owner->siteId, 'condition' => $picker['condition'], 'baseCriteria' => $picker['criteria'] + ['sectionId' => $section->id]];
        $filtered = CpActionRequest::run('get-elements', $admin, $request, controllerClass: ElementIndexesController::class);
        $unfiltered = CpActionRequest::run('get-elements', $admin, array_replace($request, ['condition' => null]), controllerClass: ElementIndexesController::class);
        $ids = function(string $html): array {
            $dom = new DOMDocument();
            @$dom->loadHTML($html);
            $xpath = new DOMXPath($dom);
            return array_values(array_unique(array_map(fn($node) => (int)$node->nodeValue, iterator_to_array($xpath->query('//*[@data-id]/@data-id')))));
        };
        expect($ids($unfiltered->data['html']))->toContain($allowed->id, $excluded->id);
        expect($ids($filtered->data['html']))->toBe([$allowed->id], json_encode(['settings' => $picker, 'response' => $filtered->data]));

        $created = CpActionRequest::run('create-links', $admin, array_replace($body, ['mode' => 'values', 'values' => [$allowed->id]]));
        expect($created->data['blocks'])->toHaveCount(1);
        $owner->setFieldValue($field->handle, [$created->data['blocks'][0]['serialized']]);
        expect(Craft::$app->elements->saveElement($owner))->toBeTrue();
        expect(Entry::find()->id($owner->id)->one()->getFieldValue($field->handle)->getLinks()[0]->getElement()->id)->toBe($allowed->id);
    }
});

it('gives every element picker its owner for dynamic conditions and opens it on the owner’s site', function() {
    $sites = F::ensureSites(2);
    $link = new EntryLink();
    $condition = Entry::createCondition();
    $condition->setConditionRules([$condition->createConditionRule(['class' => AuthorConditionRule::class, 'operator' => 'in', 'elementIds' => '{{ authorId }}'])]);
    $link->setSelectionCondition($condition);
    $field = F::hyperFieldWithLinkTypes([F::linkTypeConfig($link)], ['multipleLinks' => true]);
    $field->enableBulkAdd = true;
    expect(Craft::$app->fields->saveField($field))->toBeTrue();
    $section = F::translatableEntrySection($field, 2);
    $admin = User::find()->admin()->one();
    $handle = F::handle('pickerAuthor');
    // Another admin, so the entry author check doesn't need section permissions.
    $author = new User(['username' => $handle, 'email' => $handle . '@example.test', 'pending' => false, 'admin' => true]);
    expect(Craft::$app->elements->saveElement($author))->toBeTrue();
    $authored = function(string $title, User $by) use ($section): Entry {
        $entry = F::plainEntry($section, $title);
        $entry->setAuthorIds([$by->id]);
        expect(Craft::$app->elements->saveElement($entry))->toBeTrue();
        return $entry;
    };
    $allowed = $authored('Same author destination', $admin);
    $excluded = $authored('Other author destination', $author);
    // Edit the owner on the second site, as a slideout switched to another site does.
    $owner = F::localizedEntryForSite($authored('Picker owner', $admin), $sites[1]);

    $body = ['fieldId' => $field->id, 'siteId' => $owner->siteId, 'elementId' => $owner->id, 'handle' => 'entry', 'mode' => 'seed', 'seeds' => [[]]];
    $scripts = [
        'created' => CpActionRequest::run('create-links', $admin, $body)->data['blocks'][0]['js'],
        'bulk' => CpActionRequest::run('bulk-element-select', $admin, $body)->data['bodyHtml'],
    ];
    CpActionRequest::asUser($admin, function() use ($field, $owner, $allowed, &$scripts) {
        $typeInfo = (new ReflectionMethod($field, '_getLinkTypeInfoForInput'))->invoke($field, $owner, 'picker-owner');
        $saved = (new ReflectionMethod($field, '_getLinksForInput'))->invoke($field, $field->normalizeValue([F::entryLinkPayload($allowed)], $owner), 'picker-owner', $owner);
        $scripts['new'] = $typeInfo['linkTypes'][0]['js'];
        $scripts['saved'] = $saved[0]['js']['entry'];

        // Links nested in another link's layout must reference the real owner, not the transient link.
        $parent = new Url();
        $parent->setOwner($owner);
        $parent->siteId = $owner->siteId;
        $nested = clone $field->getLinkTypeByHandle('entry');
        $nested->setOwner($parent);
        $asset = new AssetLink();
        $asset->setOwner($owner);
        $view = Craft::$app->view;
        foreach (['nested' => $nested, 'asset' => $asset] as $path => $input) {
            $view->startJsBuffer();
            try {
                $input->getInputHtml(new LinkField(), $field);
            } finally {
                $scripts[$path] = $view->clearJsBuffer();
            }
        }
    });

    $ids = function(string $html): array {
        $dom = new DOMDocument();
        @$dom->loadHTML($html);
        $xpath = new DOMXPath($dom);
        return array_values(array_unique(array_map(fn($node) => (int)$node->nodeValue, iterator_to_array($xpath->query('//*[@data-id]/@data-id')))));
    };
    $seen = [];
    foreach ($scripts as $path => $script) {
        // Read the constructor settings emitted by the real Craft picker.
        preg_match_all('/new Craft\\.BaseElementSelectInput\\((\{[^\n]+?\})\\);/', $script, $matches);
        $pickers = array_map(fn($json) => json_decode($json, true, flags: JSON_THROW_ON_ERROR), $matches[1]);
        $pickers = array_values(array_filter($pickers, fn($config) => in_array($config['elementType'] ?? null, [Entry::class, Asset::class], true)));
        expect($pickers)->toHaveCount(1, $path);
        $picker = $pickers[0];
        $seen[$path] = [
            'referenceElementId' => $picker['referenceElementId'] ?? null,
            'referenceElementSiteId' => $picker['referenceElementSiteId'] ?? null,
            'defaultSiteId' => $picker['modalSettings']['defaultSiteId'] ?? null,
            // Craft reads the site from the criteria when the modal has no site menu.
            'criteriaSiteId' => $picker['criteria']['siteId'] ?? null,
        ];

        if ($picker['elementType'] !== Entry::class) {
            continue;
        }

        // Craft's element index sends the picker's reference element with the condition.
        $request = ['elementType' => Entry::class, 'context' => 'modal', 'source' => 'section:' . $section->uid, 'siteId' => $owner->siteId, 'condition' => $picker['condition'], 'referenceElementId' => $picker['referenceElementId'] ?? null, 'referenceElementSiteId' => $picker['referenceElementSiteId'] ?? null, 'baseCriteria' => $picker['criteria'] + ['sectionId' => $section->id]];
        $listed = $ids(CpActionRequest::run('get-elements', $admin, $request, controllerClass: ElementIndexesController::class)->data['html']);
        $seen[$path]['listsAllowed'] = in_array($allowed->id, $listed, true);
        $seen[$path]['listsExcluded'] = in_array($excluded->id, $listed, true);
    }

    $expected = ['referenceElementId' => $owner->id, 'referenceElementSiteId' => $owner->siteId, 'defaultSiteId' => $owner->siteId, 'criteriaSiteId' => $owner->siteId];
    $filtered = $expected + ['listsAllowed' => true, 'listsExcluded' => false];
    expect($seen)->toBe(['created' => $filtered, 'bulk' => $filtered, 'new' => $filtered, 'saved' => $filtered, 'nested' => $filtered, 'asset' => $expected]);
});
