<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;

/**
 * A one-time email sign-in code. The delivery field is encrypted until mail
 * sends. Expired and consumed rows are removed by
 * `model:prune` (scheduled daily).
 *
 * @property int $id
 * @property string $email
 * @property string $code_hash
 * @property string|null $delivery_secret
 * @property string|null $delivery_encryption
 * @property Carbon $expires_at
 * @property Carbon|null $consumed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['email', 'code_hash', 'expires_at', 'consumed_at', 'delivery_secret', 'delivery_encryption'])]
#[Hidden(['code_hash', 'delivery_secret'])]
class EmailLoginCode extends Model
{
    use MassPrunable;

    public const string DELIVERY_ENCRYPTION = 'laravel-aes-256-cbc-v1';

    /**
     * Ends every unused code of the address up to and including the given row, so an
     * older code never works after a newer one was issued or used. One statement, so
     * of two requests with the same code only one gets a count above zero.
     */
    public static function consumeUpTo(string $email, int $codeId): int
    {
        return static::query()
            ->where('email', $email)
            ->where('id', '<=', $codeId)
            ->whereNull('consumed_at')
            ->update(['consumed_at' => Date::now(), 'delivery_secret' => null, 'delivery_encryption' => null]);
    }

    /**
     * Expired or already-consumed codes (no longer redeemable).
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()
            ->where(function (Builder $query): void {
                $query->whereNotNull('consumed_at')
                    ->orWhere('expires_at', '<', Date::now());
            });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
            'delivery_secret' => 'encrypted',
        ];
    }
}
