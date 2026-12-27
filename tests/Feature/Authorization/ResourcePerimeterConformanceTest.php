<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\UpdateOrganisationMemberRolesAction;
use App\Data\ApiKeyData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\OrganisationRoleEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\OrganisationMembership;
use App\Models\Principal;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\Access\OrganisationPerimeterService;
use App\Services\Access\ResourceAccessGovernanceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Qiick\Access\Resources\ResourceRegistryService;
use Qiick\Access\Resources\WriteResourceGrantAction;
use Qiick\Access\Testing\PerimeterConformanceService;
use Qiick\ApiKeys\Testing\CredentialCeilingConformanceService;
use Qiick\Audit\Models\Activity;
use Tests\Support\ActivityEventLabelsTestTrait;

pest()->use(ActivityEventLabelsTestTrait::class);

beforeEach(function (): void {
    $this->recordActivityEventsForLabelCheck();
});

afterEach(function (): void {
    $this->assertRecordedActivityEventLabels();
});

it('protects accounts with a higher role in a managed organisation', function (): void {
    $administrator = permissionAdmin();
    $owner = User::factory()->create();
    $organisation = createOrganisationWithOwner($owner);
    organisationMembershipFixture(['organisation_id' => $organisation->id, 'user_id' => $administrator->id, 'roles' => ['admin']]);

    $this->actingAs($administrator)
        ->putJson(route('admin.users.update', $owner), [
            'first_name' => $owner->first_name,
            'email' => $owner->email,
        ])->assertForbidden();
    $this->deleteJson(route('admin.users.two-factor.destroy', $owner))->assertForbidden();
});

