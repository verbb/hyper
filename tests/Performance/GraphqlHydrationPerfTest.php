<?php

declare(strict_types=1);

use craft\elements\User;
use craft\helpers\StringHelper;
use craft\models\GqlSchema;
use craft\models\UserGroup;
use Tests\Support\Fixtures\HyperFixtureFactory as F;
use Tests\Support\Performance\NavLinkPerfScenario;
use Tests\Support\Performance\QueryProfiler;
use verbb\hyper\Hyper;
use verbb\hyper\links\User as UserLink;

it('executes GraphQL link hydration with exact results and a bounded cold query count', function() {
    $scenario = NavLinkPerfScenario::singleOwnerWithEntryLinks(20);
    $field = $scenario['field'];
    $type = Craft::$app->entries->getEntryTypesBySectionId($scenario['section']->id)[0];
    $schema = new GqlSchema(['uid' => StringHelper::UUID(), 'name' => 'Hydration budget', 'scope' => ['sections.' . $scenario['section']->uid . ':read']]);
    $original = Craft::$app->gql;
    $original->flushCaches();
    $gql = new \craft\services\Gql();
    Craft::$app->set('gql', $gql);
    try {
        // Schema construction is independent of link count. Measure actual execution with cold links.
        $gql->getSchemaDef($schema);
        // Craft also loads section metadata lazily during execution. Keep that
        // independent cost outside the link budget, regardless of fixture count.
        foreach (Craft::$app->entries->getAllSections() as $section) {
            $section->getSiteSettings();
            $section->getEntryTypes();
        }
        Hyper::$plugin->getLinkRelations()->resetRequestState();
        $query = '{ entries(id: ' . $scenario['owners'][0]->id . ') { ... on ' . $type->handle . '_Entry { ' . $field->handle . ' { url text element { id } } } } }';
        $result = null;
        $profile = QueryProfiler::profile(function() use ($gql, $schema, $query, &$result) {
            $result = $gql->executeQuery($schema, $query, debugMode: true);
            return $result;
        });
        expect($result['errors'] ?? [])->toBe([], json_encode($result));
        $expected = array_map(fn($row) => ['url' => $row[4], 'text' => $row[5], 'element' => ['id' => (string)$row[2]]], $scenario['expectedRows']);
        expect($result['data']['entries'][0][$field->handle])->toBe($expected);
        // Twenty per-link lookups cannot fit this unchanged execution budget.
        expect($profile['queries'])->toBeGreaterThan(0)->toBeLessThanOrEqual(10, json_encode($profile));
        expect(NavLinkPerfScenario::countElementCacheQueries($profile))->toBe(0);
    } finally {
        $gql->flushCaches();
        Craft::$app->set('gql', $original);
        $original->flushCaches();
    }
})->group('perf');

it('checks linked users against the schema\'s user groups without a query per user', function() {
    $sizes = [10, 100];
    $group = new UserGroup(['name' => 'Linked people', 'handle' => F::handle('linkedPeople')]);
    expect(Craft::$app->getUserGroups()->saveGroup($group))->toBeTrue();
    $field = F::hyperField(['linkTypes' => [UserLink::class]]);
    $section = F::entrySection($field);
    $type = Craft::$app->getEntries()->getEntryTypesBySectionId($section->id)[0];
    $userIds = [];

    foreach (range(0, max($sizes) - 1) as $i) {
        $handle = F::handle('linkedPerson');
        $user = new User(['username' => $handle, 'email' => $handle . '@example.test']);
        expect(Craft::$app->getElements()->saveElement($user))->toBeTrue();

        // Every other user is in the schema's group, so both outcomes are checked.
        if ($i % 2 === 0) {
            expect(Craft::$app->getUsers()->assignUserToGroups($user->id, [$group->id]))->toBeTrue();
        }

        $userIds[] = $user->id;
        F::plainEntry($section, sprintf('User link owner %03d', $i), [$field->handle => [['handle' => 'user', 'linkValue' => [$user->id]]]]);
    }

    $schemas = [
        'group' => ['usergroups.' . $group->uid . ':read'],
        'none' => [],
        'everyone' => ['usergroups.everyone:read'],
    ];
    $original = Craft::$app->getGql();
    $profiles = [];

    try {
        foreach ($schemas as $name => $userScope) {
            foreach ($sizes as $size) {
                // Each query stands for a new request, with fresh GraphQL registries.
                $original->flushCaches();
                $gql = new \craft\services\Gql();
                Craft::$app->set('gql', $gql);
                $schema = new GqlSchema(['uid' => StringHelper::UUID(), 'name' => "Linked users {$name}", 'scope' => ['sections.' . $section->uid . ':read', ...$userScope]]);
                $gql->getSchemaDef($schema);
                Hyper::$plugin->getLinkRelations()->resetRequestState();
                $query = '{ entries(section: "' . $section->handle . '", limit: ' . $size . ', orderBy: "elements.id asc") { ... on ' . $type->handle . '_Entry { ' . $field->handle . '(empty: null) { element { id } } } } }';
                $result = null;
                $profiles[$name][$size] = QueryProfiler::profile(function() use ($gql, $schema, $query, &$result): mixed {
                    return $result = $gql->executeQuery($schema, $query, debugMode: true);
                });

                expect($result['errors'] ?? [])->toBe([], json_encode($result));

                $expected = [];

                foreach (array_slice($userIds, 0, $size) as $i => $userId) {
                    $allowed = $name === 'everyone' || ($name === 'group' && $i % 2 === 0);
                    $expected[] = [$field->handle => [$allowed ? ['element' => ['id' => (string)$userId]] : null]];
                }

                expect($result['data']['entries'])->toBe($expected);
            }
        }
    } finally {
        $original->flushCaches();
        Craft::$app->set('gql', $original);
        Craft::$app->getUserGroups()->deleteGroup($group);
    }

    $perLink = static fn(array $bySize): float => ($bySize[100]['queries'] - $bySize[10]['queries']) / 90;

    fwrite(STDERR, "\nLinked user GraphQL queries: " . json_encode(array_map(static fn(array $bySize): array => [
        'queries' => array_map(static fn(array $profile): int => $profile['queries'], $bySize),
        'perLink' => $perLink($bySize),
        'top' => array_combine(
            array_map(static fn(string $sql): string => substr($sql, 0, 200), array_keys($bySize[100]['topPatterns'])),
            array_values($bySize[100]['topPatterns']),
        ),
    ], $profiles), JSON_PRETTY_PRINT) . "\n");

    // A schema that grants every group never needed a lookup. Others now look up the groups
    // of all linked users together, or not at all when the schema grants no groups.
    foreach ($profiles as $name => $bySize) {
        expect($perLink($bySize))->toBeLessThanOrEqual(0.05, $name)
            ->and($bySize[100]['queries'])->toBeLessThanOrEqual($profiles['everyone'][100]['queries'] + 2, $name);
    }
})->group('perf');

