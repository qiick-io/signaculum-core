<?php

declare(strict_types=1);

use App\Actions\AddOrganisationMemberAction;
use App\Actions\CreateApiKeyAction;
use App\Actions\DeleteUserAction;
use App\Concerns\ProfileValidationRules;
use App\Data\ApiKeyData;
use App\Data\LdapSettingsData;
use App\Enums\ApiErrorCodeEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\LdapEncryptionEnum;
use App\Enums\OrganisationRoleEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Enums\WebhookEventEnum;
use App\Models\ErasureRequest;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\OrganisationMembership;
use App\Models\Principal;
use App\Models\Role;
use App\Models\SigningKey;
use App\Models\User;
use App\Models\UserGroup;
use App\Notifications\EmailLoginCodeNotification;
use App\Services\Access\ResourceAccessGovernanceService;
use App\Services\Authorization\SuperAdminGuardService;
use App\Services\InitialSuperAdminPasswordService;
use App\Services\LdapSettingsService;
use App\Services\SigningKeyService;
use App\Services\WebhookDispatcherService;
use Database\Seeders\CreateSuperAdminSeeder;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Encryption\Encrypter as FrameworkEncrypter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Fortify;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Access\Data\ActorContextData;
use Qiick\Access\EffectivePermissionResolver;
use Qiick\Access\Enums\ActorKindEnum;
use Qiick\Access\Enums\DeactivationReasonEnum;
use Qiick\Access\Laravel\AccessContext;
use Qiick\Audit\Models\Activity;
use Qiick\Outbound\Delivery\WebhookDeliveryCoordinator;
use Qiick\Outbound\Enums\WebhookDeliveryStatusEnum;
use Qiick\Outbound\Models\WebhookDelivery;
use Qiick\Outbound\Models\WebhookEndpointSecret;
use Qiick\Outbound\Ssrf\RemoteUrlGuard;
use Qiick\Standards\Conformance\Support\ConformanceBehaviourProbe;
use Spatie\Permission\Events\RoleDetachedEvent;

/**
 * Product-owned behaviour hooks for the fleet conformance suite.
 *
 * @return array<string, callable(): void>
 */
