<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\CreateWebhookAction;
use App\Actions\DeleteWebhookAction;
use App\Actions\UpdateWebhookAction;
use App\Data\ApiKeyData;
use App\Data\WebhookData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\WebhookEventEnum;
use App\Http\Resources\ActivityLogResource;
use App\Models\ApiKey;
use App\Models\Client;
use App\Models\Organisation;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\SignInIdentifierService;
use App\Traits\LogsApplicationActivityTrait;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Qiick\Audit\Audit;
use Qiick\Outbound\Models\WebhookEndpoint;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\ActivityEventLabelsTestTrait;

pest()->use(ActivityEventLabelsTestTrait::class);

beforeEach(function (): void {
    $this->recordActivityEventsForLabelCheck();
});

afterEach(function (): void {
    $this->assertRecordedActivityEventLabels();
});

/**
 * Activity log (S6 / #46): auth events, model changes, settings keys, filters and retention.
 */
function activityAdmin(array $attributes = []): User
{
    return User::factory()->instanceAdmin()->create($attributes);
}

function latestActivity(string $event, ?string $subjectType = null): Activity
{
    return Activity::query()
        ->where('event', $event)
        ->when($subjectType !== null, fn ($query) => $query->where('subject_type', $subjectType))
        ->latest('id')
        ->firstOrFail();
}

it('keeps the activity log behind instance admin', function () {
    $this->get(route('admin.activity-logs.index'))->assertRedirect(route('login'));

    $this->actingAs(User::factory()->create())
        ->get(route('admin.activity-logs.index'))
        ->assertForbidden();
});

