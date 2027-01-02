<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\ConnectedApplicationData;
use App\Models\User;
use App\Support\BoundedCountService;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\Date;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;
use stdClass;

/**
 * The applications a user has authorized and that can still act for them: a client
 * counts while it holds an unexpired, unrevoked access token, or a live refresh token.
 * Passport also skips the consent screen for exactly these clients.
 */
final class ConnectedApplicationService
{
    public const int PAGE_SIZE = 20;

    private const int TOKEN_BATCH_SIZE = 200;

    /** @return CursorPaginator<int, stdClass> */
    public function pageFor(User $user, int $pageSize = self::PAGE_SIZE, Cursor|string $cursor = ''): CursorPaginator
    {
        return $this->clientGroups($user)
            ->leftJoin(Passport::client()->getTable().' as clients', 'clients.id', '=', 'applications.client_id')
            ->select(['applications.client_id as client_id', 'first_authorized_at', 'last_authorized_at', 'clients.name'])
            ->orderByDesc('last_authorized_at')
            ->orderBy('client_id')
            ->cursorPaginate($pageSize, cursor: $cursor);
    }

    /** @return array{total: int, is_total_capped: bool} */
    public function countFor(User $user): array
    {
        return BoundedCountService::forQuery($this->liveTokensQuery($user)->toBase()->select('client_id')->distinct());
    }

    /**
     * @param  CursorPaginator<int, stdClass>  $page
     * @return list<ConnectedApplicationData>
     */
    public function applicationsForPage(User $user, CursorPaginator $page): array
    {
        if ($page->isEmpty()) {
            return [];
        }

        $clientIds = array_column($page->items(), 'client_id');
        $scopesByClient = [];
        $tokens = $this->liveTokensQuery($user)->whereIn('client_id', $clientIds)
            ->select(['id', 'client_id', 'scopes'])->lazyById(self::TOKEN_BATCH_SIZE);

        foreach ($tokens as $token) {
            foreach ($token->scopes ?? [] as $scope) {
                $scopesByClient[$token->client_id][$scope] = $scope;
            }
        }

        $applications = [];

        foreach ($page->items() as $client) {
            $scopes = array_values($scopesByClient[$client->client_id] ?? []);
            sort($scopes, SORT_STRING);
            $applications[] = new ConnectedApplicationData(
                clientId: (string) $client->client_id,
                name: (string) ($client->name ?? $client->client_id),
                scopes: $scopes,
                firstAuthorizedAt: Date::parse($client->first_authorized_at)->getTimestamp(),
                lastAuthorizedAt: Date::parse($client->last_authorized_at)->getTimestamp(),
            );
        }

        return $applications;
    }

    /** @return \Generator<int, ConnectedApplicationData> */
    public function streamFor(User $user): \Generator
    {
        $cursor = '';

        do {
            $page = $this->pageFor($user, cursor: $cursor);
            foreach ($this->applicationsForPage($user, $page) as $application) {
                yield $application;
            }
        } while (($cursor = $page->nextCursor()) !== null);
    }

    private function clientGroups(User $user): QueryBuilder
    {
        $tokens = $this->liveTokensQuery($user)->toBase()
            ->select('client_id')
            ->selectRaw('MIN(COALESCE(created_at, ?)) as first_authorized_at, MAX(COALESCE(created_at, ?)) as last_authorized_at', [
                '1970-01-01 00:00:00',
                '1970-01-01 00:00:00',
            ])
            ->groupBy('client_id');

        return $tokens->newQuery()->fromSub($tokens, 'applications');
    }

    /**
     * Unrevoked access tokens of the user that are unexpired, or whose refresh token is.
     *
     * @return Builder<Token>
     */
    public function liveTokensQuery(User $user): Builder
    {
        $now = Date::now();

        return Passport::token()->newQuery()
            ->where('user_id', $user->getKey())
            ->where('revoked', false)
            ->where(function (Builder $liveQuery) use ($now): void {
                $liveQuery
                    ->where('expires_at', '>', $now)
                    ->orWhereHas('refreshToken', function (Builder $refreshTokenQuery) use ($now): void {
                        $refreshTokenQuery->where('revoked', false)->where('expires_at', '>', $now);
                    });
            });
    }
}
