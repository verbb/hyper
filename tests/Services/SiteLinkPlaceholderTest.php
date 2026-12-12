<?php

declare(strict_types=1);

use Tests\Support\Fixtures\HyperFixtureFactory;
use verbb\hyper\links\Site;

it('includes an empty placeholder as the first Site link option', function() {
    $field = HyperFixtureFactory::hyperField();
    $link = new Site();
    $link->field = $field;
    $link->sites = '*';
    $link->enabled = true;

    $options = $link->getSiteOptions();

    expect($options)->not->toBeEmpty();
    expect($options[0]['value'])->toBe('');
    expect($options[0]['label'])->toBe(Craft::t('hyper', 'Select a site'));

    $siteValues = array_column(array_slice($options, 1), 'value');
    expect($siteValues)->not->toContain('');
});

it('keeps an unset Site linkValue empty when the placeholder is selected', function() {
    $field = HyperFixtureFactory::hyperField();
    $link = new Site();
    $link->field = $field;
    $link->linkValue = null;

    expect($link->getLinkSite())->toBeNull();
    expect($link->getLinkUrl())->toBeNull();
});

it('lists every site in the link type settings once only some are allowed', function() {
    [$allowed, $other] = HyperFixtureFactory::ensureSites(2);
    $type = new Site(['sites' => [$allowed->uid]]);
    $type->field = HyperFixtureFactory::hyperField();

    $view = Craft::$app->getView();
    $mode = $view->getTemplateMode();
    $view->setTemplateMode(craft\web\View::TEMPLATE_MODE_CP);

    try {
        $html = $type->getSettingsHtml();
    } finally {
        $view->setTemplateMode($mode);
    }

    preg_match_all('/<input[^>]*type="checkbox"[^>]*>/', $html, $inputs);
    $checked = [];

    foreach ($inputs[0] as $input) {
        preg_match('/value="([^"]*)"/', $input, $value);
        $checked[$value[1] ?? ''] = (bool)preg_match('/\schecked(\s|=|>)/', $input);
    }

    // The placeholder belongs to the author's dropdown, which keeps to the allowed sites.
    expect($checked)->toHaveKeys([$allowed->uid, $other->uid])
        ->not->toHaveKey('');
    expect($checked[$allowed->uid])->toBeTrue()
        ->and($checked[$other->uid])->toBeFalse()
        ->and(array_column($type->getSiteOptions(), 'value'))->toBe(['', $allowed->uid]);
});
