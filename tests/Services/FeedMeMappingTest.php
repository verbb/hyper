<?php

use benf\neo\elements\Block as NeoBlock;
use benf\neo\Field as NeoField;
use benf\neo\helpers\Memoize as NeoMemoize;
use benf\neo\models\BlockType as NeoBlockType;
use craft\elements\Entry;
use craft\events\ElementEvent;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Matrix;
use craft\fields\PlainText;
use craft\fields\Table;
use craft\feedme\models\FeedModel;
use craft\feedme\Plugin as FeedMe;
use craft\feedme\services\Process as FeedMeProcess;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\services\Elements;
use Tests\Support\Fixtures\HyperFixtureFactory as F;
use Tests\Support\Performance\QueryProfiler;
use verbb\hyper\integrations\feedme\fields\Hyper as FeedMeHyperField;
use yii\base\Event;
use verbb\hyper\fields\HyperField;
use verbb\hyper\links\Entry as EntryLink;
use verbb\hyper\records\LinkRelation;

beforeEach(function() {
    if (!Craft::$app->plugins->isPluginInstalled('feed-me')) {
        Craft::$app->plugins->installPlugin('feed-me');
    }
});

it('imports ordered links and custom fields through the registered Feed Me mapper', function(bool $multiple) {
    $caption = new PlainText(['name' => 'Import caption', 'handle' => F::handle('importCaption')]);
    expect(Craft::$app->fields->saveField($caption))->toBeTrue();
    $link = new EntryLink();
    $layout = EntryLink::getDefaultFieldLayout();
    $tab = $layout->getTabs()[0];
    $tab->setElements([...$tab->getElements(), new CustomField($caption)]);
    $link->setFieldLayout($layout);
    $field = F::hyperFieldWithLinkTypes([F::linkTypeConfig($link)], ['multipleLinks' => $multiple]);
    $section = F::entrySection($field);
    $targets = [F::plainEntry($section, 'First destination'), F::plainEntry($section, 'Second destination')];
    $owner = F::plainEntry($section, 'Import owner');
    $mapper = FeedMe::$plugin->fields->getRegisteredField(HyperField::class);
    expect($mapper)->toBeInstanceOf(\verbb\hyper\integrations\feedme\fields\Hyper::class);
    $mapper->field = $field;
    $mapper->element = $owner;
    $mapper->feed = ['id' => null, 'setEmptyValues' => true];
    $mapper->fieldInfo = ['fields' => [
        'type' => ['node' => 'usedefault', 'default' => 'entry'],
        'linkValue' => ['node' => 'links/id'],
        'linkText' => ['node' => 'links/text'],
        'linkTitle' => ['node' => 'links/text'],
        $caption->handle => ['node' => 'links/caption', 'default' => 'Unused default'],
    ]];
    $mapper->feedData = [];
    $selected = $multiple ? $targets : [$targets[0]];
    foreach ($selected as $i => $target) {
        $mapper->feedData['links/' . $i . '/id'] = (string)$target->id;
        $mapper->feedData['links/' . $i . '/text'] = 'Link ' . $i;
        $mapper->feedData['links/' . $i . '/caption'] = 'Caption ' . $i;
    }
    try {
        $owner->setFieldValue($field->handle, $mapper->parseField());
        expect(Craft::$app->elements->saveElement($owner))->toBeTrue();
        $links = Entry::find()->id($owner->id)->one()->getFieldValue($field->handle)->getLinks();
        expect($links)->toHaveCount(count($selected));
        foreach ($links as $i => $imported) {
            expect($imported->getElement()->id)->toBe($selected[$i]->id);
            expect($imported->getUrl())->toBe($selected[$i]->getUrl());
            expect($imported->getLinkText())->toBe('Link ' . $i);
            expect($imported->getLinkTitle())->toBe('Link ' . $i);
            expect($imported->getFieldValue($caption->handle))->toBe('Caption ' . $i);
        }
        expect(array_map('intval', LinkRelation::find()->select('targetId')->where(['ownerId' => $owner->id])->orderBy('sortOrder')->column()))->toBe(array_map(fn($target) => $target->id, $selected));

        // Remove the fallback before checking an explicitly empty import.
        unset($mapper->fieldInfo['fields'][$caption->handle]['default']);
        // Feed Me uses null for an unmapped field and [] for an explicitly empty import.
        $mapper->feedData = ['unrelated' => 'leave links alone'];
        expect($mapper->parseField())->toBeNull();
        $mapper->feedData = ['links/0/id' => '', 'links/0/text' => '', 'links/0/caption' => ''];
        expect($mapper->parseField())->toBe([]);
        $owner->setFieldValue($field->handle, $mapper->parseField());
        expect(Craft::$app->elements->saveElement($owner))->toBeTrue();
        expect(Entry::find()->id($owner->id)->one()->getFieldValue($field->handle)->getLinks())->toBe([]);
        expect(LinkRelation::find()->where(['ownerId' => $owner->id])->exists())->toBeFalse();
    } finally {
        Craft::$app->fields->deleteField($caption);
    }
})->with(['single' => false, 'multiple' => true]);

