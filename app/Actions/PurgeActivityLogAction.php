<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\ActivityEventEnum;
use App\Exceptions\ActivityPurgeStoppedException;
use App\Services\ActivityPurgeLimitService;
use App\Services\ActivityRetentionService;
use Qiick\Audit\Audit;
use Qiick\Audit\Data\RetentionPurgeResultData;
use Throwable;

/**
 * The daily activity log purge with the policy of Settings → General. Each run leaves one entry in
 * the activity log, where the settings page reads the last result.
 */
final readonly class PurgeActivityLogAction
{
    public function __construct(
        private ActivityRetentionService $retention,
        private ActivityPurgeLimitService $limits,
    ) {}

    /** @throws Throwable the failure of the purge, after recording it */
    public function execute(): void
    {
        try {
            $this->retention->applyPolicy();
            $result = $this->limits->run(static fn (): RetentionPurgeResultData => Audit::prune());
        } catch (Throwable $purgeFailure) {
            // A blocked or broken database fails here too; it must not hide why the purge failed.
            rescue(fn () => $this->record(null, $purgeFailure instanceof ActivityPurgeStoppedException));

            throw $purgeFailure;
        }

        $this->record($result, $result->hasRemainingWork);
    }

    private function record(?RetentionPurgeResultData $result, bool $hasRemainingWork): void
    {
        // Its own short lock wait: the purge may have failed because the table is locked.
        $this->limits->run(static fn () => activity()
            ->causedByAnonymous()
            ->useLog('default')
            ->event(ActivityEventEnum::ActivityPurged->value)
            ->withProperties([
                'is_successful' => $result !== null,
                'deleted_rows' => $result === null ? null : $result->generalRows + $result->securityRows,
                // Until the work is complete, an excess may still be deletable.
                'is_over_limit' => $result !== null && ! $hasRemainingWork && $result->unmetCaps !== [],
                'has_remaining_work' => $hasRemainingWork,
            ])
            ->log('Activity log purged'));
    }
}
