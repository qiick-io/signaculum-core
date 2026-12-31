<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\DeactivateUserAction;
use App\Actions\DeleteUserAction;
use App\Actions\ReactivateUserAction;
use App\Actions\SetInstanceAdminAction;
use App\Data\ApiKeyData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\InstanceAdminDemotionReasonEnum;
use App\Enums\RoleEnum;
use App\Events\ApiKeyCreatorDeletedEvent;
use App\Events\InstanceAdminDemotedEvent;
use App\Listeners\NotifyAdminsOfDemotedApiKeyCreatorListener;
use App\Models\ApiKey;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use App\Notifications\ApiKeyCreatorDemotedNotification;
use App\Services\InstanceAdminDemotionService;
use App\Services\LdapUserSyncService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use LdapRecord\Laravel\Testing\DirectoryEmulator;
use Qiick\Access\EffectivePermissionResolver;

mutates(InstanceAdminDemotionService::class, NotifyAdminsOfDemotedApiKeyCreatorListener::class, ApiKeyCreatorDemotedNotification::class);

/**
 * When an Admin API key's creator stops being an instance admin, on any path, the other active
 * instance admins hear about every key of theirs that still works, and the key is not revoked
 * (decision 2026-11-22). Deletion and deactivation are the exceptions: they revoke the keys, and
 * the mail says so (rule api-auth/deactivated-person-keys).
 */
beforeEach(function (): void {
    syncPermissions();
    $this->freezeSecond();

    // Performs the demotions, and stays an admin throughout.
    $this->actingSuperAdmin = User::factory()->instanceAdmin()->create(['locale' => 'en']);
    $this->creator = User::factory()->instanceAdmin()->create(['first_name' => 'Ada', 'last_name' => 'Keys', 'password' => 'password']);
});

/**
 * @return list<ApiKey>
 */
function keysCreatedBy(User $creator, int $count = 1): array
{
    return array_map(
        static fn (int $index): ApiKey => app(CreateApiKeyAction::class)->execute(
            $creator,
            new ApiKeyData("Sync key {$index}", [ApiKeyScopeEnum::UsersRead->value], expiresAt: apiKeyExpiry()),
        )->apiKey,
        range(1, $count),
    );
}

/**
 * A user who is an instance admin only through a group holding the admin role.
 *
 * @return array{user: User, group: UserGroup}
 */
function groupOnlyAdmin(): array
{
    $user = User::factory()->create();
    $group = UserGroup::factory()->create();
    accessFixtureWrite($group, fn () => $group->users()->attach($user));
    accessFixtureWrite($group, fn () => $group->roles()->attach(Role::query()->where('name', RoleEnum::Admin->value)->sole()));

    return ['user' => $user, 'group' => $group];
}

function assertDemotedOnceFor(User $user, InstanceAdminDemotionReasonEnum $reason): void
{
    Event::assertDispatchedTimes(InstanceAdminDemotedEvent::class, 1);
    Event::assertDispatched(
        InstanceAdminDemotedEvent::class,
        static fn (InstanceAdminDemotedEvent $event): bool => $event->userSubject === $user->subject && $event->reason === $reason,
    );
}