it('checks linked users the batch didn\'t load with one query each, as before', function() {
    [$primary, $secondary] = F::ensureSites(2);
    $size = 40;
    $group = new UserGroup(['name' => 'Second site people', 'handle' => F::handle('secondSitePeople')]);
    expect(Craft::$app->getUserGroups()->saveGroup($group))->toBeTrue();
    $field = F::hyperField(['linkTypes' => [UserLink::class]]);
    $section = F::entrySection($field, null, true);
    $type = Craft::$app->getEntries()->getEntryTypesBySectionId($section->id)[0];
    $userIds = [];

    // Links saved without a link site look their user up on the owner's site. Users load on
    // the primary site, so on the second site each user misses the batch and resolves alone.
    foreach (range(1, $size) as $i) {
        $handle = F::handle('secondSitePerson');
        $user = new User(['username' => $handle, 'email' => $handle . '@example.test']);
        expect(Craft::$app->getElements()->saveElement($user))->toBeTrue()
            ->and(Craft::$app->getUsers()->assignUserToGroups($user->id, [$group->id]))->toBeTrue();
        $userIds[] = $user->id;
        F::plainEntry($section, sprintf('Second site owner %03d', $i), [$field->handle => [['handle' => 'user', 'linkValue' => [$user->id]]]]);
    }

    $original = Craft::$app->getGql();

    try {
        $original->flushCaches();
        $gql = new \craft\services\Gql();
        Craft::$app->set('gql', $gql);
        $schema = new GqlSchema(['uid' => StringHelper::UUID(), 'name' => 'Second site users', 'scope' => [
            'sections.' . $section->uid . ':read',
            'sites.' . $primary->uid . ':read',
            'sites.' . $secondary->uid . ':read',
            'usergroups.' . $group->uid . ':read',
        ]]);
        $gql->getSchemaDef($schema);
        Hyper::$plugin->getLinkRelations()->resetRequestState();
        $query = '{ entries(section: "' . $section->handle . '", site: "' . $secondary->handle . '", limit: ' . $size . ', orderBy: "elements.id asc") { ... on ' . $type->handle . '_Entry { ' . $field->handle . '(empty: null) { element { id } } } } }';
        $result = null;
        $profile = QueryProfiler::profile(function() use ($gql, $schema, $query, &$result): mixed {
            return $result = $gql->executeQuery($schema, $query, debugMode: true);
        });
    } finally {
        $original->flushCaches();
        Craft::$app->set('gql', $original);
        Craft::$app->getUserGroups()->deleteGroup($group);
    }

    expect($result['errors'] ?? [])->toBe([], json_encode($result))
        ->and(array_map(static fn(array $entry): ?string => $entry[$field->handle][0]['element']['id'] ?? null, $result['data']['entries']))
        ->toBe(array_map('strval', $userIds));

    $groupQueries = array_sum(array_filter(
        $profile['patterns'],
        static fn(string $sql): bool => str_contains($sql, 'usergroups'),
        ARRAY_FILTER_USE_KEY,
    ));

    fwrite(STDERR, "\nSecond site linked user GraphQL queries: " . json_encode([
        'queries' => $profile['queries'],
        'groupQueries' => $groupQueries,
        'top' => array_combine(
            array_map(static fn(string $sql): string => substr($sql, 0, 200), array_keys($profile['topPatterns'])),
            array_values($profile['topPatterns']),
        ),
    ], JSON_PRETTY_PRINT) . "\n");

    // The access filter and `element` each resolve a link's user, and a user the batch didn't
    // load is a separate copy each time, so Craft's `getGroups()` runs one query for each read.
    // A batch lookup for a single user takes two, which doubled this.
    expect($groupQueries)->toBeLessThanOrEqual(2 * $size + 2);
})->group('perf');
