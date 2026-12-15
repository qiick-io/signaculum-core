<?php

declare(strict_types=1);

namespace App\Services;

use Qiick\Oidc\Contracts\SsoSettingsContract;
use Qiick\Settings\Contracts\SettingsContract;

/** Reads the audited relying-party switches without coupling them to the Signaculum issuer. */
final readonly class UpstreamOidcSettingsService implements SsoSettingsContract
{
    public const string GROUP = 'upstream_oidc';

    public const string ENABLED = 'is_upstream_oidc_enabled';

    public const string PROVISION_USERS = 'is_upstream_oidc_provisioning_enabled';

    public const string AUTO_LINK = 'is_upstream_oidc_auto_link_enabled';

    public const string SSO_ONLY = 'is_upstream_oidc_sso_only';

    public const string FRONT_CHANNEL_LOGOUT = 'is_upstream_oidc_front_channel_logout_enabled';

    public function __construct(private SettingsContract $settings) {}

    public function isEnabled(): bool
    {
        return config()->boolean('oidc.routes.enabled') && $this->settings->bool(self::ENABLED);
    }

    public function isUserProvisioningEnabled(): bool
    {
        return $this->isEnabled() && $this->settings->bool(self::PROVISION_USERS);
    }

    public function isAutoLinkEnabled(): bool
    {
        return $this->isEnabled() && $this->settings->bool(self::AUTO_LINK);
    }

    public function isSsoOnlyEnabled(): bool
    {
        return $this->isEnabled() && $this->settings->bool(self::SSO_ONLY);
    }

    public function isFrontChannelLogoutEnabled(): bool
    {
        return $this->isEnabled() && $this->settings->bool(self::FRONT_CHANNEL_LOGOUT);
    }
}
