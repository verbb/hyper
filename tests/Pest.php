<?php

declare(strict_types=1);

use Tests\Support\ResetTestDatabase;
use verbb\hyper\Hyper;

uses(Tests\General\TestCase::class)
    ->in('Performance', 'Services');

uses()->beforeEach(function(): void {
    ResetTestDatabase::resetHyperData();

    if (Hyper::$plugin) {
        Hyper::$plugin->getLinkRelations()->resetRequestState();
        Hyper::$plugin->getLinkRelations()->enableRequestPriming = true;
    }

    // A test that fires a queue job's before-event without its after-event mustn't leave a job running.
    \verbb\hyper\helpers\CpInputContext::resetQueueJobs();
})->in('Services', 'Performance', 'Integrations');
