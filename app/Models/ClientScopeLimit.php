<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Laravel\Passport\Passport;

/**
 * Scope ceiling an application negotiated through dynamic client registration.
 *
 * @property list<string> $scopes
 */
final class ClientScopeLimit extends Model
{
    protected $table = 'oidc_client_scope_limits';

    protected $primaryKey = 'client_id';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['scopes' => 'array'];
    }

    public function getConnectionName(): ?string
    {
        return Passport::client()->getConnectionName();
    }
}
