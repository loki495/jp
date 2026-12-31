<?php

declare(strict_types=1);

use NunoMaduro\Essentials\Configurables;

return [
    Configurables\AggressivePrefetching::class => true,
    Configurables\AutomaticallyEagerLoadRelationships::class => true,
    Configurables\FakeSleep::class => true,
    // The scheme is forced in AppServiceProvider (skipped in tests, so forwarded-header trust stays observable).
    Configurables\ForceScheme::class => false,
    Configurables\ImmutableDates::class => true,
    Configurables\PreventStrayRequests::class => true,
    Configurables\ProhibitDestructiveCommands::class => true,
    Configurables\SetDefaultPassword::class => true,
    Configurables\ShouldBeStrict::class => true,
    Configurables\Unguard::class => false,
];