it('keeps nested table rows attached to their imported link', function(bool $multiple) {
    $table = new Table(['name' => 'Details', 'handle' => F::handle('importDetails'), 'columns' => ['col1' => ['heading' => 'Label', 'handle' => 'label', 'type' => 'singleline']]]);
    expect(Craft::$app->fields->saveField($table))->toBeTrue();
    $link = new \verbb\hyper\links\Url();
    $layout = $link::getDefaultFieldLayout();
    $tab = $layout->getTabs()[0];
    $tab->setElements([...$tab->getElements(), new CustomField($table)]);
    $link->setFieldLayout($layout);
    $field = F::hyperFieldWithLinkTypes([F::linkTypeConfig($link)], ['multipleLinks' => $multiple]);
    $owner = F::plainEntry(F::entrySection($field), 'Nested import');
    $mapper = FeedMe::$plugin->fields->getRegisteredField(HyperField::class);
    $mapper->field = $field;
    $mapper->element = $owner;
    $mapper->feed = ['id' => null, 'setEmptyValues' => true];
    $mapper->fieldInfo = ['fields' => [
        'type' => ['node' => 'usedefault', 'default' => 'url'],
        'linkValue' => ['node' => 'links/url'],
        $table->handle => ['field' => Table::class, 'fields' => ['col1' => ['node' => 'links/details/label', 'type' => 'singleline']]],
    ]];
    $mapper->feedData = [];
    $count = $multiple ? 2 : 1;
    foreach (range(0, $count - 1) as $i) {
        $mapper->feedData["links/$i/url"] = "https://example.test/$i";
        foreach ([0, 1] as $row) {
            $mapper->feedData["links/$i/details/$row/label"] = "Link $i row $row";
        }
    }
    try {
        $owner->setFieldValue($field->handle, $mapper->parseField());
        expect(Craft::$app->elements->saveElement($owner))->toBeTrue();
        $links = Entry::find()->id($owner->id)->one()->getFieldValue($field->handle)->getLinks();
        expect($links)->toHaveCount($count);
        foreach ($links as $i => $imported) {
            expect($imported->getUrl())->toBe("https://example.test/$i");
            expect(array_column($imported->getFieldValue($table->handle), 'label'))->toBe(["Link $i row 0", "Link $i row 1"]);
        }
    } finally {
        Craft::$app->fields->deleteField($table);
    }
})->with(['single' => false, 'multiple' => true]);

it('preserves zero values when an imported link uses a default type', function(string $class, string $type, string $attribute, bool $multiple, mixed $zero) {
    $field = F::hyperField(['linkTypes' => [$class], 'multipleLinks' => $multiple]);
    $owner = F::plainEntry(F::entrySection($field), 'Zero import');
    $mapper = FeedMe::$plugin->fields->getRegisteredField(HyperField::class);
    $mapper->field = $field;
    $mapper->element = $owner;
    $mapper->feed = ['id' => null, 'setEmptyValues' => true];
    $mapper->fieldInfo = ['fields' => [
        'type' => ['node' => 'usedefault', 'default' => $type],
        $attribute => ['node' => 'links/value'],
    ]];
    $mapper->feedData = ['links/0/value' => $zero];

    $imported = $mapper->parseField();
    expect($imported)->toHaveCount(1);
    $owner->setFieldValue($field->handle, $imported);
    expect(Craft::$app->elements->saveElement($owner))->toBeTrue();
    $link = Entry::find()->id($owner->id)->one()->getFieldValue($field->handle)->empty(null)->first();
    expect($link)->not->toBeNull();
    expect($attribute === 'linkValue' ? $link->getUrl() : $link->getText())->toBe($attribute === 'linkValue' ? 'tel:0' : '0');
})->with([
    'phone' => [\verbb\hyper\links\Phone::class, 'tel', 'linkValue'],
    'passive label' => [\verbb\hyper\links\Passive::class, 'passive', 'linkText'],
])->with(['single' => false, 'multiple' => true])->with(['string zero' => '0', 'integer zero' => 0]);

