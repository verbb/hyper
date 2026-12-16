<?php

declare(strict_types=1);

use craft\elements\Entry;
use Tests\Support\Fixtures\HyperFixtureFactory as F;
use verbb\hyper\Hyper;
use yii\queue\ExecEvent;
use yii\queue\Queue;

it('loads a running job\'s links together on first read, and only with() loads them up front', function() {
    $field = F::hyperField();
    $section = F::entrySection($field);
    $targets = [F::plainEntry($section, 'Job target one'), F::plainEntry($section, 'Job target two')];
    $ownerIds = array_map(fn(Entry $target) => F::entryWithLinks($section, [F::entryLinkPayload($target)])->id, $targets);
    $relations = Hyper::$plugin->getLinkRelations();
    $queue = Craft::$app->getQueue();
    $job = new ExecEvent();
    $queue->trigger(Queue::EVENT_BEFORE_EXEC, $job);

    // A job that never reads a link loads no targets.
    $owners = Entry::find()->id($ownerIds)->fixedOrder()->all();
    expect($relations->getPrimedElement($targets[0]->id, $targets[0]->siteId))->toBeNull();
    expect($relations->getPrimedElement($targets[1]->id, $targets[1]->siteId))->toBeNull();

    // Reading one link loads every owner's targets in one batch.
    expect($owners[0]->getFieldValue($field->handle)->getLinks()[0]->getElement()?->id)->toBe($targets[0]->id);
    expect($relations->getPrimedElement($targets[1]->id, $targets[1]->siteId)?->id)->toBe($targets[1]->id);

    // An explicit with() still loads targets up front.
    $relations->resetRequestState();
    Entry::find()->id($ownerIds)->with([$field->handle . '.linkedElements'])->all();
    expect($relations->getPrimedElement($targets[0]->id, $targets[0]->siteId)?->id)->toBe($targets[0]->id);

    // Once the job ends, the same request loads targets up front again.
    $queue->trigger(Queue::EVENT_AFTER_EXEC, $job);
    Entry::find()->id($ownerIds)->all();
    expect($relations->getPrimedElement($targets[1]->id, $targets[1]->siteId)?->id)->toBe($targets[1]->id);

    // A failed job ends tracking too.
    $failed = new ExecEvent();
    $queue->trigger(Queue::EVENT_BEFORE_EXEC, $failed);
    $queue->trigger(Queue::EVENT_AFTER_ERROR, $failed);
    $relations->resetRequestState();
    Entry::find()->id($ownerIds)->all();
    expect($relations->getPrimedElement($targets[0]->id, $targets[0]->siteId)?->id)->toBe($targets[0]->id);

    // A job a later listener marks handled never runs, so it doesn't defer loading.
    $handled = new ExecEvent();
    $queue->trigger(Queue::EVENT_BEFORE_EXEC, $handled);
    $handled->handled = true;
    $relations->resetRequestState();
    Entry::find()->id($ownerIds)->all();
    expect($relations->getPrimedElement($targets[0]->id, $targets[0]->siteId)?->id)->toBe($targets[0]->id);
});

it('reads a link target a running job changed after loading its owner', function() {
    $field = F::hyperField();
    $section = F::entrySection($field);
    $target = F::plainEntry($section);
    $ownerId = F::entryWithLinks($section, [F::entryLinkPayload($target)])->id;
    $queue = Craft::$app->getQueue();
    $job = new ExecEvent();
    $queue->trigger(Queue::EVENT_BEFORE_EXEC, $job);

    // The job loads the owner, then renames the link's target through a separate load. The fixture's
    // entry type has no title field, so the slug stands in for the title.
    $owner = Entry::find()->id($ownerId)->one();
    $renamed = Entry::find()->id($target->id)->one();
    $renamed->slug = 'job-target-renamed';
    expect(Craft::$app->getElements()->saveElement($renamed))->toBeTrue();

    // Targets load at the first read, so the link sees the job's own change, as the console and CP runners do.
    expect($owner->getFieldValue($field->handle)->getLinks()[0]->getElement()?->slug)->toBe('job-target-renamed');

    $queue->trigger(Queue::EVENT_AFTER_EXEC, $job);
});
