<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\ApplicationFilterData;
use App\Database\StablePaginationScope;
use App\Models\Client;
use App\Models\ClientRegistration;
use App\Support\LiteralSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Builds the admin applications list query: search, sort and pagination (non-revoked only).
 */
final class ApplicationQueryService
{
    /**
     * @var list<string>
     */
    public const SORTABLE_COLUMNS = ['name', 'created_at', 'updated_at'];

    /**
     * @return LengthAwarePaginator<int, Client>
     */
    public function paginate(ApplicationFilterData $filters): LengthAwarePaginator
    {
        $query = $this->applicationsQuery()->with('dynamicRegistration');

        if ($filters->registrationOrigin !== null) {
            $query->whereRelation('dynamicRegistration', 'initial_access_token_id', $filters->registrationOrigin);
        }

        LiteralSearch::apply($query, ['name'], $filters->search);

        $direction = $filters->direction === 'asc' ? 'asc' : 'desc';

        return $query
            ->orderBy($filters->sort, $direction)
            ->tap(new StablePaginationScope($direction))
            ->paginate($filters->perPage)
            ->withQueryString();
    }

    /**
     * Origins with at least one application still available to revoke.
     *
     * @return list<string>
     */
    public function registrationOrigins(): array
    {
        $registrations = ClientRegistration::query()
            ->whereIn('client_id', $this->applicationsQuery()->select('id'))
            ->distinct()
            ->orderBy('initial_access_token_id')
            ->get(['initial_access_token_id']);

        return array_values($registrations
            ->map(static fn (ClientRegistration $registration): string => $registration->initial_access_token_id)
            ->all());
    }

    /** @return Builder<Client> */
    private function applicationsQuery(): Builder
    {
        // Agent and service clients have their own list. Passport's personal
        // access clients issue personal tokens and are not registered applications.
        return Client::query()
            ->where('revoked', false)
            ->whereNull('principal_id')
            ->whereJsonDoesntContain('grant_types', 'personal_access');
    }
}
