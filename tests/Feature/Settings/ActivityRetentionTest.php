<?php

declare(strict_types=1);

use App\Actions\PurgeActivityLogAction;
use App\Enums\ActivityEventEnum;
use App\Models\User;
use App\Services\ActivityRetentionService;
use App\Services\SettingsRepositoryService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Qiick\Audit\Audit;
use Qiick\Audit\Models\Activity;

uses(WithConsoleEvents::class);

/**
 * Activity log retention (Settings → General): the saved policy, its limits, and the purge of
 * qiick/laravel-audit that applies it.
 */
beforeEach(function (): void {
    // The package defaults, also when a developer's own .env keeps the visitor details.
    config(['audit.retention' => []]);
    // The purge requires a cache store with shared locks, as in production.
    config(['cache.default' => 'database']);
});

/** Review the evidence produced when a fixture seals imported historical activity. */
function reviewRetentionFixtureInitialisations(): void
{
    $exitCode = Artisan::call('audit:verify', ['--json' => true]);
    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($report['breaks'])->toBe([])->and($report['reviews'])->toBe([]);

    if ($exitCode === 0) {
        return;
    }

    expect($exitCode)->toBe(2);
    $reviewer = User::factory()->createQuietly();

    foreach ($report['initialisations'] as $records) {
        foreach ($records as $record) {
            if (! $record['is_acknowledged']) {
                Audit::acknowledgeChainInitialisation($record['organisation_id'], $record['sequence'], 'Compared with the historical activity fixture.', $reviewer);
            }
        }
    }
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function retentionPayload(array $overrides = []): array
{
    return [
        'app_name' => 'Acme ID', 'description' => '', 'report_bug_url' => '',
        'activity_keep_latest' => 500, 'activity_retention_days' => 400, 'activity_max_rows' => 20000,
        ...$overrides,
    ];
}

/** The logging action always stamps the current time, so the age is set afterwards. */
function agedActivity(string $logName, int $ageInDays): void
{
    activity($logName)->log("{$logName}-{$ageInDays}");
    DB::table('activity_log')->where('description', "{$logName}-{$ageInDays}")->update(['created_at' => now('UTC')->subDays($ageInDays)]);
}

it('saves the policy and records each change with its value', function (): void {
    $admin = instanceAdmin();

    $this->actingAs($admin)->put(route('instance.update'), retentionPayload())
        ->assertSessionHasNoErrors()->assertRedirect(route('instance.edit'));

    $settings = app(SettingsRepositoryService::class);
    expect($settings->activityKeepLatest())->toBe(500)
        ->and($settings->activityRetentionDays())->toBe(400)
        ->and($settings->activityMaxRows())->toBe(20000);

    $change = Activity::query()->where('log_name', 'settings')->where('properties->setting->key', 'activity_max_rows')->sole();
    expect($change->causer_id)->toBe((string) $admin->id)
        ->and($change->attribute_changes['old']['activity_max_rows'])->toBeNull()
        ->and($change->attribute_changes['attributes']['activity_max_rows'])->toBe(20000);

    $this->put(route('instance.update'), retentionPayload(['activity_keep_latest' => 0, 'activity_max_rows' => '']))
        ->assertSessionHasNoErrors();
    expect($settings->activityKeepLatest())->toBe(0)->and($settings->activityMaxRows())->toBeNull();
});

it('refuses values outside the bounds of the package', function (string $field, mixed $value): void {
    $this->actingAs(instanceAdmin())->put(route('instance.update'), retentionPayload([$field => $value]))
        ->assertSessionHasErrors([$field]);
})->with([
    ['activity_keep_latest', -1],
    ['activity_keep_latest', ''],
    ['activity_retention_days', 364],
    ['activity_retention_days', 365001],
    ['activity_max_rows', 0],
]);

it('refuses a user who is not an instance admin', function (): void {
    $this->actingAs(User::factory()->create())->put(route('instance.update'), retentionPayload())->assertForbidden();

    expect(app(SettingsRepositoryService::class)->activityRetentionDays())->toBe(365);
});

it('purges with the saved policy: maximum age, newest entries, security minimum and legal holds', function (?string $command): void {
    app(SettingsRepositoryService::class)->save(['activity_retention_days' => 500, 'activity_keep_latest' => 1]);
    DB::table('activity_log')->delete();

    foreach (['default' => [1, 400, 501, 900], 'agents' => [600, 700], 'auth' => [1, 600, 731]] as $logName => $ages) {
        foreach ($ages as $age) {
            agedActivity($logName, $age);
        }
    }
    agedActivity('default', 800);
    DB::table('activity_log')->where('description', 'default-800')->update(['retain_until' => now('UTC')->addDay()]);

    $command === null ? app(PurgeActivityLogAction::class)->execute() : $this->artisan($command)->assertSuccessful();

    expect(Activity::query()->whereNull('event')->orderBy('description')->pluck('description')->all())
        ->toBe(['agents-600', 'auth-1', 'auth-600', 'default-1', 'default-400', 'default-800']);

    if ($command === null) {
        expect(Activity::query()->where('event', ActivityEventEnum::ActivityPurged->value)->sole()->properties['deleted_rows'])->toBe(4);
    }
})->with(['scheduled' => null, 'by hand' => 'audit:prune']);

it('removes the visitor details of expired entries it keeps in every log, never under a legal hold', function (int $maximumAge, int $expiredAge): void {
    app(SettingsRepositoryService::class)->save(['activity_retention_days' => $maximumAge]);
    $signIn = function (string $description, int $ageInDays, string $logName = 'auth', array $identity = ['identifier_hash' => 'pseudonym']): void {
        activity($logName)->event('failed')->withProperties([...$identity, 'reason' => 'kept'])->log($description);
        $entry = DB::table('activity_log')->where('description', $description);
        $properties = [...json_decode((string) $entry->value('properties'), true), 'ip' => '203.0.113.5', 'user_agent' => 'Browser'];
        $entry->update(['properties' => json_encode($properties), 'created_at' => now('UTC')->subDays($ageInDays)]);
    };
    $signIn('expired', $expiredAge);
    $signIn('expired with the typed email', $expiredAge, identity: ['identifier' => 'typed@example.test']);
    $signIn('held', $expiredAge);
    $signIn('hold ended', $expiredAge);
    $signIn('within the age', $expiredAge - 2);
    $signIn('other log', $expiredAge, 'default');
    DB::table('activity_log')->where('description', 'held')->update(['retain_until' => now('UTC')->addDay()]);
    DB::table('activity_log')->where('description', 'hold ended')->update(['retain_until' => now('UTC')->subDay()]);
    $this->artisan('audit:seal')->assertSuccessful();
    reviewRetentionFixtureInitialisations();
    $context = fn (string $description): array => array_values(array_intersect(
        ['ip', 'user_agent', 'identifier', 'identifier_hash', 'reason'],
        Activity::query()->where('description', $description)->sole()->properties->keys()->all(),
    ));

    app(PurgeActivityLogAction::class)->execute();

    expect($context('expired'))->toBe(['reason'])
        ->and($context('expired with the typed email'))->toBe(['reason'])
        ->and($context('hold ended'))->toBe(['reason'])
        ->and($context('held'))->toBe(['ip', 'user_agent', 'identifier_hash', 'reason'])
        ->and($context('within the age'))->toBe(['ip', 'user_agent', 'identifier_hash', 'reason'])
        ->and($context('other log'))->toBe(['reason'])
        ->and(app(ActivityRetentionService::class)->lastPurge())->toMatchArray(['isSuccessful' => true, 'deletedRows' => 0, 'clearedRows' => 4, 'clearedInvitationRows' => 0, 'hasRemainingWork' => false]);

    // Nothing is left to clear, and the audit chain accepts the change.
    $erasureRecords = fn (): int => DB::table('activity_log')->where('is_erasure_record', true)->count();
    expect($erasureRecords())->toBe(1);
    app(PurgeActivityLogAction::class)->execute();
    expect($erasureRecords())->toBe(1);
    $this->travel(10)->minutes();
    $this->artisan('audit:seal')->assertSuccessful();

    reviewRetentionFixtureInitialisations();
    $this->artisan('audit:verify')->assertSuccessful();
})->with(['security minimum' => [365, 731], 'longer maximum age' => [1000, 1001]]);

it('keeps the visitor details of old entries only when AUDIT_KEEP_VISITOR_DETAILS is true', function (?string $value, array $remaining): void {
    $environment = Env::getRepository();
    // A developer's own .env may set the variable.
    $value === null ? $environment->clear('AUDIT_KEEP_VISITOR_DETAILS') : $environment->set('AUDIT_KEEP_VISITOR_DETAILS', $value);

    try {
        config(['audit.retention' => (require config_path('audit.php'))['retention']]);
    } finally {
        $environment->clear('AUDIT_KEEP_VISITOR_DETAILS');
    }
    activity('auth')->log('old entry');
    DB::table('activity_log')->where('description', 'old entry')->update(['created_at' => now('UTC')->subDays(731)]);
    DB::table('activity_log')->where('description', 'old entry')->update(['properties' => json_encode([
        'ip' => '192.0.2.1', 'user_agent' => 'Browser', 'identifier' => 'typed-name', 'reason' => 'kept',
    ])]);

    app(PurgeActivityLogAction::class)->execute();

    $properties = DB::table('activity_log')->where('description', 'old entry')->value('properties');
    expect(array_keys(json_decode((string) $properties, true)))->toEqualCanonicalizing($remaining);
})->with([
    'unset' => [null, ['reason']],
    'false' => ['false', ['reason']],
    'true' => ['true', ['ip', 'user_agent', 'identifier', 'reason']],
]);

it('clears the invited email of expired invitations it keeps, never under a legal hold', function (): void {
    foreach (['created' => 731, 'resent' => 731, 'revoked' => 1100, 'held' => 1100, 'recent' => 729] as $description => $ageInDays) {
        $event = in_array($description, ['held', 'recent'], true) ? 'created' : $description;
        activity('organisations')->event("organisation_invitation_{$event}")
            ->withProperties(['invitation_id' => 'kept', 'email' => 'invited@example.test'])->log($description);
        DB::table('activity_log')->where('description', $description)->update([
            'created_at' => now('UTC')->subDays($ageInDays),
            'retain_until' => $description === 'held' ? now('UTC')->addDay() : null,
        ]);
    }
    $this->artisan('audit:seal')->assertSuccessful();
    reviewRetentionFixtureInitialisations();

    app(PurgeActivityLogAction::class)->execute();

    $entries = Activity::query()->where('log_name', 'organisations')->get();
    expect($entries->filter(fn (Activity $entry): bool => $entry->properties->has('email'))->pluck('description')->sort()->values()->all())->toBe(['held', 'recent'])
        ->and($entries->every(fn (Activity $entry): bool => $entry->properties->get('invitation_id') === 'kept'))->toBeTrue()
        ->and($entries)->toHaveCount(5)
        ->and(app(ActivityRetentionService::class)->lastPurge())->toMatchArray(['clearedRows' => 0, 'clearedInvitationRows' => 3]);
    $this->artisan('audit:verify')->assertSuccessful();
});

it('leaves the rest of the expired sign-ins to the next run', function (): void {
    config(['audit.prune.max_rows_per_run' => 1]);
    foreach ([800, 801] as $age) {
        activity('auth')->withProperties(['identifier_hash' => 'pseudonym'])->log("auth-{$age}");
        DB::table('activity_log')->where('description', "auth-{$age}")->update(['created_at' => now('UTC')->subDays($age)]);
    }
    $identified = fn (): int => Activity::query()->where('properties->identifier_hash', 'pseudonym')->count();

    app(PurgeActivityLogAction::class)->execute();
    expect($identified())->toBe(1)
        ->and(app(ActivityRetentionService::class)->lastPurge())->toMatchArray(['isSuccessful' => true, 'hasRemainingWork' => true]);

    app(PurgeActivityLogAction::class)->execute();
    expect($identified())->toBe(0)
        ->and(app(ActivityRetentionService::class)->lastPurge())->toMatchArray(['isSuccessful' => true, 'hasRemainingWork' => false]);
});

it('gives the package the saved limits without raising its minimum ages', function (): void {
    app(SettingsRepositoryService::class)->save(['activity_retention_days' => 500, 'activity_keep_latest' => 20, 'activity_max_rows' => 300]);

    app(ActivityRetentionService::class)->applyPolicy();

    // The live purge refuses an entry limit inside the transaction of this test.
    expect(Audit::retentionPolicy())->toMatchObject(['keepLatest' => 20, 'minimumAgeDays' => 365, 'maxAgeDays' => 500, 'totalMaxRows' => 300])
        ->and(Audit::retentionPolicy('auth'))->toMatchObject(['minimumAgeDays' => 730, 'maxAgeDays' => 730]);
});

it('keeps the email of entries that are not invitations', function (): void {
    activity('default')->event('updated')->withProperties(['email' => 'someone@example.test'])->log('not an invitation');
    DB::table('activity_log')->where('description', 'not an invitation')->update(['created_at' => now('UTC')->subDays(800)]);

    app(PurgeActivityLogAction::class)->execute();

    expect(Activity::query()->where('description', 'not an invitation')->sole()->properties->get('email'))->toBe('someone@example.test');
});

it('purges healthy chains, records a failure and throws when a chain failed verification', function (): void {
    app(SettingsRepositoryService::class)->save(['activity_keep_latest' => 0]);
    DB::table('activity_log')->delete();
    $damagedOrganisationId = (string) Str::uuid();
    agedActivity('default', 800);
    activity('default')->tap(Audit::inOrganisation($damagedOrganisationId))->log('damaged-800');
    DB::table('activity_log')->where('description', 'damaged-800')->update(['created_at' => now('UTC')->subDays(800)]);
    DB::table('audit_chain_evidence')->insert([
        'activity_table' => 'activity_log', 'chain_partition' => $damagedOrganisationId, 'first_position' => 1, 'last_position' => 1,
        'content_hash' => 'damaged', 'created_at' => now('UTC'), 'kind' => 'historical-break', 'digest' => 'damaged',
    ]);

    expect(fn () => app(PurgeActivityLogAction::class)->execute())->toThrow(RuntimeException::class, "skipped audit chains that failed verification or await review: {$damagedOrganisationId}");

    // The healthy instance chain is purged; the damaged chain keeps its rows for investigation.
    expect(Activity::query()->whereNull('event')->pluck('description')->all())->toBe(['damaged-800'])
        ->and(Activity::query()->where('event', ActivityEventEnum::ActivityPurged->value)->sole()->properties['is_successful'])->toBeFalse();
});

it('throws the failure of the purge when neither its outcome nor that failure can be written', function (): void {
    config(['cache.default' => 'array']);
    Activity::creating(fn () => throw new RuntimeException('activity log unavailable'));
    Log::shouldReceive('error')->once()->andThrow(new RuntimeException('application log unavailable'));

    expect(fn () => app(PurgeActivityLogAction::class)->execute())->toThrow(InvalidArgumentException::class, 'array cache store');
});

it('shows the limits, the readiness and the result of the scheduled purge', function (): void {
    $this->actingAs(instanceAdmin());

    $this->get(route('instance.edit'))->assertInertia(fn (Assert $page) => $page
        ->where('instance.activity_keep_latest', 10000)
        ->where('instance.activity_retention_days', 365)
        ->where('instance.activity_max_rows', null)
        ->where('activityRetention', [
            'minimumAgeDays' => 365,
            'securityMinimumAgeDays' => 730,
            'securityLogNames' => ['auth', 'security', 'access', 'api-keys'],
            'lastPurge' => null,
        ])
        ->missing('activityRetentionReadiness')
        ->loadDeferredProps(fn (Assert $deferred) => $deferred->where('activityRetentionReadiness', ['isReady' => true, 'message' => ''])));

    $purge = collect(app(Schedule::class)->events())->sole(fn ($event): bool => $event->description === 'activity:purge');
    expect($purge->expression)->toBe('0 3 * * *')
        ->and($purge->timezone)->toBe('UTC')
        ->and($purge->onOneServer)->toBeTrue()
        ->and($purge->withoutOverlapping)->toBeTrue()
        ->and($purge->expiresAt)->toBe(10)
        // One purge only: the package's own schedule stays off.
        ->and(collect(app(Schedule::class)->events())->contains(fn ($event): bool => str_contains((string) $event->command, 'audit:prune')))->toBeFalse();

    // More expired entries than one run may delete.
    app(SettingsRepositoryService::class)->save(['activity_keep_latest' => 0]);
    config(['audit.prune.max_rows_per_run' => 1]);
    agedActivity('default', 400);
    agedActivity('default', 401);
    $purge->run(app());

    $this->get(route('instance.edit'))->assertInertia(fn (Assert $page) => $page
        ->where('activityRetention.lastPurge.isSuccessful', true)
        ->where('activityRetention.lastPurge.deletedRows', 1)
        ->where('activityRetention.lastPurge.isOverLimit', false)
        ->where('activityRetention.lastPurge.hasRemainingWork', true));

    config(['cache.default' => 'array']);
    expect(fn () => app(PurgeActivityLogAction::class)->execute())->toThrow(InvalidArgumentException::class);

    $this->get(route('instance.edit'))->assertInertia(fn (Assert $page) => $page
        ->where('activityRetention.lastPurge.isSuccessful', false)
        ->where('activityRetention.lastPurge.deletedRows', null)
        ->loadDeferredProps(fn (Assert $deferred) => $deferred
            ->where('activityRetentionReadiness.isReady', false)
            ->where('activityRetentionReadiness.message', fn (string $message): bool => str_contains($message, 'CACHE_STORE'))));
});
