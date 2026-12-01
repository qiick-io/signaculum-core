<?php

declare(strict_types=1);

use App\Console\Commands\UpgradeCommand;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A database migrated with an older outbound beta keeps the old webhook columns (the same
 * create migrations count as applied). Since 0.2.0-beta.5 outbound:check compares the columns,
 * and the deploy must stop on it with the reset instructions instead of going green.
 */

test('the upgrade stops on a webhook schema from an older outbound beta', function (): void {
    Schema::table('webhook_deliveries', function (Blueprint $table): void {
        $table->dropIndex(['subject_public_id']);
        $table->dropColumn('subject_public_id');
    });
    Schema::table('webhook_delivery_attempts', function (Blueprint $table): void {
        $table->text('response_excerpt')->nullable();
    });

    $this->artisan(UpgradeCommand::class, ['--force' => true, '--no-migrate' => true])
        ->expectsOutputToContain('subject_public_id')
        ->expectsOutputToContain('response_excerpt was dropped; recreate the database (migrate:fresh)')
        ->assertFailed();
});
