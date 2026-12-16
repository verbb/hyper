<?php

use benf\neo\elements\Block;
use benf\neo\Field as NeoField;
use benf\neo\helpers\Memoize;
use benf\neo\models\BlockType;
use craft\base\Element;
use craft\elements\Entry;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Date;
use craft\fields\Matrix;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use Tests\Support\Fixtures\HyperFixtureFactory as F;
use verbb\hyper\links\Url;

function linkDateTimeZoneLayout(string $type, array $fields): FieldLayout
{
    $layout = new FieldLayout(['type' => $type]);
    $layout->setTabs([new FieldLayoutTab([
        'name' => 'Content',
        'layout' => $layout,
        'elements' => array_map(fn($field) => new CustomField($field), $fields),
    ])]);

    return $layout;
}

it('keeps the chosen time zone of Date fields in links and in Matrix and Neo rows inside links', function() {
    $zone = 'America/New_York';
    expect(Craft::$app->getTimeZone())->not->toBe($zone);
    $fields = Craft::$app->getFields();

    $date = new Date(['name' => 'Starts', 'handle' => F::handle('starts'), 'showDate' => true, 'showTime' => true, 'showTimeZone' => true]);
    expect($fields->saveField($date))->toBeTrue();

    $rowType = new EntryType(['name' => 'Row', 'handle' => F::handle('row'), 'hasTitleField' => false]);
    $rowType->setFieldLayout(linkDateTimeZoneLayout(Entry::class, [$date]));
    expect(Craft::$app->getEntries()->saveEntryType($rowType))->toBeTrue();
    $matrix = new Matrix(['name' => 'Rows', 'handle' => F::handle('rows')]);
    $matrix->setEntryTypes([$rowType]);
    expect($fields->saveField($matrix))->toBeTrue();

    $blockType = new BlockType(['name' => 'Block', 'handle' => F::handle('block'), 'sortOrder' => 1]);
    $blockType->setFieldLayout(linkDateTimeZoneLayout(Block::class, [$date]));
    $neo = new NeoField(['name' => 'Blocks', 'handle' => F::handle('blocks')]);
    $neo->setBlockTypes([$blockType]);
    expect($fields->saveField($neo))->toBeTrue();
    unset(Memoize::$blockTypesByFieldId[$neo->id]);

    $url = new Url();
    $layout = Url::getDefaultFieldLayout();
    $tab = $layout->getTabs()[0];
    $tab->setElements([...$tab->getElements(), new CustomField($date), new CustomField($matrix), new CustomField($fields->getFieldById($neo->id))]);
    $url->setFieldLayout($layout);
    $field = F::hyperFieldWithLinkTypes([F::linkTypeConfig($url)]);

    $value = fn() => new DateTime('2026-11-20 11:00', new DateTimeZone($zone));
    $owner = F::plainEntry(F::entrySection($field), 'Time zone owner', [$field->handle => [[
        ...F::urlLinkPayload('https://example.test/time-zone'),
        'fields' => [
            $date->handle => $value(),
            $matrix->handle => ['new1' => ['type' => $rowType->handle, 'enabled' => true, 'fields' => [$date->handle => $value()]]],
            $neo->handle => ['new1' => ['type' => $blockType->handle, 'enabled' => true, 'level' => 1, 'fields' => [$date->handle => $value()]]],
        ],
    ]]]);

    $read = function() use ($owner, $field, $date, $matrix, $neo): array {
        $link = Entry::find()->id($owner->id)->status(null)->one()->getFieldValue($field->handle)->first();
        $format = fn(?DateTime $value) => $value?->format('Y-m-d H:i e');

        return [
            'link' => $format($link->getFieldValue($date->handle)),
            'matrix' => $format($link->getFieldValue($matrix->handle)->one()?->getFieldValue($date->handle)),
            'neo' => $format($link->getFieldValue($neo->handle)->one()?->getFieldValue($date->handle)),
        ];
    };

    $expected = ['link' => '2026-11-20 11:00 ' . $zone, 'matrix' => '2026-11-20 11:00 ' . $zone, 'neo' => '2026-11-20 11:00 ' . $zone];
    expect($read())->toBe($expected);

    // A later save of the loaded link keeps the zone as well.
    $reloaded = Entry::find()->id($owner->id)->status(null)->one();
    $links = $reloaded->getFieldValue($field->handle);
    $links->first()->linkText = 'Saved again';
    $reloaded->setFieldValue($field->handle, $links);
    expect(Craft::$app->getElements()->saveElement($reloaded))->toBeTrue();
    expect($read())->toBe($expected);
});

it('stores a blank link counted towards Min Links when its Show Time Zone Date is empty', function() {
    $date = new Date(['name' => 'Starts', 'handle' => F::handle('starts'), 'showDate' => true, 'showTime' => true, 'showTimeZone' => true]);
    expect(Craft::$app->getFields()->saveField($date))->toBeTrue();
    $url = new Url();
    $layout = Url::getDefaultFieldLayout();
    $tab = $layout->getTabs()[0];
    $tab->setElements([...$tab->getElements(), new CustomField($date)]);
    $url->setFieldLayout($layout);
    $field = F::hyperFieldWithLinkTypes([F::linkTypeConfig($url)], ['multipleLinks' => true]);
    $field->minLinks = 1;
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    $owner = F::plainEntry(F::entrySection($field), 'Min links owner');

    // The control panel always posts the time zone select, even when the date is left empty.
    $entry = Entry::find()->id($owner->id)->status(null)->one();
    $entry->setFieldValue($field->handle, [['handle' => 'url', 'linkValue' => '', 'fields' => [
        $date->handle => ['date' => '', 'time' => '', 'timezone' => 'America/New_York', 'locale' => 'en-US'],
    ]]]);
    $entry->setScenario(Element::SCENARIO_LIVE);

    // Validation counts the link, so saving must keep it.
    expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();
    expect($entry->getErrors())->toBe([]);
    $links = Entry::find()->id($owner->id)->status(null)->one()->getFieldValue($field->handle)->getLinks();
    expect($links)->toHaveCount(1);
    expect($links[0]->getFieldValue($date->handle))->toBeNull();
});
