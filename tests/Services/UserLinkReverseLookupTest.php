<?php

use craft\elements\Entry;
use craft\elements\User;
use Tests\Support\Fixtures\HyperFixtureFactory as F;
use Tests\Support\Performance\QueryProfiler;
use verbb\hyper\base\ElementLink;
use verbb\hyper\Hyper;
use verbb\hyper\links\User as UserLink;

// Programmatic saves, Feed Me imports and legacy migrations store User links without a link site,
// so each propagated owner records its own site as the target site. A user only exists on the
// primary site, so those rows must still match the user from every owner site.
it('finds owners on every site that link to a user without a link site', function() {
    [$primary, $secondary] = F::ensureSites(2);
    $field = F::hyperField(['linkTypes' => [UserLink::class]]);
    $section = F::translatableEntrySection($field, 2);
    $person = User::find()->admin()->one();
    $owner = F::plainEntry($section, 'User link owner', [$field->handle => [['handle' => UserLink::typeKey(), 'linkValue' => [$person->id]]]], $primary);

    $lookup = function(string $site) use ($field, $person): array {
        $pairs = array_map(
            fn(Entry $entry): string => $entry->id . ':' . $entry->siteId,
            Hyper::$plugin->linkRelations->getRelatedElementsQuery([
                'relatedTo' => ['field' => $field->handle, 'targetElement' => $person],
                'site' => $site,
            ])->all(),
        );
        sort($pairs);

        return $pairs;
    };

    expect([
        'primary' => $lookup($primary->handle),
        'secondary' => $lookup($secondary->handle),
        'all' => $lookup('*'),
    ])->toBe([
        'primary' => [$owner->id . ':' . $primary->id],
        'secondary' => [$owner->id . ':' . $secondary->id],
        'all' => [$owner->id . ':' . $primary->id, $owner->id . ':' . $secondary->id],
    ]);
});

it('reads primed users for links without a link site on every owner site', function() {
    $count = 5;
    [$primary, $secondary] = F::ensureSites(2);
    $field = F::hyperField(['linkTypes' => [UserLink::class]]);
    $section = F::translatableEntrySection($field, 2);
    $person = User::find()->admin()->one();
    $owners = [];

    for ($i = 0; $i < $count; $i++) {
        $owners[] = F::plainEntry($section, 'User link owner ' . $i, [$field->handle => [['handle' => UserLink::typeKey(), 'linkValue' => [$person->id]]]], $primary);
    }

    $relations = Hyper::$plugin->getLinkRelations();
    $measure = function(int $siteId) use ($owners, $field, $relations, $person): array {
        $links = [];

        foreach ($owners as $owner) {
            // Users have no URL, so read every stored link rather than the non-empty selection.
            foreach (Craft::$app->getEntries()->getEntryById($owner->id, $siteId)->getFieldValue($field->handle)->getLinks() as $link) {
                $links[] = $link;
            }
        }

        $relations->resetRequestState();

        foreach ($owners as $owner) {
            $relations->registerOwner($owner->id, $siteId);
        }

        $relations->primePendingOwners();
        $resolved = [];
        $profile = QueryProfiler::profile(static function() use ($links, &$resolved): void {
            foreach ($links as $link) {
                $resolved[] = $link instanceof ElementLink ? $link->getElement()?->id : null;
            }
        });

        return [
            'primed' => $relations->getPrimedElement($person->id, $siteId)?->id,
            'resolved' => $resolved,
            'queries' => $profile['queries'],
        ];
    };

    $onPrimary = $measure($primary->id);
    $onSecondary = $measure($secondary->id);

    fwrite(STDERR, "\nUser link priming: " . json_encode(['links' => $count, 'primaryQueries' => $onPrimary['queries'], 'secondaryQueries' => $onSecondary['queries']]) . "\n");

    // Reading on another site must use the primed user rather than one query per link.
    expect($onSecondary['primed'])->toBe($person->id)
        ->and($onSecondary['resolved'])->toBe(array_fill(0, $count, $person->id))
        ->and($onSecondary['queries'])->toBe($onPrimary['queries']);
});