it('imports default custom values through the registered Feed Me mapper', function(bool $multiple, string $default) {
    $caption = new PlainText(['name' => 'Import caption', 'handle' => F::handle('importCaption')]);
    expect(Craft::$app->fields->saveField($caption))->toBeTrue();
    $link = new EntryLink();
    $layout = EntryLink::getDefaultFieldLayout();
    $tab = $layout->getTabs()[0];
    $tab->setElements([...$tab->getElements(), new CustomField($caption)]);
    $link->setFieldLayout($layout);
    $field = F::hyperFieldWithLinkTypes([F::linkTypeConfig($link)], ['multipleLinks' => $multiple]);
    $section = F::entrySection($field);
    $targets = [F::plainEntry($section, 'First destination'), F::plainEntry($section, 'Second destination')];
    $owner = F::plainEntry($section, 'Import owner');
    $mapper = FeedMe::$plugin->fields->getRegisteredField(HyperField::class);
    expect($mapper)->toBeInstanceOf(\verbb\hyper\integrations\feedme\fields\Hyper::class);
    $mapper->field = $field;
    $mapper->element = $owner;
    $mapper->feed = ['id' => null, 'setEmptyValues' => true];
    $mapper->fieldInfo = ['fields' => [
        'type' => ['node' => 'usedefault', 'default' => 'entry'],
        'linkValue' => ['node' => 'links/id'],
        'linkText' => ['node' => 'links/text'],
        $caption->handle => ['node' => 'usedefault', 'default' => $default],
    ]];
    $mapper->feedData = [];
    $selected = $multiple ? $targets : [$targets[0]];
    foreach ($selected as $i => $target) {
        $mapper->feedData['links/' . $i . '/id'] = (string)$target->id;
        $mapper->feedData['links/' . $i . '/text'] = 'Link ' . $i;
    }
    try {
        $owner->setFieldValue($field->handle, $mapper->parseField());
        expect(Craft::$app->elements->saveElement($owner))->toBeTrue();
        $links = Entry::find()->id($owner->id)->one()->getFieldValue($field->handle)->getLinks();
        expect($links)->toHaveCount(count($selected));
        foreach ($links as $i => $imported) {
            expect($imported->getElement()->id)->toBe($selected[$i]->id);
            expect($imported->getUrl())->toBe($selected[$i]->getUrl());
            expect($imported->getLinkText())->toBe('Link ' . $i);
            expect($imported->getFieldValue($caption->handle))->toBe($default);
        }
        expect(array_map('intval', LinkRelation::find()->select('targetId')->where(['ownerId' => $owner->id])->orderBy('sortOrder')->column()))->toBe(array_map(fn($target) => $target->id, $selected));

        // Feed Me uses null for an unmapped field and [] for an explicitly empty import.
        $mapper->feedData = ['unrelated' => 'leave links alone'];
        expect($mapper->parseField())->toBeNull();
        $mapper->feedData = ['links/0/id' => '', 'links/0/text' => '', 'links/0/caption' => ''];
        expect($mapper->parseField())->toBe([]);
        $owner->setFieldValue($field->handle, $mapper->parseField());
        expect(Craft::$app->elements->saveElement($owner))->toBeTrue();
        expect(Entry::find()->id($owner->id)->one()->getFieldValue($field->handle)->getLinks())->toBe([]);
        expect(LinkRelation::find()->where(['ownerId' => $owner->id])->exists())->toBeFalse();
    } finally {
        Craft::$app->fields->deleteField($caption);
    }
})->with(['single' => false, 'multiple' => true])->with(['Default caption', '0']);

