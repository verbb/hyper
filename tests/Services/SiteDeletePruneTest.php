<?php

declare(strict_types=1);

// Deleting a site prunes it twice in one process, before the delete and again when its project config is removed.
// Skipping the repeat pass must not stop later prunes of the same UID from running in the same process.

use craft\elements\Entry;
use craft\events\DeleteSiteEvent;
use craft\services\Sites;
use Tests\Support\Fixtures\HyperFixtureFactory;
use verbb\hyper\Hyper;
use verbb\hyper\links\Site as SiteLink;
use yii\base\Event;

function sitePruneLinkValue(int $entryId, string $handle): ?string
{
    $entry = Entry::find()->id($entryId)->status(null)->one();

    return $entry->getFieldValue($handle)->getLinks()[0]->linkValue;
}

it('prunes a site UID again when the public prune method is called a second time', function() {
    $sites = HyperFixtureFactory::ensureSites(3);
    $site = $sites[2];
    $field = HyperFixtureFactory::hyperFieldWithLinkTypes([HyperFixtureFactory::linkTypeConfig(SiteLink::class)]);
    $section = HyperFixtureFactory::entrySection($field);
    $content = Hyper::$plugin->getContent();

    $first = HyperFixtureFactory::plainEntry($section, 'First', [$field->handle => [HyperFixtureFactory::siteLinkPayload($site)]]);
    $content->pruneDeletedSiteUid($site->uid);
    expect(sitePruneLinkValue($first->id, $field->handle))->toBeNull();

    // A link written after the first prune is still caught by a second call for the same UID.
    $second = HyperFixtureFactory::plainEntry($section, 'Second', [$field->handle => [HyperFixtureFactory::siteLinkPayload($site)]]);
    $content->pruneDeletedSiteUid($site->uid);
    expect(sitePruneLinkValue($second->id, $field->handle))->toBeNull();
});

it('prunes a site on a retried delete after a listener cancelled the first attempt', function() {
    $sites = HyperFixtureFactory::ensureSites(3);
    $site = $sites[2];
    $field = HyperFixtureFactory::hyperFieldWithLinkTypes([HyperFixtureFactory::linkTypeConfig(SiteLink::class)]);
    $section = HyperFixtureFactory::entrySection($field);

    // A listener registered after Hyper's cancels the delete once Hyper has already pruned the site.
    $cancel = static function(DeleteSiteEvent $event): void {
        $event->isValid = false;
    };
    Event::on(Sites::class, Sites::EVENT_BEFORE_DELETE_SITE, $cancel);

    try {
        expect(Craft::$app->getSites()->deleteSite($site))->toBeFalse();
    } finally {
        Event::off(Sites::class, Sites::EVENT_BEFORE_DELETE_SITE, $cancel);
    }

    // The site still exists, so an editor links to it before the delete is retried in the same process.
    $entry = HyperFixtureFactory::plainEntry($section, 'Linked after cancel', [$field->handle => [HyperFixtureFactory::siteLinkPayload($site)]]);
    expect(sitePruneLinkValue($entry->id, $field->handle))->toBe($site->uid);

    expect(Craft::$app->getSites()->deleteSite($site))->toBeTrue();
    expect(sitePruneLinkValue($entry->id, $field->handle))->toBeNull();
});
