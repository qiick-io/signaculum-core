<?php

declare(strict_types=1);

use App\Jobs\SyncLdapUsersJob;
use App\Models\EmailLoginCode;
use App\Models\OrganisationInvitation;
use App\Models\PushedAuthorizationRequest;
use App\Services\InstanceHealthService;
use App\Services\SettingsRepositoryService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * Prune activity log rows older than Settings → General → activity retention (days).
 * Reads the setting at run time so a mid-day change applies on the next clean.
 */
Schedule::call(fn () => Artisan::call('activitylog:clean', [
    '--days' => app(SettingsRepositoryService::class)->activityRetentionDays(),
    '--force' => true,
]))->name('activitylog:clean')->dailyAt('03:00')->timezone('UTC')->withoutOverlapping()->onOneServer();

Schedule::command('model:prune', [
    '--model' => [EmailLoginCode::class, PushedAuthorizationRequest::class],
])->daily();

// Keep expired invitations available to resend, but forget any undelivered token.
Schedule::call(fn () => OrganisationInvitation::query()
    ->where('expires_at', '<=', now())
    ->whereNotNull('delivery_encryption')
    ->update(['delivery_secret' => null, 'delivery_encryption' => null]))
    ->name('organisations:forget-expired-invitation-delivery')->daily()->withoutOverlapping()->onOneServer();

// OAuth tokens and codes (PurgeOAuthTokensCommand): revoked and expired families go once the
// retention (`--hours`, 168 by default) has passed and no token of the family is usable.
Schedule::command('passport:purge')->daily()->withoutOverlapping()->onOneServer();

// qiick/laravel-api-keys: one notice per key and expiry, claimed under a lease (api-keys.expiry.*).
Schedule::command('api-keys:notify-expiring')->daily();

/*
 * LDAP read-only sync (#77). The job no-ops when disabled or when the configured
 * interval since last_synced_at has not elapsed.
 */
Schedule::job(new SyncLdapUsersJob)->everyMinute()->name('ldap:sync');

// qiick/laravel-outbound: a first attempt goes out from SendWebhookDeliveriesJob right after
// the event; this run sends the retries (due by `next_attempt_at`, so they survive a queue
// loss) and anything a lost job left behind. Once a minute, on one server: no polling cost.
// The package schedules `outbound:prune-deliveries` itself (outbound.webhooks.schedule).
Schedule::command('outbound:work-deliveries')->everyMinute()->withoutOverlapping()->onOneServer();

// Resumable user erasure (#220): retries cases a failed step or a crashed worker left open.
Schedule::command('signaculum:resume-erasures')->hourly()->withoutOverlapping()->onOneServer();
Schedule::call(fn () => InstanceHealthService::recordSchedulerHeartbeat())->everyMinute()->name('instance-health:scheduler-heartbeat');
