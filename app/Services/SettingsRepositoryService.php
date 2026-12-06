<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ThemePresetEnum;
use App\Models\Setting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;

/**
 * Instance settings stored in the `settings` table, merged over defaults, with typed getters
 * for the code that uses them (login throttle, password rule, required 2FA, UI language,
 * appearance and branding).
 *
 * Copied from qiick-io/excubia-app and trimmed to what Signaculum has. Setting keys keep the
 * externa-core / Excubia names (`project_color`, `project_logo`, …) so the three apps read the
 * same way; in Signaculum "project" means this instance.
 *
 * Storage is scoped (fleet / externa-core shape): every Signaculum setting lives at
 * scope=`instance`, scope_id=`''`, group=`app`. Public method signatures stay flat-keyed so
 * callers do not change.
 *
 * Registered as a singleton; values are read once per instance and reloaded after a write.
 */
final class SettingsRepositoryService
{
    public const string SCOPE_INSTANCE = 'instance';

    public const string GROUP_APP = 'app';

    public const int PASSWORD_MIN_LENGTH_FLOOR = 6;

    public const int PASSWORD_MIN_LENGTH_CEILING = 128;

    /**
     * Fleet enum used by Excubia / Instituta / Externa. Signaculum stores discrete flags and
     * maps this alias both ways so shared clients keep working.
     *
     * @var list<string>
     */
    public const array PASSWORD_POLICIES = ['weak', 'medium', 'strong'];

    public const array APPEARANCES = ['system', 'light', 'dark'];

    /**
     * Uploaded branding files: the public asset name → the setting holding its path on the
     * local disk (`branding/`).
     */
    public const array BRANDING_ASSETS = [
        'logo' => 'project_logo',
        'logo-dark' => 'project_logo_dark',
        'favicon' => 'public_favicon',
    ];

    /** @var array<string, mixed>|null */
    private ?array $values = null;

    /**
     * Defaults for every key.
     *
     * @return array<string, mixed>
     */
    public function defaults(): array
    {
        return [
            'app_name' => null,
            'description' => null,
            'report_bug_url' => null,
            'default_language' => $this->configLanguage(),
            'default_appearance' => 'system',
            'theme_preset' => ThemePresetEnum::default()->value,
            'project_color' => null,
            'project_color_dark' => null,
            'project_logo' => null,
            'project_logo_dark' => null,
            'public_favicon' => null,
            // Granular password policy (#119). Breached-password check stays off by default:
            // Laravel's Password::uncompromised() sends a SHA-1 prefix to Have I Been Pwned
            // (k-anonymity); that is opt-in and documented in the UI and docs/password-policy.md.
            'password_min_length' => app()->isProduction() ? 12 : 8,
            'password_require_mixed_case' => app()->isProduction(),
            'password_require_numbers' => app()->isProduction(),
            'password_require_symbols' => app()->isProduction(),
            'password_reject_compromised' => false,
            'login_max_attempts' => 5,
            'login_lockout_threshold' => 5,
            'login_lockout_minutes' => 15,
            'two_factor_required' => false,
            // Passwordless email one-time code (#121). Off by default.
            'email_code_login_enabled' => false,
            'activity_retention_days' => (int) config('activitylog.clean_after_days', 365),
            // Nested overrides for verification / reset / invitation × en/it/de; empty = lang defaults.
            'email_templates' => [],
            // Off by default: webhook deliveries must not hit private/loopback hosts (SSRF).
            'webhooks_allow_private_urls' => false,
            // Nested LDAP connector blob; defaults and secret handling live in LdapSettingsService (#77).
            'ldap' => LdapSettingsService::defaults(),
        ];
    }

    /**
     * Instance-admin overrides for transactional email templates (see EmailTemplateService).
     *
     * @return array<string, mixed>
     */
    public function emailTemplates(): array
    {
        $templates = $this->all()['email_templates'] ?? [];

        return is_array($templates) ? $templates : [];
    }

    /**
     * Every setting, stored values over defaults.
     *
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->values ??= array_merge(
            $this->defaults(),
            $this->instanceAppQuery()->pluck('value', 'key')->all(),
        );
    }

    /**
     * Drops the values this instance read, so the next read sees what is stored now: this is a
     * singleton, and another request or process may have saved since.
     */
    public function forgetReadValues(): void
    {
        $this->values = null;
    }

