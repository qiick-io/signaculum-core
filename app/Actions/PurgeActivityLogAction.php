<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\ActivityEventEnum;
use App\Services\ActivityRetentionService;
use App\Support\DatabaseFailureLogService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Qiick\Audit\Audit;
use Qiick\Audit\Data\RetentionPurgeResultData;
use RuntimeException;
use Throwable;

/**
 * The daily activity log purge with the policy of Settings → General, which also removes the
 * invited email from the expired invitations it keeps. The two parts have a budget each. Each run
 * leaves one entry in the activity log, where the settings page reads the last result.
 */
final readonly class PurgeActivityLogAction
{
    public function __construct(
        private ActivityRetentionService $retention,
        private ClearExpiredInvitedEmailAction $clearExpiredInvitedEmail,
    ) {}

    /** @throws Throwable the failure of the purge, or the chains it skipped, after recording it */
    public function execute(): void
    {
        try {
            $this->retention->applyPolicy();
            $result = Audit::prune();
            $invitations = Audit::withStatementLimits($this->clearExpiredInvitedEmail->execute(...));
        } catch (Throwable $purgeFailure) {
            // A query failure is normally a statement at its database timeout: the next run continues.
            $this->record(null, null, $purgeFailure instanceof QueryException);

            throw $purgeFailure;
        }

        $this->record($result, $invitations['clearedRows'], $result->hasRemainingWork || $invitations['hasRemainingWork']);

        if ($result->failedChains !== []) {
            // Healthy chains were purged; a chain that failed verification or awaits review keeps its rows.
            throw new RuntimeException('The activity log purge skipped audit chains that failed verification or await review: '.implode(', ', $result->failedChains).'. Run audit:verify for findings.');
        }
    }

    /**
     * Has short limits too, because what blocked the purge can block this entry. A failure goes to the application log and, even if that fails too, never replaces the error of the purge.
     */
    private function record(?RetentionPurgeResultData $result, ?int $clearedInvitationRows, bool $hasRemainingWork): void
    {
        $outcome = [
            // A partial purge counts as failed, so the settings page points to the status and the log.
            'is_successful' => $result !== null && $result->failedChains === [],
            'deleted_rows' => $result === null ? null : $result->generalRows + $result->securityRows,
            'cleared_rows' => $result?->clearedContextRows,
            // Apart, because one entry can lose both.
            'cleared_invitation_rows' => $clearedInvitationRows,
            // Until the work is complete, an excess may still be deletable.
            'is_over_limit' => $result !== null && ! $result->hasRemainingWork && $result->unmetCaps !== [],
            'has_remaining_work' => $hasRemainingWork,
        ];

        try {
            Audit::withStatementLimits(static fn () => activity()
                ->causedByAnonymous()
                ->useLog('default')
                ->event(ActivityEventEnum::ActivityPurged->value)
                ->withProperties($outcome)
                ->log('Activity log purged'));
        } catch (Throwable $recordFailure) {
            $context = DatabaseFailureLogService::context($recordFailure) ?? [...$outcome, 'exception' => $recordFailure];
            rescue(static fn () => Log::error('The outcome of the activity log purge could not be recorded.', $context), report: false);
        }
    }
}
