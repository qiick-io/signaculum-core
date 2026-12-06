<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Services\SettingsRepositoryService;
use App\Traits\AuthorizesInstanceSettingsTrait;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates Settings → Authentication & security: granular password policy, rate limit,
 * lockout and required two-factor authentication.
 *
 * Peers that still send the fleet `password_policy` enum (`weak` / `medium` / `strong`) are
 * accepted: the enum expands into the discrete flags when those flags are absent. Discrete
 * fields always win when both shapes arrive, so no richer Signaculum setting is dropped.
 */
final class UpdateInstanceSecuritySettingsRequest extends FormRequest
{
    use AuthorizesInstanceSettingsTrait;

    /**
     * Expand a lone `password_policy` alias into the discrete flags before validation.
     */
    protected function prepareForValidation(): void
    {
        if (! $this->filled('password_policy')) {
            return;
        }

        if ($this->hasAnyDiscretePasswordFlags()) {
            return;
        }

        $flags = SettingsRepositoryService::flagsFromPasswordPolicy(
            $this->string('password_policy')->toString(),
        );

        if ($flags === null) {
            return;
        }

        $this->merge($flags);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            // Optional fleet alias; discrete flags below remain the stored shape.
            // nullable: peers that echo a lossless read (`password_policy: null` + discrete flags) must save.
            'password_policy' => ['sometimes', 'nullable', 'string', Rule::in(SettingsRepositoryService::PASSWORD_POLICIES)],
            'password_min_length' => [
                'required',
                'integer',
                'between:'.SettingsRepositoryService::PASSWORD_MIN_LENGTH_FLOOR.','.SettingsRepositoryService::PASSWORD_MIN_LENGTH_CEILING,
            ],
            'password_require_mixed_case' => ['required', 'boolean'],
            'password_require_numbers' => ['required', 'boolean'],
            'password_require_symbols' => ['required', 'boolean'],
            'password_reject_compromised' => ['required', 'boolean'],
            'login_max_attempts' => ['required', 'integer', 'between:1,100'],
            'login_lockout_threshold' => ['required', 'integer', 'between:1,100'],
            'login_lockout_minutes' => ['required', 'integer', 'between:1,1440'],
            'two_factor_required' => ['required', 'boolean'],
            'email_code_login_enabled' => ['required', 'boolean'],
        ];
    }

    /**
     * @return array{
     *     password_min_length: int,
     *     password_require_mixed_case: bool,
     *     password_require_numbers: bool,
     *     password_require_symbols: bool,
     *     password_reject_compromised: bool,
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
            'password_min_length' => $this->integer('password_min_length'),
            'password_require_mixed_case' => $this->boolean('password_require_mixed_case'),
            'password_require_numbers' => $this->boolean('password_require_numbers'),
            'password_require_symbols' => $this->boolean('password_require_symbols'),
            'password_reject_compromised' => $this->boolean('password_reject_compromised'),
            'login_max_attempts' => $this->integer('login_max_attempts'),
            'login_lockout_threshold' => $this->integer('login_lockout_threshold'),
            'login_lockout_minutes' => $this->integer('login_lockout_minutes'),
            'two_factor_required' => $this->boolean('two_factor_required'),
            'email_code_login_enabled' => $this->boolean('email_code_login_enabled'),
        ];
    }

    private function hasAnyDiscretePasswordFlags(): bool
    {
        return $this->exists('password_min_length')
            || $this->exists('password_require_mixed_case')
            || $this->exists('password_require_numbers')
            || $this->exists('password_require_symbols')
            || $this->exists('password_reject_compromised');
    }
}
