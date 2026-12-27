<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\WebhookEventEnum;
use App\Jobs\SendWebhookDeliveriesJob;
use Illuminate\Support\Str;
use Qiick\Outbound\Delivery\WebhookDeliveryCoordinator;
use Qiick\Outbound\Webhooks\WebhookMessage;

/**
 * Fans a domain event out to every active webhook endpoint subscribed to its type, through
 * qiick/laravel-outbound: Standard Webhooks envelope `{type, timestamp, data}` and headers
 * (`webhook-id`, `webhook-timestamp`, `webhook-signature`), signed with the endpoint's `whsec_`
 * secrets.
 *
 * Side effects: stores one pending delivery per subscribed endpoint, with the exact body every
 * attempt signs, and queues one {@see SendWebhookDeliveriesJob} (after commit) for the first
 * attempt; `outbound:work-deliveries`, scheduled every five seconds, sends the retries.
 *
 * Every delivery about a person carries that user's `subject` (the fleet public id) as
 * `subject_public_id`, so the erasure orchestrator's OutboundEraser can cancel it and clear
 * its body; a delivery without one would keep the body until the payload retention expires.
 */
final class WebhookDispatcherService
{
    public function __construct(
        private readonly WebhookDeliveryCoordinator $webhookDeliveryCoordinator,
    ) {}

    /**
     * @param  array<string, mixed>  $data  `id` (user.*) or `user_id` (membership) is the user's subject
     */
    public function dispatch(WebhookEventEnum $event, array $data): void
    {
        $subjectKey = match ($event) {
            WebhookEventEnum::OrganisationMembershipChanged => 'user_id',
            WebhookEventEnum::ApplicationCreated, WebhookEventEnum::ApplicationDeleted => null,
            default => 'id',
        };
        $subjectPublicId = $subjectKey === null ? null : $data[$subjectKey] ?? null;

        $deliveries = $this->webhookDeliveryCoordinator->dispatch(
            new WebhookMessage(
                'msg_'.Str::ulid(),
                $event->value,
                now()->toDateTimeImmutable(),
                $data,
            ),
            subjectPublicId: is_string($subjectPublicId) ? $subjectPublicId : null,
        );

        if ($deliveries->isNotEmpty()) {
            SendWebhookDeliveriesJob::dispatch();
        }
    }
}
