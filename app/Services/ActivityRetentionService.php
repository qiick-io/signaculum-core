<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ActivityEventEnum;
use Qiick\Audit\Audit;
use Qiick\Audit\Models\Activity;

/**
 * Activity log retention (Settings → General) over qiick/laravel-audit, which owns the purge, the
 * age floors and the legal holds.
 */
final readonly class ActivityRetentionService
{
    /** The longest age qiick/laravel-audit accepts. */
    public const int MAXIMUM_AGE_DAYS = 365000;

    /** The commands that delete activity: AppServiceProvider applies the saved policy to each. */
    public const array PURGE_COMMANDS = ['audit:prune', 'activitylog:clean'];

    public function __construct(private SettingsRepositoryService $settings) {}

    /**
     * Puts the saved policy in the config the package reads. The age never goes on
     * `audit.retention_days`: raising that floor makes audit:verify report the gaps of earlier
     * purges as chain breaks.
     */
    public function applyPolicy(): void
    {
        config([
            'audit.retention.keep_latest' => $this->settings->activityKeepLatest(),
            'audit.retention.max_age_days' => $this->settings->activityRetentionDays(),
            'audit.retention.max_rows' => $this->settings->activityMaxRows(),
        ]);
    }

    /**
     * @return array{minimumAgeDays: int, securityMinimumAgeDays: int, securityLogNames: list<string>}
     */
    public function floors(): array
    {
        /** @var non-empty-list<string> $securityLogNames */
        $securityLogNames = config()->array('audit.security_log_names');

        return [
            'minimumAgeDays' => Audit::retentionPolicy()->minimumAgeDays,
            'securityMinimumAgeDays' => Audit::retentionPolicy($securityLogNames[0])->minimumAgeDays,
            'securityLogNames' => $securityLogNames,
        ];
    }

    /**
     * The last scheduled purge, from the entry PurgeActivityLogAction wrote; null before the first.
     *
     * @return array{at: string|null, isSuccessful: bool, deletedRows: int|null, clearedRows: int|null, clearedInvitationRows: int|null, isOverLimit: bool, hasRemainingWork: bool}|null
     */
    public function lastPurge(): ?array
    {
        $activity = Activity::query()->where('event', ActivityEventEnum::ActivityPurged->value)->latest('created_at')->latest('id')->first();

        if (! $activity instanceof Activity) {
            return null;
        }

        $deletedRows = $activity->properties?->get('deleted_rows');
        $clearedRows = $activity->properties?->get('cleared_rows');
        $clearedInvitationRows = $activity->properties?->get('cleared_invitation_rows');

        return [
            'at' => $activity->created_at?->toIso8601String(),
            'isSuccessful' => $activity->properties?->get('is_successful') === true,
            'deletedRows' => is_int($deletedRows) ? $deletedRows : null,
            'clearedRows' => is_int($clearedRows) ? $clearedRows : null,
            'clearedInvitationRows' => is_int($clearedInvitationRows) ? $clearedInvitationRows : null,
            'isOverLimit' => $activity->properties?->get('is_over_limit') === true,
            'hasRemainingWork' => $activity->properties?->get('has_remaining_work') === true,
        ];
    }

    /**
     * The checks of `audit:check --quick`: whether the purge can run (cache locks, floors, table).
     *
     * @return array{isReady: bool, message: string}
     */
    public function readiness(): array
    {
        $readiness = Audit::readiness();

        return ['isReady' => $readiness->isReady, 'message' => implode(' ', $readiness->problems)];
    }
}
