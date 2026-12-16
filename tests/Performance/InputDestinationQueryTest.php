<?php

declare(strict_types=1);

use craft\elements\Entry;
use craft\elements\User;
use Tests\Support\CpActionRequest;
use Tests\Support\Fixtures\HyperFixtureFactory as F;
use Tests\Support\Performance\QueryProfiler;
use verbb\hyper\Hyper;

it('loads element link destinations together when rendering the field input and Bulk Add', function() {
    $sizes = [10, 100];
    $field = F::hyperField(['multipleLinks' => true]);
    $targetSection = F::entrySection();
    $ownerSection = F::entrySection($field);
    $targets = [];

    foreach (range(1, max($sizes)) as $i) {
        $targets[] = F::plainEntry($targetSection, sprintf('Input destination %03d', $i));
    }

    $owners = [];

    foreach ($sizes as $size) {
        $payloads = array_map(static fn(Entry $target): array => F::entryLinkPayload($target), array_slice($targets, 0, $size));
        $owners[$size] = F::entryWithLinks($ownerSection, $payloads, "Input owner {$size}");
    }

    $relations = Hyper::$plugin->getLinkRelations();
    $admin = User::find()->admin()->one();
    $input = [];
    $bulk = [];

    // Control-panel requests don't prime links when their owner loads, so the input
    // and Bulk Add have to load their own destinations.
    $relations->enableRequestPriming = false;
    $view = Craft::$app->getView();
    $namespace = $view->getNamespace();
    $view->setNamespace('fields');

    try {
        // Render once first so Craft's one-off loads (field layouts, sources, templates)
        // stay out of the measured requests.
        CpActionRequest::asUser($admin, static function() use ($field, $owners, $sizes): void {
            $owner = Entry::find()->id($owners[min($sizes)]->id)->one();
            $field->getInputHtml($owner->getFieldValue($field->handle), $owner);
            $field->getBulkLinkBlocks('entry', [['linkValue' => $owner->id, 'linkSiteId' => $owner->siteId]]);
        });

        foreach ($sizes as $size) {
            $relations->resetRequestState();
            $owner = Entry::find()->id($owners[$size]->id)->one();
            $html = null;

            $input[$size] = CpActionRequest::asUser($admin, static function() use ($field, $owner, &$html): array {
                return QueryProfiler::profile(function() use ($field, $owner, &$html): int {
                    $html = $field->getInputHtml($owner->getFieldValue($field->handle), $owner);

                    return strlen($html);
                });
            });

            foreach (array_slice($targets, 0, $size) as $target) {
                expect($html)->toContain('data-id="' . $target->id . '"');
            }

            $relations->resetRequestState();
            $seeds = array_map(static fn(Entry $target): array => ['linkValue' => $target->id, 'linkSiteId' => $target->siteId], array_slice($targets, 0, $size));
            $blocks = null;

            $bulk[$size] = CpActionRequest::asUser($admin, static function() use ($field, $seeds, &$blocks): array {
                return QueryProfiler::profile(function() use ($field, $seeds, &$blocks): int {
                    $blocks = $field->getBulkLinkBlocks('entry', $seeds);

                    return count($blocks);
                });
            });

            expect($blocks)->toHaveCount($size)
                ->and($blocks[$size - 1]['html'])->toContain('data-id="' . $targets[$size - 1]->id . '"');
        }
    } finally {
        $view->setNamespace($namespace);
        $relations->enableRequestPriming = true;
    }

    $perLink = static fn(array $profiles): float => ($profiles[100]['queries'] - $profiles[10]['queries']) / 90;
    // Element queries share a long column list, so show each pattern from its FROM clause.
    $top = static fn(array $profile): array => array_combine(
        array_map(static fn(string $sql): string => substr($sql, (int)strpos($sql, ' FROM '), 200), array_keys($profile['topPatterns'])),
        array_values($profile['topPatterns']),
    );

    fwrite(STDERR, "\nInput destination queries: " . json_encode([
        'input' => array_map(static fn(array $profile): int => $profile['queries'], $input),
        'bulk' => array_map(static fn(array $profile): int => $profile['queries'], $bulk),
        'inputPerLink' => $perLink($input),
        'bulkPerLink' => $perLink($bulk),
        'inputTop' => $top($input[100]),
        'bulkTop' => $top($bulk[100]),
    ], JSON_PRETTY_PRINT) . "\n");

    // Loading each destination on its own cost two queries per link: the destination, then
    // its authors for the chip. Loaded together, both are one query for any number of links.
    expect($perLink($input))->toBeLessThanOrEqual(0.05, json_encode($top($input[100])))
        ->and($perLink($bulk))->toBeLessThanOrEqual(0.05, json_encode($top($bulk[100])))
        ->and($input[100]['queries'])->toBeLessThanOrEqual(5)
        ->and($bulk[100]['queries'])->toBeLessThanOrEqual(5);
})->group('perf');
