<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\ApplicationData;
use App\Enums\WebhookEventEnum;
use App\Models\Client;
use App\Services\WebhookDispatcherService;
use Laravel\Passport\ClientRepository;

/**
 * Registers an authorization-code OIDC application through Passport's ClientRepository.
 *
 * Side effects: creates an `oauth_clients` row (random secret when confidential);
 * queues `application.created` webhooks when endpoints are subscribed.
 * Opt-in `client_credentials` is written onto `grant_types` after Passport's create.
 */
final class CreateApplicationAction
{
    public function __construct(
        private readonly ClientRepository $clientRepository,
        private readonly WebhookDispatcherService $webhookDispatcher,
    ) {}

    /**
     * @param  list<string>|null  $grantTypes  Narrower grants negotiated at the registration endpoint.
     * @param  list<string>|null  $scopes  Requested scope ceiling, or null for the provider's default.
     */
    public function execute(ApplicationData $applicationData, ?array $grantTypes = null, ?array $scopes = null, ?string $initialAccessTokenId = null): Client
    {
        $client = (new Client)->getConnection()->transaction(fn (): Client => $this->store($applicationData, $grantTypes, $scopes, $initialAccessTokenId));

        $this->webhookDispatcher->dispatch(WebhookEventEnum::ApplicationCreated, [
            'id' => $client->getKey(),
            'name' => $client->name,
        ]);

        return $client;
    }

    /**
     * Persist the client and its negotiated restrictions together.
     *
     * @param  list<string>|null  $grantTypes
     * @param  list<string>|null  $scopes
     */
    private function store(ApplicationData $applicationData, ?array $grantTypes, ?array $scopes, ?string $initialAccessTokenId): Client
    {
        /** @var Client $client */
        $client = $this->clientRepository->createAuthorizationCodeGrantClient(
            $applicationData->name,
            $applicationData->redirectUris,
            $applicationData->isConfidential,
        );

        // Passport hashes `secret` and keeps the plain value on `$client->plainSecret` only
        // until the model is refreshed; capture it before we touch the row again.
        $plainSecret = $client->plainSecret;

        $client->forceFill([
            'is_first_party' => $applicationData->isFirstParty,
            'is_pushed_authorization_required' => $applicationData->isPushedAuthorizationRequired,
            'grant_types' => $grantTypes ?? $applicationData->grantTypes(),
            'post_logout_redirect_uris' => $applicationData->postLogoutRedirectUris ?: null,
            'frontchannel_logout_uri' => $applicationData->frontchannelLogoutUri ?: null,
            'is_frontchannel_logout_session_required' => $applicationData->isFrontchannelLogoutSessionRequired ?? $client->is_frontchannel_logout_session_required,
            'backchannel_logout_uri' => $applicationData->backchannelLogoutUri ?: null,
            'is_backchannel_logout_session_required' => $applicationData->isBackchannelLogoutSessionRequired ?? false,
        ])->save();

        if ($initialAccessTokenId !== null) {
            $client->dynamicRegistration()->forceCreate([
                'initial_access_token_id' => $initialAccessTokenId,
                'scopes' => $scopes,
            ]);
        }

        $client->plainSecret = $plainSecret;

        return $client;
    }
}
