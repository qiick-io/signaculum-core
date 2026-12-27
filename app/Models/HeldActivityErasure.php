<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A user erasure that still has to reach activity under legal hold. The id is that of the erasure
 * case. The subject is encrypted and holds what the eraser needs to find the rows. The record is
 * deleted as soon as no held row is left.
 *
 * @phpstan-type HeldSubject array{userId: string, userPublicId: string, publicIds: list<string>, identifiers: list<string>, verifiedEmail?: string|null, emailOwnedSince?: string|null, invitationIds: list<string>}
 *
 * @property string $id
 * @property HeldSubject $subject
 * @property int $last_activity_id later activity that only names the email is someone else's
 */
final class HeldActivityErasure extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'subject', 'last_activity_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['subject' => 'encrypted:array', 'last_activity_id' => 'integer'];
    }
}