describe('every demotion path raises the event once', function (): void {
    beforeEach(function (): void {
        Event::fake([InstanceAdminDemotedEvent::class]);
    });

    it('raises it when the super-admin role is revoked in the console', function (): void {
        $this->actingAs($this->actingSuperAdmin)
            ->put(route('admin.users.instance-admin.update', $this->creator), ['is_instance_admin' => false])
            ->assertRedirect(route('admin.users.index'));

        assertDemotedOnceFor($this->creator, InstanceAdminDemotionReasonEnum::RoleRevoked);
    });

    it('raises it when the super-admin role is revoked from the command line', function (): void {
        $this->artisan('signaculum:make-admin', ['email' => $this->creator->email, '--revoke' => true])->assertSuccessful();

        assertDemotedOnceFor($this->creator, InstanceAdminDemotionReasonEnum::RoleRevoked);
    });

    it('raises it when a group edit removes the member', function (): void {
        ['user' => $groupAdmin, 'group' => $group] = groupOnlyAdmin();

        $this->actingAs($this->actingSuperAdmin)
            ->put(route('admin.groups.update', $group), ['name' => $group->name, 'user_ids' => []])
            ->assertRedirect(route('admin.groups.index'));

        assertDemotedOnceFor($groupAdmin, InstanceAdminDemotionReasonEnum::GroupChanged);
    });

    it('raises it when a group edit removes the admin role', function (): void {
        ['user' => $groupAdmin, 'group' => $group] = groupOnlyAdmin();

        $this->actingAs($this->actingSuperAdmin)
            ->put(route('admin.groups.update', $group), ['name' => $group->name, 'role_ids' => []])
            ->assertRedirect(route('admin.groups.index'));

        assertDemotedOnceFor($groupAdmin, InstanceAdminDemotionReasonEnum::GroupChanged);
    });

    it('raises it when the group is deleted', function (): void {
        ['user' => $groupAdmin, 'group' => $group] = groupOnlyAdmin();

        $this->actingAs($this->actingSuperAdmin)
            ->delete(route('admin.groups.destroy', $group))
            ->assertRedirect(route('admin.groups.index'));

        assertDemotedOnceFor($groupAdmin, InstanceAdminDemotionReasonEnum::GroupChanged);
    });

    it('raises it when the account is deactivated in the console', function (): void {
        $this->actingAs($this->actingSuperAdmin)
            ->put(route('admin.users.activation.update', $this->creator), ['is_active' => false])
            ->assertRedirect(route('admin.users.index'));

        assertDemotedOnceFor($this->creator, InstanceAdminDemotionReasonEnum::Deactivated);
    });

    it('raises it when the account is deactivated through the Admin API', function (): void {
        ['plain' => $plainTextToken] = adminApiKey([ApiKeyScopeEnum::UsersWrite->value]);
        // A key never acts on a super-admin, so the creator is an instance admin by the admin role.
        $this->creator->roles()->detach();
        assignFixtureRole($this->creator, RoleEnum::Admin->value);
        app(EffectivePermissionResolver::class)->forget();
        Event::fake([InstanceAdminDemotedEvent::class]);

        $this->withToken($plainTextToken)
            ->postJson(route('api.v1.users.deactivate', $this->creator->subject))
            ->assertOk();

        assertDemotedOnceFor($this->creator, InstanceAdminDemotionReasonEnum::Deactivated);
    });

    it('raises it when the LDAP sync deactivates an account that left the directory', function (): void {
        fakeLdapDirectory();
        enableLdapSettings();
        $this->creator->forceFill(['ldap_guid' => Str::lower((string) Str::uuid())])->save();

        app(LdapUserSyncService::class)->sync();
        DirectoryEmulator::tearDown();

        assertDemotedOnceFor($this->creator, InstanceAdminDemotionReasonEnum::Deactivated);
    });

    it('raises it once, as a deletion, when the account deletes itself', function (): void {
        $this->actingAs($this->creator)
            ->delete(route('profile.destroy'), ['password' => 'password'])
            ->assertRedirect(route('home'));

        assertDemotedOnceFor($this->creator, InstanceAdminDemotionReasonEnum::Deleted);
    });

    it('does not raise it while another path still makes the user an admin', function (): void {
        ['user' => $groupAdmin, 'group' => $group] = groupOnlyAdmin();
        assignFixtureRole($groupAdmin, RoleEnum::SuperAdmin->value);

        app(SetInstanceAdminAction::class)->execute($groupAdmin, false, $this->actingSuperAdmin);

        Event::assertNotDispatched(InstanceAdminDemotedEvent::class);

        $this->actingAs($this->actingSuperAdmin)->delete(route('admin.groups.destroy', $group));

        assertDemotedOnceFor($groupAdmin, InstanceAdminDemotionReasonEnum::GroupChanged);
    });

    it('does not raise it again when a demoted user is touched on another path', function (): void {
        app(SetInstanceAdminAction::class)->execute($this->creator, false, $this->actingSuperAdmin);
        app(DeactivateUserAction::class)->execute($this->creator);
        app(DeleteUserAction::class)->execute($this->creator);

        assertDemotedOnceFor($this->creator, InstanceAdminDemotionReasonEnum::RoleRevoked);
    });

    it('sees a change the permission cache does not know about yet', function (): void {
        app(InstanceAdminDemotionService::class)->track(
            [$this->creator->getKey()],
            InstanceAdminDemotionReasonEnum::RoleRevoked,
            fn () => $this->creator->roles()->detach(),
        );

        assertDemotedOnceFor($this->creator, InstanceAdminDemotionReasonEnum::RoleRevoked);
    });

    it('does not raise it for a user who was never an admin, or when the change fails', function (): void {
        app(DeactivateUserAction::class)->execute(User::factory()->create());

        expect(fn () => app(InstanceAdminDemotionService::class)->track(
            [$this->creator->getKey()],
            InstanceAdminDemotionReasonEnum::RoleRevoked,
            static function (): never {
                throw new RuntimeException('change failed');
            },
        ))->toThrow(RuntimeException::class);

        Event::assertNotDispatched(InstanceAdminDemotedEvent::class);

        // The failed change left the service ready for the next one.
        app(DeactivateUserAction::class)->execute($this->creator);

        assertDemotedOnceFor($this->creator, InstanceAdminDemotionReasonEnum::Deactivated);
    });
});

