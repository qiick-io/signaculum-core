<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;

/**
 * Local/testing seed: permissions/roles, then the development super-admin when configured.
 * Model events stay on: laravel-access fills `roles.public_id` in a `creating` listener.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        Artisan::call('signaculum:sync-permissions');

        $this->call(CreateSuperAdminSeeder::class);
    }
}
