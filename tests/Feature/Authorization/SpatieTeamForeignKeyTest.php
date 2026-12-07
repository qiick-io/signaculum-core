<?php

declare(strict_types=1);

use App\Models\Role;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Exceptions\RoleAlreadyExists;

/**
 * Fleet alignment: Spatie's team column is organisation_id and platform assignments use a reserved team while membership roles remain authoritative.
 */
test('Spatie team_foreign_key is organisation_id and teams are enabled', function (): void {
    expect(config('permission.teams'))->toBeTrue()
        ->and(config('permission.column_names.team_foreign_key'))->toBe('organisation_id');
});

test('duplicate global role names are refused in the same guard', function (): void {
    $roles = DB::table(config()->string('permission.table_names.roles'));
    $role = ['name' => 'global-role', 'guard_name' => 'web', 'organisation_id' => null];
    $roles->insert($role + ['public_id' => (string) Str::uuid()]);

    $connection = $roles->getConnection();

    // MariaDB uses the package write guard because it has no functional index.
    if ($connection instanceof MySqlConnection && $connection->isMaria()) {
        expect(fn () => Role::create($role))->toThrow(RoleAlreadyExists::class);

        return;
    }

    expect(fn () => $roles->insert($role + ['public_id' => (string) Str::uuid()]))
        ->toThrow(UniqueConstraintViolationException::class);
});
