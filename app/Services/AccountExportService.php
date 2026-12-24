<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ActivityEventEnum;
use App\Models\ApiKey;
use App\Models\OrganisationMembership;
use App\Models\User;
use App\Services\Access\OrganisationPerimeterService;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Date;
use Laravel\Passkeys\Passkey;
use Qiick\Access\Export\AccessExporter;
use Qiick\Audit\Models\Activity;
use Qiick\Oidc\Export\OidcExporter;

/**
 * Build a GDPR-style JSON export of the signed-in user's account data.
 *
 * It covers the stores that docs/privacy.md lists as the person's. Never includes password hashes,
 * remember tokens, two-factor secrets, passkey credentials or API key hashes.
 *
 * @phpstan-import-type ExportStore from OidcExporter
 * @phpstan-import-type ExportedStore from AccessExporter
 */
final class AccountExportService
{
    public function __construct(
        private readonly BrowserSessionService $browserSessionService,
        private readonly ConnectedApplicationService $connectedApplicationService,
        private readonly OrganisationPerimeterService $perimeter,
        private readonly OidcExporter $oidcExporter,
        private readonly SignInIdentifierService $signInIdentifiers,
        private readonly AccessExporter $accessExporter,
        private readonly UserNotificationsService $userNotifications,
    ) {}

    /**
     * @return array{
     *     exported_at: string,
     *     profile: array{subject: string|null, email: string|null, email_verified_at: string|null, first_name: string|null, last_name: string|null, username: string|null, locale: string|null, timezone: string|null, is_instance_admin: bool, created_at: string|null, last_login_at: string|null, last_login_ip: string|null, failed_login_attempts: int, locked_until: string|null, second_factor_confirmed_at: string|null, directory_entry: string|null},
     *     organisations: list<array{id: string, name: string, slug: string, roles: list<string>}>,
     *     sessions: list<array{public_id: string, ip_address: string|null, browser: string, platform: string, is_current_device: bool, last_active_at: string}>,
     *     connected_applications: list<array{client_id: string, name: string, scopes: list<string>, first_authorized_at: string, last_authorized_at: string}>,
     *     failed_sign_ins: list<string>,
     *     passkeys: list<array{name: string, created_at: string|null, last_used_at: string|null}>,
     *     api_keys: list<array<string, mixed>>,
     *     access: array<string, ExportedStore>,
     *     notifications: list<array{type: string, data: array<string, mixed>, read_at: string|null, created_at: string|null}>,
     *     upstream_oidc: array{user_identities: ExportStore, oidc_logout_revocations: ExportStore}
     * }
     */
    public function exportFor(User $user, string $currentSessionId): array
    {
        // Every stored column, not only those the caller loaded.
        $user->refresh();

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
                'username' => $user->username,
                'locale' => $user->locale,
                'timezone' => $user->timezone,
                'is_instance_admin' => $user->isSuperAdmin(),
                'created_at' => $user->created_at?->toIso8601String(),
                'last_login_at' => $user->last_login_at?->toIso8601String(),
                'last_login_ip' => $user->last_login_ip,
                'failed_login_attempts' => $user->failed_login_attempts,
                'locked_until' => $user->locked_until?->toIso8601String(),
                'second_factor_confirmed_at' => $user->two_factor_confirmed_at?->toIso8601String(),
                'directory_entry' => $user->ldap_dn,
            ],
            'organisations' => $organisations,
            'sessions' => $sessions,
            'connected_applications' => $connectedApplications,
            'failed_sign_ins' => $this->failedSignIns($user),
            'passkeys' => array_values($user->passkeys()->orderBy('id')->get()->map(static fn (Passkey $passkey): array => [
                'name' => $passkey->name,
                'created_at' => $passkey->created_at?->toIso8601String(),
                'last_used_at' => $passkey->last_used_at?->toIso8601String(),
            ])->all()),
            'api_keys' => $this->apiKeys($user),
            'access' => $this->accessExporter->export((string) $user->getKey(), $user->subject),
            'notifications' => array_values($this->userNotifications->visibleTo($user)->get()->map(static fn (DatabaseNotification $notification): array => [
                'type' => $notification->type,
                'data' => $notification->data,
                'read_at' => $notification->read_at?->toIso8601String(),
                'created_at' => $notification->created_at?->toIso8601String(),
            ])->all()),
            'upstream_oidc' => $this->oidcExporter->export((string) $user->getKey(), $user->subject),
        ];
    }

    /**
     * The keys that act as the person, with their last use.
     *
     * @return list<array<string, mixed>>
     */
    private function apiKeys(User $user): array
    {
        return array_values(ApiKey::query()->where('owner_id', $user->getKey())->orderBy('id')->get()->map(static fn (ApiKey $apiKey): array => [
            'id' => $apiKey->public_id,
            'name' => $apiKey->name,
            'description' => $apiKey->description,
            'key_prefix' => $apiKey->key_prefix,
            'organisation_id' => $apiKey->organisation_id,
            'scopes' => $apiKey->scopes ?? [],
            'ip_allowlist' => $apiKey->ip_allowlist ?? [],
            'created_at' => $apiKey->created_at?->toIso8601String(),
            'expires_at' => $apiKey->expires_at->toIso8601String(),
            'revoked_at' => $apiKey->revoked_at?->toIso8601String(),
            'last_used_at' => $apiKey->last_used_at?->toIso8601String(),
            'last_used_ip' => $apiKey->last_used_ip,
            'last_used_user_agent' => $apiKey->last_used_user_agent,
        ])->all());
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
