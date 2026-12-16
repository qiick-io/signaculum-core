<?php

declare(strict_types=1);

it('keeps the inline Saved signal without a success toast on appearance save', function (): void {
    $this->actingAs(instanceAdmin())
        ->from(route('appearance.edit'))
        ->put(route('appearance.update'), ['default_appearance' => 'dark'])
        ->assertRedirect(route('appearance.edit'))
        ->assertSessionMissing('toast')
        ->assertSessionMissing('success');
});
