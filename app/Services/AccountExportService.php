<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ActivityEventEnum;
use App\Models\OrganisationMembership;
use App\Models\User;
use App\Services\Access\OrganisationPerimeterService;
use Illuminate\Support\Facades\Date;
use Qiick\Audit\Models\Activity;
use Qiick\Oidc\Export\OidcExporter;

/**
 * Build a GDPR-style JSON export of the signed-in user's account data.
 *
 * Never includes password hashes, remember tokens, or two-factor secrets.
 *
 * @phpstan-import-type ExportStore from OidcExporter
 */
final class AccountExportService
{
    public function __construct(
        private readonly BrowserSessionService $browserSessionService,
        private readonly ConnectedApplicationService $connectedApplicationService,
        private readonly OrganisationPerimeterService $perimeter,
        private readonly OidcExporter $oidcExporter,
        private readonly SignInIdentifierService $signInIdentifiers,
    ) {}

    /**
     * @return array{
     *     exported_at: string,
     *     profile: array{subject: string|null, email: string|null, email_verified_at: string|null, first_name: string|null, last_name: string|null, locale: string|null, is_instance_admin: bool, created_at: string|null},
     *     organisations: list<array{id: string, name: string, slug: string, roles: list<string>}>,
     *     sessions: list<array{public_id: string, ip_address: string|null, browser: string, platform: string, is_current_device: bool, last_active_at: string}>,
     *     connected_applications: list<array{client_id: string, name: string, scopes: list<string>, first_authorized_at: string, last_authorized_at: string}>,
     *     failed_sign_ins: list<string>,
     *     upstream_oidc: array{user_identities: ExportStore, oidc_logout_revocations: ExportStore}
     * }
     */
    public function exportFor(User $user, string $currentSessionId): array
    {
        $memberships = OrganisationMembership::query()
            ->with('organisation:id,name,slug')
            ->where('user_id', $user->getKey())
            ->whereIn('organisation_id', $this->perimeter->organisations($user, shouldIncludeInstance: false)->select('organisations.id'))
            ->get();

        /** @var list<array{id: string, name: string, slug: string, roles: list<string>}> $organisations */
        $organisations = [];

        foreach ($memberships as $membership) {
            $organisation = $membership->organisation;

            if ($organisation === null) {
                continue;
            }

            $organisations[] = [
                'id' => $organisation->id,
                'name' => $organisation->name,
                'slug' => $organisation->slug,
                'roles' => $membership->roles,
            ];
        }

        /** @var list<array{public_id: string, ip_address: string|null, browser: string, platform: string, is_current_device: bool, last_active_at: string}> $sessions */
        $sessions = [];

        foreach ($this->browserSessionService->sessionsFor($user, $currentSessionId) as $session) {
            $sessions[] = [
                'public_id' => $session->publicId,
                'ip_address' => $session->ipAddress,
                'browser' => $session->browser,
                'platform' => $session->platform,
                'is_current_device' => $session->isCurrentDevice,
                'last_active_at' => Date::createFromTimestamp($session->lastActiveAt)->toIso8601String(),
            ];
        }

        /** @var list<array{client_id: string, name: string, scopes: list<string>, first_authorized_at: string, last_authorized_at: string}> $connectedApplications */
        $connectedApplications = [];

        foreach ($this->connectedApplicationService->applicationsFor($user) as $application) {
            $connectedApplications[] = [
                'client_id' => $application->clientId,
                'name' => $application->name,
                'scopes' => $application->scopes,
                'first_authorized_at' => Date::createFromTimestamp($application->firstAuthorizedAt)->toIso8601String(),
                'last_authorized_at' => Date::createFromTimestamp($application->lastAuthorizedAt)->toIso8601String(),
            ];
        }

        return [
            'exported_at' => Date::now()->toIso8601String(),
            'profile' => [
                'subject' => $user->subject,
                'email' => $user->email,
                'email_verified_at' => $user->email_verified_at?->toIso8601String(),
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'locale' => $user->locale,
                'is_instance_admin' => $user->isSuperAdmin(),
                'created_at' => $user->created_at?->toIso8601String(),
            ],
            'organisations' => $organisations,
            'sessions' => $sessions,
            'connected_applications' => $connectedApplications,
            'failed_sign_ins' => $this->failedSignIns($user),
            'upstream_oidc' => $this->oidcExporter->export((string) $user->getKey(), $user->subject),
        ];
    }

    /**
     * When a sign-in with the person's email failed. The attempts are anonymous, so the export leaves
     * out who made them: the IP address, the browser and the hash itself. Only attempts after the
     * account got the email and confirmed it count, because the address can have been another
     * person's before. One in the same second is ambiguous and left out.
     *
     * @return list<string>
     */
    private function failedSignIns(User $user): array
    {
        if ($user->email_assigned_at === null || $user->email_verified_at === null) {
            return [];
        }

        $email = $user->email;
        $activity = Activity::newConfiguredModel();
        $identifierHashes = $this->signInIdentifiers->knownHashes($email);
        $attempts = $activity->newQuery()->toBase()
            ->where('log_name', 'auth')
            ->where('event', ActivityEventEnum::Failed->value)
            ->where('created_at', '>', $activity->fromDateTime($user->email_assigned_at->max($user->email_verified_at)))
            ->select(['id', 'properties', 'created_at'])
            ->lazyById();
        $times = [];

        foreach ($attempts as $attempt) {
            $properties = json_decode((string) $attempt->properties, true);
            // Entries from before the typed value was hashed still hold it.
            $typedIdentifier = $properties['identifier'] ?? null;

            if (in_array($properties['identifier_hash'] ?? null, $identifierHashes, true)
                || (is_string($typedIdentifier) && mb_strtolower($typedIdentifier) === mb_strtolower($email))) {
                $times[] = Date::parse($attempt->created_at, 'UTC')->toIso8601String();
            }
        }

        return $times;
    }
}