it('keeps each link when Feed Me imports multiple links inside Matrix entries', function() {
    $inner = F::hyperField(['multipleLinks' => true, 'linkTypes' => [\verbb\hyper\links\Url::class]]);
    $fixture = F::matrixFieldWithHyper($inner);
    $owner = F::plainEntry(F::entrySectionWithField($fixture['matrix']), 'Nested import owner');
    $mapper = FeedMe::$plugin->fields->getRegisteredField(\craft\fields\Matrix::class);
    $mapper->field = $fixture['matrix'];
    $mapper->element = $owner;
    $mapper->feed = ['id' => null, 'setEmptyValues' => true];
    $mapper->fieldInfo = ['blocks' => [$fixture['blockEntryType']->handle => ['fields' => [$inner->handle => [
        'field' => HyperField::class,
        'fields' => [
            'type' => ['node' => 'usedefault', 'default' => 'url'],
            'linkValue' => ['node' => 'blocks/links/url'],
            'linkText' => ['node' => 'blocks/links/text'],
        ],
    ]]]]];
    $expected = [];
    $mapper->feedData = [];
    foreach ([0, 1] as $block) {
        foreach ([0, 1] as $link) {
            $url = "https://example.test/$block/$link";
            $text = "Block $block link $link";
            $mapper->feedData["blocks/$block/links/$link/url"] = $url;
            $mapper->feedData["blocks/$block/links/$link/text"] = $text;
            $expected[$block][] = [$url, $text];
        }
    }
    $parsed = $mapper->parseField();
    $owner->setFieldValue($fixture['matrix']->handle, ['entries' => $parsed, 'sortOrder' => array_keys($parsed)]);
    expect(Craft::$app->elements->saveElement($owner))->toBeTrue();
    $owner = Entry::find()->id($owner->id)->one();
    $actual = [];
    foreach ($owner->getFieldValue($fixture['matrix']->handle)->all() as $block) {
        $actual[] = array_map(fn($link) => [$link->getUrl(), $link->getLinkText()], $block->getFieldValue($inner->handle)->getLinks());
    }
    expect($actual)->toBe($expected);
});

it('imports a mapped new window value as Feed Me parses a lightswitch', function(bool $multiple, mixed $value, bool $expected) {
    $field = F::hyperField(['linkTypes' => [\verbb\hyper\links\Url::class], 'multipleLinks' => $multiple]);
    $owner = F::plainEntry(F::entrySection($field), 'New window import');
    $mapper = FeedMe::$plugin->fields->getRegisteredField(HyperField::class);
    $mapper->field = $field;
    $mapper->element = $owner;
    $mapper->feed = ['id' => null, 'setEmptyValues' => true];
    $mapper->fieldInfo = ['fields' => [
        'type' => ['node' => 'usedefault', 'default' => 'url'],
        'linkValue' => ['node' => 'links/url'],
        'newWindow' => ['node' => 'links/newWindow'],
    ]];
    $mapper->feedData = ['links/0/url' => 'https://example.test/new-window', 'links/0/newWindow' => $value];

    $owner->setFieldValue($field->handle, $mapper->parseField());
    expect(Craft::$app->elements->saveElement($owner))->toBeTrue();
    $link = Entry::find()->id($owner->id)->one()->getFieldValue($field->handle)->first();
    expect($link->newWindow)->toBe($expected);
    expect($link->getTarget())->toBe($expected ? '_blank' : null);
})->with(['single' => false, 'multiple' => true])->with([
    'string true' => ['true', true],
    'string false' => ['false', false],
    'string no' => ['no', false],
    'string off' => ['off', false],
    'string yes' => ['yes', true],
    'string on' => ['on', true],
    'string one' => ['1', true],
    'string zero' => ['0', false],
    'boolean true' => [true, true],
    'boolean false' => [false, false],
    'blank' => ['', false],
]);
/**
 * Runs rows through Feed Me's own processing, as its import job does, and returns
 * how many owners and revisions it saved along with the queries it ran.
 */
function feedMeHyperImport(FeedModel $feed, array $rows, int $sectionId): array
{
    $process = FeedMe::$plugin->getProcess();
    $data = array_map(fn(array $row) => Cake\Utility\Hash::flatten($row, '/'), $rows);
    $saves = 0;
    $revisions = 0;
    $countSaves = function(ElementEvent $event) use (&$saves, &$revisions, $sectionId) {
        if ($event->element instanceof Entry && (int)$event->element->sectionId === $sectionId) {
            $event->element->getIsRevision() ? $revisions++ : $saves++;
        }
    };

    Event::on(Elements::class, Elements::EVENT_BEFORE_SAVE_ELEMENT, $countSaves);

    try {
        $profile = QueryProfiler::profile(function() use ($process, $feed, $data) {
            $process->beforeProcessFeed($feed, $data);
            $settings = $process->getFeedSettings($feed, $data);
            $processed = [];

            foreach ($data as $i => $row) {
                $process->processFeed($i, $settings, $processed, $row);
            }

            return $processed;
        });
    } finally {
        Event::off(Elements::class, Elements::EVENT_BEFORE_SAVE_ELEMENT, $countSaves);
    }

    return ['saves' => $saves, 'revisions' => $revisions, 'queries' => $profile['queries']];
}

