<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A user erasure that still has to reach activity under legal hold. The id is that of the erasure
 * case. The subject is encrypted and holds what the eraser needs to find the rows. The record is
 * deleted as soon as no held row is left.
 *
 * @phpstan-type HeldSubject array{userId: string, userPublicId: string, publicIds: list<string>, identifiers: list<string>}
 *
 * @property string $id
 * @property HeldSubject $subject
 * @property Carbon $created_at
 */
final class HeldActivityErasure extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'subject'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['subject' => 'encrypted:array'];
    }
}
