<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

test('outbound deliveries are worked every five seconds on one server', function (): void {
    $event = collect(app(Schedule::class)->events())
        ->sole(fn (Event $scheduled): bool => str_contains((string) $scheduled->command, 'outbound:work-deliveries'));

    expect($event->command)->toContain('--limit=200')
        ->and($event->command)->toContain('--max-seconds=60')
        ->and($event->repeatSeconds)->toBe(5)
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->onOneServer)->toBeTrue()
        ->and($event->runInBackground)->toBeTrue();
});