function feedMeHyperFeed(\craft\models\Section $section, array $fieldMapping): FeedModel
{
    $entryType = $section->getEntryTypes()[0];

    return new FeedModel([
        'name' => 'Hyper re-import',
        'feedType' => 'json',
        'elementType' => Entry::class,
        'elementGroup' => [Entry::class => ['section' => $section->id, 'entryType' => $entryType->id]],
        'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
        'duplicateHandle' => ['add', 'update'],
        'fieldMapping' => ['slug' => ['attribute' => true, 'node' => 'slug'], ...$fieldMapping],
        'fieldUnique' => ['slug' => 1],
        'setEmptyValues' => false,
        'backup' => false,
    ]);
}

it('skips unchanged Hyper values when Feed Me imports the same rows again', function(string $scenario) {
    $rows = [];
    $targets = [];

    if ($scenario === 'entry links') {
        $targetSection = F::entrySection();
        $targets = [F::plainEntry($targetSection, 'First target'), F::plainEntry($targetSection, 'Second target')];
    }

    foreach (range(0, 4) as $i) {
        $links = $scenario === 'entry links'
            ? array_map(fn($target) => ['id' => (string)$target->id], $targets)
            : [['url' => "https://example.test/$i/a", 'text' => "Row $i A"], ['url' => "https://example.test/$i/b", 'text' => "Row $i B"]];
        $rows[] = in_array($scenario, ['matrix', 'neo'], true)
            ? ['slug' => "feed-row-$i", 'blocks' => [['links' => $links], ['links' => array_reverse($links)]]]
            : ['slug' => "feed-row-$i", 'links' => $scenario === 'single url' ? $links[0] : $links];
    }

    $linkMapping = $scenario === 'entry links'
        ? ['type' => ['node' => 'usedefault', 'default' => 'entry'], 'linkValue' => ['node' => 'links/id']]
        : ['type' => ['node' => 'usedefault', 'default' => 'url'], 'linkValue' => ['node' => 'links/url'], 'linkText' => ['node' => 'links/text']];

    if ($scenario === 'matrix') {
        $hyper = F::hyperField(['multipleLinks' => true, 'linkTypes' => [\verbb\hyper\links\Url::class]]);
        $fixture = F::matrixFieldWithHyper($hyper);
        $section = F::entrySectionWithField($fixture['matrix']);
        $mapping = [$fixture['matrix']->handle => ['field' => Matrix::class, 'blocks' => [$fixture['blockEntryType']->handle => ['fields' => [
            $hyper->handle => ['field' => HyperField::class, 'fields' => array_map(fn($info) => isset($info['node']) && $info['node'] !== 'usedefault' ? ['node' => 'blocks/' . $info['node']] : $info, $linkMapping)],
        ]]]]];
    } elseif ($scenario === 'neo') {
        $hyper = F::hyperField(['multipleLinks' => true, 'linkTypes' => [\verbb\hyper\links\Url::class]]);
        $layout = new FieldLayout(['type' => NeoBlock::class]);
        $layout->setTabs([new FieldLayoutTab(['name' => 'Content', 'layout' => $layout, 'elements' => [new CustomField($hyper)]])]);
        $blockType = new NeoBlockType(['name' => 'Links', 'handle' => F::handle('links'), 'sortOrder' => 1]);
        $blockType->setFieldLayout($layout);
        $neo = new NeoField(['name' => 'Blocks', 'handle' => F::handle('blocks')]);
        $neo->setBlockTypes([$blockType]);
        expect(Craft::$app->getFields()->saveField($neo))->toBeTrue();
        unset(NeoMemoize::$blockTypesByFieldId[$neo->id]);
        $section = F::entrySectionWithField(Craft::$app->getFields()->getFieldById($neo->id));
        $mapping = [$neo->handle => ['field' => NeoField::class, 'level' => ['node' => 'blocks/level'], 'blocks' => [$blockType->handle => ['fields' => [
            $hyper->handle => ['field' => HyperField::class, 'fields' => array_map(fn($info) => isset($info['node']) && $info['node'] !== 'usedefault' ? ['node' => 'blocks/' . $info['node']] : $info, $linkMapping)],
        ]]]]];
    } else {
        $hyper = F::hyperField(['multipleLinks' => $scenario !== 'single url', 'linkTypes' => [\verbb\hyper\links\Url::class, \verbb\hyper\links\Entry::class]]);
        $section = F::entrySection($hyper);
        $mapping = [$hyper->handle => ['field' => HyperField::class, 'fields' => $linkMapping]];
    }

    $feed = feedMeHyperFeed($section, $mapping);
    $first = feedMeHyperImport($feed, $rows, $section->id);
    expect($first['saves'])->toBe(count($rows));
    // Nested entry and block IDs are part of the serialized value, so this also catches recreated blocks.
    $snapshot = fn() => array_map(fn($owner) => [
        $owner->dateUpdated->format('c'),
        $owner->getFieldLayout()->getFieldByHandle(array_key_first($mapping))->serializeValue($owner->getFieldValue(array_key_first($mapping)), $owner),
    ], Entry::find()->sectionId($section->id)->status(null)->orderBy('id')->all());
    $before = $snapshot();
    expect($before)->toHaveCount(count($rows));

    $second = feedMeHyperImport($feed, $rows, $section->id);
    expect($second['saves'])->toBe(0, "Unchanged re-import saved {$second['saves']} owners and {$second['revisions']} revisions with {$second['queries']} queries")
        ->and($second['revisions'])->toBe(0)
        // Matching each row and comparing its content takes a handful of queries, far fewer than a save.
        ->and($second['queries'])->toBeLessThan(count($rows) * 10);

    expect($snapshot())->toBe($before);

    // A changed link must still be imported.
    $rows[0] = $scenario === 'entry links'
        ? [...$rows[0], 'links' => [['id' => (string)$targets[1]->id]]]
        : (in_array($scenario, ['matrix', 'neo'], true)
            ? [...$rows[0], 'blocks' => [['links' => [['url' => 'https://example.test/changed', 'text' => 'Changed']]]]]
            : [...$rows[0], 'links' => ['url' => 'https://example.test/changed', 'text' => 'Changed']]);
    expect(feedMeHyperImport($feed, $rows, $section->id)['saves'])->toBe(1);
})->with(['single url', 'multiple urls', 'entry links', 'matrix', 'neo']);

