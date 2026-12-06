<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A signing key with its public material retained after retirement.
 *
 * @property int $id
 * @property string $kid
 * @property string $algorithm
 * @property string $public_key
 * @property string|null $private_key
 * @property int $schema_version
 * @property bool|null $is_active
 * @property Carbon|null $activated_at
 * @property Carbon|null $retired_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['kid', 'algorithm', 'public_key', 'private_key', 'is_active', 'activated_at', 'retired_at'])]
#[Hidden(['private_key'])]
class SigningKey extends Model
{
    public const int SCHEMA_VERSION = 1;

    protected $attributes = ['schema_version' => self::SCHEMA_VERSION];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'private_key' => 'encrypted',
            'schema_version' => 'integer',
            'is_active' => 'boolean',
            'activated_at' => 'datetime',
            'retired_at' => 'datetime',
        ];
    }

    /**
     * Keys that still sign new tokens (in practice one).
     *
     * @param  Builder<SigningKey>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /** @param Builder<SigningKey> $query */
    public function scopeStaged(Builder $query): void
    {
        $query->whereNull('is_active')->whereNull('retired_at')->whereNotNull('activated_at');
    }

    /**
     * Keys clients may still need to verify a token: active ones, and retired ones
     * inside the overlap window.
     *
     * @param  Builder<SigningKey>  $query
     */
    public function scopePublished(Builder $query, CarbonInterface $retiredAfter): void
    {
        $query->where(function (Builder $publishedQuery) use ($retiredAfter): void {
            $publishedQuery->whereNull('retired_at')->orWhere('retired_at', '>', $retiredAfter);
        });
    }
}
