<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\HeldActivityErasure;
use App\Models\User;
use App\Services\ActivityAnonymiserService;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Qiick\Audit\Data\ErasureSubjectData;
use Qiick\Audit\Data\MorphReferenceData;
use Qiick\Audit\Erasure\AuditEraser;
use Qiick\Audit\Models\Activity;
use Throwable;

/**
 * Removes a person from the activity log. Rows under legal hold stay as they are, and the erasure
 * is kept, encrypted, until the last of those holds has ended.
 *
 * @phpstan-import-type HeldSubject from HeldActivityErasure
 */
final readonly class EraseActivityAction
{
    public function __construct(private ActivityAnonymiserService $anonymiser) {}

    /**
     * Call it inside the transaction of the erasure step, so a replay keeps one record per case.
     *
     * @param  HeldSubject  $subject
     * @param  int  $lastActivityId  the newest activity when the erasure freed the email, the same on every replay
     * @return int rows changed
     */
    public function execute(string $erasureRequestId, array $subject, int $lastActivityId): int
    {
        [$changedRows, $hasHeldRows] = $this->eraseFreeRows($subject, $lastActivityId);

        if ($hasHeldRows) {
            HeldActivityErasure::query()->updateOrCreate(['id' => $erasureRequestId], ['subject' => $subject, 'last_activity_id' => $lastActivityId]);
        }

        return $changedRows;
    }

    /** Continues the kept erasures. One that fails is logged and does not stop the others. */
    public function resume(): void
    {
        foreach (HeldActivityErasure::query()->pluck('id') as $id) {
            try {
                DB::transaction(function () use ($id): void {
                    $erasure = HeldActivityErasure::query()->whereKey($id)->lockForUpdate()->first();

                    if ($erasure !== null && ! $this->eraseFreeRows($erasure->subject, $erasure->last_activity_id)[1]) {
                        $erasure->delete();
                    }
                });
            } catch (Throwable $exception) {
                // No message and no exception: a query's bindings would carry the person's data.
                Log::error('The erasure of held activity failed.', ['erasure_request_id' => $id, 'exception' => $exception::class]);
            }
        }
    }

    /**
     * @param  HeldSubject  $subject
     * @return array{int, bool} rows changed, and whether rows of the person remain under legal hold
     */
    private function eraseFreeRows(array $subject, int $lastActivityId): array
    {
        $emailOwnedSince = $subject['emailOwnedSince'] ?? null;
        $anonymiser = $this->anonymiser->forErasure(
            $subject['verifiedEmail'] ?? null,
            $emailOwnedSince === null ? null : Date::parse($emailOwnedSince),
            $lastActivityId,
            $subject['invitationIds'],
        );
        // Held erasures from earlier versions did not record the source of their identifiers.
        $identifiers = array_key_exists('verifiedEmail', $subject) ? $subject['identifiers'] : [];
        // Looked up before and after, so a hold that ends or starts in between is not forgotten.
        $hadHeldRows = $this->hasHeldRows($anonymiser, $subject);
        $changedRows = new AuditEraser($anonymiser)
            ->erase($subject['userId'], $subject['userPublicId'], AuditEraser::ANONYMISE, $subject['publicIds'], $identifiers)
            ->changed();

        return [$changedRows, $hadHeldRows || $this->hasHeldRows($anonymiser, $subject)];
    }

    /** @param  HeldSubject  $subject */
    private function hasHeldRows(ActivityAnonymiserService $anonymiser, array $subject): bool
    {
        $activity = Activity::newConfiguredModel();
        $now = Date::now('UTC');

        // Finding the rows of the person reads far more.
        if (! $activity->newQuery()->useWritePdo()->where('is_erasure_record', false)->where('retain_until', '>', $now)->exists()) {
            return false;
        }

        $references = array_map(
            static fn (string $type): MorphReferenceData => new MorphReferenceData($type, $subject['userId']),
            array_values(array_unique([(new User)->getMorphClass(), User::class])),
        );
        $rows = $anonymiser->ownedRowsForExport(
            $activity,
            new ErasureSubjectData($references, config()->string('audit.erasure_tombstone')),
            array_map(strtolower(...), [$subject['userPublicId'], ...$subject['publicIds']]),
            null,
        );

        return array_any($rows, static fn (array $row): bool => ! $row['is_erasure_record']
            && $row['retain_until'] !== null
            && Date::parse($row['retain_until'], 'UTC')->isAfter($now));
    }
}
