<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\CommandPaletteSearchResultData;
use App\Enums\PermissionEnum;
use App\Models\Organisation;
use App\Models\User;
use App\Services\Access\OrganisationPerimeterService;
use Illuminate\Support\Facades\Gate;
use Qiick\Access\EffectivePermissionResolver;

/**
 * Permission-scoped record search for the command palette.
 */
final class CommandPaletteSearchService
{
    private const int GROUP_LIMIT = 6;

    public function __construct(
        private readonly EffectivePermissionResolver $permissionResolver,
        private readonly OrganisationPerimeterService $perimeter,
    ) {}

    /**
     * @return list<array{type: string, items: list<array{id: string, label: string, url: string, description?: string}>}>
     */
    public function search(User $user, string $query): array
    {
        $groups = [];
        $prefix = strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';

        if ($this->permissionResolver->hasPermission($user, PermissionEnum::CanShowUsers->value)) {
            $groups[] = [
                'type' => 'users',
                'items' => $this->users($user, $prefix),
            ];
        }

        if (Gate::forUser($user)->allows('viewAny', Organisation::class)) {
            $groups[] = [
                'type' => 'organisations',
                'items' => $this->organisations($user, $prefix),
            ];
        }

        return array_values(array_filter(
            $groups,
            static fn (array $group): bool => $group['items'] !== [],
        ));
    }

    /**
     * @return list<array{id: string, label: string, url: string, description?: string}>
     */
    private function users(User $user, string $prefix): array
    {
        $matches = $this->perimeter->visibleUsers($user, 'manage')
            ->where(function ($builder) use ($prefix): void {
                $builder
                    ->whereRaw("first_name LIKE ? ESCAPE '!'", [$prefix])
                    ->orWhereRaw("last_name LIKE ? ESCAPE '!'", [$prefix])
                    ->orWhereRaw("email LIKE ? ESCAPE '!'", [$prefix]);
            })
            ->orderBy('first_name')
            ->limit(self::GROUP_LIMIT)
            ->get(['id', 'subject', 'first_name', 'last_name', 'email']);

        $items = [];

        foreach ($matches as $match) {
            $items[] = (new CommandPaletteSearchResultData(
                id: 'users:'.$match->subject,
                label: trim($match->first_name.' '.($match->last_name ?? '')),
                url: '/admin/users?search='.rawurlencode($match->email),
                description: $match->email,
            ))->toArray();
        }

        return $items;
    }

    /**
     * @return list<array{id: string, label: string, url: string, description?: string}>
     */
    private function organisations(User $user, string $prefix): array
    {
        $organisations = $this->perimeter->organisations($user)
            ->whereRaw("name LIKE ? ESCAPE '!'", [$prefix])
            ->orderBy('name')
            ->limit(self::GROUP_LIMIT)
            ->get(['id', 'name', 'slug']);

        $items = [];

        foreach ($organisations as $organisation) {
            $items[] = (new CommandPaletteSearchResultData(
                id: 'organisations:'.$organisation->id,
                label: $organisation->name,
                url: route('organisations.show', $organisation, absolute: false),
                description: $organisation->slug,
            ))->toArray();
        }

        return $items;
    }
}
