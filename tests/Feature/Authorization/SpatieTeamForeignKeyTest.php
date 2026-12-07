<?php

declare(strict_types=1);

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Fleet alignment: Spatie's team column is organisation_id and platform assignments use a reserved team while membership roles remain authoritative.
 */
test('Spatie team_foreign_key is organisation_id and teams are enabled', function (): void {
    expect(config('permission.teams'))->toBeTrue()
        ->and(config('permission.column_names.team_foreign_key'))->toBe('organisation_id');
});

test('the database rejects duplicate global role names in the same guard', function (): void {
    $roles = DB::table(config()->string('permission.table_names.roles'));
    $role = ['name' => 'global-role', 'guard_name' => 'web', 'organisation_id' => null];
    $roles->insert($role + ['public_id' => (string) Str::uuid()]);

    expect(fn () => $roles->insert($role + ['public_id' => (string) Str::uuid()]))
        ->toThrow(UniqueConstraintViolationException::class);
});
