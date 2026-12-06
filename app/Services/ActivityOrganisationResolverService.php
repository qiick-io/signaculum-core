<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\OrganisationMembership;
use App\Models\Principal;
use App\Models\UserGroup;
use Illuminate\Database\Eloquent\Model;

/**
 * Resolves the organisation id that should stamp an activity row.
 *
 * Prefer an explicit property, then the subject when it is an organisation or
 * belongs to one. Non-organisation actions stay null. Do not probe arbitrary
 * models for `organisation_id`: under Model::shouldBeStrict() that throws.
 */
final class ActivityOrganisationResolverService
{
    /**
     * @param  array<string, mixed>  $properties
     */
    public function resolve(?Model $subject, array $properties = []): ?string
    {
        $fromProperties = $properties['organisation_id'] ?? null;

        if (is_string($fromProperties) && $fromProperties !== '') {
            return $fromProperties;
        }

        return $this->fromSubject($subject);
    }

    private function fromSubject(?Model $subject): ?string
    {
        if ($subject === null) {
            return null;
        }

        if ($subject instanceof Organisation) {
            return (string) $subject->getKey();
        }

        if ($subject instanceof ApiKey || $subject instanceof Principal || $subject instanceof UserGroup) {
            return $subject->organisation_id;
        }

        if ($subject instanceof OrganisationMembership || $subject instanceof OrganisationInvitation) {
            $organisationId = $subject->organisation_id;

            return $organisationId !== '' ? $organisationId : null;
        }

        return null;
    }
}