    /**
     * Only the given keys, for one settings page.
     *
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    public function forEditOnly(array $keys): array
    {
        return array_intersect_key($this->all(), array_flip($keys));
    }

    /**
     * Saves the given keys in one transaction.
     *
     * @param  array<string, mixed>  $values
     */
    public function save(array $values): void
    {
        DB::transaction(function () use ($values): void {
            foreach ($values as $key => $value) {
                Setting::query()->updateOrCreate(
                    [
                        'scope' => self::SCOPE_INSTANCE,
                        'scope_id' => '',
                        'group' => self::GROUP_APP,
                        'key' => $key,
                    ],
                    ['value' => $value],
                );
            }
        });

        $this->values = null;
    }

    /**
     * Instance-scoped rows in the shared `app` group.
     *
     * @return Builder<Setting>
     */
    private function instanceAppQuery(): Builder
    {
        return Setting::query()
            ->where('scope', self::SCOPE_INSTANCE)
            ->where('scope_id', '')
            ->where('group', self::GROUP_APP);
    }

    /**
     * The instance name shown in the UI and the browser title; `APP_NAME` until one is saved.
     */
    public function appName(): string
    {
        return $this->string('app_name') ?? (string) config('app.name');
    }

    /**
     * Public URLs of the uploaded logo, dark logo and favicon (null when not uploaded), served
     * by BrandingController. The stored file name changes on every upload, so it busts caches.
     *
     * @return array{logoUrl: string|null, logoDarkUrl: string|null, faviconUrl: string|null}
     */
    public function brandingUrls(): array
    {
        $url = function (string $asset): ?string {
            $path = $this->string(self::BRANDING_ASSETS[$asset]);

            return $path === null ? null : route('branding.show', ['asset' => $asset, 'v' => pathinfo($path, PATHINFO_FILENAME)]);
        };

        return ['logoUrl' => $url('logo'), 'logoDarkUrl' => $url('logo-dark'), 'faviconUrl' => $url('favicon')];
    }

    public function reportBugUrl(): ?string
    {
        return $this->string('report_bug_url');
    }

    /**
     * Default UI locale for people without a personal or cookie choice.
     */
    public function defaultLanguage(): string
    {
        $language = $this->all()['default_language'];

        return is_string($language) && in_array($language, $this->availableLanguages(), true)
            ? $language
            : $this->configLanguage();
    }

    /**
     * Light/dark/system default for visitors without an `appearance` cookie.
     */
    public function defaultAppearance(): string
    {
        $appearance = $this->all()['default_appearance'];

        return is_string($appearance) && in_array($appearance, self::APPEARANCES, true) ? $appearance : 'system';
    }

    public function themePreset(): string
    {
        $preset = $this->all()['theme_preset'];

        return ThemePresetEnum::tryFromNullable(is_string($preset) ? $preset : null)->value;
    }

    /**
     * Custom brand colour (`#RRGGBB`) that overrides the preset primary, or null.
     */
    public function projectColor(): ?string
    {
        return $this->hexColor('project_color');
    }

    /**
     * Custom dark-mode brand colour, or null (the light one is used then).
     */
    public function projectColorDark(): ?string
    {
        return $this->hexColor('project_color_dark');
    }

    /**
     * Expand a fleet `password_policy` enum into Signaculum's discrete flags.
     * Returns null when the value is unknown so validation can reject it.
     *
     * @return array{
     *     password_min_length: int,
     *     password_require_mixed_case: bool,
     *     password_require_numbers: bool,
     *     password_require_symbols: bool,
     *     password_reject_compromised: bool
     * }|null
     */
    public static function flagsFromPasswordPolicy(string $passwordPolicy): ?array
    {
        return match ($passwordPolicy) {
            'weak' => [
                'password_min_length' => 8,
                'password_require_mixed_case' => false,
                'password_require_numbers' => false,
                'password_require_symbols' => false,
                'password_reject_compromised' => false,
            ],
            'medium' => [
                'password_min_length' => 12,
                'password_require_mixed_case' => true,
                'password_require_numbers' => true,
                'password_require_symbols' => false,
                'password_reject_compromised' => false,
            ],
            'strong' => [
                'password_min_length' => 15,
                'password_require_mixed_case' => true,
                'password_require_numbers' => true,
                'password_require_symbols' => true,
                'password_reject_compromised' => true,
            ],
            default => null,
        };
    }

