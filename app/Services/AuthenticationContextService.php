<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AuthenticationContextClassEnum;
use App\Enums\AuthenticationMethodEnum;
use Illuminate\Support\Facades\Auth;
use Laravel\Passkeys\Passkey;
use Webauthn\PublicKeyCredentialDescriptor;

/**
 * Records how the user authenticated in this browser session (RFC 8176 `amr`).
 *
 * Values live in the session until they are copied onto the authorization code and
 * into the `id_token`. `PendingAuthorizationService` still owns `nonce` / `auth_time`.
 *
 * Methods are bound to the user who proved them: a factor proven for one account (for
 * example a passkey of an inactive account, verified before the login is refused) must
 * never count for a different account that signs in later in the same browser session.
 * The binding is checked on every read as well as on write, so `amr`, `acr` and the
 * organisation MFA gate never depend on every login path having rewritten the subject.
 */
final class AuthenticationContextService
{
    public const string SESSION_KEY = 'oidc.authentication_methods';

    public const string SUBJECT_SESSION_KEY = 'oidc.authentication_subject';

    /**
     * @var list<string>
     */
    private const array HARDWARE_TRANSPORTS = [
        PublicKeyCredentialDescriptor::AUTHENTICATOR_TRANSPORT_USB,
        PublicKeyCredentialDescriptor::AUTHENTICATOR_TRANSPORT_NFC,
        PublicKeyCredentialDescriptor::AUTHENTICATOR_TRANSPORT_BLE,
        PublicKeyCredentialDescriptor::AUTHENTICATOR_TRANSPORT_SMART_CARD,
        PublicKeyCredentialDescriptor::AUTHENTICATOR_TRANSPORT_CABLE,
    ];

    /**
     * Append an authentication method. When two concrete factors are present, also
     * append `mfa` (RFC 8176). A passkey with user verification supplies both factors.
     *
     * Methods recorded for a different user are discarded first.
     */
    public function record(AuthenticationMethodEnum $authenticationMethod, int|string $userIdentifier): void
    {
        if (! request()->hasSession()) {
            return;
        }

        $authenticationMethods = $this->methodsFor($userIdentifier);

        if (! in_array($authenticationMethod->value, $authenticationMethods, true)) {
            $authenticationMethods[] = $authenticationMethod->value;
        }

        $factorCount = count(array_filter(
            $authenticationMethods,
            fn (string $method): bool => AuthenticationMethodEnum::tryFrom($method)?->isFactor() ?? false,
        ));

        if ($factorCount >= 2 && ! in_array(AuthenticationMethodEnum::MultipleFactors->value, $authenticationMethods, true)) {
            $authenticationMethods[] = AuthenticationMethodEnum::MultipleFactors->value;
        }

        request()->session()->put([
            self::SESSION_KEY => $authenticationMethods,
            self::SUBJECT_SESSION_KEY => (string) $userIdentifier,
        ]);
    }

    /**
     * Map a verified passkey to `hwk` or `swk` from its credential transports (RFC 8176).
     *
     * External authenticators (USB / NFC / BLE / smart-card) are hardware keys; platform
     * and hybrid authenticators are software keys when no hardware transport is present.
     */
    public function recordPasskey(Passkey $passkey, int|string $userIdentifier, bool $isUserVerified = false): void
    {
        $this->record($this->methodForPasskey($passkey), $userIdentifier);

        if ($isUserVerified) {
            $this->record(AuthenticationMethodEnum::MultipleFactors, $userIdentifier);
        }
    }

    /**
     * Clear recorded methods (logout / new authentication without prior factors).
     */
    public function reset(): void
    {
        if (request()->hasSession()) {
            request()->session()->forget([self::SESSION_KEY, self::SUBJECT_SESSION_KEY]);
        }
    }

    /**
     * Every recorded method, whoever proved it. Private on purpose: callers read
     * through {@see methodsFor()}, which checks the subject.
     *
     * @return list<string>
     */
    private function storedMethodsIgnoringSubject(): array
    {
        if (! request()->hasSession()) {
            return [];
        }

        /** @var mixed $storedMethods */
        $storedMethods = request()->session()->get(self::SESSION_KEY, []);

        if (! is_array($storedMethods)) {
            return [];
        }

        $authenticationMethods = [];

        foreach ($storedMethods as $storedMethod) {
            if (is_string($storedMethod) && AuthenticationMethodEnum::tryFrom($storedMethod) !== null) {
                $authenticationMethods[] = $storedMethod;
            }
        }

        return $authenticationMethods;
    }

