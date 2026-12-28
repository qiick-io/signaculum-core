<?php

declare(strict_types=1);

use App\Actions\DeactivateUserAction;
use App\Data\TokenFamilyData;
use App\Enums\TokenFamilyRootEnum;
use App\Models\ClientSession;
use App\Models\User;
use App\Services\TokenFamilyService;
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
 *
 * @return array{0: mixed, 1: mixed} the results of `$request` and of `$parallel`; the second
 *                                   is a Throwable's class and message when `$parallel` threw
 */
function raceDuring(Closure $request, string $pauseAtQuery, string $pauseAtTable, Closure $parallel, int $occurrence = 1): array
{
    $matchCount = 0;
    $forkedProcessId = null;
    $resultFile = tempnam(sys_get_temp_dir(), 'race');

    DB::listen(function (QueryExecuted $query) use (&$matchCount, &$forkedProcessId, $pauseAtQuery, $pauseAtTable, $parallel, $occurrence, $resultFile): void {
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
                $result = $parallel();
            } catch (Throwable $exception) {
                $result = $exception::class.': '.$exception->getMessage();
            } finally {
                file_put_contents($resultFile, serialize($result ?? null));
                // Skip shutdown and destructors, which would touch the parent's socket.
                posix_kill(posix_getpid(), SIGKILL);
            }
        }

        sleep(3);
    });

    $result = $request();

    expect($forkedProcessId)->toBeInt()->toBeGreaterThan(0);

    pcntl_waitpid($forkedProcessId, $forkedProcessStatus);
    $parallelResult = unserialize((string) file_get_contents($resultFile));
    unlink($resultFile);

    return [$result, $parallelResult];
}

/**
 * Redeem a device code and report the answer, and whether the exchange reached the claim
 * on the device code row.
 *
 * @return array{status: int, error: mixed, hasReachedClaim: bool}
 */
function redeemDeviceCodeAndReport(object $testCase, string $deviceCode): array
{
    $hasReachedClaim = false;
    DB::listen(function (QueryExecuted $query) use (&$hasReachedClaim): void {
        $isDeviceCodeLock = str_contains($query->sql, 'oauth_device_codes')
            && (str_contains($query->sql, 'for update') || str_starts_with($query->sql, 'update'));
        $hasReachedClaim = $hasReachedClaim || $isDeviceCodeLock;
    });

    $response = redeemDeviceCode($testCase->client, $deviceCode);

    return ['status' => $response->getStatusCode(), 'error' => $response->json('error'), 'hasReachedClaim' => $hasReachedClaim];
}

function deactivateInParallel(User $user): Closure
{
    return function () use ($user): bool {
        app(DeactivateUserAction::class)->execute(User::query()->findOrFail($user->getKey()));

        return true;
    };
}

// The refresh is inserting its new access token when the account is deactivated.
test('a refresh in flight during deactivation leaves no live token', function () {
    $user = User::factory()->create();
    $this->client = createOidcClient();
    $pkce = pkcePair();
    $this->actingAs($user);
    $code = approveAuthorization($this->client, $pkce['challenge'])['code'];
    $issued = redeemCode($this->client, $code, $pkce['verifier'])->assertOk()->json();

    [, $parallel] = raceDuring(
        fn () => refreshTokens($this, $issued['refresh_token']),
        'insert into',
        'oauth_access_tokens',
        deactivateInParallel($user),
    );

    expect($parallel)->toBeTrue()
        ->and(Passport::token()->newQuery()->where('user_id', $user->getKey())->where('revoked', false)->count())->toBe(0)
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
    [, $parallel] = raceDuring(
        fn () => redeemCode($client, $code, $pkce['verifier']),
        'select',
        'for update',
        deactivateInParallel($user),
        occurrence: 2,
    );

    expect($parallel)->toBeTrue()
        ->and(ClientSession::query()->where('user_id', $user->getKey())->whereNull('ended_at')->count())->toBe(0)
        ->and(Passport::token()->newQuery()->where('user_id', $user->getKey())->where('revoked', false)->count())->toBe(0);
});

// Two exchanges of one approved device code: the one that loses the claim stores nothing.
test('a device code exchange that loses the claim stores no tokens', function () {
    $this->client = deviceAuthorizationClient();
    $this->actingAs(User::factory()->create());
    $device = issueDeviceCode($this->client);
    approveDeviceAuthorization($device['user_code']);

    [$response, $parallel] = raceDuring(
        fn () => redeemDeviceCode($this->client, $device['device_code']),
        'insert into',
        'oauth_access_tokens',
        fn () => redeemDeviceCodeAndReport($this, $device['device_code']),
    );

    expect($parallel)->toBe(['status' => 400, 'error' => 'invalid_grant', 'hasReachedClaim' => true])
        ->and(Passport::token()->newQuery()->count())->toBe(1)
        ->and(Passport::refreshToken()->newQuery()->count())->toBe(1);
});

// The exchange is writing its tokens when a reuse cleanup of the same family starts. Both take
// the family root before the token rows, so neither waits on the other in a cycle.
test('a device code exchange and a family cleanup lock in the same order', function () {
    $this->client = deviceAuthorizationClient();
    $this->actingAs(User::factory()->create());
    $device = issueDeviceCode($this->client);
    approveDeviceAuthorization($device['user_code']);

    [$response, $parallel] = raceDuring(
        fn () => redeemDeviceCode($this->client, $device['device_code']),
        'update',
        'oauth_access_tokens',
        function () use ($device): bool {
            app(TokenFamilyService::class)->revokeWhenReused(
                new TokenFamilyData(TokenFamilyRootEnum::DeviceCode, $device['device_code']),
                fn (): bool => true,
            );

            return true;
        },
    );

    expect($parallel)->toBeTrue()
        ->and(Passport::token()->newQuery()->where('revoked', false)->count())->toBe(0);
});
