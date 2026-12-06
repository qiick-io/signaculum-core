<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\OrganisationRoleEnum;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * Pivot row for organisation membership (`roles` is a JSON array of OrganisationRoleEnum values).
 *
 * @property int $id
 * @property string $public_id
 * @property int $access_revision
 * @property string $organisation_id
 * @property int $user_id
 * @property list<string> $roles
 */
class OrganisationMembership extends Pivot
{
    use HasUuids;

    public $incrementing = true;

    protected $table = 'organisation_user';

    /** @var array<string, mixed> */
    protected $attributes = ['access_revision' => 1];

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    /** The slot also appears in the live membership source view. */
    public function accessSlot(): int
    {
        return match ($this->accessBundle()) {
            'owner' => 3,
            'admin' => 2,
            default => 1,
        };
    }

    public function accessBundle(): string
    {
        return match (true) {
            $this->hasRole(OrganisationRoleEnum::Owner) => 'owner',
            $this->hasRole(OrganisationRoleEnum::Admin) => 'admin',
            default => 'member',
        };
    }

    /**
     * @var list<string>
     */
    protected $fillable = [
        'organisation_id',
        'user_id',
        'roles',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'roles' => 'array',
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
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function hasRole(OrganisationRoleEnum $role): bool
    {
        return in_array($role->value, $this->roles ?? [], true);
    }
}
