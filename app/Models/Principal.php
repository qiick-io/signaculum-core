<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PrincipalTypeEnum;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Qiick\Access\Principals\Principal as PackagePrincipal;

/**
 * qiick/laravel-access' principal (`access.principals.model`) with Signaculum's relations: a
 * human membership (`user`), an organisation `agent` or `service` account (#317), or the singleton
 * `instance_service` Admin API owner (#229). Rows are written only through
 * `Qiick\Access\Contracts\PrincipalDirectoryContract`; `type` is the plain string the package compares
 * ({@see PrincipalTypeEnum} holds the values).
 *
 * @property Carbon|null $created_at
 */
class Principal extends PackagePrincipal
{
    /**
     * @return BelongsTo<Organisation, $this>
     */
    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class, 'organisation_id');
    }

    /**
     * @return HasMany<ApiKey, $this>
     */
    public function apiKeys(): HasMany
    {
        return $this->hasMany(ApiKey::class, 'owner_principal_id');
    }

    /**
     * The client_credentials client of an agent or service principal (#317).
     *
     * @return HasOne<Client, $this>
     */
    public function oauthClient(): HasOne
    {
        return $this->hasOne(Client::class, 'principal_id');
    }
}
