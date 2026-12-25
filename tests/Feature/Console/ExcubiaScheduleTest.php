<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;

it('checks the installation once a day and sends nothing to an excubia app by default', function (): void {
    $commands = collect(app(Schedule::class)->events());
    $check = $commands->sole(fn ($event): bool => str_contains((string) $event->command, 'excubia:check'));

    expect($check->expression)->toBe('30 4 * * *')
        ->and($check->onOneServer)->toBeTrue()
        ->and($check->withoutOverlapping)->toBeTrue()
        ->and($commands->contains(fn ($event): bool => str_contains((string) $event->command, 'excubia:push')))->toBeFalse();
});
