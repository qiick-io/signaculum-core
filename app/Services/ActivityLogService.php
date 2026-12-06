<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ApiKey;
use App\Models\OrganisationMembership;
use App\Models\Principal;
use App\Models\User;
use App\Services\Access\OrganisationPerimeterService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Qiick\Audit\Models\Activity;

/**
 * Builds the filtered, newest-first activity log query of the activity log page.
 */
final class ActivityLogService
{
    public function __construct(private readonly OrganisationPerimeterService $perimeter) {}

    /**
     * @param  array{search: string, user_ids: list<int>, event: string, log_name: string, date_from: string, date_to: string}  $filters
     * @return Builder<Activity>
     */
    public function filteredQuery(User $actor, array $filters): Builder
    {
        $query = Activity::query()->useWritePdo()->latest('id');
        $hasInstanceAccess = $this->perimeter->hasInstanceAccess($actor);

        if ($hasInstanceAccess) {
            $query->with(['causer', 'subject']);
        } else {
            $organisations = $this->perimeter->organisations($actor, 'manage')->select('organisations.id');
            $query->whereIn('organisation_id', $organisations);

            $limitRelations = static function (MorphTo $relation) use ($organisations): void {
                $relation->constrain([
                    User::class => static fn (Builder $users) => $users->whereIn('users.id', OrganisationMembership::query()
                        ->whereIn('organisation_id', $organisations)->select('user_id')),
                    Principal::class => static fn (Builder $principals) => $principals->whereIn('organisation_id', $organisations),
                    ApiKey::class => static fn (Builder $keys) => $keys->whereIn('organisation_id', $organisations),
                ]);
            };
            $query->with(['causer' => $limitRelations, 'subject' => $limitRelations]);
        }

        if ($filters['user_ids'] !== []) {
            // Admin API actions are caused by the key's service account; filtering by a user also
            // shows those of the keys they created (`properties.api_key_id`, a UUID string, so
            // the JSON comparison behaves the same on every driver).
            $keys = ApiKey::query()->whereIn('created_by', $filters['user_ids']);

            if (! $hasInstanceAccess) {
                $keys->whereIn('organisation_id', $this->perimeter->organisations($actor, 'manage')->select('organisations.id'));
            }

            $apiKeyIds = $keys->pluck('public_id')->all();

            $query->where(function (Builder $causers) use ($filters, $apiKeyIds): void {
                // causer_id is a string column (UUID and integer keys share it); PostgreSQL
                // refuses to compare it with integer bindings.
                $causers->where(static fn (Builder $users) => $users
                    ->where('causer_type', (new User)->getMorphClass())
                    ->whereIn('causer_id', array_map(strval(...), $filters['user_ids'])));

                if ($apiKeyIds !== []) {
                    $causers->orWhere(static fn (Builder $servicePrincipal) => $servicePrincipal
                        ->where('causer_type', (new Principal)->getMorphClass())
                        ->whereIn('properties->api_key_id', $apiKeyIds));
                }
            });
        }

        if (filled($filters['event'])) {
            $query->forEvent($filters['event']);
        }

        if (filled($filters['log_name'])) {
            $query->inLog($filters['log_name']);
        }

        if (filled($filters['date_from'])) {
            $query->whereDate('created_at', '>=', $filters['date_from']);
        }

        if (filled($filters['date_to'])) {
            $query->whereDate('created_at', '<=', $filters['date_to']);
        }

        if (filled($filters['search'])) {
            $operator = $query->getModel()->getConnection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
            $term = '%'.$filters['search'].'%';

            $query->where(function (Builder $inner) use ($operator, $term): void {
                $inner->where('description', $operator, $term)
                    ->orWhere('subject_type', $operator, $term)
                    ->orWhere('event', $operator, $term);
            });
        }

        return $query;
    }
}
