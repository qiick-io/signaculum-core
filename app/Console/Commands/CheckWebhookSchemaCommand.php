<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Qiick\Outbound\Models\WebhookDelivery;
use Qiick\Outbound\Models\WebhookDeliveryAttempt;

/**
 * Refuses a webhook schema older than qiick/laravel-outbound 0.2.0-beta.4. The package changed
 * its `create_` migrations before 1.0, so a database migrated with an earlier beta keeps the
 * same migration names as applied and `migrate` adds nothing; `outbound:check` only checks that
 * the tables exist. The dispatcher writes `subject_public_id` and the worker leases with
 * `claimed_triggered_by`, so an old schema breaks every event. Run by `signaculum:upgrade` and
 * the Docker entrypoint after `outbound:check`.
 *
 * shortcut: one hard-coded list for the beta.4 cut-over; drop the command once outbound ships a
 * column-level check (or 1.0 freezes its migrations).
 */
#[Signature('signaculum:check-webhook-schema')]
#[Description('Fail when the webhook tables predate qiick/laravel-outbound 0.2.0-beta.4')]
final class CheckWebhookSchemaCommand extends Command
{
    public function handle(): int
    {
        $deliveries = new WebhookDelivery;
        $attempts = new WebhookDeliveryAttempt;
        $deliverySchema = Schema::connection($deliveries->getConnectionName());
        $attemptSchema = Schema::connection($attempts->getConnectionName());
        $problems = [];

        foreach (['subject_public_id', 'claimed_triggered_by'] as $column) {
            if (! $deliverySchema->hasColumn($deliveries->getTable(), $column)) {
                $problems[] = "{$deliveries->getTable()}.{$column} is missing.";
            }
        }

        if ($attemptSchema->hasColumn($attempts->getTable(), 'response_excerpt')) {
            $problems[] = "{$attempts->getTable()}.response_excerpt still exists.";
        }

        if ($problems === []) {
            $this->components->info('Webhook schema is current.');

            return self::SUCCESS;
        }

        foreach ($problems as $problem) {
            $this->components->error($problem);
        }

        $this->line('The webhook tables predate qiick/laravel-outbound 0.2.0-beta.4. Recreate the database (php artisan migrate:fresh --seed) or apply the column changes in the package UPGRADING.md "To 0.2.0-beta.4", then deploy again.');

        return self::FAILURE;
    }
}
