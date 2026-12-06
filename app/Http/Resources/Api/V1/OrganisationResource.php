<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Models\Organisation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Admin REST API organisation representation.
 *
 * @mixin Organisation
 */
final class OrganisationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Organisation $organisation */
        $organisation = $this->resource;

        return [
            'id' => $organisation->getKey(),
            'name' => $organisation->name,
            'slug' => $organisation->slug,
            'is_mfa_required' => (bool) $organisation->is_mfa_required,
            'created_at' => $organisation->created_at?->toIso8601String(),
            'updated_at' => $organisation->updated_at?->toIso8601String(),
        ];
    }
}
