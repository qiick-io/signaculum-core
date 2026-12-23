<?php

declare(strict_types=1);

namespace App\Support;

use Closure;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Database\QueryException;
use Illuminate\Support\Sleep;

/**
 * Laravel's database cache store, with its writes retried when the database picks them as a
 * deadlock victim.
 *
 * Every rate limiter writes here by default. When a window expires, parallel requests all delete
 * the old row and insert the new one: on InnoDB each `insert ignore` takes a shared lock on the
 * deleted row and then waits for an exclusive one, so all but one are rolled back as deadlocks.
 * MySQL expects the client to send such a statement again; without that the request answers 500.
 *
 * The victim's write was rolled back, so a retry never counts an attempt twice. A write that keeps
 * failing still throws: a rate limit never lets a request through because its store is busy.
 */
final class DeadlockRetryingDatabaseStore extends DatabaseStore
{
    public const int MAXIMUM_ATTEMPTS = 10;

    /** The SQLSTATEs of a deadlock: MySQL and MariaDB, PostgreSQL. */
    private const array DEADLOCK_STATES = ['40001', '40P01'];

    private const int MINIMUM_DELAY_MICROSECONDS = 1_000;

    private const int MAXIMUM_DELAY_MICROSECONDS = 10_000;

    public function add($key, $value, $seconds)
    {
        return $this->retryDeadlock(fn () => parent::add($key, $value, $seconds));
    }

    /** @param  array<array-key, mixed>  $values */
    public function putMany(array $values, $seconds)
    {
        return $this->retryDeadlock(fn () => parent::putMany($values, $seconds));
    }

    public function touch($key, $seconds)
    {
        return $this->retryDeadlock(fn () => parent::touch($key, $seconds));
    }

    protected function incrementOrDecrement($key, $value, Closure $callback)
    {
        return $this->retryDeadlock(fn () => parent::incrementOrDecrement($key, $value, $callback));
    }

    /** @param  array<array-key, string>  $keys */
    protected function forgetMany(array $keys)
    {
        return $this->retryDeadlock(fn () => parent::forgetMany($keys));
    }

    /** @param  array<array-key, string>  $keys */
    protected function forgetManyIfExpired(array $keys, bool $prefixed = false)
    {
        return $this->retryDeadlock(fn () => parent::forgetManyIfExpired($keys, $prefixed));
    }

    /**
     * Inside a caller's transaction the deadlock rolled that whole transaction back, so only its
     * owner can start it again.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $write
     * @return TResult
     *
     * @throws QueryException when it is not a deadlock, or after the last attempt
     */
    private function retryDeadlock(Closure $write): mixed
    {
        $isInsideTransaction = $this->connection->transactionLevel() > 0;

        for ($attempt = 1; ; $attempt++) {
            try {
                return $write();
            } catch (QueryException $exception) {
                if ($isInsideTransaction || $attempt >= self::MAXIMUM_ATTEMPTS
                    || ! in_array((string) $exception->getCode(), self::DEADLOCK_STATES, true)) {
                    throw $exception;
                }

                // A random, growing pause, so the victims do not collide again.
                Sleep::usleep(random_int(self::MINIMUM_DELAY_MICROSECONDS, self::MAXIMUM_DELAY_MICROSECONDS) * $attempt);
            }
        }
    }
}
