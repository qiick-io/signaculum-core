<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\BrowserSessionData;
use App\Models\User;
use App\Support\BoundedCountService;
use Generator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

/**
 * Reads the user's signed-in browsers from the database session store.
 *
 * ponytail: works only with `SESSION_DRIVER=database` (the default); other drivers
 * cannot list sessions per user, and the page then shows only the current one.
 * The browser and platform come from a few user-agent patterns, not a full parser.
 */
final class BrowserSessionService
{
    private const int EXPORT_BATCH_SIZE = 100;

    /**
     * shortcut: the settings page renders all sessions, paginate when the session list is addressed.
     *
     * @return list<BrowserSessionData> most recently active first
     */
    public function sessionsFor(User $user, string $currentSessionId): array
    {
        return iterator_to_array($this->streamFor($user, $currentSessionId), preserve_keys: false);
    }

    /** @return array{total: int, is_total_capped: bool} */
    public function countFor(User $user): array
    {
        if (config('session.driver') !== 'database') {
            return ['total' => 0, 'is_total_capped' => false];
        }

        return BoundedCountService::forQuery($this->activeSessions($user)->select('id'));
    }

    /** @return Generator<int, BrowserSessionData> */
    public function streamFor(User $user, string $currentSessionId): Generator
    {
        if (config('session.driver') !== 'database') {
            return;
        }

        $sessions = $this->activeSessions($user)->select(['id', 'ip_address', 'user_agent', 'last_activity'])
            ->orderByDesc('last_activity')->orderBy('id');
        $cursor = '';

        do {
            // These keysets are used only inside the service. Raw session IDs never enter the response.
            $page = (clone $sessions)->cursorPaginate(self::EXPORT_BATCH_SIZE, cursor: $cursor);
            foreach ($page->items() as $session) {
                yield new BrowserSessionData(
                    publicId: $this->publicId((string) $session->id),
                    ipAddress: $session->ip_address,
                    browser: $this->browser((string) $session->user_agent),
                    platform: $this->platform((string) $session->user_agent),
                    isCurrentDevice: hash_equals($currentSessionId, (string) $session->id),
                    lastActiveAt: (int) $session->last_activity,
                );
            }
        } while (($cursor = $page->nextCursor()) !== null);
    }

    private function activeSessions(User $user): Builder
    {
        return DB::connection(config('session.connection'))
            ->table((string) config('session.table'))
            ->where('user_id', $user->getKey())
            ->where('last_activity', '>=', Date::now()->subMinutes(config()->integer('session.lifetime'))->getTimestamp());
    }

    /**
     * The session id behind a public id, limited to this user's sessions.
     */
    public function sessionIdFor(User $user, string $publicId): ?string
    {
        if (config('session.driver') !== 'database') {
            return null;
        }

        $sessionIds = DB::connection(config('session.connection'))
            ->table((string) config('session.table'))
            ->where('user_id', $user->getKey())
            ->select('id')->lazyById();

        foreach ($sessionIds as $session) {
            if (hash_equals($this->publicId((string) $session->id), $publicId)) {
                return (string) $session->id;
            }
        }

        return null;
    }

    public function publicId(string $sessionId): string
    {
        return hash('sha256', $sessionId);
    }

    private function browser(string $userAgent): string
    {
        $browserPatterns = [
            'Edge' => '/Edg\//',
            'Opera' => '/OPR\//',
            'Firefox' => '/Firefox\//',
            'Chrome' => '/Chrome\//',
            'Safari' => '/Safari\//',
        ];

        foreach ($browserPatterns as $browserName => $pattern) {
            if (preg_match($pattern, $userAgent) === 1) {
                return $browserName;
            }
        }

        return 'Unknown';
    }

    private function platform(string $userAgent): string
    {
        $platformPatterns = [
            'iOS' => '/iPhone|iPad|iPod/',
            'Android' => '/Android/',
            'macOS' => '/Macintosh|Mac OS X/',
            'Windows' => '/Windows/',
            'Linux' => '/Linux/',
        ];

        foreach ($platformPatterns as $platformName => $pattern) {
            if (preg_match($pattern, $userAgent) === 1) {
                return $platformName;
            }
        }

        return 'Unknown';
    }
}
