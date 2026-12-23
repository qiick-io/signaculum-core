<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ActivityEventEnum;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Qiick\Audit\Anonymisation\ActivityAnonymiser;
use Qiick\Audit\Contracts\AuditAnonymiserContract;
use Qiick\Audit\Data\AnonymisationReportData;
use Qiick\Audit\Data\ErasureSubjectData;
use Qiick\Audit\Erasure\ErasureReport;
use Qiick\Audit\Events\ActivityAnonymisedEvent;
use Qiick\Audit\Models\Activity;
use Qiick\Audit\Services\ActivityChainService;
use Qiick\Audit\Services\AuditCommitService;
use stdClass;

/**
 * Preserves the package's ownership erasure and also scrubs the identity typed at a failed sign-in,
 * and named in an invitation that the person accepted. Failed sign-ins now store a keyed hash instead,
 * a pseudonym that only the retention removes; older ones have the typed value.
 */
final readonly class ActivityAnonymiserService implements AuditAnonymiserContract
{
    public function __construct(
        private ActivityAnonymiser $packageAnonymiser,
        private Repository $config,
        private ?int $lastReferenceId = null,
        private ?CarbonInterface $emailAssignedAt = null,
        /** @var list<string> */
        private array $acceptedInvitationIds = [],
    ) {}

    /**
     * Limits the rows without an account to those that are certainly about this person. A failed sign-in
     * only names the email, so it must fall after the account got it and before the erasure freed it; one
     * in the second of the change is ambiguous and stays. An invitation must be one the account accepted.
     *
     * @param  list<string>  $acceptedInvitationIds
     */
    public function forErasure(?CarbonInterface $emailAssignedAt, int $lastActivityId, array $acceptedInvitationIds): self
    {
        return new self($this->packageAnonymiser, $this->config, $lastActivityId, $emailAssignedAt, $acceptedInvitationIds);
    }

    public function anonymise(ErasureSubjectData $subject): AnonymisationReportData
    {
        $activity = Activity::newConfiguredModel();
        $connection = $activity->getConnection();

        return $connection->transaction(function () use ($activity, $connection, $subject): AnonymisationReportData {
            $report = $this->anonymiseForErasure($activity, $subject, [], null, 'anonymise', false);
            AuditCommitService::afterCommit($connection, fn () => event(new ActivityAnonymisedEvent($report->changed())));

            return new AnonymisationReportData($report->changed());
        });
    }

    public function anonymiseForErasure(
        Activity $activityModel,
        ErasureSubjectData $subject,
        array $publicIds,
        ?string $organisationId,
        string $mode,
        bool $isDryRun,
    ): ErasureReport {
        $report = $this->packageAnonymiser->anonymiseForErasure($activityModel, $subject, $publicIds, $organisationId, $mode, $isDryRun);
        $connection = $activityModel->getConnection();
        $now = Date::now('UTC');
        $utcTimestamp = $activityModel->fromDateTime($now);
        $anonymisedIds = [];

        $referenceRows = $this->referenceRows($activityModel, $organisationId);

        foreach ($referenceRows->lazyById() as $candidate) {
            if ($this->redactedProperties($candidate, $subject) === null) {
                continue;
            }

            $row = $isDryRun ? $candidate : (clone $referenceRows)->where('id', $candidate->id)->lockForUpdate()->first();

            if ($row === null || ($row->retain_until !== null && Date::parse($row->retain_until, 'UTC')->isAfter($now))) {
                continue;
            }

            $properties = $this->redactedProperties($row, $subject);

            if ($properties === null) {
                continue;
            }

            if (! $isDryRun) {
                $connection->table($activityModel->getTable())->where('id', $row->id)->update([
                    'properties' => json_encode($properties, JSON_THROW_ON_ERROR),
                    'anonymised_at' => $utcTimestamp,
                    'personal_salt' => null,
                ]);
            }

            $anonymisedIds[] = (string) $row->public_id;
        }

        if (! $isDryRun && $anonymisedIds !== []) {
            ActivityChainService::recordErasure($connection, $activityModel->getTable(), $this->config, $anonymisedIds);
        }

        $table = $activityModel->getTable();
        $stores = $report->stores;
        $activityCounts = $stores[$table] ?? ['deleted' => 0, 'anonymised' => 0, 'kept' => 0, 'reason' => null];
        $activityCounts['anonymised'] += count($anonymisedIds);
        $stores[$table] = $activityCounts;

        return new ErasureReport($report->package, $report->mode, $report->dryRun, $stores);
    }

    public function ownedRowsForExport(Activity $activityModel, ErasureSubjectData $subject, array $publicIds, ?string $organisationId): array
    {
        $rows = array_column($this->packageAnonymiser->ownedRowsForExport($activityModel, $subject, $publicIds, $organisationId), null, 'id');

        foreach ($this->referenceRows($activityModel, $organisationId)->lazyById() as $row) {
            if ($this->redactedProperties($row, $subject) !== null) {
                $rows[$row->id] = get_object_vars($row);
            }
        }

        ksort($rows);

        return array_values($rows);
    }

    private function referenceRows(Activity $activity, ?string $organisationId): Builder
    {
        return $activity->getConnection()->table($activity->getTable())
            ->whereIn('event', [
                ActivityEventEnum::Failed->value,
                ActivityEventEnum::OrganisationInvitationCreated->value,
                ActivityEventEnum::OrganisationInvitationResent->value,
                ActivityEventEnum::OrganisationInvitationRevoked->value,
            ])
            ->whereNotNull('properties')
            ->when($this->lastReferenceId !== null, fn (Builder $query) => $query
                ->where('id', '<=', $this->lastReferenceId)
                ->where(fn (Builder $owned) => $owned
                    ->where('event', '!=', ActivityEventEnum::Failed->value)
                    ->when($this->emailAssignedAt !== null, fn (Builder $signIns) => $signIns->orWhere('created_at', '>', $activity->fromDateTime($this->emailAssignedAt)))))
            ->when($organisationId !== null, fn (Builder $query) => $query->where('organisation_id', $organisationId));
    }

    /** @return array<string, mixed>|null */
    private function redactedProperties(stdClass $row, ErasureSubjectData $subject): ?array
    {
        $properties = json_decode((string) $row->properties, true);

        if (! is_array($properties)) {
            return null;
        }

        if ($row->event !== ActivityEventEnum::Failed->value) {
            // Never by the email: it can have been another person's when they were invited.
            if (! in_array($properties['invitation_id'] ?? null, $this->acceptedInvitationIds, true) || ($properties['email'] ?? $subject->tombstone) === $subject->tombstone) {
                return null;
            }

            // The request data belongs to whoever sent the invitation.
            return [...$properties, 'email' => $subject->tombstone];
        }

        $identifier = $properties['identifier'] ?? null;

        if (! is_string($identifier) || ! in_array(mb_strtolower($identifier), array_map(mb_strtolower(...), $subject->identifiers), true)) {
            return null;
        }

        $properties['identifier'] = $subject->tombstone;

        if (isset($properties['ip'])) {
            $properties['ip'] = $subject->tombstone;
        }

        return $properties;
    }
}