    /**
     * Fleet enum that matches the stored discrete flags exactly, or null when the
     * combination is custom. Lossless for read-modify-write: only echo an alias that
     * expands back to the same flags (never overstate strength).
     */
    public function passwordPolicy(): ?string
    {
        $current = [
            'password_min_length' => $this->passwordMinLength(),
            'password_require_mixed_case' => $this->requiresPasswordMixedCase(),
            'password_require_numbers' => $this->requiresPasswordNumbers(),
            'password_require_symbols' => $this->requiresPasswordSymbols(),
            'password_reject_compromised' => $this->rejectsCompromisedPasswords(),
        ];

        foreach (self::PASSWORD_POLICIES as $passwordPolicy) {
            if (self::flagsFromPasswordPolicy($passwordPolicy) === $current) {
                return $passwordPolicy;
            }
        }

        return null;
    }

    /**
     * Minimum password length for new and changed passwords.
     */
    public function passwordMinLength(): int
    {
        return $this->integer(
            'password_min_length',
            self::PASSWORD_MIN_LENGTH_FLOOR,
            self::PASSWORD_MIN_LENGTH_CEILING,
        );
    }

    public function requiresPasswordMixedCase(): bool
    {
        return (bool) $this->all()['password_require_mixed_case'];
    }

    public function requiresPasswordNumbers(): bool
    {
        return (bool) $this->all()['password_require_numbers'];
    }

    public function requiresPasswordSymbols(): bool
    {
        return (bool) $this->all()['password_require_symbols'];
    }

    /**
     * When true, Laravel calls Have I Been Pwned with a SHA-1 hash prefix (k-anonymity).
     * Off by default so a self-hosted instance never talks to that service unless an admin opts in.
     */
    public function rejectsCompromisedPasswords(): bool
    {
        return (bool) $this->all()['password_reject_compromised'];
    }

    /**
     * The password rule of the saved policy, used as `Password::defaults()`.
     */
    public function passwordRule(): Password
    {
        $rule = Password::min($this->passwordMinLength());

        if ($this->requiresPasswordMixedCase()) {
            $rule = $rule->mixedCase();
        }

        if ($this->requiresPasswordNumbers()) {
            $rule = $rule->numbers();
        }

        if ($this->requiresPasswordSymbols()) {
            $rule = $rule->symbols();
        }

        if ($this->rejectsCompromisedPasswords()) {
            $rule = $rule->uncompromised();
        }

        return $rule;
    }

    /**
     * Login attempts per minute for one email and IP (Fortify `login` rate limiter).
     */
    public function loginMaxAttempts(): int
    {
        return $this->integer('login_max_attempts', 1, 100);
    }

    /**
     * Failed password logins before the account is locked (per user, not per IP).
     */
    public function loginLockoutThreshold(): int
    {
        return $this->integer('login_lockout_threshold', 1, 100);
    }

    /**
     * How long a lockout lasts after the failure threshold is reached.
     */
    public function loginLockoutMinutes(): int
    {
        return $this->integer('login_lockout_minutes', 1, 1440);
    }

    public function isTwoFactorRequired(): bool
    {
        return (bool) $this->all()['two_factor_required'];
    }

    /**
     * When true, outbound webhook URLs may target private / loopback hosts (local QA only).
     * Metadata endpoints stay blocked either way.
     */
    public function areWebhookPrivateUrlsAllowed(): bool
    {
        return (bool) $this->all()['webhooks_allow_private_urls'];
    }

    /**
     * Whether guests may sign in with a one-time code emailed to them (#121).
     */
    public function isEmailCodeLoginEnabled(): bool
    {
        return (bool) $this->all()['email_code_login_enabled'];
    }

    /**
     * Days to keep activity log rows before the daily `activitylog:clean` schedule deletes them.
     */
    public function activityRetentionDays(): int
    {
        return $this->integer('activity_retention_days', 1, 3650);
    }

    /**
     * @return list<string>
     */
    private function availableLanguages(): array
    {
        return array_keys((array) config('i18n.available_locales', ['en' => 'English']));
    }

    private function configLanguage(): string
    {
        $locale = (string) config('app.locale', 'en');

        return in_array($locale, $this->availableLanguages(), true) ? $locale : 'en';
    }

    private function hexColor(string $key): ?string
    {
        $value = $this->string($key);

        return $value !== null && preg_match('/^#[0-9A-Fa-f]{6}$/', $value) === 1 ? $value : null;
    }

    private function string(string $key): ?string
    {
        $value = $this->all()[$key];

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function integer(string $key, int $min, int $max): int
    {
        $value = $this->all()[$key];

        return max($min, min($max, is_numeric($value) ? (int) $value : (int) $this->defaults()[$key]));
    }
}
