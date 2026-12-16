<?php

declare(strict_types=1);

use craft\db\Query;
use craft\elements\Entry;
use craft\helpers\Json;
use Tests\Support\Fixtures\HyperFixtureFactory as F;
use verbb\hyper\Hyper;
use verbb\hyper\links\Entry as EntryLink;

it('points element links at the prevailing element when Craft merges elements', function() {
    $field = F::hyperField(['multipleLinks' => true]);
    $section = F::entrySection($field);
    $merged = F::plainEntry($section, 'Merged target');
    $prevailing = F::plainEntry($section, 'Prevailing target');
    $other = F::plainEntry($section, 'Other target');
    $url = 'https://example.test/' . $merged->id;

    $owner = F::plainEntry($section, 'Merge owner', [$field->handle => [
        F::entryLinkPayload($merged),
        F::entryLinkPayload($other),
        F::urlLinkPayload($url),
    ]]);
    $draft = Craft::$app->getDrafts()->createDraft($owner);
    $revisionId = Craft::$app->getRevisions()->createRevision($owner);

    ['matrix' => $matrix, 'blockEntryType' => $blockType] = F::matrixFieldWithHyper($field);
    $matrixOwner = F::entryWithMatrixHyperLink(F::entrySectionWithField($matrix), $matrix, $field, $blockType, [F::entryLinkPayload($merged)]);
    $block = Entry::find()->ownerId($matrixOwner->id)->fieldId($matrix->id)->status(null)->one();

    // Content saved before Hyper 3 can hold a single string ID.
    $legacyOwner = F::plainEntry($section, 'Legacy owner');
    $legacyUid = $legacyOwner->getFieldLayout()->getFieldByHandle($field->handle)->layoutElement->uid;
    Craft::$app->getDb()->createCommand()->update('{{%elements_sites}}', [
        'content' => new yii\db\JsonExpression([$legacyUid => [['linkTypeHandle' => EntryLink::typeKey(), 'linkValue' => (string)$merged->id]]]),
    ], ['elementId' => $legacyOwner->id])->execute();

    $stored = function(int $elementId, ?Entry $layoutOwner = null) use ($field, $owner): array {
        $uid = ($layoutOwner ?? $owner)->getFieldLayout()->getFieldByHandle($field->handle)->layoutElement->uid;
        $content = Json::decode((string)(new Query())->select('content')->from('{{%elements_sites}}')->where(['elementId' => $elementId])->scalar());

        return array_column($content[$uid] ?? [], 'linkValue');
    };
    $targets = fn(int $ownerId) => array_map('intval', (new Query())->select('targetId')->from('{{%hyper_links}}')->where(['ownerId' => $ownerId])->orderBy('sortOrder')->column());

    expect($stored($owner->id))->toBe([[$merged->id], [$other->id], $url])
        ->and($stored($draft->id))->toBe([[$merged->id], [$other->id], $url])
        ->and($stored($revisionId))->toBe([[$merged->id], [$other->id], $url])
        ->and($stored($block->id, $block))->toBe([[$merged->id]])
        ->and($targets($owner->id))->toBe([$merged->id, $other->id])
        ->and($targets($block->id))->toBe([$merged->id]);

    expect(Craft::$app->getElements()->mergeElements($merged, $prevailing))->toBeTrue();

    expect($stored($owner->id))->toBe([[$prevailing->id], [$other->id], $url])
        ->and($stored($draft->id))->toBe([[$prevailing->id], [$other->id], $url])
        ->and($stored($revisionId))->toBe([[$prevailing->id], [$other->id], $url])
        ->and($stored($block->id, $block))->toBe([[$prevailing->id]])
        ->and($stored($legacyOwner->id))->toBe([(string)$prevailing->id])
        ->and($targets($owner->id))->toBe([$prevailing->id, $other->id])
        ->and($targets($block->id))->toBe([$prevailing->id]);

    $fresh = Entry::find()->id($owner->id)->status(null)->one();
    expect($fresh->getFieldValue($field->handle)->getLinks()[0]->getElement()?->id)->toBe($prevailing->id);

    $related = Hyper::$plugin->getLinkRelations()->getRelatedElementsQuery([
        'relatedTo' => ['field' => $field->handle, 'targetElement' => $prevailing],
    ])->status(null)->ids();
    sort($related);
    expect($related)->toBe([$owner->id, $block->id]);
});

