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
     *     connectedApplications: list<ConnectedApplicationData>,
     *     connectedApplicationCount: int,
     *     hasTwoFactor: bool,
     *     passkeyCount: int,
     * }
     */
    public function overviewFor(User $user): array
    {
        return [
            'activeSessionCount' => max(1, $this->browserSessionService->countFor($user)),
            'connectedApplications' => $this->connectedApplicationService->applicationsForPage(
                $user,
                $this->connectedApplicationService->pageFor($user, self::APPLICATION_PREVIEW_SIZE),
            ),
            'connectedApplicationCount' => $this->connectedApplicationService->countFor($user),
            'hasTwoFactor' => $user->hasEnabledTwoFactorAuthentication(),
            'passkeyCount' => $user->passkeys()->count(),
        ];
    }
}