describe('the other instance admins are told about the keys', function (): void {
    beforeEach(function (): void {
        Notification::fake();
    });

    it('mails every other active super-admin once per affected key and retains the key records', function (): void {
        $otherAdmin = User::factory()->instanceAdmin()->create();
        $inactiveAdmin = User::factory()->instanceAdmin()->create(['is_active' => false]);
        $regularUser = User::factory()->create();
        $workingKeys = keysCreatedBy($this->creator, 2);
        [$revokedKey, $expiredKey] = keysCreatedBy($this->creator, 2);
        $revokedKey->forceFill(['revoked_at' => now()])->save();
        $expiredKey->forceFill(['expires_at' => now()])->save();
        keysCreatedBy($otherAdmin);

        app(SetInstanceAdminAction::class)->execute($this->creator, false, $this->actingSuperAdmin);

        foreach ([$this->actingSuperAdmin, $otherAdmin] as $admin) {
            Notification::assertSentToTimes($admin, ApiKeyCreatorDemotedNotification::class, 2);

            foreach ($workingKeys as $workingKey) {
                Notification::assertSentTo(
                    $admin,
                    ApiKeyCreatorDemotedNotification::class,
                    fn (ApiKeyCreatorDemotedNotification $notification): bool => $notification->apiKey->is($workingKey)
                        && ! $notification->isRevoked
                        && $notification->creatorLabel === "Ada Keys ({$this->creator->subject})",
                );
            }
        }

        Notification::assertNotSentTo([$this->creator, $inactiveAdmin, $regularUser], ApiKeyCreatorDemotedNotification::class);

        foreach ($workingKeys as $workingKey) {
            expect($workingKey->fresh()?->isActive())->toBeTrue();
        }
    });

    it('names the key and its creator, and links to the console to revoke it', function (): void {
        [$apiKey] = keysCreatedBy($this->creator);

        app(SetInstanceAdminAction::class)->execute($this->creator, false, $this->actingSuperAdmin);

        Notification::assertSentTo(
            $this->actingSuperAdmin,
            ApiKeyCreatorDemotedNotification::class,
            function (ApiKeyCreatorDemotedNotification $notification) use ($apiKey): bool {
                $mail = $notification->toMail($this->actingSuperAdmin);

                expect($mail->subject)->toBe('API key Sync key 1: its creator is no longer an instance admin')
                    ->and($mail->introLines)->toBe([
                        "The API key Sync key 1 ({$apiKey->key_prefix}) on Signaculum was created by Ada Keys ({$this->creator->subject}), who is no longer an instance admin.",
                        'The key cannot authenticate while its creator lacks instance access. Create a replacement key for integrations that still need access.',
                    ])
                    ->and($mail->actionUrl)->toBe(route('settings.api-keys.index'))
                    ->and($notification->via($this->actingSuperAdmin))->toBe(['mail']);

                return true;
            },
        );

        expect($apiKey->fresh()?->isRevoked())->toBeFalse();
    });

    it('tells the admins about every key a deletion revokes, even when the creator was demoted earlier', function (): void {
        [$firstKey, $secondKey] = keysCreatedBy($this->creator, 2);

        app(SetInstanceAdminAction::class)->execute($this->creator, false, $this->actingSuperAdmin);

        Notification::assertSentToTimes($this->actingSuperAdmin, ApiKeyCreatorDemotedNotification::class, 2);

        app(DeleteUserAction::class)->execute($this->creator->fresh() ?? $this->creator);

        Notification::assertSentToTimes($this->actingSuperAdmin, ApiKeyCreatorDemotedNotification::class, 4);

        foreach ([$firstKey, $secondKey] as $revokedKey) {
            Notification::assertSentTo(
                $this->actingSuperAdmin,
                ApiKeyCreatorDemotedNotification::class,
                static fn (ApiKeyCreatorDemotedNotification $notification): bool => $notification->isRevoked
                    && $notification->apiKey->is($revokedKey),
            );

            expect($revokedKey->fresh()?->isRevoked())->toBeTrue();
        }
    });

    it('raises the deletion event for the working keys it revoked only, and not when there were none', function (): void {
        Event::fake([ApiKeyCreatorDeletedEvent::class]);
        [$activeKey] = keysCreatedBy($this->creator);
        [$alreadyRevokedKey, $expiredKey] = keysCreatedBy($this->creator, 2);
        $alreadyRevokedKey->forceFill(['revoked_at' => now()->subMinute()])->save();
        $expiredKey->forceFill(['expires_at' => now()->subDays(2)])->save();
        $userWithoutKeys = User::factory()->create();
        $userWithOnlyExpiredKeys = User::factory()->instanceAdmin()->create();
        [$onlyKey] = keysCreatedBy($userWithOnlyExpiredKeys);
        $onlyKey->forceFill(['expires_at' => now()])->save();

        app(DeleteUserAction::class)->execute($this->creator);
        app(DeleteUserAction::class)->execute($userWithoutKeys);
        app(DeleteUserAction::class)->execute($userWithOnlyExpiredKeys);

        expect($expiredKey->fresh()?->isRevoked())->toBeTrue()
            ->and($onlyKey->fresh()?->isRevoked())->toBeTrue();

        Event::assertDispatchedTimes(ApiKeyCreatorDeletedEvent::class, 1);
        Event::assertDispatched(
            ApiKeyCreatorDeletedEvent::class,
            fn (ApiKeyCreatorDeletedEvent $event): bool => $event->creatorSubject === $this->creator->subject
                && $event->revokedApiKeyPublicIds === [$activeKey->public_id],
        );
    });

    // The deleted creator is being erased: named by the public subject only, never by name or email.
    it('tells the admins which keys a deletion revoked', function (): void {
        [$apiKey] = keysCreatedBy($this->creator);
        [$alreadyRevokedKey] = keysCreatedBy($this->creator);
        $alreadyRevokedKey->forceFill(['revoked_at' => now()->subMinute()])->save();

        app(DeleteUserAction::class)->execute($this->creator);

        Notification::assertSentToTimes($this->actingSuperAdmin, ApiKeyCreatorDemotedNotification::class, 1);
        Notification::assertSentTo(
            $this->actingSuperAdmin,
            ApiKeyCreatorDemotedNotification::class,
            function (ApiKeyCreatorDemotedNotification $notification) use ($apiKey): bool {
                $mail = $notification->toMail($this->actingSuperAdmin);

                expect($notification->apiKey->is($apiKey))->toBeTrue()
                    ->and($notification->isRevoked)->toBeTrue()
                    ->and($mail->subject)->toBe('API key Sync key 1 was revoked')
                    ->and($mail->introLines[0])->toBe(
                        "The API key Sync key 1 ({$apiKey->key_prefix}) on Signaculum was revoked because its creator {$this->creator->subject} was deleted.",
                    );

                return true;
            },
        );

        expect($apiKey->fresh()?->isRevoked())->toBeTrue();
    });

    it('mails in the recipient locale', function (): void {
        $italianAdmin = User::factory()->instanceAdmin()->create(['locale' => 'it']);
        keysCreatedBy($this->creator);

        app(SetInstanceAdminAction::class)->execute($this->creator, false, $this->actingSuperAdmin);

        Notification::assertSentTo(
            $italianAdmin,
            ApiKeyCreatorDemotedNotification::class,
            static fn (ApiKeyCreatorDemotedNotification $notification): bool => $notification->toMail($italianAdmin)->subject
                === 'Chiave API Sync key 1: il suo creatore non è più admin di istanza',
        );
    });

    it('mails in the instance locale when the recipient has none', function (): void {
        config(['app.locale' => 'de']);
        $adminWithoutLocale = User::factory()->instanceAdmin()->create(['locale' => null]);
        keysCreatedBy($this->creator);

        app(SetInstanceAdminAction::class)->execute($this->creator, false, $this->actingSuperAdmin);

        Notification::assertSentTo(
            $adminWithoutLocale,
            ApiKeyCreatorDemotedNotification::class,
            static fn (ApiKeyCreatorDemotedNotification $notification): bool => $notification->toMail($adminWithoutLocale)->subject
                === 'API-Schlüssel Sync key 1: Ersteller ist kein Instanz-Admin mehr',
        );
    });

    it('revokes the keys a deactivated admin created for good and tells the admins which', function (): void {
        [$workingKey, $alreadyRevokedKey, $expiredKey] = keysCreatedBy($this->creator, 3);
        $alreadyRevokedKey->forceFill(['revoked_at' => now()->subMinute()])->save();
        $expiredKey->forceFill(['expires_at' => now()->subDay()])->save();
        [$otherAdminKey] = keysCreatedBy($this->actingSuperAdmin);

        app(DeactivateUserAction::class)->execute($this->creator, $this->actingSuperAdmin);
        app(ReactivateUserAction::class)->execute($this->creator->fresh() ?? $this->creator);

        $workingKey = $workingKey->fresh();
        expect($workingKey?->isRevoked())->toBeTrue()
            ->and($workingKey?->revocation_reason)->toBe('admin')
            ->and($workingKey?->revoked_by)->toBe($this->actingSuperAdmin->getKey())
            ->and($expiredKey->fresh()?->isRevoked())->toBeTrue()
            ->and($otherAdminKey->fresh()?->isRevoked())->toBeFalse();

        Notification::assertSentToTimes($this->actingSuperAdmin, ApiKeyCreatorDemotedNotification::class, 1);
        Notification::assertSentTo(
            $this->actingSuperAdmin,
            ApiKeyCreatorDemotedNotification::class,
            function (ApiKeyCreatorDemotedNotification $notification) use ($workingKey): bool {
                $mail = $notification->toMail($this->actingSuperAdmin);

                expect($notification->apiKey->is($workingKey))->toBeTrue()
                    ->and($mail->subject)->toBe('API key Sync key 1 was revoked')
                    ->and($mail->introLines[0])->toBe(
                        "The API key Sync key 1 ({$workingKey?->key_prefix}) on Signaculum was revoked because its creator Ada Keys ({$this->creator->subject}) was deactivated.",
                    );

                return true;
            },
        );
    });

    it('refuses a key whose creator is deactivated between its authorization and its write', function (): void {
        // The deactivation commits right after the issuance passed its policy check.
        Gate::after(function (User $user, string $ability) {
            if ($ability === 'create' && $user->is($this->creator) && $this->creator->fresh()?->is_active) {
                app(DeactivateUserAction::class)->execute($this->creator, $this->actingSuperAdmin);
            }
        });

        expect(fn () => keysCreatedBy($this->creator))->toThrow(AuthorizationException::class, 'The issuer is no longer active.')
            ->and(ApiKey::query()->where('created_by', $this->creator->getKey())->count())->toBe(0);
    });

    it('restores a mail queued before the deactivation copy existed as the deletion copy', function (): void {
        [$apiKey] = keysCreatedBy($this->creator);
        $values = (new ApiKeyCreatorDemotedNotification($apiKey, (string) $this->creator->subject, true))->__serialize();
        unset($values['isCreatorDeactivated']);

        $restored = (new ReflectionClass(ApiKeyCreatorDemotedNotification::class))->newInstanceWithoutConstructor();
        $restored->__unserialize($values);

        expect($restored->isCreatorDeactivated)->toBeFalse()
            ->and($restored->toMail($this->actingSuperAdmin)->subject)->toBe('API key Sync key 1 was revoked')
            ->and($restored->toMail($this->actingSuperAdmin)->introLines[0])->toContain('was deleted.');
    });

    it('uses the system reason when the LDAP sync or another process deactivates the creator', function (): void {
        [$apiKey] = keysCreatedBy($this->creator);

        app(DeactivateUserAction::class)->execute($this->creator);

        expect($apiKey->fresh()?->revocation_reason)->toBe('system')
            ->and($apiKey->fresh()?->revoked_by)->toBeNull();
    });

    it('stays silent when the demoted admin created no working key', function (): void {
        [$revokedKey] = keysCreatedBy($this->creator);
        $revokedKey->forceFill(['revoked_at' => now()])->save();

        app(DeactivateUserAction::class)->execute($this->creator);

        Notification::assertNothingSent();
    });
});
