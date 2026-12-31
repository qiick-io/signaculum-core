<?php

declare(strict_types=1);

use App\Services\UpstreamOidcSettingsService;
use Qiick\Excubia\Laravel\ExceptionPayloadService;
use Qiick\Oidc\Data\ProviderConfigurationData;
use Qiick\Oidc\Models\OidcLogoutRevocation;
use Qiick\Oidc\Testing\FakeIdentityProvider;
use Qiick\Settings\Contracts\SettingsContract;
use Tests\Support\WithUpstreamOidcRoutes;

pest()->use(WithUpstreamOidcRoutes::class);

test('laravel-oidc rc13 keeps the provider client secret behind clientSecret and refuses serialization', function (): void {
    $configuration = new ProviderConfigurationData(
        issuer: 'https://id.example.test',
        clientId: 'signaculum-client',
        clientSecret: 'provider-secret-'.bin2hex(random_bytes(8)),
        redirectUri: 'https://signaculum.example.test/oidc/callback',
        scopes: ['openid'],
    );

    $secret = $configuration->clientSecret();

    expect($secret)->toBeString()->not->toBe('')
        ->and(json_encode($configuration))->not->toContain($secret)
        ->and(fn (): string => serialize($configuration))->toThrow(LogicException::class);
});

test('excubia-core rc8 masks file URLs in exception messages before telemetry leaves the app', function (): void {
    $projectRoot = base_path();

    expect(ExceptionPayloadService::mask('Open file:///opt/example/orders.csv', $projectRoot))->toBe('Open orders.csv')
        ->and(ExceptionPayloadService::mask('Missing:file:///etc/ssl/private/server.key', $projectRoot))->toBe('Missing:server.key');
});

test('upstream OIDC logout still records a valid back-channel logout token after laravel-oidc rc13', function (): void {
    $identityProvider = FakeIdentityProvider::fake();
    app(SettingsContract::class)->set([UpstreamOidcSettingsService::ENABLED => true]);
    $token = $identityProvider->sign(
        $identityProvider->logoutTokenClaims(['jti' => 'rc13-logout-smoke']),
        ['typ' => 'logout+jwt'],
    );

    $this->post(route('oidc.backchannel-logout'), ['logout_token' => $token])->assertOk();

    expect(OidcLogoutRevocation::query()->sole()->jti)->toBe('rc13-logout-smoke');
});