<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Actions\SetInstanceAdminAction;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'first_name' => fake()->firstName(),
            'last_name' => fake()->lastName(),
            'email' => fake()->unique()->safeEmail(),
            'username' => null,
            'ldap_guid' => null,
            'ldap_dn' => null,
            // Keep nullable / default flags in the attribute bag for Model::shouldBeStrict().
            'locale' => null,
            'timezone' => 'UTC',
            'is_active' => true,
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ];
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    /**
     * Indicate that the model has two-factor authentication configured.
     */
    public function withTwoFactor(): static
    {
        return $this->state(fn (array $attributes) => [
            'two_factor_secret' => encrypt('secret'),
            'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code-1'])),
            'two_factor_confirmed_at' => now(),
        ]);
    }

    /**
     * Super-admin: may open Admin and Instance settings. Requires `signaculum:sync-permissions`.
     */
    public function instanceAdmin(): static
    {
        return $this->afterCreating(function (User $user): void {
            // Roles live in sync-permissions, not the migration (core-hardening).
            Artisan::call('signaculum:sync-permissions');

            // Fixture creation is a system write. Some tests build fixtures after signing in.
            $guard = Auth::guard('web');
            $signedInUser = $guard->hasUser() ? $guard->user() : null;
            $sessionKey = $guard->getName();
            $sessionUserId = session()->pull($sessionKey);
            $guard->forgetUser();

            try {
                app(SetInstanceAdminAction::class)->execute($user, true);
            } finally {
                if ($sessionUserId !== null) {
                    session()->put($sessionKey, $sessionUserId);
                }

                if ($signedInUser !== null) {
                    $guard->setUser($signedInUser);
                }
            }
        });
    }

    /**
     * Deactivated account (list filter; login refusal lands with activation middleware).
     */
    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_active' => false,
        ]);
    }
}
