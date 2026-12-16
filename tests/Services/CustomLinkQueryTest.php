<?php

declare(strict_types=1);

use craft\base\Element;
use craft\elements\Entry;
use craft\elements\db\ElementQueryInterface;
use Tests\Support\Fixtures\HyperFixtureFactory as F;
use verbb\hyper\Hyper;
use verbb\hyper\links\Entry as EntryLink;
use verbb\hyper\services\MultisiteLinks;

// A custom link type whose query reads the link's own values, here finding nothing for links with the text `Hidden`.
function customQueryLink(int $targetId, string $linkText, int $siteId): EntryLink
{
    static $prototype;

    $prototype ??= new class () extends EntryLink {
        public function modifyElementQuery(ElementQueryInterface $query, mixed $status = Element::STATUS_ENABLED): void
        {
            parent::modifyElementQuery($query, $status);

            if ($this->linkText === 'Hidden') {
                $query->andWhere('0 = 1');
            }
        }
    };

    $link = clone $prototype;
    $link->linkValue = [$targetId];
    $link->linkText = $linkText;
    $link->linkSiteId = $siteId;
    $link->ownerSiteId = $siteId;

    return $link;
}

it('applies a custom link type’s own query conditions to each link', function() {
    [$primary, $secondary] = F::ensureSites(2);
    $section = F::translatableEntrySection(F::hyperField(), 2);
    $alpha = F::plainEntry($section, 'Alpha', [], $primary);
    $beta = F::plainEntry($section, 'Beta', [], $primary);

    expect(EntryLink::usesHyperElementQuery())->toBeTrue();
    expect(customQueryLink($alpha->id, 'Alpha', $primary->id)::usesHyperElementQuery())->toBeFalse();

    // Localizing to another site. A shared query would apply the first link's conditions to all three.
    $links = [
        customQueryLink($alpha->id, 'Hidden', $primary->id),
        customQueryLink($beta->id, 'Beta', $primary->id),
        customQueryLink($alpha->id, 'Alpha', $primary->id),
    ];
    $payloads = array_map(fn(EntryLink $link): array => $link->getSerializedValues(), $links);
    $localize = new ReflectionMethod(MultisiteLinks::class, '_localizeElementLinkPayloads');
    $localized = $localize->invoke(Hyper::$plugin->getMultisiteLinks(), $links, $payloads, $secondary->id);

    expect(array_column($localized, 'linkSiteId'))->toBe([$primary->id, $secondary->id, $secondary->id]);

    // Loading destinations for the field input. A batch without the link's query would find Alpha for the hidden link too.
    $relations = Hyper::$plugin->getLinkRelations();
    $relations->resetRequestState();
    $relations->primeLinkTargets($links);

    expect($relations->getPrimedElement($alpha->id, $primary->id))->toBeNull();
    expect(array_map(fn(EntryLink $link): ?int => $link->getElement()?->id, $links))->toBe([null, $beta->id, $alpha->id]);
});

it('keeps a custom link type’s own query conditions when another link shares its destination', function() {
    $section = F::entrySection();
    $alpha = F::plainEntry($section, 'Alpha');
    $siteId = $alpha->siteId;
    $relations = Hyper::$plugin->getLinkRelations();

    $builtIn = new EntryLink();
    $builtIn->linkValue = [$alpha->id];
    $builtIn->ownerSiteId = $siteId;

    $relations->resetRequestState();
    expect(customQueryLink($alpha->id, 'Hidden', $siteId)->getElement())->toBeNull();

    // The field input and Bulk Add load every built-in link's destination, which this link's query would reject.
    $relations->primeLinkTargets([customQueryLink($alpha->id, 'Hidden', $siteId), $builtIn]);

    expect($relations->getPrimedElement($alpha->id, $siteId)?->id)->toBe($alpha->id);
    expect((clone $builtIn)->getElement()?->id)->toBe($alpha->id);
    expect(customQueryLink($alpha->id, 'Hidden', $siteId)->getElement())->toBeNull();

    // An owner query's priming loads every link's destination, and links read it as they always have.
    $relations->primeElementsForRelationRows([['targetId' => $alpha->id, 'targetSiteId' => $siteId, 'targetType' => Entry::class]]);

    expect(customQueryLink($alpha->id, 'Hidden', $siteId)->getElement()?->id)->toBe($alpha->id);
});
