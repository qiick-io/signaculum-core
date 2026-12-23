<?php

declare(strict_types=1);

use App\Actions\PurgeActivityLogAction;
use App\Exceptions\ActivityPurgeStoppedException;
use App\Services\ActivityRetentionService;
use App\Services\SettingsRepositoryService;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Qiick\Audit\Models\Activity;

/**
 * The time limits of the scheduled activity log purge on a server database, with the cache and its
 * locks on the connection of the purge, as in production with CACHE_STORE=database.
 */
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

    expect(fn () => app(PurgeActivityLogAction::class)->execute())->toThrow(ActivityPurgeStoppedException::class)
        ->and(microtime(true) - $startedAt)->toBeLessThan(15.0)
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

    expect(fn () => app(PurgeActivityLogAction::class)->execute())->toThrow(ActivityPurgeStoppedException::class)
        ->and(microtime(true) - $startedAt)->toBeLessThan(20.0)
        ->and($limitsAtRelease)->toBe([$originalLimits])
        ->and(sessionLimits())->toBe($originalLimits)
        ->and(isPurgeLockHeld())->toBeFalse();

    $isPostgres ? $blocker->rollBack() : $blocker->unprepared('unlock tables');
    expect(app(ActivityRetentionService::class)->lastPurge())->toBeNull();
});

it('leaves no limit active when only some of them could be set', function (): void {
    $originalLimits = sessionLimits();
    $limitsAtRelease = [];
    watchPurgeLockRelease($limitsAtRelease);
    $hasFailed = false;
    DB::connection()->beforeExecuting(function (string $query) use (&$hasFailed): void {
        if (! $hasFailed && preg_match('/^set session (max_execution_time|max_statement_time|statement_timeout)/', $query) === 1) {
            $hasFailed = true;

            throw new RuntimeException('limit refused');
        }
    });

    expect(fn () => app(PurgeActivityLogAction::class)->execute())->toThrow(RuntimeException::class, 'limit refused')
        ->and($limitsAtRelease)->toBe([$originalLimits])
        ->and(sessionLimits())->toBe($originalLimits)
        ->and(isPurgeLockHeld())->toBeFalse();
});

it('drops the connection when its limits cannot be restored, even if that cannot be reported', function (): void {
    purgeableActivity('default', 400);
    $originalLimits = sessionLimits();
    $pdo = DB::getPdo();
    $this->mock(ExceptionHandler::class)->shouldReceive('report')->andThrow(new RuntimeException('application log unavailable'));
    $changedSettings = [];
    $hasFailed = false;
    DB::connection()->beforeExecuting(function (string $query) use (&$changedSettings, &$hasFailed): void {
        if ($hasFailed || preg_match('/^set session (\w+)/', $query, $match) !== 1) {
            return;
        }

        // Each limit is set once; the first one set again is being restored.
        if (in_array($match[1], $changedSettings, true)) {
            $hasFailed = true;

            throw new RuntimeException('restore refused');
        }

        $changedSettings[] = $match[1];
    });

    app(PurgeActivityLogAction::class)->execute();
    DB::select('select 1');

    expect($hasFailed)->toBeTrue()
        ->and(DB::getPdo())->not->toBe($pdo)
        ->and(sessionLimits())->toBe($originalLimits)
        ->and(isPurgeLockHeld())->toBeFalse()
        ->and(DB::table('activity_log')->where('description', 'default-400')->exists())->toBeFalse();
});

it('starts no second delete of a batch past the time limit', function (): void {
    config(['audit.prune.max_seconds_per_run' => 1]);
    app(SettingsRepositoryService::class)->save(['activity_retention_days' => 2000, 'activity_max_rows' => 1]);
    DB::table('activity_log')->delete();
    purgeableActivity('default', 900);
    purgeableActivity('auth', 900);
    purgeableActivity('default', 1);

    // One batch over the entry limit holds both rows and deletes each kind on its own.
    $deletes = 0;
    DB::listen(function (QueryExecuted $query) use (&$deletes): void {
        if (preg_match('/^delete from .activity_log./', $query->sql) === 1) {
            $deletes++;
            usleep(1_100_000);
        }
    });

    expect(fn () => app(PurgeActivityLogAction::class)->execute())->toThrow(ActivityPurgeStoppedException::class)
        ->and($deletes)->toBe(1)
        ->and(Activity::query()->where('description', 'like', '%-900')->count())->toBe(1)
        ->and(isPurgeLockHeld())->toBeFalse();
});