it('keeps neighbouring administration, activity and export records unobservable', function (): void {
    $actor = permissionAdmin();
    $ownOrganisation = createOrganisationWithOwner($actor);
    $localUser = User::factory()->create(['first_name' => 'Fleet', 'email' => 'local@example.test']);
    organisationMembershipFixture(['organisation_id' => $ownOrganisation->id, 'user_id' => $localUser->id, 'roles' => ['member']]);

    $foreignUser = User::factory()->create(['first_name' => 'Fleet', 'email' => 'foreign@example.test']);
    $foreignOrganisation = createOrganisationWithOwner($foreignUser);
    $visible = activity()->performedOn($ownOrganisation)->causedBy($localUser)->log('Fleet fixture');
    $hidden = activity()->performedOn($foreignOrganisation)->causedBy($foreignUser)->log('Fleet fixture');
    activity()->causedBy($foreignUser)->log('Fleet instance event');

    $this->actingAs($actor)->withSession(['auth.password_confirmed_at' => time()]);
    $inventory = [
        'admin.users.index',
        'admin.users.update',
        'admin.activity-logs.index',
        'admin.activity-logs.export',
        'organisations.index',
        'profile.export',
    ];
    $adapters = [
        'admin.users.index' => function (): array {
            $page = $this->get(route('admin.users.index', ['search' => 'Fleet']))->assertOk()->viewData('page')['props']['users'];

            return ['ids' => array_column($page['data'], 'id'), 'total' => $page['meta']['total']];
        },
        'admin.users.update' => fn (): array => ['status' => $this->put(route('admin.users.update', $foreignUser), [
            'first_name' => 'Unauthorized',
            'email' => $foreignUser->email,
        ])->status()],
        'admin.activity-logs.index' => function () use ($foreignUser): array {
            $path = route('admin.activity-logs.index', ['search' => 'Fleet', 'per_page' => 1]);
            $page = $this->get($path)->assertOk()->viewData('page')['props'];
            $filtered = $this->get(route('admin.activity-logs.index', ['user_id' => $foreignUser->id]))
                ->assertOk()->viewData('page')['props']['activityLogs'];

            return [
                'ids' => array_column($page['activityLogs']['data'], 'id'),
                'total' => $page['activityLogs']['meta']['total'],
                'foreignMatches' => $filtered['meta']['total'],
                'userOptions' => array_column($page['users'], 'id'),
            ];
        },
        'admin.activity-logs.export' => function () use ($visible, $hidden): array {
            $rows = json_decode(
                $this->get(route('admin.activity-logs.export', ['format' => 'json', 'search' => 'Fleet']))
                    ->assertOk()
                    ->streamedContent(),
                true,
                flags: JSON_THROW_ON_ERROR,
            );

            return [
                'ids' => array_column($rows, 'id'),
                'total' => count($rows),
                'includesVisible' => in_array($visible->public_id, array_column($rows, 'id'), true),
                'includesHidden' => in_array($hidden->public_id, array_column($rows, 'id'), true),
            ];
        },
        'organisations.index' => fn (): array => [
            'ids' => array_column($this->get(route('organisations.index'))->assertOk()->viewData('page')['props']['organisations']['data'], 'id'),
        ],
        'profile.export' => fn (): array => [
            'ids' => array_column(json_decode($this->get(route('profile.export'))->assertOk()->streamedContent(), true, flags: JSON_THROW_ON_ERROR)['organisations'], 'id'),
        ],
    ];

    $kit = app(PerimeterConformanceService::class);
    $kit->assertGuardedUserGroupRelation($actor->groups());
    $kit->assertHiddenRowsAreUnobservable($inventory, $adapters, [
        'admin.users.index' => ['ids' => [$localUser->id], 'total' => 1],
        'admin.users.update' => ['status' => 404],
        'admin.activity-logs.index' => [
            'ids' => [$visible->public_id], 'total' => 1, 'foreignMatches' => 0,
            'userOptions' => User::query()->whereKey([$actor->id, $localUser->id])->orderBy('first_name')->orderBy('last_name')->pluck('id')->all(),
        ],
        'admin.activity-logs.export' => [
            'ids' => [$visible->public_id],
            'total' => 1,
            'includesVisible' => true,
            'includesHidden' => false,
        ],
        'organisations.index' => ['ids' => [$ownOrganisation->id]],
        'profile.export' => ['ids' => [$ownOrganisation->id]],
    ], function () use ($foreignOrganisation, $foreignUser, $hidden): void {
        Activity::query()->whereKey($hidden->id)->update(['description' => 'No longer matches']);
        activity()->performedOn($foreignOrganisation)->causedBy($foreignUser)->log('Fleet fixture replacement');
        $foreignUser->update(['email' => 'foreign-changed@example.test']);
    });

    expect($foreignUser->refresh()->first_name)->toBe('Fleet');
});

it('refuses global account changes when the target is also in an unmanaged organisation', function (): void {
    $actor = permissionAdmin();
    $organisation = createOrganisationWithOwner($actor);
    $target = User::factory()->create();
    organisationMembershipFixture(['organisation_id' => $organisation->id, 'user_id' => $target->id, 'roles' => ['member']]);
    createOrganisationWithOwner($target);

    $this->actingAs($actor)->putJson(route('admin.users.activation.update', $target), ['is_active' => false])->assertForbidden();

    expect($target->refresh()->is_active)->toBeTrue();
});

it('shows admin directory details only for organisations the actor manages', function (): void {
    $actor = permissionAdmin();
    $unmanagedUser = User::factory()->create(['first_name' => 'Picker Unmanaged']);
    $unmanagedOrganisation = createOrganisationWithOwner($unmanagedUser);
    organisationMembershipFixture(['organisation_id' => $unmanagedOrganisation->id, 'user_id' => $actor->id, 'roles' => ['member']]);
    $managedUser = User::factory()->create(['first_name' => 'Picker Managed']);
    sharedOrganisationFixture($actor, $managedUser);

    $this->actingAs($actor)->get(route('admin.users.index'))->assertOk()
        ->assertInertia(fn ($page) => $page->has('users.data', 2)
            ->where('users.meta.total', 2));
    $listedUsers = $this->get(route('admin.users.index'))->assertOk()->viewData('page')['props']['users']['data'];
    $this->get(route('admin.groups.index'))->assertOk()->assertInertia(fn ($page) => $page->missing('users'));
    $pickerUsers = $this->getJson(route('admin.groups.member-options', ['search' => 'Picker']))->assertOk()->json('data');

    expect(array_column($listedUsers, 'id'))->toContain($managedUser->id)->not->toContain($unmanagedUser->id)
        ->and(array_column($pickerUsers, 'id'))->toContain($managedUser->id)->not->toContain($unmanagedUser->id)
        ->and(Gate::forUser($actor)->allows('view', $managedUser))->toBeTrue()
        ->and(Gate::forUser($actor)->allows('view', $unmanagedUser))->toBeFalse();
});

