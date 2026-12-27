<?php

declare(strict_types=1);

use App\Actions\EraseActivityAction;
use App\Actions\PurgeActivityLogAction;
use App\Jobs\SyncLdapUsersJob;
use App\Models\EmailLoginCode;
use App\Models\OrganisationInvitation;
use App\Models\PushedAuthorizationRequest;
use App\Services\InstanceHealthService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Activity log retention: qiick/laravel-audit's purge with the policy of Settings → General. The
// package's own schedule is off (config/audit.php), so that the action can record each result.
// The package bounds each run (`audit.prune`), because it holds the scheduler process.
// The overlap lock expires after 10 minutes, well past the longest run, in case a run is killed.
Schedule::call(fn () => app(PurgeActivityLogAction::class)->execute())
    ->name('activity:purge')->dailyAt('03:00')->timezone('UTC')->withoutOverlapping(10)->onOneServer();

Schedule::command('model:prune', [
    '--model' => [EmailLoginCode::class, PushedAuthorizationRequest::class],
])->daily();

// Expired password reset tokens: each row holds an email address.
Schedule::command('auth:clear-resets')->daily()->withoutOverlapping()->onOneServer();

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
// loss) and anything a lost job left behind. Every five seconds, as the package README
// schedules it, so a backlog is not capped at two deliveries a minute per endpoint.
// Laravel 13 `schedule:run` stays alive until the end of the minute and runs these
// sub-minute tasks. `runInBackground()` keeps a slow run from delaying the next tick.
// After a deploy, `schedule:interrupt` stops a `schedule:run` that is still using the previous code.
// The package schedules `outbound:prune-deliveries` itself (outbound.webhooks.schedule).
Schedule::command('outbound:work-deliveries --limit=200 --max-seconds=60')
    ->everyFiveSeconds()
    ->withoutOverlapping(5)
    ->onOneServer()
    ->runInBackground();

// Resumable user erasure (#220): retries cases a failed step or a crashed worker left open.
Schedule::command('signaculum:resume-erasures')->hourly()->withoutOverlapping()->onOneServer();
// Finishes those erasures in activity that was under legal hold, once the hold has ended.
Schedule::call(fn () => app(EraseActivityAction::class)->resume())
    ->name('activity:resume-held-erasures')->daily()->withoutOverlapping()->onOneServer();
Schedule::call(fn () => InstanceHealthService::recordSchedulerHeartbeat())->everyMinute()->name('instance-health:scheduler-heartbeat');

// qiick/excubia-core: the installation checks itself once a day. A finding of high severity makes
// the task fail, so Laravel writes it to the log. It asks public registries about package names
// and versions only (docs/privacy.md); it sends nothing to an Excubia app by itself.
Schedule::command('excubia:check')->dailyAt('04:30')->timezone('UTC')->withoutOverlapping(30)->onOneServer();
