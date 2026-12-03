<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ApiKey;
use App\Models\User;
use App\Services\Access\OrganisationPerimeterService;
use Qiick\ApiKeys\Contracts\ApiKeyRecordContract;
use Qiick\ApiKeys\Contracts\ExpiryRecipientResolverContract;
use Qiick\ApiKeys\Enums\ExpiryRecipientEnum;

/**
 * Who `api-keys:notify-expiring` warns about an expiring Admin API key
 * ({@see ExpiryRecipientResolverContract}): the owner and the issuer while they are still active
 * instance admins, and every active instance admin when neither is, so a key nobody can act on
 * never expires unannounced (decision 2026-11-22).
 */
final class ApiKeyExpiryRecipientService implements ExpiryRecipientResolverContract
{
    public function __construct(
        private readonly InstanceAdminPresenceService $instanceAdminPresenceService,
        private readonly OrganisationPerimeterService $perimeter,
    ) {}

    /**
     * @param  list<ExpiryRecipientEnum>  $roles
     * @return iterable<User>
     */
    public function recipientsFor(ApiKeyRecordContract $record, array $roles): iterable
    {
        if (! $record instanceof ApiKey) {
            return [];
        }

        if ($record->organisation_id !== null) {
            $owner = $record->owner;

            return $owner !== null && $this->instanceAdminPresenceService->isActiveInstanceAdmin($owner)
                && $this->perimeter->organisations($owner, 'manage', shouldIncludeInstance: false)->whereKey($record->organisation_id)->exists()
                ? [$owner] : [];
        }

        $candidates = [];

        if (in_array(ExpiryRecipientEnum::Owner, $roles, true)) {
            $candidates[] = $record->owner;
        }

        if (in_array(ExpiryRecipientEnum::Issuer, $roles, true)) {
            $candidates[] = $record->creator;
        }

        $recipients = collect($candidates)
            ->filter(fn (?User $candidate): bool => $candidate !== null && $this->instanceAdminPresenceService->isActiveInstanceAdmin($candidate))
            ->unique(static fn (User $recipient): mixed => $recipient->getKey())
            ->values();

        return $recipients->isEmpty()
            ? $this->instanceAdminPresenceService->activeInstanceAdmins()->filter(fn (User $admin): bool => $admin->isSuperAdmin())->all()
            : $recipients->all();
    }
}
