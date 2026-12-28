<?php

declare(strict_types=1);

use App\Actions\DeactivateUserAction;
use App\Models\ClientSession;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Passport\Passport;

/**
 * Real two-session races between token issuance and account deactivation: a second PHP
 * process with its own database connection runs one operation while this one is paused
 * inside another.
 *
 * Runs on PostgreSQL and MySQL only: SQLite has a single writer, so it cannot race.
 */
beforeEach(function () {
    if (! in_array(DB::getDriverName(), ['pgsql', 'mysql', 'mariadb'], true) || ! function_exists('pcntl_fork')) {
        $this->markTestSkipped('Needs PostgreSQL or MySQL row locks and pcntl.');
    }

    Queue::fake();
});

// DatabaseTruncation empties the tables before each test only: leave no committed rows to the suites after this one.
afterEach(function () {
    if (in_array(DB::getDriverName(), ['pgsql', 'mysql', 'mariadb'], true)) {
        $this->truncateDatabaseTables();
    }
});

/**
 * Run `$request` and, right after its `$occurrence`-th query that starts with `$pauseAtQuery`
 * and mentions `$pauseAtTable`, run `$parallel` in a forked process with its own database
 * session. This process pauses long enough for the other one to reach its first lock,
 * carries on, then waits for it to end.
 */
function raceDuring(Closure $request, string $pauseAtQuery, string $pauseAtTable, Closure $parallel, int $occurrence = 1): mixed
{
    $matchCount = 0;
    $forkedProcessId = null;

    DB::listen(function (QueryExecuted $query) use (&$matchCount, &$forkedProcessId, $pauseAtQuery, $pauseAtTable, $parallel, $occurrence): void {
        if ($forkedProcessId !== null || ! str_starts_with($query->sql, $pauseAtQuery) || ! str_contains($query->sql, $pauseAtTable)) {
            return;
        }

        if (++$matchCount < $occurrence) {
            return;
        }

        $forkedProcessId = pcntl_fork();

        if ($forkedProcessId === 0) {
            // Keep the inherited connection object alive: closing it would end the
            // parent's session, which shares the socket.
            $GLOBALS['inheritedDatabaseConnection'] = DB::connection()->getPdo();
            DB::connection()->setPdo(null)->setReadPdo(null);
            DB::reconnect();

            try {
                $parallel();
            } finally {
                // Skip shutdown and destructors, which would touch the parent's socket.
                posix_kill(posix_getpid(), SIGKILL);
            }
        }

        sleep(3);
    });

    $result = $request();

    expect($forkedProcessId)->toBeInt()->toBeGreaterThan(0);

    pcntl_waitpid($forkedProcessId, $forkedProcessStatus);

    return $result;
}

function deactivateInParallel(User $user): Closure
{
    return fn () => app(DeactivateUserAction::class)->execute(User::query()->findOrFail($user->getKey()));
}

// The refresh is inserting its new access token when the account is deactivated.
test('a refresh in flight during deactivation leaves no live token', function () {
    $user = User::factory()->create();
    $this->client = createOidcClient();
    $pkce = pkcePair();
    $this->actingAs($user);
    $code = approveAuthorization($this->client, $pkce['challenge'])['code'];
    $issued = redeemCode($this->client, $code, $pkce['verifier'])->assertOk()->json();

    raceDuring(
        fn () => refreshTokens($this, $issued['refresh_token']),
        'insert into',
        'oauth_access_tokens',
        deactivateInParallel($user),
    );

    expect(Passport::token()->newQuery()->where('user_id', $user->getKey())->where('revoked', false)->count())->toBe(0)
        ->and(Passport::refreshToken()->newQuery()->where('revoked', false)->count())->toBe(0);
});

// The code exchange has committed its tokens and is building the ID token when the account is deactivated.
test('an ID token built during deactivation leaves no open client session', function () {
    $user = User::factory()->create(['email' => 'race@example.test']);
    $client = createOidcClient();
    $pkce = pkcePair();
    $this->post('/login', ['email' => 'race@example.test', 'password' => 'password'])->assertRedirect();
    $code = approveAuthorization($client, $pkce['challenge'])['code'];

    // The second account lock of the exchange is the one taken for the ID token.
    raceDuring(
        fn () => redeemCode($client, $code, $pkce['verifier']),
        'select',
        'for update',
        deactivateInParallel($user),
        occurrence: 2,
    );

    expect(ClientSession::query()->where('user_id', $user->getKey())->whereNull('ended_at')->count())->toBe(0)
        ->and(Passport::token()->newQuery()->where('user_id', $user->getKey())->where('revoked', false)->count())->toBe(0);
});

// Two exchanges of one approved device code: the one that loses the claim stores nothing.
test('a device code exchange that loses the claim stores no tokens', function () {
    $this->client = deviceAuthorizationClient();
    $this->actingAs(User::factory()->create());
    $device = issueDeviceCode($this->client);
    approveDeviceAuthorization($device['user_code']);

    raceDuring(
        fn () => redeemDeviceCode($this->client, $device['device_code']),
        'insert into',
        'oauth_access_tokens',
        fn () => redeemDeviceCode($this->client, $device['device_code']),
    );

    expect(Passport::token()->newQuery()->count())->toBe(1)
        ->and(Passport::refreshToken()->newQuery()->count())->toBe(1);
});
