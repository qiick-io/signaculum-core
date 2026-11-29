<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Principal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One agent or service principal on Admin → Agents (#317). `is_active` is the stored state
 * (suspended or expired); an inactive owner suspends the agent through the package cascade.
 *
 * @mixin Principal
 */
final class AgentResource extends JsonResource
{
    /**
     * @return array{
     *     id: string,
     *     name: string,
     *     type: string,
     *     organisation_name: string|null,
     *     owner_name: string|null,
     *     client_id: string|null,
     *     is_active: bool,
     *     deactivated_at: string|null,
     *     created_at: string|null,
     * }
     */
    public function toArray(Request $request): array
    {
        /** @var Principal $principal */
        $principal = $this->resource;

        return [
            'id' => (string) $principal->getKey(),
            'name' => $principal->name,
            'type' => $principal->type,
            'organisation_name' => $principal->organisation?->name,
            'owner_name' => $principal->owner?->name,
            'client_id' => $principal->oauthClient?->getKey(),
            'is_active' => $principal->deactivated_at === null && ($principal->expires_at === null || $principal->expires_at->isFuture()),
            'deactivated_at' => $principal->deactivated_at?->toIso8601String(),
            'created_at' => $principal->created_at?->toIso8601String(),
        ];
    }
}
