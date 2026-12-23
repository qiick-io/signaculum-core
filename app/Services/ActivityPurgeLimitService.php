<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ActivityPurgeStoppedException;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Qiick\Audit\Models\Activity;
use Throwable;

/**
 * Bounds how long the scheduled activity log purge holds the scheduler. qiick/laravel-audit checks
 * its own time budget only between batches and cannot stop a blocked statement, so this refuses to
 * start a delete past the budget and gives every activity statement short database timeouts.
 *
 * shortcut: MySQL has no time limit for a running DELETE, only for its lock waits, and a statement
 * retried after a lost connection runs without the session limits. Move this into the package when
 * it checks the budget before every statement.
 */
final readonly class ActivityPurgeLimitService
{
    /** Time past the budget for the reads that count a batch already deleted. */
    private const int GRACE_SECONDS = 10;

    private const int NANOSECONDS_PER_SECOND = 1_000_000_000;

    /** Lock waits end after 5 seconds and statements after 10, in the unit of each setting. */
    private const array SESSION_LIMITS = [
        'mysql' => ['innodb_lock_wait_timeout' => '5', 'lock_wait_timeout' => '5', 'max_execution_time' => '10000'],
        'mariadb' => ['innodb_lock_wait_timeout' => '5', 'lock_wait_timeout' => '5', 'max_statement_time' => '10'],
        'pgsql' => ['lock_timeout' => '5s', 'statement_timeout' => '10s'],
    ];

    /** MySQL and MariaDB lock wait and statement timeouts. */
    private const array TIMEOUT_ERROR_CODES = [1205, 1969, 3024];

    /** PostgreSQL statement and lock timeouts. */
    private const array TIMEOUT_SQL_STATES = ['57014', '55P03'];

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $work
     * @return TResult
     *
     * @throws ActivityPurgeStoppedException when the work reached its deadline or a database timeout
     */
    public function run(Closure $work): mixed
    {
        $connection = Activity::newConfiguredModel()->getConnection();
        $isRunning = true;
        /** @var array<string, string>|null $originalSettings null while the session has its own limits */
        $originalSettings = null;
        $this->limitActivityStatements($connection, $isRunning, $originalSettings);

        try {
            return $work();
        } catch (QueryException $failure) {
            throw $this->isTimeout($failure)
                ? new ActivityPurgeStoppedException('The activity log purge stopped: a statement reached its database timeout.', previous: $failure)
                : $failure;
        } finally {
            $isRunning = false;
            $this->restoreSession($connection, $originalSettings ?? []);
        }
    }

    /**
     * Applies the deadline and the session limits to statements on the activity table only. A
     * database cache can share this connection: a limit that failed the release of the purge lock
     * would leave it held for 24 hours.
     *
     * Laravel cannot unregister the hook, so it stays inert once `$isRunning` is false.
     *
     * @param  array<string, string>|null  $originalSettings
     */
    private function limitActivityStatements(Connection $connection, bool &$isRunning, ?array &$originalSettings): void
    {
        // The exact quoted name: a lock table may be named activity_log_locks, sit in a schema named
        // activity_log or, on PostgreSQL, differ only in case.
        $table = $connection->getQueryGrammar()->wrapTable(Activity::newConfiguredModel()->getTable());
        $activityTarget = '/\b(?i:from|into|update|join) '.preg_quote($table, '/').'(?!\.)/';
        $budget = config()->integer('audit.prune.max_seconds_per_run') * self::NANOSECONDS_PER_SECOND;
        $deadline = null;
        $hasStartedDeleting = false;

        $connection->beforeExecuting(function (string $query) use ($connection, &$isRunning, &$originalSettings, &$deadline, &$hasStartedDeleting, $activityTarget, $budget): void {
            if (! $isRunning) {
                return;
            }

            $isActivityStatement = preg_match($activityTarget, $query) === 1;

            if ($isActivityStatement) {
                // The package's clock starts just before its first statement, so that it stops first
                // and reports its counts wherever it checks the time itself.
                $deadline ??= hrtime(true) + $budget;
                $isDelete = str_starts_with($query, 'delete');
                $grace = $hasStartedDeleting && ! $isDelete ? self::GRACE_SECONDS * self::NANOSECONDS_PER_SECOND : 0;

                if (hrtime(true) >= $deadline + $grace) {
                    throw new ActivityPurgeStoppedException('The activity log purge stopped at its time limit.');
                }

                $hasStartedDeleting = $hasStartedDeleting || $isDelete;
            }

            if ($isActivityStatement === ($originalSettings !== null)) {
                return;
            }

            // The statements that change the session run through this hook too.
            $isRunning = false;

            try {
                if ($isActivityStatement) {
                    $originalSettings = $this->limitSession($connection);
                } else {
                    $this->restoreSession($connection, $originalSettings ?? []);
                    $originalSettings = null;
                }
            } finally {
                $isRunning = true;
            }
        });
    }

    /** @return array<string, string> the values to restore */
    private function limitSession(Connection $connection): array
    {
        $limits = self::SESSION_LIMITS[$connection->getDriverName()] ?? [];
        $originalSettings = [];

        foreach (array_keys($limits) as $name) {
            $value = $connection->scalar($this->isPostgres($connection) ? "select current_setting('{$name}')" : "select @@session.{$name}", useReadPdo: false);
            $originalSettings[$name] = is_scalar($value) ? (string) $value : '0';
        }

        try {
            $this->setSession($connection, $limits);
        } catch (Throwable $failure) {
            // Some of the limits may already be active.
            $this->restoreSession($connection, $originalSettings);

            throw $failure;
        }

        return $originalSettings;
    }

    /** @param array<string, string> $originalSettings */
    private function restoreSession(Connection $connection, array $originalSettings): void
    {
        try {
            $this->setSession($connection, $originalSettings);
        } catch (Throwable $failure) {
            // A session that keeps the short limits must not serve other work. Disconnect first:
            // reporting can fail too, and must not hide why the purge failed.
            $connection->disconnect();
            rescue(static fn () => report($failure), report: false);
        }
    }

    /** @param array<string, string> $settings */
    private function setSession(Connection $connection, array $settings): void
    {
        foreach ($settings as $name => $value) {
            $connection->statement($this->isPostgres($connection)
                ? "set session {$name} = '{$value}'"
                : "set session {$name} = {$value}");
        }
    }

    private function isPostgres(Connection $connection): bool
    {
        return $connection->getDriverName() === 'pgsql';
    }

    private function isTimeout(QueryException $failure): bool
    {
        return in_array($failure->errorInfo[1] ?? null, self::TIMEOUT_ERROR_CODES, true)
            || in_array($failure->errorInfo[0] ?? null, self::TIMEOUT_SQL_STATES, true);
    }
}
