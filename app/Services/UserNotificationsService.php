<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\StablePaginationScope;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Notifications\DatabaseNotification;

/**
 * Reads the signed-in user's in-app notifications for the app-ui notification centre
 * (`docs/notifications.md`): newest first, ISO 8601 times, own rows only.
 */
final class UserNotificationsService
{
    /** Notifications per page, as the contract fixes it. */
    public const PER_PAGE = 20;

    /**
     * @return array{data: list<array{id: string, type: string, data: array<string, mixed>, read_at: string|null, created_at: string|null}>, current_page: int, last_page: int, per_page: int, total: int}
     */
    public function page(User $user): array
    {
        $paginator = $this->visibleTo($user)
            ->tap(new StablePaginationScope('desc'))
            ->paginate(self::PER_PAGE);

        return [
            'data' => array_values($paginator->getCollection()->map(static fn (DatabaseNotification $notification): array => [
                'id' => (string) $notification->id,
                'type' => $notification->type,
                'data' => $notification->data,
                'read_at' => $notification->read_at?->toIso8601String(),
                'created_at' => $notification->created_at?->toIso8601String(),
            ])->all()),
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ];
    }

    public function unreadCount(User $user): int
    {
        return $this->visibleTo($user)->whereNull('read_at')->count();
    }

    /** @return MorphMany<DatabaseNotification, User> */
    public function visibleTo(User $user): MorphMany
    {
        return $user->notifications()->useWritePdo();
    }
}
