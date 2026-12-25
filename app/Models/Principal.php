<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PrincipalTypeEnum;
use Illuminate\Database\Eloquent\Casts\Attribute;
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
    private const int NAME_MAX_LENGTH = 255;

    /**
     * Cut to the column: a directory sync, or an account from before the limit on first and last
     * names, can hold a longer full name, and MySQL and PostgreSQL refuse it.
     *
     * @return Attribute<string, string>
     */
    protected function name(): Attribute
    {
        return Attribute::set(static fn (string $name): string => mb_substr($name, 0, self::NAME_MAX_LENGTH));
    }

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
