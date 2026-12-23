<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\ActivityEventEnum;
use App\Exceptions\ActivityPurgeStoppedException;
use App\Services\ActivityPurgeLimitService;
use App\Services\ActivityRetentionService;
use Illuminate\Support\Facades\Log;
use Qiick\Audit\Audit;
use Qiick\Audit\Data\RetentionPurgeResultData;
use Throwable;

/**
 * The daily activity log purge with the policy of Settings → General, which also clears the personal
 * context of the expired sign-ins and invitations it keeps. The two parts have a budget each. Each run leaves one entry in
 * the activity log, where the settings page reads the last result.
 */
final readonly class PurgeActivityLogAction
{
    public function __construct(
        private ActivityRetentionService $retention,
        private ActivityPurgeLimitService $limits,
        private ClearExpiredPersonalContextAction $clearExpiredPersonalContext,
    ) {}

    /** @throws Throwable the failure of the purge, after recording it */
    public function execute(): void
    {
        try {
            $this->retention->applyPolicy();
            $result = $this->limits->run(static fn (): RetentionPurgeResultData => Audit::prune());
            $hasRemainingContext = $this->limits->run($this->clearExpiredPersonalContext->execute(...));
        } catch (Throwable $purgeFailure) {
            $this->record(null, $purgeFailure instanceof ActivityPurgeStoppedException);

            throw $purgeFailure;
        }

        $this->record($result, $result->hasRemainingWork || $hasRemainingContext);
    }

    /**
     * Has its own short lock wait, because what blocked the purge can block this entry too. A failure
     * goes to the application log and, even if that fails too, never replaces the error of the purge.
     */
    private function record(?RetentionPurgeResultData $result, bool $hasRemainingWork): void
    {
        $outcome = [
            'is_successful' => $result !== null,
            'deleted_rows' => $result === null ? null : $result->generalRows + $result->securityRows,
            // Until the work is complete, an excess may still be deletable.
            'is_over_limit' => $result !== null && ! $result->hasRemainingWork && $result->unmetCaps !== [],
            'has_remaining_work' => $hasRemainingWork,
        ];

        try {
            $this->limits->run(static fn () => activity()
                ->causedByAnonymous()
                ->useLog('default')
                ->event(ActivityEventEnum::ActivityPurged->value)
                ->withProperties($outcome)
                ->log('Activity log purged'));
        } catch (Throwable $recordFailure) {
            rescue(static fn () => Log::error('The outcome of the activity log purge could not be recorded.', [...$outcome, 'exception' => $recordFailure]), report: false);
        }
    }
}
