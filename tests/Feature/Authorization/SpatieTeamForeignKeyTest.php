<?php

declare(strict_types=1);

/**
 * Fleet alignment: Spatie's team column is organisation_id and platform assignments use a reserved team while membership roles remain authoritative.
 */
test('Spatie team_foreign_key is organisation_id and teams are enabled', function (): void {
    expect(config('permission.teams'))->toBeTrue()
        ->and(config('permission.column_names.team_foreign_key'))->toBe('organisation_id');
});