it('applies a draft that edited a merged element’s link without reporting a conflict', function() {
    $field = F::hyperField(['multipleLinks' => true]);
    $section = F::entrySection($field);
    $merged = F::plainEntry($section, 'Merged target');
    $prevailing = F::plainEntry($section, 'Prevailing target');
    $owner = F::plainEntry($section, 'Merge owner', [$field->handle => [F::entryLinkPayload($merged, 'Old text')]]);

    $draft = Craft::$app->getDrafts()->createDraft($owner);
    $draft = Entry::find()->id($draft->id)->drafts(true)->status(null)->one();
    $draft->setFieldValue($field->handle, [F::entryLinkPayload($merged, 'New text')]);
    expect(Craft::$app->getElements()->saveElement($draft))->toBeTrue();

    expect(Craft::$app->getElements()->mergeElements($merged, $prevailing))->toBeTrue();

    $draft = Entry::find()->id($draft->id)->drafts(true)->status(null)->one();
    Craft::$app->getDrafts()->applyDraft($draft);

    $link = Entry::find()->id($owner->id)->status(null)->one()->getFieldValue($field->handle)->getLinks()[0];
    expect($link->linkText)->toBe('New text')
        ->and($link->getElement()?->id)->toBe($prevailing->id);
});

it('points links in legacy string-stored values at the prevailing element, compact or pretty-printed', function() {
    $field = F::hyperField(['multipleLinks' => true]);
    $section = F::entrySection($field);
    $merged = F::plainEntry($section, 'Merged target');
    $prevailing = F::plainEntry($section, 'Prevailing target');
    $owners = [];

    // Values written by older versions or import scripts can be a JSON string, including pretty-printed
    // JSON, where a list item sits after an escaped newline and indentation.
    foreach (['compact' => 0, 'pretty' => JSON_PRETTY_PRINT] as $label => $flags) {
        $owner = F::plainEntry($section, "Legacy $label owner");
        $uid = $owner->getFieldLayout()->getFieldByHandle($field->handle)->layoutElement->uid;
        $value = json_encode([['linkTypeHandle' => EntryLink::typeKey(), 'linkValue' => [$merged->id]]], $flags);
        Craft::$app->getDb()->createCommand()->update('{{%elements_sites}}', [
            'content' => new yii\db\JsonExpression([$uid => $value]),
        ], ['elementId' => $owner->id])->execute();
        $owners[$label] = [$owner, $uid];
    }

    expect(Craft::$app->getElements()->mergeElements($merged, $prevailing))->toBeTrue();

    foreach ($owners as [$owner, $uid]) {
        $content = Json::decode((string)(new Query())->select('content')->from('{{%elements_sites}}')->where(['elementId' => $owner->id])->scalar());
        $value = Json::decodeIfJson($content[$uid]);
        expect(array_column($value, 'linkValue'))->toBe([[$prevailing->id]]);
    }
});

it('merges elements when a large content row holds the merged element’s digits', function() {
    $field = F::hyperField(['multipleLinks' => true]);
    $section = F::entrySection($field);
    $merged = F::plainEntry($section, 'Merged target');
    $prevailing = F::plainEntry($section, 'Prevailing target');
    $owner = F::plainEntry($section, 'Merge owner', [$field->handle => [F::entryLinkPayload($merged)]]);

    // A long JSON document stored as a string (as Vizy stores pages) that contains the merged ID's digits
    // but no link to it. MySQL stops a regular expression on rows this size (`regexp_time_limit`).
    $large = F::plainEntry($section, 'Large row');
    $rows = [];

    for ($i = 0; $i < 12000; $i++) {
        $rows[] = ['type' => 'paragraph', 'text' => "Block $i"];
    }

    $rows[] = ['type' => 'paragraph', 'text' => 'ref' . $merged->id . 'x'];
    $content = Json::decode((string)(new Query())->select('content')->from('{{%elements_sites}}')->where(['elementId' => $large->id])->scalar()) ?: [];
    $content['document'] = Json::encode($rows);
    expect(strlen($content['document']))->toBeGreaterThan(400000);
    Craft::$app->getDb()->createCommand()->update('{{%elements_sites}}', [
        'content' => new yii\db\JsonExpression($content),
    ], ['elementId' => $large->id])->execute();

    try {
        expect(Craft::$app->getElements()->mergeElements($merged, $prevailing))->toBeTrue();

        $link = Entry::find()->id($owner->id)->status(null)->one()->getFieldValue($field->handle)->getLinks()[0];
        expect($link->getElement()?->id)->toBe($prevailing->id);
    } finally {
        // Later tests sort entry queries that select content, and a row this size exceeds MySQL's sort buffer.
        Craft::$app->getElements()->deleteElement($large, true);
    }
});
