<?php

use craft\elements\User;
use Tests\Support\CpActionRequest;
use Tests\Support\Fixtures\HyperFixtureFactory as F;
use verbb\hyper\links\Url;

/**
 * Render a Hyper field's CP input and return the visible URL input values, split into
 * saved link blocks and the Add-link type templates.
 */
function hyperUrlDefaultInputValues(Url $url, array $links): array
{
    $field = F::hyperFieldWithLinkTypes([F::linkTypeConfig($url)], ['multipleLinks' => true]);
    $owner = F::plainEntry(F::entrySection($field), 'URL default owner', [$field->handle => $links]);

    $html = CpActionRequest::asUser(User::find()->admin()->one(), function() use ($field, $owner) {
        $view = Craft::$app->getView();
        $namespace = $view->getNamespace();
        $view->setNamespace('fields');

        try {
            return $field->getInputHtml($owner->getFieldValue($field->handle), $owner);
        } finally {
            $view->setNamespace($namespace);
        }
    });

    expect($html)->not->toContain('Link fields unavailable');

    $dom = new DOMDocument();
    @$dom->loadHTML($html);
    $xpath = new DOMXPath($dom);
    $values = fn(string $scope) => array_map(
        fn(DOMElement $input) => $input->getAttribute('value'),
        iterator_to_array($xpath->query($scope . '//input[@type="text" and contains(@name, "[linkValue]")]')),
    );

    return [
        'links' => $values('//*[@data-hyper-links]'),
        'templates' => $values('//*[@data-hyper-link-templates]'),
    ];
}

it('prefills the URL default only for new links', function() {
    $url = new Url(['defaultLinkValue' => 'https://example.test/default']);

    $values = hyperUrlDefaultInputValues($url, [
        F::urlLinkPayload('https://example.test/authored', 'Authored'),
        ['handle' => 'url', 'linkText' => 'Label only', 'newWindow' => false],
    ]);

    expect($values['links'])->toBe(['https://example.test/authored', '']);
    expect($values['templates'])->toBe(['https://example.test/default']);
});

it('keeps showing a fixed URL on saved links without a stored URL', function() {
    $url = new Url(['defaultLinkValue' => 'https://example.test/fixed', 'fixedLinkValue' => true]);

    $values = hyperUrlDefaultInputValues($url, [
        ['handle' => 'url', 'linkText' => 'Label only', 'newWindow' => false],
    ]);

    expect($values['links'])->toBe(['https://example.test/fixed']);
    expect($values['templates'])->toBe(['https://example.test/fixed']);
});
