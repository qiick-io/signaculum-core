<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\WebhookEventEnum;
use App\Models\Client;
use App\Services\WebhookDispatcherService;
use Laravel\Passport\Passport;

/**
 * Revokes an OIDC application and every Passport token it issued.
 *
 * Side effects: marks the client revoked and revokes related access/refresh tokens;
 * queues `application.deleted` webhooks when endpoints are subscribed.
 */
final class DeleteApplicationAction
{
    public function __construct(
        private readonly WebhookDispatcherService $webhookDispatcher,
    ) {}

    public function execute(Client $application): void
    {
        $payload = [
            'id' => $application->getKey(),
            'name' => $application->name,
        ];

        $application->getConnection()->transaction(static function () use ($application): void {
            $tokens = $application->tokens();
            $tokens->where('revoked', false)->update(['revoked' => true]);
            // A refresh may still be live when its associated access token was revoked.
            Passport::refreshToken()->newQuery()
                ->whereIn('access_token_id', $application->tokens()->select('id'))
                ->where('revoked', false)
                ->update(['revoked' => true]);
            $application->forceFill(['revoked' => true])->save();
        });

        $this->webhookDispatcher->dispatch(WebhookEventEnum::ApplicationDeleted, $payload);
    }
}