it('shows the activity log to instance admins', function () {
    $this->actingAs(activityAdmin())->get(route('admin.activity-logs.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('admin/activity-logs/index')
            ->has('activityLogs.data')
            ->where('logNames', ['default', 'auth', 'settings', 'ldap', 'access'])
            ->where('events', fn ($events) => collect($events)->contains('settings_updated'))
            ->where('auth.canShowActivityLogs', true));
});

it('finds any visible user for the user filter and keeps the picked ones', function (): void {
    $admin = activityAdmin(['first_name' => 'Aaa']);
    User::factory()->count(25)->create(['first_name' => 'Aaa']);
    $late = User::factory()->create(['first_name' => 'Zed', 'last_name' => 'Last_Name']);
    $picked = User::factory()->create(['first_name' => 'Zoe']);
    $options = function (array $query) use ($admin): array {
        $ids = [];
        $this->actingAs($admin)->get(route('admin.activity-logs.index', $query))
            ->assertInertia(function (Assert $page) use (&$ids): void {
                $ids = array_column($page->toArray()['props']['users'], 'id');
            });

        return $ids;
    };

    expect($options([]))->toHaveCount(20)->not->toContain($late->id)
        ->and($options(['user_search' => 'zed last_n']))->toBe([$late->id])
        ->and($options(['user_search' => 'zed%']))->toBe([])
        ->and($options(['user_search' => 'Zed', 'user_ids' => (string) $picked->id]))->toBe([$late->id, $picked->id]);
});

it('filters a whole UTC date without applying a function to the indexed timestamp', function () {
    foreach (['01-14 23:59:59', '01-15 00:00:00', '01-15 23:59:59', '01-16 00:00:00'] as $dateTime) {
        $this->travelTo(Date::parse('2041-'.$dateTime, 'UTC'));
        activity('auth')->log($dateTime);
    }

    $this->actingAs(activityAdmin());
    DB::enableQueryLog();

    try {
        $this->get(route('admin.activity-logs.index', [
            'log_name' => 'auth',
            'date_from' => '2041-01-15',
            'date_to' => '2041-01-15',
        ]))->assertInertia(fn (Assert $page) => $page
            ->has('activityLogs.data', 2)
            ->where('activityLogs.data.0.description', '01-15 23:59:59')
            ->where('activityLogs.data.1.description', '01-15 00:00:00'));

        $dateQueries = collect(DB::getQueryLog())->filter(
            fn (array $statement): bool => str_contains($statement['query'], 'activity_log')
                && in_array('2041-01-16 00:00:00', DB::connection()->prepareBindings($statement['bindings']), true),
        );
        expect($dateQueries)->toHaveCount(2);
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
        $this->travelBack();
    }
});

it('logs user creation and updates with the acting admin and never the password', function () {
    $admin = activityAdmin();

    $this->actingAs($admin)->post(route('admin.users.store'), [
        'first_name' => 'Grace',
        'last_name' => 'Hopper',
        'email' => 'grace@example.com',
        'password' => 'correct-horse-battery',
    ])->assertRedirect(route('admin.users.index'));

    $user = User::query()->where('email', 'grace@example.com')->sole();
    $created = latestActivity('created', $user->getMorphClass());

    expect($created->causer_id)->toBe((string) $admin->id)
        ->and($created->subject_id)->toBe((string) $user->id)
        ->and($created->attribute_changes['attributes']['email'] ?? null)->toBe('grace@example.com')
        ->and($created->attribute_changes['attributes'] ?? [])->not->toHaveKey('password');

    $this->actingAs($admin)->put(route('admin.users.update', $user), [
        'first_name' => 'Grace',
        'last_name' => 'Murray',
        'email' => 'grace@example.com',
        'password' => '',
    ])->assertRedirect(route('admin.users.index'));

    $updated = latestActivity('updated', $user->getMorphClass());

    expect($updated->causer_id)->toBe((string) $admin->id)
        ->and($updated->attribute_changes['attributes']['last_name'] ?? null)->toBe('Murray')
        ->and(json_encode($updated->attribute_changes))->not->toContain('password');
});

it('excludes a password-only change from the activity log', function () {
    $admin = activityAdmin();
    $user = User::factory()->create();

    $this->actingAs($admin);

    $user->update([
        'first_name' => 'Renamed',
        'password' => Hash::make('new-secret-password'),
    ]);

    $activity = latestActivity('updated', $user->getMorphClass());
    $encoded = json_encode($activity->attribute_changes?->toArray() ?? []);

    expect($encoded)->not->toContain('new-secret-password')
        ->and($encoded)->not->toContain('password')
        ->and($activity->attribute_changes['attributes']['first_name'] ?? null)->toBe('Renamed');
});

it('logs logins, logouts and failed logins without the password', function () {
    $user = User::factory()->create(['email' => 'ada@example.com']);

    $this->post(route('login.store'), ['email' => 'ada@example.com', 'password' => 'wrong-password']);

    $failed = latestActivity('failed');

    expect($failed->log_name)->toBe('auth')
        ->and($failed->causer_id)->toBeNull()
        ->and($failed->properties['identifier_hash'] ?? null)->toBe(app(SignInIdentifierService::class)->hash('ADA@example.com '))
        ->and(json_encode($failed->properties))->not->toContain('ada@example.com')
        ->and(json_encode($failed->properties))->not->toContain('wrong-password');

    $this->post(route('login.store'), ['email' => 'ada@example.com', 'password' => 'password'])
        ->assertRedirect();

    expect(latestActivity('login'))->causer_id->toBe((string) $user->id)->log_name->toBe('auth')
        ->and(latestActivity('login')->properties['ip'] ?? null)->not->toBeNull();

    $this->actingAs($user)->post(route('logout'));

    expect(latestActivity('logout')->causer_id)->toBe((string) $user->id);
});

it('stores and reads back the subject of every logged model, integer and UUID keys alike', function () {
    // Clients have UUID keys, the other three integer keys: the morph columns hold both.
    // A bigint column passed on SQLite only; MySQL, MariaDB and PostgreSQL refused the UUID.
    $admin = activityAdmin();
    $this->actingAs($admin);

    $loggedModels = [
        'user' => User::factory()->create(),
        'client' => createOidcClient(),
        'api key' => app(CreateApiKeyAction::class)
            ->execute($admin, new ApiKeyData('Morph check', [ApiKeyScopeEnum::UsersRead->value], expiresAt: apiKeyExpiry()))
            ->apiKey,
        'webhook' => (function (): WebhookEndpoint {
            fakeWebhookNetwork();

            return app(CreateWebhookAction::class)->execute(new WebhookData('https://hooks.example.com/signaculum', [WebhookEventEnum::UserCreated->value], true))->endpoint;
        })(),
    ];

    foreach ($loggedModels as $modelLabel => $loggedModel) {
        $created = latestActivity('created', $loggedModel->getMorphClass());

        expect($created->subject_id)->toBe((string) $loggedModel->getKey(), $modelLabel)
            ->and($created->subject?->is($loggedModel))->toBeTrue($modelLabel)
            ->and($created->causer?->is($admin))->toBeTrue($modelLabel);
    }
});

it('shows each subject id with its model key type, integer or UUID', function () {
    $admin = activityAdmin();
    $this->actingAs($admin);

    $user = User::factory()->create();
    $client = createOidcClient();

    $this->get(route('admin.activity-logs.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where(
            'activityLogs.data',
            fn ($rows) => collect($rows)->pluck('subject.id')->contains(fn ($subjectId) => $subjectId === $user->getKey())
                && collect($rows)->pluck('subject.id')->contains(fn ($subjectId) => $subjectId === $client->getKey()),
        ));
});

it('requires an explicit subject label arm for every activity-logged model', function () {
    // Trait users plus models only attached via activity()->performedOn(...) (Organisation).
    $loggedModelClasses = collect(File::files(app_path('Models')))
        ->map(fn ($file): string => 'App\\Models\\'.$file->getFilenameWithoutExtension())
        ->filter(fn (string $class): bool => class_exists($class)
            && in_array(LogsApplicationActivityTrait::class, class_uses_recursive($class), true))
        ->push(Organisation::class)
        // qiick/laravel-outbound endpoints, logged by the webhook actions.
        ->push(WebhookEndpoint::class)
        ->unique()
        ->sort()
        ->values()
        ->all();

    $resource = new ActivityLogResource(new Activity);
    $subjectLabel = new ReflectionMethod(ActivityLogResource::class, 'subjectLabel');

    foreach ($loggedModelClasses as $modelClass) {
        $subject = match ($modelClass) {
            User::class => User::factory()->make(['first_name' => 'Ada', 'last_name' => 'Lovelace']),
            Client::class => (new Client)->forceFill(['name' => 'Externa', 'id' => '00000000-0000-0000-0000-000000000001']),
            ApiKey::class => (new ApiKey)->forceFill(['name' => 'CI key', 'id' => 1]),
            Organisation::class => Organisation::factory()->make(['name' => 'Acme', 'slug' => 'acme']),
            WebhookEndpoint::class => (new WebhookEndpoint)->forceFill(['url' => 'https://hooks.example.com/label', 'id' => 1]),
            UserGroup::class => UserGroup::factory()->make(['name' => 'Operators']),
            default => throw new RuntimeException(
                "Add a subject fixture and ActivityLogResource::subjectLabel() arm for {$modelClass}.",
            ),
        };

        expect($subjectLabel->invoke($resource, $subject))->toBeString();
    }
});

it('renders the activity log with webhook create update and delete without exposing the secret', function () {
    $admin = activityAdmin();
    $this->actingAs($admin);

    $webhookUrl = 'https://hooks.example.com/signaculum-activity';
    fakeWebhookNetwork();

    $issuedWebhook = app(CreateWebhookAction::class)->execute(new WebhookData($webhookUrl, [WebhookEventEnum::UserCreated->value], true));
    $webhook = $issuedWebhook->endpoint;
    $webhookSecret = $issuedWebhook->plainSecret;

    // Flip is_active so an update is logged; url stays the readable label on the live subject.
    app(UpdateWebhookAction::class)->execute($webhook, new WebhookData($webhookUrl, [WebhookEventEnum::UserCreated->value], false));

    // Subject must still exist so the page resolves a label under Model::shouldBeStrict (#171).
    $response = $this->get(route('admin.activity-logs.index'))->assertOk();

    expect($response->getContent())->not->toContain($webhookSecret);

    $response->assertInertia(fn (Assert $page) => $page
        ->has('activityLogs.data')
        ->where(
            'activityLogs.data',
            function ($rows) use ($webhookUrl): bool {
                $webhookRows = collect($rows)->filter(
                    fn ($row): bool => ($row['subject']['type'] ?? null) === 'WebhookEndpoint'
                        && ($row['subject']['label'] ?? null) === $webhookUrl,
                );

                return $webhookRows->contains(fn ($row): bool => ($row['event'] ?? null) === 'created')
                    && $webhookRows->contains(fn ($row): bool => ($row['event'] ?? null) === 'updated');
            },
        ));

    app(DeleteWebhookAction::class)->execute($webhook);

    $afterDelete = $this->get(route('admin.activity-logs.index'))->assertOk();

    expect($afterDelete->getContent())->not->toContain($webhookSecret)
        ->and(Activity::query()->where('event', 'deleted')
            ->where('subject_type', $webhook->getMorphClass())->exists())->toBeTrue();
});

it('logs instance settings updates with keys only', function () {
    $admin = activityAdmin();

    $this->actingAs($admin)->put(route('instance.update'), [
        'app_name' => 'Logged HQ',
        'description' => 'Audit me',
        'report_bug_url' => '',
        'activity_keep_latest' => 10000,
        'activity_retention_days' => 400,
    ])->assertRedirect(route('instance.edit'));

    $activity = latestActivity('settings_updated');

    expect($activity->log_name)->toBe('settings')
        ->and($activity->causer_id)->toBe((string) $admin->id)
        ->and($activity->properties['section'] ?? null)->toBe('general')
        ->and($activity->properties['keys'] ?? [])->toContain('app_name')
        ->and($activity->properties['keys'] ?? [])->toContain('activity_retention_days')
        ->and(json_encode($activity->properties))->not->toContain('Logged HQ');
});

it('logs consent grants and application access revocation without secrets', function () {
    $user = User::factory()->create();
    $client = createOidcClient();
    $pkce = pkcePair();

    $this->actingAs($user);
    $code = approveAuthorization($client, $pkce['challenge'])['code'];
    redeemCode($client, $code, $pkce['verifier'])->assertOk();

    $consent = latestActivity('consent_granted');

    expect($consent->causer_id)->toBe((string) $user->id)
        ->and($consent->log_name)->toBe('auth')
        ->and($consent->properties['client_id'] ?? null)->toBe($client->getKey())
        ->and($consent->properties['scopes'] ?? [])->toContain('openid');

    $this->delete(route('connected-applications.destroy', $client->getKey()))
        ->assertRedirect(route('connected-applications.index'));

    $revoked = latestActivity('token_revoked');

    expect($revoked->causer_id)->toBe((string) $user->id)
        ->and($revoked->properties['client_id'] ?? null)->toBe($client->getKey())
        ->and(json_encode(Activity::query()->get()->toArray()))->not->toContain($code);
});

it('filters the activity log by user, action, log, date and search', function () {
    $owner = activityAdmin(['first_name' => 'Owner']);
    $other = activityAdmin(['first_name' => 'Other']);

    activity()->causedBy($owner)->event('settings_updated')->useLog('settings')->log('Instance settings updated');
    activity()->causedBy($other)->event('login')->useLog('auth')->log('User logged in');
    Carbon::setTestNow(now()->subDays(10));
    activity()->causedBy($other)->event('logout')->useLog('auth')->log('User logged out');
    Carbon::setTestNow();

    $cases = [
        [['user_id' => $other->id], ['User logged in', 'User logged out']],
        [['user_ids' => [$owner->id]], ['Instance settings updated']],
        [['event' => 'login'], ['User logged in']],
        [['log_name' => 'settings'], ['Instance settings updated']],
        [['log_name' => 'auth', 'date_from' => now()->subDay()->toDateString()], ['User logged in']],
        [['log_name' => 'auth', 'date_to' => now()->subDays(5)->toDateString()], ['User logged out']],
        [['log_name' => 'auth', 'date_to' => '2026-02-31'], []],
        [['search' => 'logged out'], ['User logged out']],
        [['search' => 'logged'], ['User logged in', 'User logged out']],
    ];

    foreach ($cases as [$filters, $expected]) {
        $this->actingAs($owner)->get(route('admin.activity-logs.index', $filters))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where(
                    'activityLogs.data',
                    fn ($rows) => collect($rows)->pluck('description')->sort()->values()->all() === $expected,
                ));
    }
});

