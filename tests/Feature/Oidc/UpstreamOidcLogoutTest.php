<?php

declare(strict_types=1);

use App\Services\UpstreamOidcSettingsService;
use Qiick\Oidc\Contracts\ProviderConfigurationRepositoryContract;
use Qiick\Oidc\Models\OidcLogoutRevocation;
use Qiick\Oidc\Repositories\ConfigProviderConfigurationRepository;
use Qiick\Oidc\Testing\FakeIdentityProvider;
use Qiick\Settings\Contracts\SettingsContract;
use Tests\Support\WithUpstreamOidcRoutes;

pest()->use(WithUpstreamOidcRoutes::class);

test('the bound provider configuration repository exposes clientSecret and refuses serialization after laravel-oidc rc13', function (): void {
    $clientSecret = 'upstream-provider-secret';

    app(SettingsContract::class)->set([UpstreamOidcSettingsService::ENABLED => true]);
    config([
        'oidc.issuer' => 'https://idp.example.com/realms/upstream',
        'oidc.client_id' => 'signaculum-upstream-client',
        'oidc.client_secret' => $clientSecret,
    ]);

    expect(app(ProviderConfigurationRepositoryContract::class))->toBeInstanceOf(ConfigProviderConfigurationRepository::class);

    $configuration = app(ProviderConfigurationRepositoryContract::class)->configuration();

    expect($configuration->clientSecret())->toBe($clientSecret)
        ->and(fn (): string => serialize($configuration))->toThrow(LogicException::class);
});

test('upstream back-channel logout records a valid Logout Token in the revocation ledger', function (?string $type) {
    $identityProvider = FakeIdentityProvider::fake();
    app(SettingsContract::class)->set([UpstreamOidcSettingsService::ENABLED => true]);
    $claims = $identityProvider->logoutTokenClaims(['jti' => 'conformance-logout-token']);
    $headers = $type === null ? [] : ['typ' => $type];
    $token = $identityProvider->sign($claims, $headers, isTypeOmitted: $type === null);

    $this->post(route('oidc.backchannel-logout'), ['logout_token' => $token])->assertOk();

    expect(OidcLogoutRevocation::query()->sole()->jti)->toBe('conformance-logout-token');
})->with(['explicit Logout Token type' => ['logout+jwt'], 'optional type omitted' => [null]]);

test('upstream back-channel logout refuses an incompatible JWT type without recording a revocation', function () {
    $identityProvider = FakeIdentityProvider::fake();
    app(SettingsContract::class)->set([UpstreamOidcSettingsService::ENABLED => true]);
    $token = $identityProvider->sign($identityProvider->logoutTokenClaims(), ['typ' => 'JWT']);

    $this->post(route('oidc.backchannel-logout'), ['logout_token' => $token])
        ->assertBadRequest()
        ->assertJsonPath('error', 'invalid_request')
        ->assertJsonPath('error_description', 'logout_token header [typ] is not logout+jwt.');

    expect(OidcLogoutRevocation::query()->count())->toBe(0);
});
