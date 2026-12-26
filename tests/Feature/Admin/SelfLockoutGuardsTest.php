<?php

declare(strict_types=1);

use App\Actions\CreateOrganisationAction;
use App\Actions\DeactivateUserAction;
use App\Data\OrganisationData;
use App\Models\User;
use Illuminate\Validation\ValidationException;

it('does not let an admin deactivate their own account', function (): void {
    $this->withIdentityConfirmationFixture();
    instanceAdmin();
    $admin = instanceAdmin();

    $this->actingAs($admin)->put(route('admin.users.activation.update', $admin), ['is_active' => false])
        ->assertSessionHasErrors('user');

    expect($admin->refresh()->is_active)->toBeTrue()
        // The Admin API passes the key's acting admin to the same action.
        ->and(fn () => app(DeactivateUserAction::class)->execute($admin, $admin))->toThrow(ValidationException::class);
});

it('still lets an admin deactivate another account', function (): void {
    $this->withIdentityConfirmationFixture();
    $user = User::factory()->create();

    $this->actingAs(instanceAdmin())->put(route('admin.users.activation.update', $user), ['is_active' => false])
        ->assertSessionHasNoErrors();

    expect($user->refresh()->is_active)->toBeFalse();
});

it('asks for a confirmation to turn an organisation MFA requirement off, not to turn it on', function (): void {
    $owner = User::factory()->create();
    $organisation = createOrganisationWithOwner($owner);
    $update = fn (bool $isMfaRequired) => $this->actingAs($owner)->putJson(route('organisations.update', $organisation), [
        'name' => $organisation->name,
        'slug' => $organisation->slug,
        'is_mfa_required' => $isMfaRequired,
    ]);

    $update(true)->assertRedirect();
    expect($organisation->refresh()->is_mfa_required)->toBeTrue();

    $update(true)->assertRedirect();
    $update(false)->assertStatus(423);
    expect($organisation->refresh()->is_mfa_required)->toBeTrue();

    $this->withIdentityConfirmationFixture();
    $update(false)->assertRedirect();
    expect($organisation->refresh()->is_mfa_required)->toBeFalse();
});

it('keeps the MFA requirement passed to the create organisation action', function (): void {
    $organisation = app(CreateOrganisationAction::class)->execute(
        new OrganisationData('Strict Org', 'strict-org', isMfaRequired: true),
        User::factory()->create(),
    );

    expect($organisation->refresh()->is_mfa_required)->toBeTrue();
});
