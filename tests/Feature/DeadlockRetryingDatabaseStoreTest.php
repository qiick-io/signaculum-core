<?php

declare(strict_types=1);

use App\Support\DeadlockRetryingDatabaseStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\Repository;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;

/**
 * Deadlocks are simulated on a second connection, outside the test transaction: a store never
 * retries inside a caller's transaction. ConcurrentRateLimitTest proves the real race.
 */
beforeEach(function (): void {
    Sleep::fake();
    config(['database.connections.cache_deadlocks' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
    Schema::connection('cache_deadlocks')->create('cache', function ($table): void {
        $table->string('key')->primary();
        $table->text('value');
        $table->integer('expiration');
    });
    $this->connection = DB::connection('cache_deadlocks');
    $this->store = new DeadlockRetryingDatabaseStore($this->connection, 'cache');
    $this->limiter = new RateLimiter(new Repository($this->store));
});

/** Fail the next statements that start with `$statementStart` and return the counter of failures. */
function failCacheStatements(Connection $connection, string $statementStart, int $times, int $code = 40001): object
{
    $failures = (object) ['count' => 0];

    $connection->beforeExecuting(function (string $sql, array $bindings) use ($failures, $statementStart, $times, $code): void {
        if ($failures->count < $times && str_starts_with($sql, $statementStart)) {
            $failures->count++;

            throw new QueryException('cache_deadlocks', $sql, $bindings, new PDOException('Simulated failure', $code));
        }
    });

    return $failures;
}

it('is the store behind the database cache driver', function (): void {
    expect(Cache::store('database')->getStore())->toBeInstanceOf(DeadlockRetryingDatabaseStore::class)
        ->and(Cache::store('database')->getStore()->getPrefix())->toBe(config('cache.prefix'));
});

it('counts an attempt once when its writes are deadlock victims', function (string $statementStart): void {
    $this->limiter->hit('client');
    $failures = failCacheStatements($this->connection, $statementStart, times: 2);

    if ($statementStart === 'insert') {
        $this->store->flush();
    }

    $this->limiter->hit('client');

    expect($failures->count)->toBe(2)
        ->and($this->limiter->attempts('client'))->toBe($statementStart === 'insert' ? 1 : 2);
})->with(['insert', 'update']);

it('throws instead of letting the attempt through when the deadlock persists', function (): void {
    $failures = failCacheStatements($this->connection, 'insert', times: PHP_INT_MAX);

    expect(fn (): int => $this->limiter->hit('client'))->toThrow(QueryException::class)
        ->and($failures->count)->toBe(DeadlockRetryingDatabaseStore::MAXIMUM_ATTEMPTS);
});

it('does not retry another database error', function (): void {
    $failures = failCacheStatements($this->connection, 'insert', times: PHP_INT_MAX, code: 42000);

    expect(fn (): int => $this->limiter->hit('client'))->toThrow(QueryException::class)
        ->and($failures->count)->toBe(1);
});

it('leaves a deadlock inside a transaction to the owner of that transaction', function (): void {
    $failures = failCacheStatements($this->connection, 'insert', times: PHP_INT_MAX);

    expect(fn (): mixed => $this->connection->transaction(fn (): bool => $this->store->add('client', 1, 60)))->toThrow(QueryException::class)
        ->and($failures->count)->toBe(1);
});
