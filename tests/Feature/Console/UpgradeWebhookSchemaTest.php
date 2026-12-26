<?php

declare(strict_types=1);

use App\Console\Commands\UpgradeCommand;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * A database migrated with an older outbound beta keeps the old webhook columns (the same
 * create migrations count as applied). The upgrade must stop when outbound:check finds
 * the obsolete schema and tell the operator how to proceed.
 */

test('the upgrade stops on a webhook schema from an older outbound beta', function (): void {
    Schema::table('webhook_deliveries', function (Blueprint $table): void {
        $table->dropIndex(['organisation_id', 'subject_public_id']);
        $table->dropIndex(['subject_public_id']);
        $table->dropColumn('subject_public_id');
    });
    Schema::table('webhook_delivery_attempts', function (Blueprint $table): void {
        $table->text('response_excerpt')->nullable();
    });

    // MySQL and MariaDB commit the fixture's DDL. Discard Laravel's stale test transaction level.
    $connection = DB::connection();

    if (! $connection->getPdo()->inTransaction()) {
        $connection->rollBack();
    }

    $this->artisan(UpgradeCommand::class, ['--force' => true, '--no-migrate' => true])
        ->expectsOutputToContain('webhook_deliveries.subject_public_id is missing')
        ->expectsOutputToContain('response_excerpt was dropped; see UPGRADING.md#upgrading-from-a-beta')
        ->assertFailed();
});
