<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

/**
 * A pending invitation to join an organisation (roles stored as a JSON list).
 *
 * @property int $id
 * @property string $public_id names the invitation in the activity log
 * @property string $organisation_id
 * @property string $email
 * @property list<string> $roles
 * @property string $token_hash
 * @property string|null $delivery_secret
 * @property string|null $delivery_encryption
 * @property int $invited_by_user_id
 * @property Carbon $expires_at
 * @property Carbon|null $accepted_at
 * @property int|null $accepted_by_user_id
 */
#[Hidden(['token_hash', 'delivery_secret'])]
class OrganisationInvitation extends Model
{
    public const string TOKEN_HASH_ALGORITHM = 'sha256';

    public const int TOKEN_SCHEMA_VERSION = 1;

    public const string DELIVERY_ENCRYPTION = 'laravel-aes-256-cbc-v1';

    protected $attributes = [
        'hash_algorithm' => self::TOKEN_HASH_ALGORITHM,
        'schema_version' => self::TOKEN_SCHEMA_VERSION,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'organisation_id',
        'email',
        'roles',
        'token_hash',
        'delivery_secret',
        'delivery_encryption',
        'invited_by_user_id',
        'expires_at',
        'accepted_at',
    ];

    protected static function booted(): void
    {
        static::creating(static function (self $invitation): void {
            $invitation->public_id = Str::uuid7()->toString();
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'roles' => 'array',
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
            'delivery_secret' => 'encrypted',
        ];
    }

    /**
     * @return BelongsTo<Organisation, $this>
     */
    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by_user_id');
    }

    /** @param Builder<OrganisationInvitation> $query */
    public function scopeForToken(Builder $query, #[\SensitiveParameter] string $token): void
    {
        $query->where('hash_algorithm', self::TOKEN_HASH_ALGORITHM)
            ->where('schema_version', self::TOKEN_SCHEMA_VERSION)
            ->where('token_hash', hash(self::TOKEN_HASH_ALGORITHM, $token));
    }

    public function isPending(): bool
    {
        return $this->accepted_at === null && $this->expires_at->isFuture();
    }

    public function isExpired(): bool
    {
        return $this->accepted_at === null && $this->expires_at->lte(Date::now());
    }
}
