<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\CommandPaletteSearchResultData;
use App\Enums\PermissionEnum;
use App\Models\Organisation;
use App\Models\User;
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
    ) {}

    /**
     * @return list<array{type: string, items: list<array{id: string, label: string, url: string, description?: string}>}>
     */
    public function search(User $user, string $query): array
    {
        $groups = [];

        if ($this->permissionResolver->hasPermission($user, PermissionEnum::CanShowUsers->value)) {
            $groups[] = [
                'type' => 'users',
                'items' => $this->users($query),
            ];
        }

        if (Gate::forUser($user)->allows('viewAny', Organisation::class)) {
            $groups[] = [
                'type' => 'organisations',
                'items' => $this->organisations($query),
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
    private function users(string $query): array
    {
        $matches = User::query()
            ->where(function ($builder) use ($query): void {
                $builder
                    ->where('first_name', 'like', $query.'%')
                    ->orWhere('last_name', 'like', $query.'%')
                    ->orWhere('email', 'like', $query.'%');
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
    private function organisations(string $query): array
    {
        $organisations = Organisation::query()
            ->where('name', 'like', $query.'%')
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