it('hides the API directory when a key issuer retains only membership', function (): void {
    $issuer = permissionAdmin();
    $organisation = createOrganisationWithOwner($issuer);
    $otherOwner = User::factory()->create();
    organisationMembershipFixture(['organisation_id' => $organisation->id, 'user_id' => $otherOwner->id, 'roles' => ['owner']]);
    $issued = app(CreateApiKeyAction::class)->execute($issuer, new ApiKeyData(
        'Directory key', ['users:read'], apiKeyExpiry(), organisationId: $organisation->id,
    ));
    $headers = ['Authorization' => 'Bearer '.$issued->plainTextToken, 'X-Organisation-Id' => $organisation->id];
    $detailUrl = route('api.v1.users.show', ['user' => $otherOwner->subject]);
    $this->getJson(route('api.v1.users.index'), $headers)->assertOk()->assertJsonCount(2, 'data');
    $this->getJson($detailUrl, $headers)->assertOk()->assertJsonPath('data.id', $otherOwner->subject);

    app(UpdateOrganisationMemberRolesAction::class)->execute($organisation, $issuer, [OrganisationRoleEnum::Member->value]);

    $this->getJson(route('api.v1.users.index'), $headers)->assertOk()->assertJsonCount(0, 'data');
    $this->getJson($detailUrl, $headers)->assertNotFound();
});

