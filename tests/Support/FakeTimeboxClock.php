<?php

declare(strict_types=1);

namespace Tests\Support {
    use Carbon\CarbonInterval;
    use Illuminate\Support\Sleep;

    /**
     * A clock for Laravel's Timebox that only a faked sleep moves, so nested timeboxes add up as
     * they do in production without any real waiting.
     */
    final class FakeTimeboxClock
    {
        public static ?self $current = null;

        public float $seconds = 0.0;

        public static function start(): self
        {
            $clock = self::$current = new self;

            Sleep::fake();
            Sleep::whenFakingSleep(static function (CarbonInterval $duration) use ($clock): void {
                $clock->seconds += $duration->totalSeconds;
            });

            return $clock;
        }

        public static function stop(): void
        {
            self::$current = null;
        }
    }
}

namespace Illuminate\Support {
    use Tests\Support\FakeTimeboxClock;

    /** Timebox calls `microtime()` unqualified, so PHP finds this one first. */
    function microtime(bool $asFloat = false): string|float
    {
        return FakeTimeboxClock::$current->seconds ?? \microtime($asFloat);
    }
}
