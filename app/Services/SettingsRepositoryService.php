<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ThemePresetEnum;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rules\Password;
use Qiick\Access\Enums\PasswordPolicyEnum;
use Qiick\Access\Passwords\PasswordPolicyService;
use Qiick\Settings\Cache\SettingsGroupMemo;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\ScopeRef;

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
 * The shared settings store owns validation, persistence and request-scoped reads.
 */
final class SettingsRepositoryService
{
    public const string SCOPE_INSTANCE = 'instance';

    public const string GROUP_APP = 'app';

    public const string MCP_OAUTH_ALLOWED = 'is_mcp_oauth_allowed';

    public const string MCP_CIMD_ALLOWED = 'is_mcp_cimd_allowed';

    /**
     * Whether every password sign-in also challenges a second factor. It does not: the
     * instance and organisation MFA requirements make a user enrol after the password, so the
     * password can be the only factor. NIST SP 800-63B-4 then allows only the strong policy.
     */
    public const bool IS_SECOND_FACTOR_CHALLENGED_AT_PASSWORD_SIGN_IN = false;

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

    public function __construct(
        private readonly SettingsContract $store,
        private readonly SettingsGroupMemo $memo,
    ) {}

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
            // The fleet password policy (qiick/laravel-access, NIST SP 800-63B-4). The breach
            // check sends a SHA-1 prefix to Have I Been Pwned, so it is opt-in.
            'password_policy' => PasswordPolicyEnum::Strong->value,
            'breach_check' => false,
            'login_max_attempts' => 5,
            'login_lockout_threshold' => 5,
            'login_lockout_minutes' => 15,
            'two_factor_required' => false,
            // Passwordless email one-time code (#121). Off by default.
            'email_code_login_enabled' => false,
            'activity_retention_days' => (int) config('audit.retention_days', 365),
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
        // Instance settings have no inherited scopes. The package's edit snapshot
        // loads the group once even inside a transaction and redacts secret values.
        return array_intersect_key($this->store->forEdit(self::GROUP_APP), $this->defaults());
    }

    /**
     * Drops the values this instance read, so the next read sees what is stored now: this is a
     * singleton, and another request or process may have saved since.
     */
    public function forgetReadValues(): void
    {
        $this->memo->forget(ScopeRef::instance(), self::GROUP_APP);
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
        $this->store->set($values);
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
        $settings = $this->all();
        $url = static function (string $asset) use ($settings): ?string {
            $path = $settings[self::BRANDING_ASSETS[$asset]];

            if (! is_string($path) || trim($path) === '') {
                return null;
            }

            return route('branding.show', ['asset' => $asset, 'v' => pathinfo(trim($path), PATHINFO_FILENAME)]);
        };

        return ['logoUrl' => $url('logo'), 'logoDarkUrl' => $url('logo-dark'), 'faviconUrl' => $url('favicon')];
    }

    /**
     * Absolute HTTPS URL of a PNG or JPEG logo that mail clients can fetch without signing in.
     *
     * WebP and SVG stay in the UI. When no usable logo is stored, including after a settings
     * reset or when the file is missing, the shipped `apple-touch-icon.png` is used.
     */
    public function mailLogoUrl(): string
    {
        $path = $this->string(self::BRANDING_ASSETS['logo']);

        if (is_string($path)) {
            $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

            if (in_array($extension, ['png', 'jpg', 'jpeg'], true) && Storage::disk('local')->exists($path)) {
                $logoUrl = $this->brandingUrls()['logoUrl'];

                if (is_string($logoUrl) && $logoUrl !== '') {
                    return $this->publicHttpsUrl($logoUrl);
                }
            }
        }

        return $this->publicHttpsUrl('/apple-touch-icon.png');
    }

    /**
     * Root a URL or path in the configured public origin and force the HTTPS scheme.
     */
    private function publicHttpsUrl(string $urlOrPath): string
    {
        $origin = rtrim((string) config('app.url'), '/');

        if (str_starts_with($origin, 'http://')) {
            $origin = 'https://'.substr($origin, 7);
        } elseif (! str_starts_with($origin, 'https://')) {
            $origin = 'https://'.$origin;
        }

        if (str_starts_with($urlOrPath, 'https://')) {
            return $urlOrPath;
        }

        if (str_starts_with($urlOrPath, 'http://')) {
            return 'https://'.substr($urlOrPath, 7);
        }

        return $origin.'/'.ltrim($urlOrPath, '/');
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
        return $this->themeSettings()['theme_preset'];
    }

    /**
     * Read the preset and colours from one package snapshot, including inside a transaction.
     *
     * @return array{theme_preset: string, project_color: ?string, project_color_dark: ?string}
     */
    public function themeSettings(): array
    {
        $settings = $this->all();
        $preset = $settings['theme_preset'];

        return [
            'theme_preset' => ThemePresetEnum::tryFromNullable(is_string($preset) ? $preset : null)->value,
            'project_color' => $this->hexColor($settings['project_color']),
            'project_color_dark' => $this->hexColor($settings['project_color_dark']),
        ];
    }

    /**
     * The saved fleet password policy. An unknown stored value fails loudly instead of
     * falling back to a weaker rule.
     */
    public function passwordPolicy(): PasswordPolicyEnum
    {
        $policy = $this->all()['password_policy'];

        return PasswordPolicyEnum::from(is_string($policy) ? $policy : get_debug_type($policy));
    }

    /**
     * When true, the package checks new passwords against Have I Been Pwned with a SHA-1 hash
     * prefix (k-anonymity). Off by default so a self-hosted instance never talks to that
     * service unless an admin opts in.
     */
    public function rejectsCompromisedPasswords(): bool
    {
        return (bool) $this->all()['breach_check'];
    }

    /**
     * The package rule for the saved policy, registered as `Password::defaults()`. The
     * Application Name is a context word because admins can change it at runtime.
     */
    public function passwordRule(): Password
    {
        return app(PasswordPolicyService::class)->rule(
            $this->passwordPolicy(),
            $this->rejectsCompromisedPasswords(),
            self::IS_SECOND_FACTOR_CHALLENGED_AT_PASSWORD_SIGN_IN,
            [$this->appName()],
        );
    }

    /** The length guidance shown under new-password fields, for the saved policy. */
    public function passwordGuidance(): string
    {
        return app(PasswordPolicyService::class)->guidance($this->passwordPolicy());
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
        return $this->integer('activity_retention_days', (int) config('audit.retention_days', 365), 3650);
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

    private function hexColor(mixed $value): ?string
    {
        $color = is_string($value) ? trim($value) : '';

        return preg_match('/^#[0-9A-Fa-f]{6}$/', $color) === 1 ? $color : null;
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