it('ignores an unknown action filter', function () {
    $this->actingAs(activityAdmin())->get(route('admin.activity-logs.index', ['event' => 'ai_prompt']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('filters.event', ''));
});

test('an instance admin can export activity logs as json and csv', function () {
    $admin = activityAdmin();
    activity()->causedBy($admin)->event('login')->log('export-coverage');

    $jsonResponse = $this->actingAs($admin)
        ->get(route('admin.activity-logs.export', ['format' => 'json']));
    $jsonResponse->assertOk()->assertHeader('content-type', 'application/json; charset=UTF-8');
    $jsonRows = json_decode($jsonResponse->streamedContent(), true, flags: JSON_THROW_ON_ERROR);
    expect($jsonRows)->toBeArray()->not->toBeEmpty()
        ->and($jsonRows[0])->toHaveKeys([
            'id',
            'created_at',
            'log_name',
            'event',
            'description',
            'causer_id',
            'causer_email',
            'subject_type',
            'subject_id',
            'properties',
        ]);

    expect(Activity::query()->where('event', 'activity_exported')->where('causer_id', (string) $admin->id)->exists())->toBeTrue();

    $csvResponse = $this->actingAs($admin)
        ->get(route('admin.activity-logs.export', ['format' => 'csv']));
    $csvResponse->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
    $csvBody = $csvResponse->streamedContent();
    expect($csvBody)->toContain('causer_email')
        ->and($csvBody)->toContain($admin->email);

    $this->actingAs($admin)
        ->get(route('admin.activity-logs.export', ['format' => 'xml']))
        ->assertOk()
        ->assertHeader('content-type', 'text/csv; charset=UTF-8');
});

test('writes activity csv exports that hold no formula for a reader with any separator', function (string $separator) {
    $admin = activityAdmin();
    $payloads = [
        '=1+1', '+1+1', '-1+1', '@SUM(1+1)', "\t=1+1", "\r=1+1", "\n=1+1", "\u{200B}=1+1", "\u{FEFF}=1+1", "\x00=1+1",
        'x;=1+1;y', "x\t=1+1\ty", "x\n=1+1\ny", 'x; "=1+1', 'Mozilla\\",=1+1,"',
    ];

    foreach ($payloads as $payload) {
        activity()->causedBy($admin)->event('login')->withProperties(['user_agent' => $payload])->log($payload);
    }

    $body = $this->actingAs($admin)->get(route('admin.activity-logs.export', ['format' => 'csv']))->assertOk()->streamedContent();
    $stream = fopen('php://memory', 'r+');
    fwrite($stream, substr($body, strlen("\u{FEFF}")));
    rewind($stream);
    $rows = [];

    while (($row = fgetcsv($stream, separator: $separator, escape: '')) !== false) {
        $rows[] = $row;
    }

    $formulas = preg_grep('/^[\s"\x00\x{200B}\x{FEFF}]*[=+\-@]/u', array_merge(...$rows));

    expect(count($rows))->toBeGreaterThan(count($payloads))
        ->and($formulas)->toBe([]);

    if ($separator === ',') {
        // The double quote after a backslash stays inside its cell.
        expect(array_unique(array_map(count(...), $rows)))->toBe([count($rows[0])])
            ->and(array_column($rows, array_search('description', $rows[0], true)))->toContain("'=1+1", 'Mozilla\\",=1+1,"');
    }
})->with(['comma' => ',', 'semicolon' => ';', 'tab' => "\t"]);

it('logs a package erasure proof with a translated event type', function (): void {
    $entry = activity()->event('updated')->log('Audit label fixture');

    expect($entry)->not->toBeNull();

    $entry->getConnection()->transaction(fn () => Audit::recordErasure([$entry->public_id]));

    $proofEvent = Activity::query()->where('is_erasure_record', true)->sole()->event;

    expect($this->recordedActivityEvents)->toHaveKey($proofEvent);
});
