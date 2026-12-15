<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Laravel\Passport\Passport;

/**
 * Origin and optional scope ceiling of a dynamically registered OAuth client.
 *
 * @property string $initial_access_token_id
 * @property list<string>|null $scopes
 */
final class ClientRegistration extends Model
{
    protected $table = 'oidc_client_registrations';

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
