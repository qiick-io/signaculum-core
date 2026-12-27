<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ActivityEventEnum;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Qiick\Audit\Anonymisation\ActivityAnonymiser;
use Qiick\Audit\Audit;
use Qiick\Audit\Contracts\AuditAnonymiserContract;
use Qiick\Audit\Data\AnonymisationReportData;
use Qiick\Audit\Data\ErasureSubjectData;
use Qiick\Audit\Erasure\ErasureReport;
use Qiick\Audit\Events\ActivityAnonymisedEvent;
use Qiick\Audit\Models\Activity;
use SensitiveParameter;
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
        private ?int $lastReferenceId = null,
        #[SensitiveParameter] private ?string $verifiedEmail = null,
        private ?CarbonInterface $emailOwnedSince = null,
        /** @var list<string> */
        private array $acceptedInvitationIds = [],
    ) {}

    /**
     * Limits the rows without an account to those that are certainly about this person. A failed sign-in
     * only names the email, so it must fall after the account got and verified it and before the erasure
     * freed it. An invitation must be one the account accepted.
     *
     * @param  list<string>  $acceptedInvitationIds
     */
    public function forErasure(#[SensitiveParameter] ?string $verifiedEmail, ?CarbonInterface $emailOwnedSince, int $lastActivityId, array $acceptedInvitationIds): self
    {
        return new self($this->packageAnonymiser, $lastActivityId, $verifiedEmail, $emailOwnedSince, $acceptedInvitationIds);
    }

    public function anonymise(ErasureSubjectData $subject): AnonymisationReportData
    {
        $activity = Activity::newConfiguredModel();
        $connection = $activity->getConnection();

        return $connection->transaction(function () use ($activity, $connection, $subject): AnonymisationReportData {
            $report = $this->anonymiseForErasure($activity, $subject, [], null, 'anonymise', false);
            $connection->afterCommit(fn () => event(new ActivityAnonymisedEvent($report->changed())));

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
        $identifiers = array_filter($subject->identifiers, fn (string $identifier): bool => $identifier === $this->verifiedEmail
            || filter_var($identifier, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) !== false
            || filter_var($identifier, FILTER_VALIDATE_IP) !== false
            || in_array($identifier, $publicIds, true));

        if (count($identifiers) !== count($subject->identifiers)) {
            $subject = new ErasureSubjectData($subject->refs, $subject->tombstone, array_values($identifiers));
        }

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
            Audit::recordErasure($anonymisedIds);
        }

        $table = $activityModel->getTable();
        $stores = $report->stores;
        $activityCounts = $stores[$table] ?? ['deleted' => 0, 'anonymised' => 0, 'kept' => 0, 'reason' => null];
        $activityCounts['anonymised'] += count($anonymisedIds);
        $stores[$table] = $activityCounts;

        return new ErasureReport($report->package, $report->mode, $report->dryRun, $stores);
    }

    /** @return list<array<array-key, mixed>> */
    public function ownedRowsForExport(Activity $activityModel, ErasureSubjectData $subject, array $publicIds, ?string $organisationId): array
    {
        $rows = [];

        foreach ($this->packageAnonymiser->ownedRowsForExport($activityModel, $subject, $publicIds, $organisationId) as $row) {
            $rows[$row['id']] = $row;
        }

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
            ->where(fn (Builder $query) => $query
                ->whereIn('event', ActivityEventEnum::withInvitedEmail())
                // Fortify's login field in Signaculum is email. The profile username is an OIDC claim.
                ->when($this->verifiedEmail !== null && $this->emailOwnedSince !== null, fn (Builder $owned) => $owned
                    ->orWhere(fn (Builder $signIns) => $signIns
                        ->where('log_name', 'auth')
                        ->where('event', ActivityEventEnum::Failed->value)
                        ->whereNull(['causer_type', Activity::idColumn('causer_id'), 'subject_type', Activity::idColumn('subject_id')])
                        ->where('created_at', '>', $activity->fromDateTime($this->emailOwnedSince)))))
            ->whereNotNull('properties')
            ->when($this->lastReferenceId !== null, fn (Builder $query) => $query->where('id', '<=', $this->lastReferenceId))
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

        if ($this->verifiedEmail === null || ! is_string($identifier) || mb_strtolower($identifier) !== mb_strtolower($this->verifiedEmail)) {
            return null;
        }

        $properties['identifier'] = $subject->tombstone;

        if (isset($properties['ip'])) {
            $properties['ip'] = $subject->tombstone;
        }

        return $properties;
    }
}
