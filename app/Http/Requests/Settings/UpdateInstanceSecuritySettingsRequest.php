<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Models\User;
use App\Services\SecondFactorAvailabilityService;
use App\Services\SettingsRepositoryService;
use App\Traits\AuthorizesInstanceSettingsTrait;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Qiick\Access\Enums\PasswordPolicyEnum;

/**
 * Validates Settings → Authentication & security: the fleet password policy, the breach check,
 * rate limit, lockout and required two-factor authentication.
 *
 * Only `strong` is accepted: a password can be the only factor at Signaculum's password
 * sign-in (see SettingsRepositoryService::IS_SECOND_FACTOR_CHALLENGED_AT_PASSWORD_SIGN_IN), and
 * NIST SP 800-63B-4 allows a shorter minimum only when it never is.
 */
final class UpdateInstanceSecuritySettingsRequest extends FormRequest
{
    use AuthorizesInstanceSettingsTrait;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'password_policy' => ['required', 'string', Rule::enum(PasswordPolicyEnum::class)->only([PasswordPolicyEnum::Strong])],
            'breach_check' => ['required', 'boolean'],
            'login_max_attempts' => ['required', 'integer', 'between:1,100'],
            'login_lockout_threshold' => ['required', 'integer', 'between:1,100'],
            'login_lockout_minutes' => ['required', 'integer', 'between:1,1440'],
            'two_factor_required' => ['required', 'boolean'],
            'email_code_login_enabled' => ['required', 'boolean'],
        ];
    }

    /**
     * The requirement applies to the next request, also of the admin who turns it on. Without a
     * factor of their own they would be sent away from this page, the only one that turns it off.
     *
     * @return list<Closure(Validator): void>
     */
    public function after(SettingsRepositoryService $settings, SecondFactorAvailabilityService $secondFactors): array
    {
        return [function (Validator $validator) use ($settings, $secondFactors): void {
            $actor = $this->user();

            if ($this->boolean('two_factor_required') && ! $settings->isTwoFactorRequired()
                && $actor instanceof User && ! $secondFactors->hasUsableSecondFactor($actor)) {
                $validator->errors()->add('two_factor_required', __('Set up two-factor authentication for your own account first.'));
            }
        }];
    }

    /**
     * @return array{
     *     password_policy: string,
     *     breach_check: bool,
     *     login_max_attempts: int,
     *     login_lockout_threshold: int,
     *     login_lockout_minutes: int,
     *     two_factor_required: bool,
     *     email_code_login_enabled: bool
     * }
     */
    public function settings(): array
    {
        return [
            'password_policy' => $this->string('password_policy')->toString(),
            'breach_check' => $this->boolean('breach_check'),
            'login_max_attempts' => $this->integer('login_max_attempts'),
            'login_lockout_threshold' => $this->integer('login_lockout_threshold'),
            'login_lockout_minutes' => $this->integer('login_lockout_minutes'),
            'two_factor_required' => $this->boolean('two_factor_required'),
            'email_code_login_enabled' => $this->boolean('email_code_login_enabled'),
        ];
    }
}
