<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\ConnectedApplicationData;
use App\Models\User;

/**
 * The key numbers on the Home page: how many browsers are signed in, how many
 * applications hold access, and how well the account is protected.
 */
final class AccountOverviewService
{
    private const int APPLICATION_PREVIEW_SIZE = 5;

    public function __construct(
        private readonly BrowserSessionService $browserSessionService,
        private readonly ConnectedApplicationService $connectedApplicationService,
    ) {}

    /**
     * @return array{
     *     activeSessionCount: int,
     *     isActiveSessionCountCapped: bool,
     *     connectedApplications: list<ConnectedApplicationData>,
     *     connectedApplicationCount: int,
     *     isConnectedApplicationCountCapped: bool,
     *     hasTwoFactor: bool,
     *     passkeyCount: int,
     * }
     */
    public function overviewFor(User $user): array
    {
        $sessions = $this->browserSessionService->countFor($user);
        $applications = $this->connectedApplicationService->countFor($user);

        return [
            'activeSessionCount' => max(1, $sessions['total']),
            'isActiveSessionCountCapped' => $sessions['is_total_capped'],
            'connectedApplications' => $this->connectedApplicationService->applicationsForPage(
                $user,
                $this->connectedApplicationService->pageFor($user, self::APPLICATION_PREVIEW_SIZE),
            ),
            'connectedApplicationCount' => $applications['total'],
            'isConnectedApplicationCountCapped' => $applications['is_total_capped'],
            'hasTwoFactor' => $user->hasEnabledTwoFactorAuthentication(),
            'passkeyCount' => $user->passkeys()->count(),
        ];
    }
}
