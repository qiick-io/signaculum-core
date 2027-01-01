<?php

declare(strict_types=1);

use App\Models\User;
use Qiick\Access\StepUp\StepUpService;

return [

    /*
    |--------------------------------------------------------------------------
    | Authentication Defaults
    |--------------------------------------------------------------------------
    |
    | This option defines the default authentication "guard" and password
    | reset "broker" for your application. You may change these values
    | as required, but they're a perfect start for most applications.
    |
    */

    'defaults' => [
        'guard' => env('AUTH_GUARD', 'web'),
        'passwords' => env('AUTH_PASSWORD_BROKER', 'users'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Authentication Guards
    |--------------------------------------------------------------------------
    |
    | Next, you may define every authentication guard for your application.
    | Of course, a great default configuration has been defined for you
    | which utilizes session storage plus the Eloquent user provider.
    |
    | All authentication guards have a user provider, which defines how the
    | users are actually retrieved out of your database or other storage
    | system used by the application. Typically, Eloquent is utilized.
    |
    | Supported: "session"
    |
    */

    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],

        // Bearer access tokens issued by Passport (userinfo endpoint).
        'api' => [
            'driver' => 'passport',
            'provider' => 'users',
        ],

        // Admin REST API keys (AuthenticateApiKeyMiddleware). Kept apart from `web` so a key can
        // never establish or ride a session.
        'api-key' => [
            'driver' => 'api-key',
            'provider' => 'users',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | User Providers
    |--------------------------------------------------------------------------
    |
    | All authentication guards have a user provider, which defines how the
    | users are actually retrieved out of your database or other storage
    | system used by the application. Typically, Eloquent is utilized.
    |
    | If you have multiple user tables or models you may configure multiple
    | providers to represent the model / table. These providers may then
    | be assigned to any extra authentication guards you have defined.
    |
    | Supported: "database", "eloquent"
    |
    */

    'providers' => [
        'users' => [
            'driver' => 'eloquent',
            'model' => env('AUTH_MODEL', User::class),
        ],

        'password-recovery' => [
            'driver' => 'verified-email',
            'model' => env('AUTH_MODEL', User::class),
        ],

        // 'users' => [
        //     'driver' => 'database',
        //     'table' => 'users',
        // ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Resetting Passwords
    |--------------------------------------------------------------------------
    |
    | These configuration options specify the behavior of Laravel's password
    | reset functionality, including the table utilized for token storage
    | and the user provider that is invoked to actually retrieve users.
    |
    | The expiry time is the number of minutes that each reset token will be
    | considered valid. This security feature keeps tokens short-lived so
    | they have less time to be guessed. You may change this as needed.
    |
    | The throttle setting is the number of seconds a user must wait before
    | generating more password reset tokens. This prevents the user from
    | quickly generating a very large amount of password reset tokens.
    |
    */

    'passwords' => [
        'users' => [
            'provider' => 'password-recovery',
            'table' => env('AUTH_PASSWORD_RESET_TOKEN_TABLE', 'password_reset_tokens'),
            'expire' => 60,
            'throttle' => 60,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Password Confirmation Timeout
    |--------------------------------------------------------------------------
    |
    | Here you may define the number of seconds before a password confirmation
    | window expires and users are asked to confirm their identity again.
    |
    */

    'password_timeout' => StepUpService::FRESHNESS,

    /*
    |--------------------------------------------------------------------------
    | Failed sign-in duration
    |--------------------------------------------------------------------------
    |
    | Minimum time a rejected password sign-in takes, in microseconds. Kept
    | within the bounds of PasswordSignInTimeboxService (500 ms to 5 s), since
    | Fortify and the session guard use this value as it is. Raise it when two Argon2id checks, or an LDAP bind, take longer
    | on this server: a check that overruns it is not padded.
    |
    */

    'timebox_duration' => max(500_000, min((int) env('AUTH_TIMEBOX_DURATION', 500_000), 5_000_000)),

    /*
    |--------------------------------------------------------------------------
    | Email login code (passwordless)
    |--------------------------------------------------------------------------
    |
    | Minutes until a one-time email sign-in code expires (#121).
    |
    */

    'email_login_code_expire_minutes' => (int) env('AUTH_EMAIL_LOGIN_CODE_EXPIRE_MINUTES', 10),

];
