<?php

declare(strict_types=1);

use App\Actions\PurgeActivityLogAction;
use App\Services\ActivityRetentionService;
use App\Services\SettingsRepositoryService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The time limits of the scheduled activity log purge on a server database, with the cache and its
 * locks on the connection of the purge, as in production with CACHE_STORE=database.
 */
/**
 * On MySQL and MariaDB, laravel-audit tries its locking delete up to three times after a lock wait
 * timeout (since rc.14). Each try waits at most the purge's lock limit, far below the session default.
 */
const PURGE_LOCK_WAIT_ATTEMPTS = 3;

/** Setup and the outcome entry around the lock waits. */
const PURGE_TIME_MARGIN_SECONDS = 5.0;

beforeEach(function (): void {
    if (! in_array(DB::getDriverName(), ['pgsql', 'mysql', 'mariadb'], true)) {
        $this->markTestSkipped('Needs a database with row locks and session limits.');
    }

    config([
        'cache.default' => 'database',
        'cache.stores.database.lock_table' => 'cache_locks',
        'database.connections.blocker' => config('database.connections.'.DB::getDefaultConnection()),
    ]);
    app(SettingsRepositoryService::class)->save(['activity_keep_latest' => 0]);
    DB::table('activity_log')->delete();
});

afterEach(function (): void {
    if (in_array(DB::getDriverName(), ['pgsql', 'mysql', 'mariadb'], true)) {
        DB::purge('blocker');
        Schema::dropIfExists('activity_log_locks');

        if (DB::getDriverName() === 'pgsql') {
            Schema::dropIfExists('ACTIVITY_LOG');
        }

        $this->truncateDatabaseTables();
    }
});

function purgeableActivity(string $logName, int $ageInDays): void
{
    activity($logName)->log("{$logName}-{$ageInDays}");
    DB::table('activity_log')->where('description', "{$logName}-{$ageInDays}")->update(['created_at' => now('UTC')->subDays($ageInDays)]);
}

/**
 * Read over raw PDO: a query through Laravel would run the hook, which restores the session first.
 *
 * @return list<mixed>
 */
function sessionLimits(): array
{
    $names = match (true) {
        DB::getDriverName() === 'pgsql' => ['lock_timeout', 'statement_timeout'],
        DB::getDriverName() === 'mariadb' => ['innodb_lock_wait_timeout', 'lock_wait_timeout', 'max_statement_time'],
        default => ['innodb_lock_wait_timeout', 'lock_wait_timeout', 'max_execution_time'],
    };

    return array_map(fn (string $name): mixed => DB::getPdo()->query(DB::getDriverName() === 'pgsql' ? "select current_setting('{$name}')" : "select @@session.{$name}")->fetchColumn(), $names);
}

/** @param list<list<mixed>> $limits receives the session limits at each release of the purge lock */
function watchPurgeLockRelease(array &$limits): void
{
    DB::listen(function (QueryExecuted $query) use (&$limits): void {
        if (preg_match('/^delete from .'.config('cache.stores.database.lock_table').'. where .*owner/', $query->sql) === 1) {
            $limits[] = sessionLimits();
        }
    });
}

function isPurgeLockHeld(): bool
{
    return DB::table(config('cache.stores.database.lock_table'))->where('key', 'like', '%retention-purge%')->exists();
}

it('stops when an entry is locked, frees the purge lock without its limits and lets the next run continue', function (string $lockTable): void {
    if ($lockTable === 'ACTIVITY_LOG' && DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Only PostgreSQL tells quoted names apart by case everywhere.');
    }
    if ($lockTable !== 'cache_locks') {
        Schema::create($lockTable, function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->string('owner');
            $table->integer('expiration')->index();
        });
    }
    config(['cache.stores.database.lock_table' => $lockTable]);
    purgeableActivity('default', 400);
    $originalLimits = sessionLimits();
    $limitsAtRelease = [];
    watchPurgeLockRelease($limitsAtRelease);

    $blocker = DB::connection('blocker');
    $blocker->beginTransaction();
    $blocker->table('activity_log')->where('description', 'default-400')->lockForUpdate()->first();
    $startedAt = microtime(true);

    expect(fn () => app(PurgeActivityLogAction::class)->execute())->toThrow(QueryException::class)
        ->and(microtime(true) - $startedAt)->toBeLessThan(config()->integer('audit.prune.lock_timeout_seconds') * PURGE_LOCK_WAIT_ATTEMPTS + PURGE_TIME_MARGIN_SECONDS)
        ->and($limitsAtRelease)->toBe([$originalLimits])
        ->and(sessionLimits())->toBe($originalLimits)
        ->and(isPurgeLockHeld())->toBeFalse();

    $blocker->rollBack();
    expect(app(ActivityRetentionService::class)->lastPurge())->toMatchArray(['isSuccessful' => false, 'hasRemainingWork' => true]);

    app(PurgeActivityLogAction::class)->execute();
    expect(app(ActivityRetentionService::class)->lastPurge())->toMatchArray(['isSuccessful' => true, 'deletedRows' => 1]);
})->with(['cache_locks', 'activity_log_locks', 'ACTIVITY_LOG']);

it('reports why the purge failed when its outcome cannot be recorded either', function (): void {
    $originalLimits = sessionLimits();
    $limitsAtRelease = [];
    watchPurgeLockRelease($limitsAtRelease);

    // The whole table is locked, so the entry with the outcome has to wait too.
    $blocker = DB::connection('blocker');
    $isPostgres = DB::getDriverName() === 'pgsql';
    $isPostgres && $blocker->beginTransaction();
    $blocker->unprepared($isPostgres ? 'lock table activity_log in access exclusive mode' : 'lock tables activity_log write');
    $startedAt = microtime(true);

    expect(fn () => app(PurgeActivityLogAction::class)->execute())->toThrow(QueryException::class)
        ->and(microtime(true) - $startedAt)->toBeLessThan(20.0)
        ->and($limitsAtRelease)->toBe([$originalLimits])
        ->and(sessionLimits())->toBe($originalLimits)
        ->and(isPurgeLockHeld())->toBeFalse();

    $isPostgres ? $blocker->rollBack() : $blocker->unprepared('unlock tables');
    expect(app(ActivityRetentionService::class)->lastPurge())->toBeNull();
});