return [
    'assertTeamSwitch' => static function (): void {
        $teams = app(TeamContextContract::class);
        $resolver = app(EffectivePermissionResolver::class);
        $actor = permissionReader();
        $instanceTeam = $teams->currentId();
        $organisation = createOrganisationWithOwner($actor);

        if (! $resolver->hasPermission($actor, PermissionEnum::CanShowUsers->value)) {
            throw new RuntimeException('The actor lacks the instance team assignment.');
        }

        try {
            $teams->switchTo($organisation->id);

            if ($resolver->hasPermission($actor, PermissionEnum::CanShowUsers->value)) {
                throw new RuntimeException('An instance team assignment leaked into an organisation team.');
            }
        } finally {
            $teams->switchTo($instanceTeam);
        }

        if (! $resolver->hasPermission($actor, PermissionEnum::CanShowUsers->value)) {
            throw new RuntimeException('Switching back did not restore the instance team assignment.');
        }
    },

    'assertErasure' => static function (): void {
        syncPermissions();
        // Not the last super-admin, so the deletion is allowed.
        User::factory()->instanceAdmin()->create();

        $email = 'erase-me-conformance@example.test';
        $username = 'erase-me-conformance';
        $firstName = 'Erase';
        $lastName = 'Conformance';
        $ip = '203.0.113.77';
        $created = adminApiKey([ApiKeyScopeEnum::UsersRead->value]);
        /** @var User $owner */
        $owner = $created['admin'];
        $owner->forceFill(['email' => $email, 'username' => $username, 'last_name' => $lastName, 'last_login_ip' => $ip])->save();
        // A real update makes Spatie write an `updated` row whose `attribute_changes` holds the
        // old values too: both it and the `created` row must be clean after the erasure.
        $owner->update(['first_name' => $firstName]);
        $subject = $owner->subject;
        $databaseKey = (string) $owner->getKey();
        $apiKey = $created['apiKey'];
        $organisation = Organisation::factory()->create();
        app(AddOrganisationMemberAction::class)->execute($organisation, $owner, [OrganisationRoleEnum::Member->value]);
        $principal = Principal::query()->where('user_id', $owner->getKey())->sole();
        existingWebhook(['events' => [WebhookEventEnum::UserUpdated->value]]);
        app(WebhookDispatcherService::class)->dispatch(WebhookEventEnum::UserUpdated, ['id' => $subject, 'email' => $email]);
        $delivery = WebhookDelivery::query()->where('subject_public_id', $subject)->sole();

        // A row someone else caused that names the person (an invitation they accepted).
        $inviter = User::factory()->create();
        $invitation = OrganisationInvitation::query()->create([
            'organisation_id' => $organisation->id, 'email' => $email, 'roles' => [OrganisationRoleEnum::Member->value],
            'token_hash' => hash('sha256', 'conformance'), 'invited_by_user_id' => $inviter->getKey(), 'expires_at' => now()->addDay(),
        ]);
        $invitation->forceFill(['accepted_at' => now(), 'accepted_by_user_id' => $owner->getKey()])->save();
        activity('organisations')->causedBy($inviter)->performedOn($organisation)
            ->event('organisation_invitation_created')->withProperties(['invitation_id' => $invitation->public_id, 'email' => $email])->log('Invitation created');
        $otherCausedId = Activity::query()->where('event', 'organisation_invitation_created')->value('id');

        $activityIds = Activity::query()
            ->where('subject_type', $owner->getMorphClass())
            ->where('subject_id', $databaseKey)
            ->whereIn('event', ['created', 'updated'])
            ->pluck('id')
            ->all();

        if ($activityIds === []) {
            throw new RuntimeException('C17 needs the user\'s own model events to prove the scrub.');
        }

        app(DeleteUserAction::class)->execute($owner);

        $erased = User::withTrashed()->find($owner->getKey());
        $erasureRequest = ErasureRequest::query()->sole();

        expect($erased)->not->toBeNull()
            ->and($erased?->trashed())->toBeTrue()
            ->and($erased?->email)->toBe('deleted+'.$subject.'@example.invalid')
            ->and($erased?->username)->toBe('deleted_'.str_replace('-', '', $subject))
            ->and($erased?->first_name)->toBe('Deleted')
            ->and($erased?->last_name)->toBeNull()
            ->and($erased?->last_login_ip)->toBeNull()
            ->and($erased?->is_active)->toBeFalse()
            // Not cascade-deleted: the key stays, revoked and inert, on the tombstone.
            ->and($apiKey->fresh())->not->toBeNull()
            ->and($apiKey->fresh()?->isRevoked())->toBeTrue()
            ->and($apiKey->fresh()?->owner_id)->toBe($owner->getKey())
            ->and($principal->fresh()?->deactivation_reason)->toBe(DeactivationReasonEnum::Erased)
            ->and($principal->fresh()?->deactivated_at)->not->toBeNull()
            ->and($delivery->fresh()?->status)->toBe(WebhookDeliveryStatusEnum::Cancelled)
            ->and($erasureRequest->status)->toBe(ErasureRequest::STATUS_COMPLETED)
            ->and($erasureRequest->getRawOriginal('subject'))->toBeNull()
            ->and($erasureRequest->user_id)->toBeNull();

        $needles = [$email, $username, $firstName, $lastName, $ip];

        foreach ([...$activityIds, $otherCausedId] as $activityId) {
            $activity = Activity::query()->findOrFail($activityId);
            $payload = json_encode([
                'properties' => $activity->properties?->toArray() ?? [],
                'attribute_changes' => $activity->attribute_changes?->toArray() ?? [],
            ], JSON_THROW_ON_ERROR);

            foreach ($needles as $needle) {
                if (str_contains($payload, $needle)) {
                    throw new RuntimeException("C17 activity {$activityId} still contains a value of the erased person.");
                }
            }

            // Anonymised, never deleted: the audit link to the tombstone stays.
            if ($activityId !== $otherCausedId) {
                expect($activity->subject_id)->toBe($databaseKey);
            }
        }

        // Unique tombstones: the email and username can be registered again.
        User::factory()->create(['email' => $email, 'username' => $username]);
    },

    'assertSoftDeletedGroupGrantsNothing' => static function (): void {
        syncPermissions();

        $user = User::factory()->create();
        $group = UserGroup::query()->create([
            'name' => 'conformance-deleted-group-'.uniqid(),
            'description' => null,
        ]);
        $readerRole = Role::findByName(RoleEnum::Reader->value, 'web');
        accessFixtureWrite($group, fn () => $group->roles()->attach($readerRole->getKey()));
        accessFixtureWrite($group, fn () => $group->users()->attach($user->getKey()));

        $resolver = app(EffectivePermissionResolver::class);
        $permission = PermissionEnum::CanShowUsers->value;

        if (! $resolver->hasPermission($user, $permission)) {
            throw new RuntimeException('Expected the reader group role to grant can-show-users before soft-delete.');
        }

        test()->actingAs(instanceAdmin())->delete(route('admin.groups.destroy', $group))->assertRedirect(route('admin.groups.index'));
        $resolver->forget($user);
        $user->unsetRelation('groups');
        $user->unsetRelation('roles');
        $user->unsetRelation('permissions');

        if ($resolver->hasPermission($user->fresh(), $permission)) {
            throw new RuntimeException('Soft-deleted group still grants permissions through the resolver.');
        }
    },

    'assertGlobalRoleGuard' => static function (): void {
        syncPermissions();

        $roleTable = config('permission.table_names.roles', 'roles');
        $guard = 'web';
        $name = RoleEnum::Admin->value;

        if (DB::table($roleTable)->where('name', $name)->where('guard_name', $guard)->count() !== 1) {
            throw new RuntimeException("Expected exactly one {$name} role before the duplicate probe.");
        }

        test()->artisan('signaculum:sync-permissions')->assertSuccessful();

        if (DB::table($roleTable)->where('name', $name)->where('guard_name', $guard)->count() !== 1) {
            throw new RuntimeException('Global role definitions must not duplicate via sync-permissions.');
        }
    },

    'assertApiKeyActivityUuid' => static function (): void {
        $created = adminApiKey([ApiKeyScopeEnum::UsersWrite->value]);
        $target = User::factory()->create(['first_name' => 'Before']);

        $request = Request::create('/api/v1/users/'.$target->subject, 'PATCH', [
            'first_name' => 'After',
            'email' => $target->email,
        ]);
        $request->headers->set('Authorization', 'Bearer '.$created['plain']);
        $request->headers->set('Accept', 'application/json');

        $response = app(HttpKernel::class)->handle($request);

        if ($response->getStatusCode() >= 400) {
            throw new RuntimeException('API-key write for C13 failed: '.$response->getContent());
        }

        $activity = DB::table('activity_log')
            ->where('subject_type', User::class)
            ->where(function ($query) use ($target): void {
                $query->where('subject_id', (string) $target->getKey())
                    ->orWhere('subject_id', $target->subject);
            })
            ->orderByDesc('id')
            ->first();

        if ($activity === null) {
            throw new RuntimeException('Expected an activity row for the API-key write.');
        }

        $properties = json_decode((string) $activity->properties, true, 512, JSON_THROW_ON_ERROR);
        $recorded = $properties['api_key_id'] ?? null;

        if (! is_string($recorded) || ! Str::isUuid($recorded) || $recorded !== $created['apiKey']->public_id) {
            throw new RuntimeException('activity properties.api_key_id must be the key public UUID.');
        }
    },

    'assertInitialAdminSeeder' => static function (): void {
        syncPermissions();

        $email = 'conformance-admin-'.bin2hex(random_bytes(4)).'@example.test';
        $password = 'C0nform4nce-Strong!Pass';

        config([
            'super_admin.email' => $email,
            'super_admin.password' => $password,
            'super_admin.first_name' => 'Conformance',
            'super_admin.last_name' => 'Admin',
        ]);

        Artisan::call('db:seed', ['--class' => CreateSuperAdminSeeder::class, '--force' => true]);

        $user = User::query()->where('email', $email)->first();

        if (! $user instanceof User || ! Hash::check($password, (string) $user->password)) {
            throw new RuntimeException('The seeder did not create the admin with the explicit strong password.');
        }

        if (! $user->hasRole(RoleEnum::SuperAdmin->value)) {
            throw new RuntimeException('The seeded admin does not hold the super-admin role.');
        }

        config(['super_admin.password' => 'Another-Strong!Pass']);
        Artisan::call('db:seed', ['--class' => CreateSuperAdminSeeder::class, '--force' => true]);

        $afterReseed = User::query()->findOrFail($user->getKey());

        if (! Hash::check($password, (string) $afterReseed->password)) {
            throw new RuntimeException('Re-seeding rewrote an existing admin.');
        }

        if (app(InitialSuperAdminPasswordService::class)->rejectionReasons('password', 'production') === []) {
            throw new RuntimeException('The known default password is accepted outside local/testing.');
        }

        // Red-first: the seeder itself must refuse APP_ENV=production + password "password".
        $weakEmail = 'conformance-weak-'.bin2hex(random_bytes(4)).'@example.test';
        $previousEnvironment = app()->environment();

        config([
            'super_admin.email' => $weakEmail,
            'super_admin.password' => 'password',
            'app.env' => 'production',
        ]);
        app()->detectEnvironment(static fn (): string => 'production');

        try {
            Artisan::call('db:seed', ['--class' => CreateSuperAdminSeeder::class, '--force' => true]);
        } finally {
            app()->detectEnvironment(static fn (): string => $previousEnvironment);
            config(['app.env' => $previousEnvironment]);
        }

        if (User::query()->where('email', $weakEmail)->exists()) {
            throw new RuntimeException('The seeder created an admin with the known default password outside local/testing.');
        }
    },

    'assertErrorContract' => static function (): void {
        config(['app.debug' => false]);

        $documentation = (string) file_get_contents(base_path('docs/error-codes.md'));
        preg_match_all('/^\|\s*`([a-z_]+)`\s*\|/m', $documentation, $documentationMatches);
        $documented = array_values(array_unique($documentationMatches[1] ?? []));

        if ($documented === []) {
            throw new RuntimeException('docs/error-codes.md must list machine error codes in the codes table.');
        }

        // RFC 6750 / API-key codes keep their own bodies and are documented outside the enum.
        $known = [...$documented, 'invalid_token', 'insufficient_scope', 'ip_not_allowed'];

        $assertMachineError = static function (Request $request, string $label) use ($known): void {
            $response = app(HttpKernel::class)->handle($request);
            $payload = json_decode((string) $response->getContent(), true);

            if (! is_array($payload) || ! isset($payload['error']) || ! is_string($payload['error'])) {
                throw new RuntimeException("Machine errors ({$label}) must expose an error field.");
            }

            if (array_key_exists('code', $payload)) {
                throw new RuntimeException("Machine errors ({$label}) must not expose a code field.");
            }

            foreach (['trace', 'exception', 'file', 'line'] as $debugKey) {
                if (array_key_exists($debugKey, $payload)) {
                    throw new RuntimeException("APP_DEBUG=false must not expose {$debugKey} ({$label}).");
                }
            }

            if (! in_array($payload['error'], $known, true)) {
                throw new RuntimeException("error ({$label}) must be a documented machine code; got {$payload['error']}");
            }
        };

        $unauthenticated = Request::create('/api/v1/users', 'GET');
        $unauthenticated->headers->set('Accept', 'application/json');
        $assertMachineError($unauthenticated, '401 Accept json');

        $noAccept = Request::create('/api/v1/users', 'GET');
        $assertMachineError($noAccept, '401 without Accept');

        Route::middleware('api')->get('/api/v1/__conformance-500', static function (): never {
            throw new RuntimeException('conformance forced 500');
        });

        $serverError = Request::create('/api/v1/__conformance-500', 'GET');
        $serverError->headers->set('Accept', 'application/json');
        $response = app(HttpKernel::class)->handle($serverError);
        $payload = json_decode((string) $response->getContent(), true);

        if ($response->getStatusCode() < 500) {
            throw new RuntimeException('Expected a 500 path for the error-contract probe; got '.$response->getStatusCode());
        }

        if (! is_array($payload) || ($payload['error'] ?? null) !== 'server_error') {
            throw new RuntimeException('500 responses must expose error=server_error.');
        }

        if (array_key_exists('code', $payload) || array_key_exists('trace', $payload)) {
            throw new RuntimeException('500 responses must not expose code or trace when APP_DEBUG=false.');
        }

        foreach (ApiErrorCodeEnum::cases() as $case) {
            if (! in_array($case->value, $documented, true)) {
                throw new RuntimeException('ApiErrorCodeEnum case missing from docs/error-codes.md: '.$case->name);
            }
        }
    },

    'assertContentLanguage' => static function (): void {
        $okRequest = Request::create('/api/v1/openapi.json', 'GET');
        $okRequest->headers->set('Accept', 'application/json');
        $okRequest->headers->set('Accept-Language', 'it');
        $ok = app(HttpKernel::class)->handle($okRequest);

        if ($ok->headers->get('Content-Language') !== 'it') {
            throw new RuntimeException('Success responses must set Content-Language from Accept-Language.');
        }

        $errorRequest = Request::create('/api/v1/users', 'GET');
        $errorRequest->headers->set('Accept', 'application/json');
        $errorRequest->headers->set('Accept-Language', 'de');
        $error = app(HttpKernel::class)->handle($errorRequest);

        if ($error->getStatusCode() < 400) {
            throw new RuntimeException('Expected an unauthenticated error for Content-Language check.');
        }

        if ($error->headers->get('Content-Language') !== 'de') {
            throw new RuntimeException('Error responses must set Content-Language from Accept-Language.');
        }
    },

    'assertPaginationShape' => static function (): void {
        $created = adminApiKey([ApiKeyScopeEnum::UsersRead->value]);

        $request = Request::create('/api/v1/users', 'GET');
        $request->headers->set('Authorization', 'Bearer '.$created['plain']);
        $request->headers->set('Accept', 'application/json');
        $response = app(HttpKernel::class)->handle($request);

        if ($response->getStatusCode() !== 200) {
            throw new RuntimeException('The paginated JSON endpoint did not answer 200: '.$response->getStatusCode());
        }

        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        if (array_keys($payload) !== ['data', 'links', 'meta']) {
            throw new RuntimeException('Pagination shape must be exactly data, links, meta; got '.implode(', ', array_keys($payload)));
        }
    },

    'assertSsrfGuard' => static function (): void {
        // qiick/laravel-outbound's guard, with a fixed DNS answer so the check needs no network.
        fakeWebhookNetwork(['example.com' => ['93.184.216.34']]);
        $guard = app(RemoteUrlGuard::class);

        if ($guard->tryAuthorize('http://169.254.169.254/latest/meta-data/')['ok']) {
            throw new RuntimeException('SSRF guard must refuse the EC2 metadata address.');
        }

        if ($guard->tryAuthorize('http://2852039166/')['ok']) {
            throw new RuntimeException('SSRF guard must refuse non-dotted-decimal IPv4 spellings of metadata.');
        }

        $safe = $guard->tryAuthorize('https://example.com/hooks');

        if (! $safe['ok']) {
            throw new RuntimeException('SSRF guard must allow a public HTTPS URL: '.$safe['reason']);
        }

        if ($safe['destination']->curlConnectToEntry === '') {
            throw new RuntimeException('SSRF guard must pin with CURLOPT_CONNECT_TO entries.');
        }
    },

    'assertWebhooks' => static function (): void {
        // C27: Standard Webhooks headers, a whsec_ secret and the {type, timestamp, data} body.
        $http = fakeWebhookNetwork();
        $endpoint = existingWebhook(['events' => [WebhookEventEnum::UserCreated->value]]);
        app(WebhookDispatcherService::class)->dispatch(WebhookEventEnum::UserCreated, ['user_id' => 'conformance']);
        app(WebhookDeliveryCoordinator::class)->work(10);

        $request = $http->recorded()[0][0] ?? null;

        if ($request === null) {
            throw new RuntimeException('A subscribed endpoint must receive the event.');
        }

        foreach (['webhook-id', 'webhook-timestamp', 'webhook-signature'] as $header) {
            if ($request->header($header) === []) {
                throw new RuntimeException("Webhook requests must carry the {$header} header.");
            }
        }

        if (array_keys(json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR)) !== ['type', 'timestamp', 'data']) {
            throw new RuntimeException('The webhook body must be {type, timestamp, data}.');
        }

        $secret = (string) WebhookEndpointSecret::query()->where('endpoint_id', $endpoint->id)->sole()->secret;

        if (! str_starts_with($secret, 'whsec_')) {
            throw new RuntimeException('Webhook secrets must be whsec_ secrets.');
        }
    },

    'assertSuperAdmin' => static function (): void {
        syncPermissions();

        $superAdmin = User::factory()->instanceAdmin()->create();
        $resolver = app(EffectivePermissionResolver::class);

        if (! $resolver->isSuperAdmin($superAdmin)) {
            throw new RuntimeException('Instance super-admin must resolve with zero organisations.');
        }

        if (OrganisationMembership::query()->where('user_id', $superAdmin->getKey())->exists()) {
            throw new RuntimeException('Conformance super-admin fixture must have no organisations.');
        }
    },

    'assertApiResourcesHideBigints' => static function (): void {
        $created = adminApiKey([ApiKeyScopeEnum::UsersRead->value]);
        $target = User::factory()->create();

        $request = Request::create('/api/v1/users/'.$target->subject, 'GET');
        $request->headers->set('Authorization', 'Bearer '.$created['plain']);
        $request->headers->set('Accept', 'application/json');
        $response = app(HttpKernel::class)->handle($request);

        if ($response->getStatusCode() !== 200) {
            throw new RuntimeException('User show failed for C31: '.$response->getContent());
        }

        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $id = $payload['data']['id'] ?? null;

        if (! is_string($id) || ! Str::isUuid($id) || $id !== $target->subject) {
            throw new RuntimeException('API user id must be the public subject UUID.');
        }

        if (array_key_exists('uuid', $payload['data'] ?? [])) {
            throw new RuntimeException('API user payload must not expose a separate uuid field alongside id.');
        }

        $encoded = (string) $response->getContent();

        if (str_contains($encoded, '"id":'.$target->getKey()) || str_contains($encoded, '"id": '.$target->getKey())) {
            throw new RuntimeException('API user payload must not expose the internal bigint id.');
        }
    },

    'assertEncryptedCasts' => static function (): void {
        $user = User::factory()->create(['password' => 'password']);

        // Real Fortify enable path (same action as POST /user/two-factor-authentication).
        app(EnableTwoFactorAuthentication::class)($user);

        $user->refresh();

        if ($user->two_factor_secret === null || $user->two_factor_secret === '') {
            throw new RuntimeException('Fortify enable did not persist a two_factor_secret.');
        }

        $storedUser = DB::table('users')->where('id', $user->getKey())->first();

        if ($storedUser === null || ! str_starts_with((string) $storedUser->two_factor_secret, 'eyJpdiI6')) {
            throw new RuntimeException('The 2FA secret is not stored encrypted at rest (raw column).');
        }

        $plainSecret = Fortify::currentEncrypter()->decrypt((string) $storedUser->two_factor_secret);

        if (! is_string($plainSecret) || $plainSecret === '') {
            throw new RuntimeException('The raw encrypted 2FA secret does not decrypt to a non-empty string.');
        }

        $webhook = existingWebhook();
        $webhookSecret = WebhookEndpointSecret::query()->where('endpoint_id', $webhook->getKey())->sole();
        $storedSecret = $webhookSecret->getRawOriginal('secret');
        $encryptedEnvelope = is_string($storedSecret) ? explode(':', $storedSecret, 4) : [];

        if (count($encryptedEnvelope) !== 4 || $encryptedEnvelope[0] !== 'v2') {
            throw new RuntimeException('New webhook secrets must use the Outbound row-bound encryption envelope.');
        }

        // The model supplies the row context. The app encrypter alone cannot open the payload.
        expect(fn () => Crypt::decryptString($encryptedEnvelope[3]))->toThrow(DecryptException::class);

        if (! is_string($webhookSecret->secret) || ! str_starts_with($webhookSecret->secret, 'whsec_')) {
            throw new RuntimeException('The raw encrypted webhook secret does not decrypt to the signing secret.');
        }

        app(SigningKeyService::class)->activeKey();
        $signingRow = DB::table('signing_keys')->orderByDesc('id')->first();

        if ($signingRow === null || ! str_starts_with((string) $signingRow->private_key, 'eyJpdiI6')) {
            throw new RuntimeException('Signing key private material must use the encrypted cast.');
        }

        if (! SigningKey::query()->exists()) {
            throw new RuntimeException('Expected a signing key row after activeKey().');
        }

        app(LdapSettingsService::class)->save(new LdapSettingsData(
            isEnabled: false,
            hosts: ['ldap.example.test'],
            port: 636,
            encryption: LdapEncryptionEnum::Tls,
            bindDn: 'cn=binder,dc=example,dc=test',
            bindPassword: 'ldap-bind-secret',
            baseDn: 'dc=example,dc=test',
            userFilter: '(objectClass=person)',
            attributeMail: 'mail',
            attributeGivenName: 'givenName',
            attributeFamilyName: 'sn',
            attributeDisplayName: 'displayName',
            attributeUsername: 'uid',
            attributeGuid: 'objectGUID',
            syncIntervalMinutes: 60,
        ));

        $bindPassword = DB::table('settings')->where('key', LdapSettingsService::BIND_PASSWORD_KEY)->first();

        if ($bindPassword === null || ! is_string($bindPassword->encryption)
            || ! str_starts_with($bindPassword->encryption, 'v3:')
            || str_contains((string) $bindPassword->value, 'ldap-bind-secret')
            || app(LdapSettingsService::class)->decryptedBindPassword() !== 'ldap-bind-secret') {
            throw new RuntimeException('LDAP bind password must be encrypted at rest.');
        }

        $previousKey = random_bytes(32);
        $previousEncrypter = new FrameworkEncrypter($previousKey, strtolower((string) config('app.cipher')));
        $oldPayload = $previousEncrypter->encrypt('rotated-secret');
        $currentEncrypter = app(Encrypter::class);
        $currentEncrypter->previousKeys([$previousKey]);

        try {
            if (Crypt::decrypt($oldPayload) !== 'rotated-secret') {
                throw new RuntimeException('APP_PREVIOUS_KEYS did not decrypt a value written by the old key.');
            }
        } finally {
            $currentEncrypter->previousKeys([]);
        }
    },

    // C71 (qiick/laravel-access): a role change clears the resolver through Spatie's events.
    'assertRoleDetachClearsResolver' => static function (ConformanceBehaviourProbe $probe): void {
        syncPermissions();

        $user = User::factory()->create();
        assignFixtureRole($user, RoleEnum::Reader->value);
        $resolver = app(EffectivePermissionResolver::class);

        if (! $resolver->hasPermission($user, PermissionEnum::CanShowUsers->value)) {
            throw new RuntimeException('Expected the reader role to grant can-show-users.');
        }

        $role = Role::findByName(RoleEnum::Reader->value, 'web');
        $didDetachRole = false;
        app('events')->listen(RoleDetachedEvent::class, static function () use (&$didDetachRole): void {
            $didDetachRole = true;
        });
        app(ResourceAccessGovernanceService::class)->writePlatformRole($user, (int) $role->getKey(), isGranted: false, isProvisioning: true);

        if (! $didDetachRole || $resolver->hasPermission($user, PermissionEnum::CanShowUsers->value)) {
            throw new RuntimeException('Detaching a role must emit the Spatie event and clear the resolver without a manual forget().');
        }

        $probe->pass();
    },

    // C71: an Admin API key acting as a super-admin gets no super-admin authority (REST policy).
    'assertApiActorDeniedSuperAdmin' => static function (ConformanceBehaviourProbe $probe): void {
        syncPermissions();

        $superAdminIssuer = User::factory()->instanceAdmin()->create();
        $superAdminTarget = User::factory()->instanceAdmin()->create(['email' => 'conformance-super@example.com']);
        $issuedApiKey = app(CreateApiKeyAction::class)->execute(
            $superAdminIssuer,
            new ApiKeyData('Conformance key', [ApiKeyScopeEnum::UsersWrite->value], expiresAt: apiKeyExpiry()),
        );

        $status = test()->withToken($issuedApiKey->plainTextToken)
            ->patchJson('/api/v1/users/'.$superAdminTarget->subject, ['first_name' => 'Changed', 'last_name' => 'Changed', 'email' => 'changed@example.com'])
            ->status();

        if ($status !== 403 || $superAdminTarget->fresh()?->email !== 'conformance-super@example.com') {
            throw new RuntimeException("An API key acting as a super-admin changed another super-admin (HTTP {$status}).");
        }

        $probe->pass();
    },

    // C77: the same super-admin is allowed by the product policy on the web and denied as an API actor.
    'policySuperAdminDecisions' => static function (): array {
        syncPermissions();

        $superAdmin = User::factory()->instanceAdmin()->create();
        $group = UserGroup::factory()->create(['name' => 'conformance-policy-'.uniqid()]);
        accessFixtureWrite($group, fn () => $group->roles()->attach(Role::findByName(RoleEnum::SuperAdmin->value, 'web')->getKey()));

        AccessContext::clear();
        $webAllowed = Gate::forUser($superAdmin)->allows('update', $group);

        AccessContext::enter(new ActorContextData(ActorKindEnum::ApiKey, $superAdmin, 'conformance-c77'));

        try {
            $apiAllowed = Gate::forUser($superAdmin)->allows('update', $group);
        } finally {
            AccessContext::clear();
        }

        return ['web' => $webAllowed, 'api' => $apiAllowed];
    },

    // C73: an expired group membership grants nothing, super-admin included.
    'assertExpiredMembershipGrantsNothing' => static function (ConformanceBehaviourProbe $probe): void {
        syncPermissions();

        $user = User::factory()->create();
        $group = UserGroup::factory()->create(['name' => 'conformance-expired-'.uniqid()]);
        accessFixtureWrite($group, fn () => $group->roles()->attach([
            Role::findByName(RoleEnum::Reader->value, 'web')->getKey(),
            Role::findByName(RoleEnum::SuperAdmin->value, 'web')->getKey(),
        ]));
        accessFixtureWrite($group, fn () => $group->users()->attach($user->getKey(), ['expires_at' => now()->subMinute()]));
        $resolver = app(EffectivePermissionResolver::class);
        $resolver->forget($user);

        if ($resolver->hasPermission($user, PermissionEnum::CanShowUsers->value) || $resolver->isSuperAdmin($user)) {
            throw new RuntimeException('An expired group membership still grants permissions or super-admin.');
        }

        if (app(SuperAdminGuardService::class)->hasSuperAdminUser([$user->getKey()])) {
            throw new RuntimeException('The last-super-admin rule counts an expired group membership.');
        }

        $probe->pass();
    },

    // C74: group activity entries carry public UUIDs only, never the bigint id.
    'assertAccessActivityUuidOnly' => static function (ConformanceBehaviourProbe $probe): void {
        syncPermissions();

        $group = UserGroup::factory()->create(['name' => 'conformance-audit-'.uniqid()]);
        $group->forceFill(['name' => 'conformance-audit-renamed-'.uniqid()])->save();
        test()->actingAs(instanceAdmin())->delete(route('admin.groups.destroy', $group))->assertRedirect(route('admin.groups.index'));

        $entries = Activity::query()->where('subject_type', $group->getMorphClass())->where('subject_id', $group->getKey())->get();

        if ($entries->count() < 2) {
            throw new RuntimeException('Expected activity entries for the group changes.');
        }

        foreach ($entries as $entry) {
            foreach (['attributes', 'old'] as $section) {
                $values = (array) ($entry->properties?->get($section) ?? []);

                foreach ($values as $key => $value) {
                    if (($key === 'id' || str_ends_with((string) $key, '_id')) && is_int($value)) {
                        throw new RuntimeException("Group activity property {$section}.{$key} carries a bigint id.");
                    }
                }
            }
        }

        $probe->pass();
    },

    // C80: the admin API's user and organisation lists, as an API client reads them.
    'apiTimestampPayloads' => static function (): array {
        $created = adminApiKey([ApiKeyScopeEnum::UsersRead->value, ApiKeyScopeEnum::OrganisationsRead->value]);
        Organisation::factory()->create();

        return array_map(static function (string $uri) use ($created): array {
            $request = Request::create($uri, 'GET');
            $request->headers->set('Authorization', 'Bearer '.$created['plain']);
            $request->headers->set('Accept', 'application/json');
            $response = app(HttpKernel::class)->handle($request);

            if ($response->getStatusCode() !== 200) {
                throw new RuntimeException("{$uri} did not answer 200: ".$response->getStatusCode());
            }

            return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        }, ['/api/v1/users', '/api/v1/organisations']);
    },

    // C81: the locales offered in profile settings, which SetLocaleMiddleware emits in Content-Language.
    'publicLanguageTags' => static fn (): array => [
        ...array_keys((array) config('i18n.available_locales')),
        (string) config('app.locale'),
        (string) config('app.fallback_locale'),
    ],

    // C82: the shared profile trait's time zone rule, used by the profile settings and first-owner requests.
    'timeZoneRules' => static fn (): mixed => (new class
    {
        use ProfileValidationRules;

        /** @return array<string, mixed> */
        public function exposedProfileRules(): array
        {
            return $this->profileRules();
        }
    })->exposedProfileRules()['timezone'],

    // C86: rendered HTML of a real transactional mail, so the header logo check sees the product layout.
    'transactionalMailHtml' => static function (): string {
        $recipient = User::factory()->create();

        return (new EmailLoginCodeNotification('123456', 10))->toMail($recipient)->render()->toHtml();
    },
];
