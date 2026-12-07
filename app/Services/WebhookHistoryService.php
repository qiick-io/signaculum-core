<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\MySqlConnection;
use Qiick\Outbound\Models\WebhookDelivery;
use Qiick\Outbound\Models\WebhookEndpoint;

/** Loads the settings page's delivery summaries in one read, with a limit per endpoint. */
final class WebhookHistoryService
{
    private const int RECENT_DELIVERY_LIMIT = 5;

    private const array DELIVERY_COLUMNS = [
        'id', 'endpoint_id', 'event_id', 'event_type', 'status', 'last_http_status', 'attempts_count', 'created_at',
    ];

    /** @return Collection<int, WebhookEndpoint> */
    public function endpointsWithRecentDeliveries(): Collection
    {
        $endpoints = WebhookEndpoint::query()->with('subscriptions')->latest()->orderByDesc('id')->get();

        if ($endpoints->isEmpty()) {
            return $endpoints;
        }

        $connection = $endpoints->firstOrFail()->getConnection();

        if ($connection->getDriverName() !== 'pgsql'
            && ! ($connection instanceof MySqlConnection && ! $connection->isMaria())) {
            return $endpoints->load(['deliveries' => static fn ($deliveries) => $deliveries
                ->select(self::DELIVERY_COLUMNS)
                ->latest()->orderByDesc('id')
                ->limit(self::RECENT_DELIVERY_LIMIT)]);
        }

        // Rank ids through the endpoint/time index before fetching delivery rows.
        // SQLite and MariaDB use Laravel's partitioned eager limit above.
        $recentDeliveries = WebhookDelivery::query()
            ->select('id')
            ->whereColumn('webhook_deliveries.endpoint_id', 'webhook_endpoints.id')
            ->latest()->orderByDesc('id')
            ->limit(self::RECENT_DELIVERY_LIMIT);
        $deliveriesByEndpoint = WebhookDelivery::query()
            ->from('webhook_endpoints')
            ->joinLateral($recentDeliveries, 'recent_deliveries')
            ->join('webhook_deliveries', 'webhook_deliveries.id', '=', 'recent_deliveries.id')
            ->whereIntegerInRaw('webhook_endpoints.id', $endpoints->modelKeys())
            ->orderByDesc('webhook_deliveries.created_at')->orderByDesc('webhook_deliveries.id')
            ->get(array_map(static fn (string $column): string => 'webhook_deliveries.'.$column, self::DELIVERY_COLUMNS))
            ->groupBy('endpoint_id');

        foreach ($endpoints as $endpoint) {
            $endpoint->setRelation('deliveries', $deliveriesByEndpoint->get($endpoint->getKey(), new Collection));
        }

        return $endpoints;
    }
}
