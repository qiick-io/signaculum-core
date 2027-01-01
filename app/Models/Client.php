<?php

declare(strict_types=1);

namespace App\Models;

use App\Oidc\OidcAccessToken;
use App\Services\ResourceIndicatorService;
use App\Traits\LogsApplicationActivityTrait;
use App\Traits\RejectsInvalidUuidRouteKeysTrait;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Laravel\Passport\Client as PassportClient;
use Laravel\Passport\Scope;
use Spatie\Activitylog\Support\LogOptions;

/**
 * OIDC application (Passport client) registered on this IdP.
 *
 * UI name is "Application"; protocol name is "client". First-party qiick apps set
 * {@see $is_first_party} so {@see skipsAuthorization()} skips consent. Logout URI
 * columns live beside Passport's schema because `oauth_clients` is upstream-owned.
 *
 * @property string $id
 * @property string $name
 * @property string|null $secret
 * @property string|null $provider
 * @property list<string> $redirect_uris
 * @property list<string> $grant_types
 * @property bool $revoked
 * @property bool $is_first_party
 * @property bool $is_pushed_authorization_required
 * @property list<string>|null $post_logout_redirect_uris
 * @property string|null $backchannel_logout_uri
 * @property bool $is_backchannel_logout_session_required
 * @property string|null $frontchannel_logout_uri
 * @property bool $is_frontchannel_logout_session_required
 * @property string|null $principal_id the agent or service principal that owns this client (#317)
 */
class Client extends PassportClient
{
    use LogsApplicationActivityTrait;
    use RejectsInvalidUuidRouteKeysTrait;

    /** @var array<string, mixed> New relying parties receive the OIDC logout session identifiers. */
    protected $attributes = ['is_frontchannel_logout_session_required' => true];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'grant_types' => 'array',
        'scopes' => 'array',
        'redirect_uris' => 'array',
        'personal_access_client' => 'bool',
        'password_client' => 'bool',
        'revoked' => 'bool',
        'is_first_party' => 'bool',
        'is_pushed_authorization_required' => 'bool',
        'post_logout_redirect_uris' => 'array',
        'is_backchannel_logout_session_required' => 'bool',
        'is_frontchannel_logout_session_required' => 'bool',
    ];

    /**
     * Passport's factories omit the provider for several grant types. Bind both user and
     * client_credentials clients to the subject provider for credential attribution.
     * Client credentials still issue tokens without a user.
     */
    protected static function booted(): void
    {
        static::creating(static function (self $client): void {
            $client->provider ??= config('mcp-oauth.subject_provider') ?? config()->string('auth.guards.api.provider');
        });
    }

    /**
     * First-party qiick apps skip the consent screen (Passport extension point).
     *
     * @param  list<Scope>  $scopes
     */
    public function skipsAuthorization(Authenticatable $user, array $scopes): bool
    {
        $resource = request()->attributes->get(ResourceIndicatorService::AUTHORIZATION_ATTRIBUTE);

        return $this->is_first_party && ($resource === null || $resource === OidcAccessToken::defaultAudience());
    }

    /**
     * RFC 9126 §6 `require_pushed_authorization_requests`: authorization requests
     * from this client are accepted only through the PAR endpoint.
     */
    public function requiresPushedAuthorizationRequests(): bool
    {
        return (bool) $this->is_pushed_authorization_required;
    }

    /** Enforce the registration's scope ceiling when Passport finalizes a grant. */
    public function hasScope(string $scope): bool
    {
        if (! $this->relationLoaded('dynamicRegistration')) {
            $this->setRelation('dynamicRegistration', $this->dynamicRegistration()->first());
        }

        $registration = $this->getRelation('dynamicRegistration');

        return parent::hasScope($scope) && (! $registration instanceof ClientRegistration || $registration->scopes === null || in_array($scope, $registration->scopes, true));
    }

    /** @return HasOne<ClientRegistration, $this> */
    public function dynamicRegistration(): HasOne
    {
        return $this->hasOne(ClientRegistration::class);
    }

    /**
     * Never log the client secret (hashed or plain).
     */
    public function getActivitylogOptions(): LogOptions
    {
        return $this->applicationActivityLogOptions()
            ->logExcept(['secret']);
    }

    /**
     * @return HasMany<ClientSession, $this>
     */
    public function clientSessions(): HasMany
    {
        return $this->hasMany(ClientSession::class, 'client_id');
    }

    /**
     * The agent or service principal behind a client_credentials-only client (#317); null for an
     * application.
     *
     * @return BelongsTo<Principal, $this>
     */
    public function principal(): BelongsTo
    {
        return $this->belongsTo(Principal::class, 'principal_id');
    }
}
