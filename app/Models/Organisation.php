<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\OrganisationRoleEnum;
use App\Traits\RejectsInvalidUuidRouteKeysTrait;
use Database\Factories\OrganisationFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A Signaculum organisation (`id` / `slug` appear on the `qiick.orgs` claim).
 *
 * @property string $id
 * @property string $name
 * @property string $slug
 * @property bool $is_mfa_required
 * @property string|null $logo_path
 * @property string|null $logo_dark_path
 * @property string|null $brand_color
 * @property string|null $brand_color_dark
 * @property Carbon|null $deleted_at
 */
class Organisation extends Model
{
    /** @use HasFactory<OrganisationFactory> */
    use HasFactory;

    use HasUuids;
    use RejectsInvalidUuidRouteKeysTrait;

    // Deleted organisations are offboarded and kept as evidence (DeleteOrganisationAction).
    use SoftDeletes;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'slug',
        'is_mfa_required',
        'logo_path',
        'logo_dark_path',
        'brand_color',
        'brand_color_dark',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_mfa_required' => 'boolean',
        ];
    }

    /**
     * @return BelongsToMany<User, $this, OrganisationMembership>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)
            ->using(OrganisationMembership::class)
            ->withPivot(['roles'])
            ->withTimestamps();
    }

    /**
     * @return HasMany<OrganisationMembership, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(OrganisationMembership::class);
    }

    /**
     * @return HasMany<OrganisationInvitation, $this>
     */
    public function invitations(): HasMany
    {
        return $this->hasMany(OrganisationInvitation::class);
    }

    public function ownerCount(): int
    {
        return $this->memberships()
            ->get()
            ->filter(fn (OrganisationMembership $membership): bool => $membership->hasRole(OrganisationRoleEnum::Owner))
            ->count();
    }
}
