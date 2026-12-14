<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Qiick\Outbound\Contracts\PortPolicyContract;
use Qiick\Outbound\Ssrf\RemoteUrlGuard;
use Qiick\Outbound\Ssrf\UnsafeUrlException;
use Qiick\Outbound\Ssrf\UrlGuardOptions;

/** Validate the RP's server-side logout endpoint (OIDC Back-Channel Logout §2.2). */
final readonly class BackchannelLogoutUriRule implements ValidationRule
{
    public const string CONFORMANCE_BINDING = 'signaculum.conformance.backchannel';

    public function __construct(private RemoteUrlGuard $guard) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || str_contains($value, '#')) {
            $fail(__('The back-channel logout URI must be an absolute HTTPS URL without a fragment.'));

            return;
        }

        try {
            $this->guard->authorize($value, self::urlOptions());
        } catch (UnsafeUrlException) {
            $fail(__('The back-channel logout URI must resolve to an allowed HTTPS destination on port 443.'));
        }
    }

    public static function urlOptions(): UrlGuardOptions
    {
        return new UrlGuardOptions(
            httpsOnly: true,
            allowPrivateHosts: app()->bound(self::CONFORMANCE_BINDING),
            portPolicy: new class implements PortPolicyContract
            {
                private const int HTTPS_PORT = 443;

                public function allows(int $port, string $scheme): bool
                {
                    return $port === self::HTTPS_PORT;
                }
            },
        );
    }
}
