<?php

declare(strict_types=1);

use craft\elements\Entry;
use Tests\Support\Fixtures\HyperFixtureFactory as F;
use Tests\Support\Performance\QueryProfiler;
use verbb\hyper\Hyper;

it('looks up a disabled destination once when a template reads the collection repeatedly', function() {
    $field = F::hyperField();
    $section = F::entrySection($field);
    $target = F::plainEntry($section, 'Retired page');
    $owner = F::entryWithLinks($section, [F::entryLinkPayload($target, 'Retired')], 'Owner');

    $target->enabled = false;
    expect(Craft::$app->getElements()->saveElement($target))->toBeTrue();

    Hyper::$plugin->getLinkRelations()->resetRequestState();
    $links = Entry::find()->id($owner->id)->status(null)->one()->getFieldValue($field->handle);

    // The first read resolves the destination; the same template checks repeat it.
    expect($links->getUrl())->toBeNull();

    $repeat = QueryProfiler::profile(function() use ($links): int {
        $reads = 0;

        foreach (range(1, 5) as $i) {
            $links->getUrl();
            $links->first();
            count($links);
            $reads++;
        }

        return $reads;
    });

    expect($repeat['queries'])->toBe(0)
        ->and(count($links))->toBe(0)
        ->and($links->first())->toBeNull();

    // Enabling the destination is picked up by a freshly loaded owner.
    $target->enabled = true;
    expect(Craft::$app->getElements()->saveElement($target))->toBeTrue();
    Hyper::$plugin->getLinkRelations()->resetRequestState();

    $fresh = Entry::find()->id($owner->id)->one()->getFieldValue($field->handle);

    expect($fresh->getUrl())->toBe($target->getUrl());
})->group('perf');

it('does not query link relations for elements without a Hyper field', function() {
    $plain = F::entrySection();
    F::plainEntry($plain, 'No links here');
    F::plainEntry($plain, 'Nor here');

    Hyper::$plugin->getLinkRelations()->resetRequestState();

    $profile = QueryProfiler::profile(fn() => Entry::find()->section($plain->handle)->all());
    $relationQueries = array_filter(
        array_keys($profile['patterns']),
        static fn(string $sql): bool => str_contains($sql, 'hyper_links'),
    );

    expect($profile['resultSize'])->toBe(2)
        ->and($relationQueries)->toBe([]);
})->group('perf');

it('does not look up expired, pending or site-disabled destinations again after the batch loaded them', function() {
    $sizes = [10, 100];
    $field = F::hyperField();
    // Destinations with their own Hyper field are the costlier case, since a lookup outside
    // the batch registers them as owners to prime.
    $targetSection = F::entrySection($field);
    $ownerSection = F::entrySection($field);
    $statuses = ['expired', 'pending', 'site-disabled'];

    foreach (range(0, max($sizes) - 1) as $i) {
        $status = $statuses[$i % 3];
        $target = F::plainEntry($targetSection, sprintf('Unavailable %s %03d', $status, $i));
        $target->postDate = new DateTime($status === 'pending' ? '+1 year' : '-2 years');
        $target->expiryDate = $status === 'expired' ? new DateTime('-1 year') : null;
        $target->setEnabledForSite($status !== 'site-disabled');
        expect(Craft::$app->getElements()->saveElement($target))->toBeTrue();
        F::entryWithLinks($ownerSection, [F::entryLinkPayload($target)], sprintf('Unavailable owner %03d', $i));
    }

    $live = F::plainEntry($targetSection, 'Live destination');
    $liveOwner = F::entryWithLinks($ownerSection, [F::entryLinkPayload($live)], 'Live owner');
    $handle = $field->handle;
    $profiles = [];

    foreach ($sizes as $size) {
        Hyper::$plugin->getLinkRelations()->resetRequestState();

        // Each `entry.field` read in a template returns a fresh copy of the collection, so
        // reading it twice, as a template checking `.url` and then `.first()` does, must not
        // repeat the lookups either.
        $profiles[$size] = QueryProfiler::profile(function() use ($ownerSection, $size, $handle, $liveOwner): int {
            $urls = 0;
            $owners = Entry::find()->section($ownerSection->handle)->id(['not', $liveOwner->id])->orderBy(['elements.id' => SORT_ASC])->limit($size)->all();

            foreach ($owners as $owner) {
                $urls += $owner->$handle->getUrl() !== null ? 1 : 0;
                $urls += $owner->$handle->first()?->getUrl() !== null ? 1 : 0;
            }

            return $urls;
        });

        expect($profiles[$size]['resultSize'])->toBe(0);
    }

    $perLink = ($profiles[100]['queries'] - $profiles[10]['queries']) / 90;

    fwrite(STDERR, "\nUnavailable destination queries: " . json_encode([
        'queries' => array_map(static fn(array $profile): int => $profile['queries'], $profiles),
        'perLink' => $perLink,
        'top' => array_combine(
            array_map(static fn(string $sql): string => substr($sql, (int)strpos($sql, ' WHERE '), 200), array_keys($profiles[100]['topPatterns'])),
            array_values($profiles[100]['topPatterns']),
        ),
    ], JSON_PRETTY_PRINT) . "\n");

    // The owner query, the relation rows and one batch for the destinations, whatever their status.
    expect($perLink)->toBeLessThanOrEqual(0.05)
        ->and($profiles[100]['queries'])->toBeLessThanOrEqual(5);

    // A live destination still resolves from the batch.
    Hyper::$plugin->getLinkRelations()->resetRequestState();
    $owner = Entry::find()->id($liveOwner->id)->one();

    expect($owner->$handle->getUrl())->toBe($live->getUrl())
        ->and($owner->$handle->first()?->getElement()?->id)->toBe($live->id);
})->group('perf');
