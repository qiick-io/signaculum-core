<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\Role;
use Database\Seeders\DatabaseSeeder;

test('the database seeder creates every built-in role with a public id', function () {
    $this->seed(DatabaseSeeder::class);

    expect(Role::query()->count())->toBe(count(RoleEnum::cases()))
        ->and(Role::query()->whereNull('public_id')->exists())->toBeFalse();
});
