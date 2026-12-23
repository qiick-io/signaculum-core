<?php

declare(strict_types=1);

namespace App\Actions;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Qiick\Audit\Audit;
use Qiick\Audit\Models\Activity;
use Qiick\Audit\Services\ActivityChainService;

/**
 * Data minimisation for the sign-in log: an entry past its maximum age that the purge keeps, because
 * it is one of the newest, loses what identifies the visitor. The entry itself stays. Each change is
 * recorded as an erasure in the audit chain, so audit:verify accepts it.
 */
final readonly class ClearExpiredSignInContextAction
{
    private const string LOG_NAME = 'auth';

    /** The request, and the email typed at a failed sign-in or its keyed hash. */
    private const array CONTEXT_KEYS = ['ip', 'ip_address', 'user_agent', 'identifier', 'identifier_hash'];

    private const int CHUNK_SIZE = 500;

    private const int NANOSECONDS_PER_SECOND = 1_000_000_000;

    public function __construct(private Repository $config) {}

    /**
     * Applies the retention policy in the config, within the budget of one purge.
     *
     * @return bool whether entries are left for the next run
     */
    public function execute(): bool
    {
        $deadline = hrtime(true) + config()->integer('audit.prune.max_seconds_per_run') * self::NANOSECONDS_PER_SECOND;
        $remainingRows = config()->integer('audit.prune.max_rows_per_run');
        $lastId = 0;

        while ($remainingRows > 0 && hrtime(true) < $deadline) {
            /** @var list<int> $ids */
            $ids = $this->expiredEntries()->where('id', '>', $lastId)->orderBy('id')
                ->limit(min(self::CHUNK_SIZE, $remainingRows))->pluck('id')->all();

            if ($ids === []) {
                return false;
            }

            $this->clear($ids);
            $lastId = end($ids);
            $remainingRows -= count($ids);
        }

        return $this->expiredEntries()->where('id', '>', $lastId)->exists();
    }

    /** @param list<int> $ids */
    private function clear(array $ids): void
    {
        $activity = Activity::newConfiguredModel();
        $connection = $activity->getConnection();

        $connection->transaction(function () use ($activity, $connection, $ids): void {
            // Selected again under the lock: a legal hold can have started since.
            $entries = $this->expiredEntries()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id', 'public_id', 'properties']);
            $clearedIds = [];

            foreach ($entries as $entry) {
                $properties = json_decode((string) $entry->properties, flags: JSON_THROW_ON_ERROR);

                foreach (self::CONTEXT_KEYS as $key) {
                    unset($properties->{$key});
                }

                $connection->table($activity->getTable())->where('id', $entry->id)->update([
                    'properties' => json_encode($properties, JSON_THROW_ON_ERROR),
                    'anonymised_at' => $activity->fromDateTime(Date::now('UTC')),
                    'personal_salt' => null,
                ]);
                $clearedIds[] = (string) $entry->public_id;
            }

            if ($clearedIds !== []) {
                ActivityChainService::recordErasure($connection, $activity->getTable(), $this->config, $clearedIds);
            }
        });
    }

    private function expiredEntries(): Builder
    {
        $activity = Activity::newConfiguredModel();
        $now = Date::now('UTC');
        // The larger of the saved maximum age and the security minimum.
        $expiresBefore = $now->subDays(Audit::retentionPolicy(self::LOG_NAME)->maxAgeDays);

        return $activity->getConnection()->table($activity->getTable())->useWritePdo()
            ->where('log_name', self::LOG_NAME)
            ->where('is_erasure_record', false)
            ->where('created_at', '<', $activity->fromDateTime($expiresBefore))
            ->where(fn (Builder $holds) => $holds->whereNull('retain_until')->orWhere('retain_until', '<=', $activity->fromDateTime($now)))
            ->where(function (Builder $context): void {
                foreach (self::CONTEXT_KEYS as $key) {
                    $context->orWhereNotNull('properties->'.$key);
                }
            });
    }
}
