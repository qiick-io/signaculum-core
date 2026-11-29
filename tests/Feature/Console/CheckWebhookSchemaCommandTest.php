<?php

declare(strict_types=1);

use App\Console\Commands\UpgradeCommand;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A database migrated with an outbound beta before 0.2.0-beta.4 keeps the old webhook columns
 * (the same create migrations count as applied), and outbound:check sees only the tables: the
 * deploy must stop with the reset instructions instead of going green.
 */

test('the webhook schema check passes on the current schema', function (): void {
    $this->artisan('signaculum:check-webhook-schema')->assertSuccessful();
});

test('the upgrade stops on a webhook schema from an older outbound beta', function (): void {
    Schema::table('webhook_deliveries', function (Blueprint $table): void {
        $table->dropIndex(['subject_public_id']);
        $table->dropColumn('subject_public_id');
    });
    Schema::table('webhook_delivery_attempts', function (Blueprint $table): void {
        $table->text('response_excerpt')->nullable();
    });

    $this->artisan('outbound:check')->assertSuccessful();

    $this->artisan(UpgradeCommand::class, ['--force' => true, '--no-migrate' => true])
        ->expectsOutputToContain('webhook_deliveries.subject_public_id is missing.')
        ->expectsOutputToContain('webhook_delivery_attempts.response_excerpt still exists.')
        ->expectsOutputToContain('migrate:fresh --seed')
        ->assertFailed();
});
