<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\AgentData;
use App\Data\IssuedAgentData;
use App\Enums\PrincipalTypeEnum;
use App\Listeners\RevokeDeactivatedPrincipalClientsListener;
use App\Models\Client;
use App\Models\OrganisationMembership;
use App\Models\Principal;
use App\Models\User;
use App\Services\Access\OrganisationPerimeterService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\ClientRepository;
use Qiick\Access\Contracts\PrincipalDirectoryContract;

/**
 * Creates an agent or service principal (#317) through qiick/laravel-access'
 * {@see PrincipalDirectoryContract::createService()}, with its own confidential OAuth client that may use
 * client_credentials only: no password, no redirect URI, no user login. When an owner is given,
 * the principal is owned by that member's `user` principal, so offboarding or erasing the member
 * suspends it ({@see RevokeDeactivatedPrincipalClientsListener}).
 *
 * Side effects: one `principals` row, one `oauth_clients` row (hashed secret), and a `created`
 * entry in the `agents` activity log, all in one transaction.
 *
 * @throws ValidationException when the owner is not an active member of the organisation
 */
final class CreateAgentAction
{
    public function __construct(
        private readonly PrincipalDirectoryContract $principalDirectory,
        private readonly ClientRepository $clientRepository,
        private readonly OrganisationPerimeterService $perimeter,
    ) {}

    public function execute(AgentData $agentData, User $createdBy): IssuedAgentData
    {
        return DB::transaction(function () use ($agentData, $createdBy): IssuedAgentData {
            $organisationId = strtolower($agentData->organisationId);

            if (! $this->perimeter->organisations($createdBy, 'manage')->whereKey($organisationId)->exists()) {
                throw new AuthorizationException;
            }

            $ownerPrincipal = $agentData->ownerEmail === null ? null : $this->activeMemberPrincipal($agentData->ownerEmail, $organisationId);

            $createdPrincipal = $this->principalDirectory->createService(
                $agentData->type->value,
                $organisationId,
                $agentData->name,
                $ownerPrincipal,
                $createdBy,
            );
            $principal = Principal::query()->whereKey($createdPrincipal->getKey())->firstOrFail();

            /** @var Client $client */
            $client = $this->clientRepository->createClientCredentialsGrantClient($agentData->name);
            // Passport keeps the plain secret on the instance only until the next refresh.
            $plainTextSecret = (string) $client->plainSecret;
            $client->forceFill(['principal_id' => $principal->getKey()])->save();

            activity('agents')
                ->performedOn($principal)
                ->causedBy($createdBy)
                ->event('created')
                ->withProperties([
                    'type' => $principal->type,
                    'organisation_id' => $principal->organisation_id,
                    'owner_principal_id' => $principal->owner_principal_id,
                    'client_id' => $client->getKey(),
                ])
                ->log('Agent created');

            return new IssuedAgentData($principal, $client, $plainTextSecret);
        });
    }

    private function activeMemberPrincipal(string $email, string $organisationId): Principal
    {
        $ownerPrincipal = Principal::query()
            ->active()
            ->where('type', PrincipalTypeEnum::User->value)
            ->where('organisation_id', $organisationId)
            ->whereIn('user_id', OrganisationMembership::query()->where('organisation_id', $organisationId)->select('user_id'))
            ->whereHas('user', static fn (Builder $users) => $users->where('email', $email)->where('is_active', true))
            ->first();

        if (! $ownerPrincipal instanceof Principal) {
            throw ValidationException::withMessages([
                'owner_email' => __('The owner must be an active member of the organisation.'),
            ]);
        }

        return $ownerPrincipal;
    }
}
