<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Recorded authentication methods, including the internal marker for email code sign-in.
 *
 * `EmailCode` is never emitted as `amr` or counted as a factor. `MultipleFactors`
 * represents two independent factors, including a passkey with user verification.
 */
enum AuthenticationMethodEnum: string
{
    case Password = 'pwd';
    case OneTimePassword = 'otp';
    case HardwareKey = 'hwk';
    case SoftwareKey = 'swk';
    case MultipleFactors = 'mfa';
    case EmailCode = 'email_code';

    /**
     * Methods that count towards multi-factor authentication.
     */
    public function isFactor(): bool
    {
        return $this !== self::MultipleFactors && $this !== self::EmailCode;
    }
}
