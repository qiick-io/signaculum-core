<?php

declare(strict_types=1);

it('keeps the inline Saved signal without a success toast on appearance save', function (): void {
    $this->actingAs(instanceAdmin())
        ->from(route('appearance.edit'))
        ->put(route('appearance.update'), ['default_appearance' => 'dark'])
        ->assertRedirect(route('appearance.edit'))
        ->assertInertiaFlashMissing('toast')
        ->assertSessionMissing('success');
});

it('keeps the inline Saved signal without a success toast on password save', function (): void {
    $this->withIdentityConfirmationFixture()->actingAs(instanceAdmin())
        ->from(route('security.edit'))
        ->put(route('user-password.update'), [
            'current_password' => 'password',
            'password' => 'a new password long enough',
            'password_confirmation' => 'a new password long enough',
        ])
        ->assertRedirect(route('security.edit'))
        ->assertInertiaFlashMissing('toast')
        ->assertSessionMissing('success');
});
