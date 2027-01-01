<?php

declare(strict_types=1);

namespace App\Models;

use App\Actions\RedeemRecoveryCodeAction;
use App\Support\LiteralSearch;
use App\Traits\LogsApplicationActivityTrait;
use App\Traits\NormalisesUserEmailTrait;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;
use Qiick\Access\EffectivePermissionResolver;
use Qiick\Access\Resources\GuardsResourceRoleWritesTrait;
use Spatie\Activitylog\Support\LogOptions;

/**
 * @property int $id
 * @property string $subject Fleet public_id and OpenID Connect `sub`: opaque UUID, never reassigned (declared divergence: no second public_id column)
 * @property string $first_name
 * @property string|null $last_name
 * @property-read string $name first and last name
 * @property string $email
 * @property string|null $username optional, unique and stored lowercase (fleet baseline / #206)
 * @property string|null $ldap_guid converted objectGUID / entryUUID when synced from LDAP
 * @property string|null $ldap_dn directory distinguished name for bind-on-login
 * @property string|null $locale UI language, also the OIDC `locale` claim
 * @property string $timezone IANA zone for the account (fleet baseline, default UTC)
 * @property Carbon|null $email_verified_at
 * @property Carbon|null $email_assigned_at when the account got its current email
 * @property bool $is_active false refuses login (Fortify + EnsureUserIsActiveMiddleware)
 * @property int $failed_login_attempts consecutive wrong passwords since last success
 * @property Carbon|null $locked_until when set in the future, password login is refused
 * @property string|null $password null for LDAP-sourced users (directory bind only, #187)
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $last_login_at
 * @property string|null $last_login_ip
 * @property Carbon|null $deleted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['first_name', 'last_name', 'email', 'username', 'locale', 'timezone', 'password', 'ldap_guid', 'ldap_dn'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements HasLocalePreference, MustVerifyEmail, OAuthenticatable, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use GuardsResourceRoleWritesTrait, HasApiTokens, HasFactory, HasUuids, LogsApplicationActivityTrait, NormalisesUserEmailTrait, Notifiable, PasskeyAuthenticatable, SoftDeletes, TwoFactorAuthenticatable;

    /** First and last name, with the space between them, fit in the 255 characters of a principal's name. */
    public const int NAME_PART_MAX_LENGTH = 127;

    /** Fortify checks the submitted code before arriving here. Recheck under the write lock. */
    public function replaceRecoveryCode(#[\SensitiveParameter] string $code): void
    {
        if (! app(RedeemRecoveryCodeAction::class)->execute($this, $code)) {
            throw ValidationException::withMessages([
                'recovery_code' => __('The provided two factor recovery code was invalid.'),
            ]);
        }
    }

    public function hasRecoveryFactor(): bool
    {
        return $this->hasEnabledTwoFactorAuthentication() || $this->hasPasskeysEnabled();
    }

    /**
     * The full name travels with the user to the pages (avatar, menus).
     *
     * @var list<string>
     */
    protected $appends = ['name'];

    /**
     * Full display name from first and last name, as in externa-core (OIDC `name`).
     */
    /**
     * The attributes qiick/laravel-access reads for context-specific password words, for an
     * account being created or edited (PasswordPolicyService::forAccount()). The new values
     * count, not the signed-in admin's. Takes raw input, since form requests build it before
     * validation: a value that is not a string adds no word.
     *
     * @return array{email: ?string, name: string, username: ?string}
     */
    public static function passwordOwner(mixed $firstName, mixed $lastName, mixed $email, mixed $username = null): array
    {
        return [
            'email' => is_string($email) ? $email : null,
            'name' => implode(' ', array_filter([$firstName, $lastName], is_string(...))),
            'username' => is_string($username) ? $username : null,
        ];
    }

    public function getNameAttribute(): string
    {
        return trim("{$this->first_name} {$this->last_name}");
    }

    /**
     * Organisation membership principals for this person (one per organisation).
     *
     * @return HasMany<Principal, $this>
     */
    public function principals(): HasMany
    {
        return $this->hasMany(Principal::class);
    }

    /** @return HasMany<OrganisationMembership, $this> */
    public function organisationMemberships(): HasMany
    {
        return $this->hasMany(OrganisationMembership::class);
    }

    /**
     * Groups the user belongs to; their roles add to the user's own (EffectivePermissionResolver).
     *
     * @return BelongsToMany<UserGroup, $this>
     */
    public function groups(): BelongsToMany
    {
        return UserGroup::groupsFor($this);
    }

    /**
     * Whether the user can use super-admin access now: never for a deactivated account.
     */
    public function isSuperAdmin(): bool
    {
        return app(EffectivePermissionResolver::class)->isSuperAdmin($this);
    }

    /**
     * Whether the super-admin role is assigned (direct or via a group), also on a deactivated
     * account, which gets the access back when it is reactivated.
     */
    public function holdsSuperAdminRole(): bool
    {
        return app(EffectivePermissionResolver::class)->holdsSuperAdminRole($this);
    }

    /**
     * The one canonical form of a username, shared by the model and the request validators.
     */
    public static function normalizeUsername(?string $value): ?string
    {
        $normalized = mb_strtolower(trim($value ?? ''));

        return $normalized === '' ? null : $normalized;
    }

    /**
     * Whether a value matches the fleet username rules (length + charset) after normalization.
     */
    public static function isValidUsername(?string $value): bool
    {
        $normalized = self::normalizeUsername($value);

        if ($normalized === null) {
            return false;
        }

        $length = mb_strlen($normalized);

        return $length >= 3
            && $length <= 32
            && preg_match('/^[a-z0-9](?:[a-z0-9._-]*[a-z0-9])?$/', $normalized) === 1;
    }

    /**
     * Canonicalize usernames on every write, including CLI and seeder writes that bypass the
     * request validators. The unique index then compares lowercase values on every database.
     */
    public function setUsernameAttribute(?string $value): void
    {
        $this->attributes['username'] = self::normalizeUsername($value);
    }

    /**
     * Preferred locale for queued mail (verification, password reset) and UI.
     */
    public function preferredLocale(): ?string
    {
        return $this->locale;
    }

    /**
     * Linked to a directory entry by sync (`ldap_guid` set). Credentials live in the directory.
     */
    /**
     * Spatie roles always use the web guard. API-key auth must not look up roles on `api-key`.
     */
    protected function getDefaultGuardName(): string
    {
        return 'web';
    }

    public function isLdapSourced(): bool
    {
        return $this->ldap_guid !== null && $this->ldap_guid !== '';
    }

    /** A verification request may have loaded the account before an administrator changed its address. */
    public function markEmailAsVerified(): bool
    {
        $email = $this->email;

        return $this->getConnection()->transaction(function () use ($email): bool {
            $this->refreshForUpdate();

            return $this->email === $email && ! $this->hasVerifiedEmail() && parent::markEmailAsVerified();
        });
    }

    /**
     * Refuse Fortify password-reset mail for directory-managed accounts (#187).
     *
     * @param  string  $token
     */
    public function sendPasswordResetNotification($token): void
    {
        if ($this->isLdapSourced()) {
            return;
        }

        // After the response: a slow mail server must not tell known addresses from unknown ones.
        defer(fn () => parent::sendPasswordResetNotification($token));
    }

    /**
     * Never log secrets or session tokens on the user row.
     */
    protected static function booted(): void
    {
        // Screens and the audit log show the principal's name, so it follows the person's.
        static::updated(static function (self $user): void {
            if ($user->wasChanged(['first_name', 'last_name'])) {
                $user->principals()->get()->each(fn (Principal $principal) => $principal->forceFill(['name' => $user->name])->save());
            }
        });

        static::saving(static function (self $user): void {
            if ($user->isDirty('email')) {
                $user->forceFill(['email_assigned_at' => Date::now()]);
            }
        });

        // Erasure knows only the current address. A code left behind would also work for the next
        // account that gets the old one.
        static::updated(static function (self $user): void {
            if ($user->wasChanged('email')) {
                foreach (['password_reset_tokens', 'email_login_codes'] as $table) {
                    DB::table($table)->where('email', $user->getOriginal('email'))->delete();
                }
            }
        });
    }

    public function getActivitylogOptions(): LogOptions
    {
        return $this->applicationActivityLogOptions()
            ->logExcept([
                'password',
                'two_factor_secret',
                'two_factor_recovery_codes',
                'remember_token',
                'email_assigned_at',
                // Login stamps only; never an "updated" activity row or audit noise.
                'last_login_at',
                'last_login_ip',
                // Sign-in counters: `failed`, `locked` and `unlocked` entries tell the same.
                'failed_login_attempts',
                'locked_until',
                // Alone it is one of the stamps above; next to another change it says nothing new.
                'updated_at',
            ]);
    }

    /**
     * Only `subject` is a generated UUID; the primary key stays an auto-increment id.
     *
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['subject'];
    }

    /**
     * Admin API binds `{user:subject}`; refuse a non-UUID before PostgreSQL raises 22P02 (#197).
     * The Inertia admin still binds the bigint primary key.
     *
     * @param  mixed  $value
     * @param  string|null  $field
     */
    public function resolveRouteBinding($value, $field = null): ?Model
    {
        if ($field === 'subject' && (! is_string($value) || ! Str::isUuid($value))) {
            return null;
        }

        return parent::resolveRouteBinding($value, $field);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'email_assigned_at' => 'datetime',
            'is_active' => 'boolean',
            'failed_login_attempts' => 'integer',
            'locked_until' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    /**
     * Every word of the search is in the first name, the last name or the email, so a full name
     * finds its person. Matches the text literally: `%` and `_` are no wildcards.
     *
     * @param  Builder<User>  $query
     */
    #[Scope]
    protected function matchingSearch(Builder $query, string $search): void
    {
        foreach (preg_split('/\s+/u', $search, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            LiteralSearch::apply($query, ['first_name', 'last_name', 'email'], $word);
        }
    }
}