it('evaluates a super-admin installation grant once for a populated users page', function (): void {
    $actor = instanceAdmin();
    User::factory()->count(10)->create();
    DB::enableQueryLog();

    try {
        $this->actingAs($actor)->get(route('admin.users.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->has('users.data', 11));
        $installationQueries = collect(DB::getQueryLog())->filter(static fn (array $entry): bool => str_contains($entry['query'], 'resource_grant_registry') && str_contains($entry['query'], 'resource_grants'));
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect($installationQueries)->toHaveCount(1);
});

it('keeps a delegated directory page of 50 users within a fixed query budget', function (): void {
    $actor = permissionAdmin();
    $ordinaryUsers = User::factory()->count(47)->create();
    $sharedUser = User::factory()->create();
    $privilegedUser = instanceAdmin();
    $inactiveUser = User::factory()->create(['is_active' => false]);
    sharedOrganisationFixture($actor, ...[...$ordinaryUsers, $sharedUser, $privilegedUser, $inactiveUser]);
    $readableOrganisation = createOrganisationWithOwner($sharedUser);
    organisationMembershipFixture(['organisation_id' => $readableOrganisation->id, 'user_id' => $actor->id, 'roles' => ['member']]);
    $hiddenUser = User::factory()->create();
    organisationMembershipFixture(['organisation_id' => $readableOrganisation->id, 'user_id' => $hiddenUser->id, 'roles' => ['member']]);

    DB::enableQueryLog();

    try {
        $page = $this->actingAs($actor)->get(route('admin.users.index', ['per_page' => 50]))->assertOk()->viewData('page')['props']['users'];
        $numberOfQueries = count(DB::getQueryLog());
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    $rows = collect($page['data'])->keyBy('id');
    // Default status is all (catalogue): actor + 47 ordinary + shared + privileged + inactive.
    expect($numberOfQueries)->toBeLessThan(50)
        ->and($page['meta']['total'])->toBe(51)
        ->and($rows->has($hiddenUser->id))->toBeFalse()
        ->and($rows->has($inactiveUser->id))->toBeTrue()
        ->and($rows[$ordinaryUsers->first()->id])->toMatchArray(['can_update' => true, 'can_impersonate' => true, 'is_instance_admin' => false])
        ->and($rows[$sharedUser->id])->toMatchArray(['can_update' => false, 'can_impersonate' => false])
        ->and($rows[$privilegedUser->id])->toMatchArray(['can_update' => false, 'can_impersonate' => false, 'is_instance_admin' => true]);

    $inactiveRows = $this->get(route('admin.users.index', ['status' => 'deactivated']))->assertOk()->viewData('page')['props']['users']['data'];
    expect($inactiveRows)->toHaveCount(1)
        ->and($inactiveRows[0])->toMatchArray(['id' => $inactiveUser->id, 'can_update' => true, 'can_impersonate' => false]);
});

it('refuses member adds when the API key issuer only has read access to the organisation', function (): void {
    $actor = permissionAdmin();
    $organisation = createOrganisationWithOwner($actor);
    $otherOwner = User::factory()->create();
    organisationMembershipFixture(['organisation_id' => $organisation->id, 'user_id' => $otherOwner->id, 'roles' => ['owner']]);
    $outsider = User::factory()->create();
    $issued = app(CreateApiKeyAction::class)->execute($actor, new ApiKeyData(
        'Membership key', [ApiKeyScopeEnum::OrganisationsWrite->value], apiKeyExpiry(), organisationId: $organisation->id,
    ));
    app(UpdateOrganisationMemberRolesAction::class)->execute($organisation, $actor, [OrganisationRoleEnum::Member->value]);
    $headers = ['Authorization' => 'Bearer '.$issued->plainTextToken, 'X-Organisation-Id' => $organisation->id];
    $path = '/api/v1/organisations/'.$organisation->id.'/memberships';

    $this->getJson($path, $headers)->assertOk();
    $this->postJson($path, ['user_id' => $outsider->subject, 'roles' => ['member']], $headers)->assertForbidden();

    $this->assertDatabaseMissing('organisation_user', ['organisation_id' => $organisation->id, 'user_id' => $outsider->id]);
});

it('preserves directory row flags for group roles and direct permissions', function (): void {
    syncPermissions();
    $actor = User::factory()->create();
    $actor->givePermissionTo(PermissionEnum::CanShowUsers->value, PermissionEnum::CanEditUsers->value, PermissionEnum::CanImpersonateUsers->value);
    $groupSuperAdmin = User::factory()->create();
    $instanceGroup = UserGroup::factory()->create(['is_instance' => true]);
    accessFixtureWrite($instanceGroup, function () use ($instanceGroup, $groupSuperAdmin): void {
        $role = Role::findByName(RoleEnum::SuperAdmin->value);
        $instanceGroup->roles()->attach($role->id);
        $instanceGroup->users()->attach($groupSuperAdmin->id);
    });
    $userWithDirectPermission = User::factory()->create();
    $userWithDirectPermission->givePermissionTo(PermissionEnum::CanManageSettings->value);
    sharedOrganisationFixture($actor, $groupSuperAdmin, $userWithDirectPermission);

    $rows = collect($this->actingAs($actor)->get(route('admin.users.index'))->assertOk()->viewData('page')['props']['users']['data'])->keyBy('id');

    expect($rows[$groupSuperAdmin->id])->toMatchArray(['is_instance_admin' => true, 'can_update' => false, 'can_impersonate' => false])
        ->and($rows[$userWithDirectPermission->id])->toMatchArray(['is_instance_admin' => false, 'can_update' => true, 'can_impersonate' => false]);
});

it('authorizes a membership grant only while its authoritative membership and role remain live', function (): void {
    $actor = User::factory()->create();
    $organisation = createOrganisationWithOwner(User::factory()->create());
    $membership = organisationMembershipFixture(['organisation_id' => $organisation->id, 'user_id' => $actor->id, 'roles' => ['admin']]);

    $perimeter = app(OrganisationPerimeterService::class);
    expect($perimeter->organisations($actor, 'manage')->whereKey($organisation->id)->exists())->toBeTrue();

    OrganisationMembership::query()->whereKey($membership->id)->update(['roles' => json_encode(['billing'], JSON_THROW_ON_ERROR)]);
    expect($perimeter->organisations($actor, 'manage')->whereKey($organisation->id)->exists())->toBeFalse();

    app(UpdateOrganisationMemberRolesAction::class)->execute($organisation, $actor, [OrganisationRoleEnum::Billing->value]);
    expect($perimeter->organisations($actor)->whereKey($organisation->id)->exists())->toBeTrue();

    OrganisationMembership::query()->whereKey($membership->id)->delete();
    expect($perimeter->organisations($actor)->whereKey($organisation->id)->exists())->toBeFalse();
});

it('passes the credential ceiling probe against the real Admin REST perimeter', function (): void {
    $owner = permissionAdmin();
    $organisation = createOrganisationWithOwner($owner);
    $otherOwner = permissionAdmin();
    $otherOrganisation = createOrganisationWithOwner($otherOwner);

    $issuer = app(CreateApiKeyAction::class);
    $issued = $issuer->execute($owner, new ApiKeyData('Tenant key', ['users:read'], apiKeyExpiry(), organisationId: $organisation->id));
    $other = $issuer->execute($otherOwner, new ApiKeyData('Other tenant key', ['users:read'], apiKeyExpiry(), organisationId: $otherOrganisation->id));
    $grantId = DB::table('resource_grants')->where('principal_id', $issued->apiKey->ceiling_principal_id)
        ->where('resource_type', ResourceRegistryService::OWNER_EQUIVALENT)->value('public_id');

    app(CredentialCeilingConformanceService::class)->assertConforms(
        DB::connection(),
        $issued->apiKey->public_id,
        $other->apiKey->ceiling_principal_id,
        fn (?string $boundary): int => $this->getJson(route('api.v1.users.index'), [
            'Authorization' => 'Bearer '.$issued->plainTextToken,
            'X-Organisation-Id' => $boundary,
        ])->status(),
        fn () => app(ResourceAccessGovernanceService::class)->provision($organisation->id, ['revoke'],
            fn () => app(WriteResourceGrantAction::class)->revoke($grantId, $organisation->id, 'security')),
        fn () => Principal::query()->whereKey($issued->apiKey->owner_principal_id)->update(['deactivated_at' => now()]),
    );

    $this->getJson(route('api.v1.users.index'), [
        'Authorization' => 'Bearer '.$issued->plainTextToken,
        'X-Organisation-Id' => $organisation->id,
    ])->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $owner->subject)
        ->assertJsonPath('meta.total', 1);
});

it('takes the organisation of a tenant key from the server, never from the header', function (): void {
    $owner = permissionAdmin();
    $organisation = createOrganisationWithOwner($owner);
    $otherOwner = permissionAdmin();
    $otherOrganisation = createOrganisationWithOwner($otherOwner);
    organisationMembershipFixture(['organisation_id' => $otherOrganisation->id, 'user_id' => $owner->id, 'roles' => ['owner']]);
    $issued = app(CreateApiKeyAction::class)->execute($owner, new ApiKeyData(
        'Tenant key', ['users:read', 'organisations:read'], apiKeyExpiry(), organisationId: $organisation->id,
    ));
    $bearer = ['Authorization' => 'Bearer '.$issued->plainTextToken];
    $foreignHeader = $bearer + ['X-Organisation-Id' => $otherOrganisation->id];
    $refusal = ['message' => 'The API key is not valid.', 'error' => 'invalid_token'];

    // The owner also owns the other organisation, but the key does not reach it.
    $this->getJson(route('api.v1.users.index'), $bearer)->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $owner->subject);
    $this->getJson(route('api.v1.users.show', ['user' => $otherOwner->subject]), $bearer)->assertNotFound();
    $this->getJson(route('api.v1.organisations.show', $organisation), $bearer)->assertOk();
    $this->getJson(route('api.v1.organisations.show', $otherOrganisation), $bearer)->assertUnauthorized()->assertExactJson($refusal);

    $this->getJson(route('api.v1.users.index'), $foreignHeader)->assertUnauthorized()->assertExactJson($refusal);
    $this->getJson(route('api.v1.organisations.show', $organisation), $foreignHeader)->assertUnauthorized();
    $this->getJson(route('api.v1.organisations.show', $otherOrganisation), $foreignHeader)->assertUnauthorized();
});

it('keeps an installation key unbound on organisation routes', function (): void {
    $organisation = createOrganisationWithOwner(User::factory()->create());
    $issued = app(CreateApiKeyAction::class)->execute(instanceAdmin(), new ApiKeyData('Installation key', ['organisations:read'], apiKeyExpiry()));
    $bearer = ['Authorization' => 'Bearer '.$issued->plainTextToken];

    $this->getJson(route('api.v1.organisations.show', $organisation), $bearer)->assertOk();
    $this->getJson(route('api.v1.organisations.show', $organisation), $bearer + ['X-Organisation-Id' => $organisation->id])->assertUnauthorized();
});

it('rechecks the issuer installation grant independently of the key ceiling', function (): void {
    $issuer = instanceAdmin();
    $issued = app(CreateApiKeyAction::class)->execute($issuer, new ApiKeyData('Installation key', ['users:read'], apiKeyExpiry()));
    $this->withToken($issued->plainTextToken)->getJson(route('api.v1.users.index'))->assertOk();

    $grantId = DB::table('resource_grants')->where('resource_type', OrganisationPerimeterService::INSTALLATION)
        ->where('action_key', 'administer')->soleValue('public_id');
    $isRevoked = app(ResourceAccessGovernanceService::class)->provision(null, ['revoke'],
        fn () => app(WriteResourceGrantAction::class)->revoke($grantId, null, 'security'));

    expect($isRevoked)->toBeTrue();
    $this->withToken($issued->plainTextToken)->getJson(route('api.v1.users.index'))->assertUnauthorized();
});

it('authenticates organisation keys after a worker resets its request scope', function (): void {
    $owner = permissionAdmin();
    $organisation = createOrganisationWithOwner($owner);
    $issued = app(CreateApiKeyAction::class)->execute($owner, new ApiKeyData(
        'Worker key', ['users:read'], apiKeyExpiry(), organisationId: $organisation->id,
    ));
    $headers = ['Authorization' => 'Bearer '.$issued->plainTextToken, 'X-Organisation-Id' => $organisation->id];

    $this->getJson(route('api.v1.users.index'), $headers)->assertOk()->assertJsonPath('data.0.id', $owner->subject);

    $this->app->forgetScopedInstances();

    $this->getJson(route('api.v1.users.index'), $headers)->assertOk()->assertJsonPath('data.0.id', $owner->subject);
});

it('allows the same group name across organisations and denies cross-organisation group assignments', function (): void {
    $actor = permissionAdmin();
    $ownOrganisation = createOrganisationWithOwner($actor);
    $foreignUser = User::factory()->create();
    $foreignOrganisation = createOrganisationWithOwner($foreignUser);

    UserGroup::factory()->create([
        'name' => 'Operators', 'organisation_id' => $foreignOrganisation->id, 'is_instance' => false,
    ]);

    $this->actingAs($actor)->post(route('admin.groups.store'), ['name' => 'Operators'])
        ->assertRedirect(route('admin.groups.index'));

    $group = UserGroup::query()->where('organisation_id', $ownOrganisation->id)->sole();
    expect($group->name)->toBe('Operators');

    $this->post(route('admin.groups.store'), ['name' => 'Operators'])->assertSessionHasErrors('name');
    $this->put(route('admin.groups.update', $group), [
        'name' => $group->name, 'user_ids' => [$foreignUser->id],
    ])->assertSessionHasErrors('user_ids');

    expect($group->users()->exists())->toBeFalse();
});
