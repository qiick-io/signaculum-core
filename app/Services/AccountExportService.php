<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ActivityEventEnum;
use App\Models\ApiKey;
use App\Models\OrganisationMembership;
use App\Models\User;
use App\Services\Access\OrganisationPerimeterService;
use Generator;
use Illuminate\Support\Facades\Date;
use Qiick\Access\Export\AccessExporter;
use Qiick\Audit\Models\Activity;
use Qiick\Oidc\Export\OidcExporter;

/**
 * Build a GDPR-style JSON export of the signed-in user's account data.
 * It covers the stores that docs/privacy.md lists as the person's. Never includes password hashes,
 * remember tokens, two-factor secrets, passkey credentials or API key hashes.
 */
final class AccountExportService
{
    private const int BATCH_SIZE = 100;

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
     * Yield each section in wire order so only the section being written is in memory.
     *
     * @return Generator<string, mixed>
     */
    public function exportFor(User $user, string $currentSessionId): Generator
    {
        // Every stored column, not only those the caller loaded.
        $user->refresh();

        yield 'exported_at' => Date::now()->toIso8601String();
        yield 'profile' => [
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
        ];
        yield 'organisations' => $this->organisations($user);
        yield 'sessions' => $this->sessions($user, $currentSessionId);
        yield 'connected_applications' => $this->connectedApplications($user);
        yield 'failed_sign_ins' => $this->failedSignIns($user);
        yield 'passkeys' => $this->passkeys($user);
        yield 'api_keys' => $this->apiKeys($user);
        yield 'access' => $this->accessExporter->export((string) $user->getKey(), $user->subject);
        yield 'notifications' => $this->notifications($user);
        yield 'upstream_oidc' => $this->oidcExporter->export((string) $user->getKey(), $user->subject);
    }

    /** @return Generator<int, array{id: string, name: string, slug: string, roles: list<string>}> */
    private function organisations(User $user): Generator
    {
        $memberships = OrganisationMembership::query()
            ->with('organisation:id,name,slug')
            ->where('user_id', $user->getKey())
            ->whereIn('organisation_id', $this->perimeter->organisations($user, shouldIncludeInstance: false)->select('organisations.id'))
            ->select(['id', 'organisation_id', 'roles'])->lazyById(self::BATCH_SIZE);

        foreach ($memberships as $membership) {
            $organisation = $membership->organisation;

            if ($organisation === null) {
                continue;
            }

            yield [
                'id' => $organisation->id,
                'name' => $organisation->name,
                'slug' => $organisation->slug,
                'roles' => $membership->roles,
            ];
        }
    }

    /** @return Generator<int, array{public_id: string, ip_address: string|null, browser: string, platform: string, is_current_device: bool, last_active_at: string}> */
    private function sessions(User $user, string $currentSessionId): Generator
    {
        foreach ($this->browserSessionService->streamFor($user, $currentSessionId) as $session) {
            yield [
                'public_id' => $session->publicId,
                'ip_address' => $session->ipAddress,
                'browser' => $session->browser,
                'platform' => $session->platform,
                'is_current_device' => $session->isCurrentDevice,
                'last_active_at' => Date::createFromTimestamp($session->lastActiveAt)->toIso8601String(),
            ];
        }
    }

    /** @return Generator<int, array{client_id: string, name: string, scopes: list<string>, first_authorized_at: string, last_authorized_at: string}> */
    private function connectedApplications(User $user): Generator
    {
        foreach ($this->connectedApplicationService->streamFor($user) as $application) {
            yield [
                'client_id' => $application->clientId,
                'name' => $application->name,
                'scopes' => $application->scopes,
                'first_authorized_at' => Date::createFromTimestamp($application->firstAuthorizedAt)->toIso8601String(),
                'last_authorized_at' => Date::createFromTimestamp($application->lastAuthorizedAt)->toIso8601String(),
            ];
        }
    }

    /** @return Generator<int, array{name: string, created_at: string|null, last_used_at: string|null}> */
    private function passkeys(User $user): Generator
    {
        $passkeys = $user->passkeys()->select(['id', 'name', 'created_at', 'last_used_at'])->lazyById(self::BATCH_SIZE);

        foreach ($passkeys as $passkey) {
            yield [
                'name' => $passkey->name,
                'created_at' => $passkey->created_at?->toIso8601String(),
                'last_used_at' => $passkey->last_used_at?->toIso8601String(),
            ];
        }
    }

    /** @return Generator<int, array{type: string, data: array<string, mixed>, read_at: string|null, created_at: string|null}> */
    private function notifications(User $user): Generator
    {
        $notifications = $this->userNotifications->visibleTo($user)
            ->select(['id', 'type', 'data', 'read_at', 'created_at'])
            ->selectRaw("COALESCE(created_at, '1970-01-01 00:00:00') as account_export_created_at")
            ->reorder('account_export_created_at', 'desc')->orderBy('id');
        $cursor = '';

        do {
            $page = (clone $notifications)->cursorPaginate(self::BATCH_SIZE, cursor: $cursor);
            foreach ($page as $notification) {
                yield [
                    'type' => $notification->type,
                    'data' => $notification->data,
                    'read_at' => $notification->read_at?->toIso8601String(),
                    'created_at' => $notification->created_at?->toIso8601String(),
                ];
            }
        } while (($cursor = $page->nextCursor()) !== null);
    }

    /**
     * The keys that act as the person, with their last use.
     *
     * @return Generator<int, array<string, mixed>>
     */
    private function apiKeys(User $user): Generator
    {
        $apiKeys = ApiKey::query()->where('owner_id', $user->getKey())
            ->select(['id', 'public_id', 'name', 'description', 'key_prefix', 'organisation_id', 'scopes', 'ip_allowlist', 'created_at', 'expires_at', 'revoked_at', 'last_used_at', 'last_used_ip', 'last_used_user_agent'])
            ->lazyById(self::BATCH_SIZE);

        foreach ($apiKeys as $apiKey) {
            yield [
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
            ];
        }
    }

    /**
     * When a sign-in with the person's email failed. The attempts are anonymous, so the export leaves
     * out who made them: the IP address, the browser and the hash itself. Only attempts after the
     * account got the email and confirmed it count, because the address can have been another
     * person's before. One in the same second is ambiguous and left out.
     *
     * @return Generator<int, string>
     */
    private function failedSignIns(User $user): Generator
    {
        if ($user->email_assigned_at === null || $user->email_verified_at === null) {
            return;
        }

        $email = $user->email;
        $activity = Activity::newConfiguredModel();
        $identifierHashes = $this->signInIdentifiers->knownHashes($email);
        $attempts = $activity->newQuery()->toBase()
            ->where('log_name', 'auth')
            ->where('event', ActivityEventEnum::Failed->value)
            ->where('created_at', '>', $activity->fromDateTime($user->email_assigned_at->max($user->email_verified_at)))
            ->select(['id', 'properties', 'created_at'])
            ->lazyById(self::BATCH_SIZE);

        foreach ($attempts as $attempt) {
            $properties = json_decode((string) $attempt->properties, true);
            // Entries from before the typed value was hashed still hold it.
            $typedIdentifier = $properties['identifier'] ?? null;

            if (in_array($properties['identifier_hash'] ?? null, $identifierHashes, true)
                || (is_string($typedIdentifier) && mb_strtolower($typedIdentifier) === mb_strtolower($email))) {
                yield Date::parse($attempt->created_at, 'UTC')->toIso8601String();
            }
        }
    }
}
