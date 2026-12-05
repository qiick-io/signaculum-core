<?php

declare(strict_types=1);

namespace App\Actions\Fortify;

use App\Models\User;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\CreatesNewUsers;

/**
 * Fortify create-user contract. Public self-registration is disabled; users join through
 * organisation invitations or the first-owner setup wizard.
 */
class CreateNewUser implements CreatesNewUsers
{
    /**
     * @param  array<string, string>  $input
     */
    public function create(array $input): User
    {
        throw ValidationException::withMessages([
            'email' => __('Registration is currently disabled.'),
        ]);
    }
}
