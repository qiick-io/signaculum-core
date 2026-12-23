<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\ActivityEventEnum;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Qiick\Audit\Actions\ClearExpiredContextAction;
use Qiick\Audit\Audit;
use Qiick\Audit\Models\Activity;

/**
 * Removes the invited email from the invitation entries that the purge keeps past their maximum age,
 * because they are among the newest. qiick/laravel-audit removes the IP address, user agent and
 * sign-in identifier itself, but its list of properties applies to every log and event, and an email
 * elsewhere is not an invitation.
 */
final readonly class ClearExpiredInvitedEmailAction
{
    private const string INVITED_EMAIL_KEY = 'email';

    private const int CHUNK_SIZE = 500;

    private const int NANOSECONDS_PER_SECOND = 1_000_000_000;

    public function __construct(private Repository $config) {}

    /**
     * Applies the retention policy in the config, within its own budget of the size of one purge.
     *
     * @return array{clearedRows: int, hasRemainingWork: bool}
     */
    public function execute(): array
    {
        $deadline = hrtime(true) + config()->integer('audit.prune.max_seconds_per_run') * self::NANOSECONDS_PER_SECOND;
        $remainingRows = config()->integer('audit.prune.max_rows_per_run');
        $clearEmail = new ClearExpiredContextAction($this->config, [self::INVITED_EMAIL_KEY]);
        $clearedRows = 0;
        $lastId = 0;

        while ($remainingRows > 0 && hrtime(true) < $deadline) {
            /** @var list<int> $ids */
            $ids = $this->expiredEntries()->where('id', '>', $lastId)->orderBy('id')
                ->limit(min(self::CHUNK_SIZE, $remainingRows))->pluck('id')->all();

            if ($ids === []) {
                return ['clearedRows' => $clearedRows, 'hasRemainingWork' => false];
            }

            // Selects the entries again under a lock, and records the change in the audit chain.
            $clearedRows += $clearEmail->execute($this->expiredEntries(), $ids);
            $lastId = end($ids);
            $remainingRows -= count($ids);
        }

        return ['clearedRows' => $clearedRows, 'hasRemainingWork' => $this->expiredEntries()->where('id', '>', $lastId)->exists()];
    }

    private function expiredEntries(): Builder
    {
        $activity = Activity::newConfiguredModel();
        $now = Date::now('UTC');
        /** @var non-empty-list<string> $securityLogNames */
        $securityLogNames = config()->array('audit.security_log_names');
        // The larger of the saved maximum age and the security minimum, as for the visitor details.
        $expiresBefore = $now->subDays(Audit::retentionPolicy($securityLogNames[0])->maxAgeDays);

        return $activity->getConnection()->table($activity->getTable())->useWritePdo()
            ->where('is_erasure_record', false)
            ->where('created_at', '<', $activity->fromDateTime($expiresBefore))
            ->where(fn (Builder $holds) => $holds->whereNull('retain_until')->orWhere('retain_until', '<=', $activity->fromDateTime($now)))
            ->whereIn('event', ActivityEventEnum::withInvitedEmail())
            ->whereNotNull('properties->'.self::INVITED_EMAIL_KEY);
    }
}
