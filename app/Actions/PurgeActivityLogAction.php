<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\ActivityEventEnum;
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
    public function __construct(private ActivityRetentionService $retention) {}

    /** @throws Throwable the failure of the purge, after recording it */
    public function execute(): void
    {
        try {
            $this->retention->applyPolicy();
            $result = Audit::prune();
        } catch (Throwable $purgeFailure) {
            // A database that is down fails here too; it must not hide why the purge failed.
            rescue(fn () => $this->record(null));

            throw $purgeFailure;
        }

        $this->record($result);
    }

    private function record(?RetentionPurgeResultData $result): void
    {
        $hasRemainingWork = $result !== null && $result->hasRemainingWork;

        activity()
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
            ->log('Activity log purged');
    }
}