it('saves a re-imported Hyper value that only differs as a number', function(string $type, string $attribute, string $from, string $to) {
    $hyper = F::hyperField(['linkTypes' => [\verbb\hyper\links\Url::class, \verbb\hyper\links\Phone::class]]);
    $section = F::entrySection($hyper);
    $feed = feedMeHyperFeed($section, [$hyper->handle => ['field' => HyperField::class, 'fields' => [
        'type' => ['node' => 'usedefault', 'default' => $type],
        'linkValue' => ['node' => 'links/value'],
        'linkText' => ['node' => 'links/text'],
    ]]]);
    $row = ['slug' => 'numeric-row', 'links' => ['value' => $type === 'tel' ? '412345678' : 'https://example.test/numeric', 'text' => 'Text']];
    $row['links'][$attribute] = $from;

    expect(feedMeHyperImport($feed, [$row], $section->id)['saves'])->toBe(1)
        ->and(feedMeHyperImport($feed, [$row], $section->id)['saves'])->toBe(0);

    // Feed Me's own comparison treats these as equal, so Hyper must not report them as unchanged.
    $row['links'][$attribute] = $to;
    expect(feedMeHyperImport($feed, [$row], $section->id)['saves'])->toBe(1);
    $link = Entry::find()->slug('numeric-row')->sectionId($section->id)->one()->getFieldValue($hyper->handle)->first();
    expect($attribute === 'value' ? $link->linkValue : $link->linkText)->toBe($to);
})->with([
    'phone leading zero' => ['tel', 'value', '412345678', '0412345678'],
    'text 1 to 01' => ['url', 'text', '1', '01'],
    'text 5 to 5.0' => ['url', 'text', '5', '5.0'],
    'text 100 to 1e2' => ['url', 'text', '100', '1e2'],
]);

it('only compares Hyper values when Feed Me provides the compare event', function() {
    // Feed Me added the event in 6.9.0. Older releases must not break plugin initialization.
    $legacyProcess = get_class(new class() extends \yii\base\Component {});
    FeedMeHyperField::registerContentComparison($legacyProcess);

    expect(Event::hasHandlers($legacyProcess, FeedMeProcess::EVENT_COMPARE_CONTENT))->toBeFalse()
        ->and(Event::hasHandlers(FeedMeProcess::class, FeedMeProcess::EVENT_COMPARE_CONTENT))->toBeTrue();
});
