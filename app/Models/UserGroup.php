<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\LogsApplicationActivityTrait;
use Database\Factories\UserGroupFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;
use Qiick\Access\Groups\UserGroup as AccessUserGroup;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Signaculum's shared group model with activity logging.
 *
 * @property int $id
 * @property string $public_id
 * @property string|null $organisation_id
 * @property bool $is_instance
 * @property array<string, mixed>|null $metadata
 * @property string $name
 * @property string|null $description
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 */
class UserGroup extends AccessUserGroup
{
    /** @use HasFactory<UserGroupFactory> */
    use HasFactory, LogsApplicationActivityTrait;

    /**
     * @var list<string>
     */
    protected $fillable = ['name', 'description'];

    /**
     * Signaculum has no organisation groups: every group is an instance group.
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['is_instance' => true];

    /** The audit entry records the public UUID, so attribute changes omit the internal key. */
    public function getActivitylogOptions(): LogOptions
    {
        return $this->applicationActivityLogOptions()->logExcept(['id']);
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function users(): BelongsToMany
    {
        /** @var BelongsToMany<User, $this> $members */
        $members = $this->members();

        return $members;
    }
}