    /**
     * Methods recorded in this browser session for the given user; empty when they were
     * proven for someone else.
     *
     * @return list<string>
     */
    public function methodsFor(int|string $userIdentifier): array
    {
        if (! request()->hasSession() || request()->session()->get(self::SUBJECT_SESSION_KEY) !== (string) $userIdentifier) {
            return [];
        }

        return $this->normalizeEmailCodeMethods($this->storedMethodsIgnoringSubject());
    }

    /**
     * The browser's subject-bound methods, including internal markers needed at token issuance.
     *
     * @return list<string>
     */
    public function currentMethods(): array
    {
        $userIdentifier = Auth::guard('web')->id();

        return is_int($userIdentifier) || is_string($userIdentifier)
            ? $this->methodsFor($userIdentifier)
            : [];
    }

    /**
     * Emit only verified methods, with `pwd` as the existing single-factor fallback.
     * Codes approved before the upgrade can still carry the old email-code markers.
     *
     * @param  list<string>  $authenticationMethods
     * @return list<string>
     */
    public function amrValues(array $authenticationMethods): array
    {
        $methods = array_values(array_filter(
            $this->normalizeEmailCodeMethods($authenticationMethods),
            fn (string $method): bool => $method !== AuthenticationMethodEnum::EmailCode->value,
        ));

        return $methods === [] ? [AuthenticationMethodEnum::Password->value] : $methods;
    }

    /**
     * `acr` value for the emitted methods when the client requested one (OIDC Core §2).
     *
     * MFA (`urn:qiick:loa:mfa`) when `amr` includes `mfa`; otherwise the single-factor level.
     *
     * @param  list<string>  $authenticationMethods
     */
    public function authenticationContextClass(array $authenticationMethods): AuthenticationContextClassEnum
    {
        if (in_array(AuthenticationMethodEnum::MultipleFactors->value, $authenticationMethods, true)) {
            return AuthenticationContextClassEnum::MultipleFactors;
        }

        return AuthenticationContextClassEnum::Password;
    }

    /**
     * Organisation MFA requires the same evidence as the OIDC MFA assurance class.
     */
    public function sessionSatisfiesOrganisationMfa(): bool
    {
        return in_array(AuthenticationMethodEnum::MultipleFactors->value, $this->currentMethods(), true);
    }

    /**
     * Older email sessions began with `otp`. Only an immediately following `mfa`
     * represented the completed Fortify challenge, whose `otp` can still be emitted.
     *
     * @param  list<string>  $methods
     * @return list<string>
     */
    private function normalizeEmailCodeMethods(array $methods): array
    {
        if (($methods[0] ?? null) !== AuthenticationMethodEnum::OneTimePassword->value) {
            return $methods;
        }

        $didCompleteFortifyChallenge = ($methods[1] ?? null) === AuthenticationMethodEnum::MultipleFactors->value;
        $remainingMethods = array_values(array_diff(array_slice($methods, 1), [AuthenticationMethodEnum::MultipleFactors->value]));

        return [
            AuthenticationMethodEnum::EmailCode->value,
            ...($didCompleteFortifyChallenge ? [AuthenticationMethodEnum::OneTimePassword->value] : []),
            ...$remainingMethods,
        ];
    }

    private function methodForPasskey(Passkey $passkey): AuthenticationMethodEnum
    {
        /** @var mixed $transports */
        $transports = $passkey->credential['transports'] ?? [];

        if (! is_array($transports)) {
            return AuthenticationMethodEnum::SoftwareKey;
        }

        foreach ($transports as $transport) {
            if (is_string($transport) && in_array($transport, self::HARDWARE_TRANSPORTS, true)) {
                return AuthenticationMethodEnum::HardwareKey;
            }
        }

        return AuthenticationMethodEnum::SoftwareKey;
    }
}
