<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Actions\SetInstanceAdminAction;
use App\Models\User;
use App\Services\InitialSuperAdminPasswordService;
use App\Services\InstallEnvironmentGuardService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Validation\ValidationException;
use Qiick\Access\Passwords\PasswordPolicyService;

/**
 * Seeds a development or test super-admin from config/super_admin.php.
 * Existing users are left alone. The password meets the shared policy even locally: it is
 * hashed through PasswordPolicyService::validatedHash(), never handed to the `hashed` cast.
 */
class CreateSuperAdminSeeder extends Seeder
{
    /** @var list<string> */
    public const ENVIRONMENTS = ['local', 'testing'];

    public function run(InitialSuperAdminPasswordService $initialSuperAdminPassword, InstallEnvironmentGuardService $environmentGuard, PasswordPolicyService $passwordPolicy): void
    {
        // A console --env option changes the detected environment, not the loaded configuration.
        $isTesting = app()->environment('testing') && config('app.env') === 'testing';

        if (! app()->environment(self::ENVIRONMENTS)
            || (! $isTesting && $environmentGuard->hasProtectedConfiguration())) {
            $this->command?->warn('Skipped the initial super-admin. Use php artisan signaculum:setup-link.');

            return;
        }

        $password = config('super_admin.password');
        $passwordValue = is_string($password) ? $password : null;
        $reasons = $initialSuperAdminPassword->rejectionReasons($passwordValue);

        if ($reasons !== []) {
            $this->command?->warn('Skipped the initial super-admin: '.implode('; ', $reasons));

            return;
        }

        try {
            $passwordHash = $passwordPolicy->validatedHash((string) $passwordValue, User::passwordOwner((string) config('super_admin.first_name'), (string) config('super_admin.last_name'), (string) config('super_admin.email')));
        } catch (ValidationException $exception) {
            $this->command?->warn('Skipped the initial super-admin: '.implode(' ', $exception->validator->errors()->all()));

            return;
        }

        Artisan::call('signaculum:sync-permissions');

        $user = User::query()->firstOrNew(['email' => config('super_admin.email')]);

        if ($user->exists) {
            $this->command?->warn('Skipped the initial super-admin: a user with that email already exists.');

            return;
        }

        $user->forceFill([
            'first_name' => config('super_admin.first_name'),
            'last_name' => config('super_admin.last_name'),
            'password' => $passwordHash,
            'email_verified_at' => now(),
            'is_active' => true,
        ])->save();

        app(SetInstanceAdminAction::class)->execute($user, true);
    }
}
