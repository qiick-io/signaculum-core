<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\AccountExportService;
use App\Services\ErasureOrchestratorService;
use App\Services\UpstreamOidcSettingsService;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Qiick\Oidc\Contracts\SsoSettingsContract;
use Qiick\Oidc\Exceptions\InvalidTokenException;
use Qiick\Oidc\Models\OidcLogoutRevocation;
use Qiick\Oidc\Models\UserIdentity;
use Qiick\Oidc\Services\BackChannelLogoutService;
use Qiick\Oidc\Testing\FakeIdentityProvider;
use Qiick\Settings\Contracts\SettingsContract;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

test('the upstream settings and schema are installed while the provider keeps its own issuer', function () {
    config(['oidc.provider_issuer' => 'https://signaculum.example.test', 'oidc.issuer' => 'https://upstream.example.test']);

    $this->getJson('/.well-known/openid-configuration')->assertOk()->assertJsonPath('issuer', 'https://signaculum.example.test');
    $this->artisan('oidc:check')->expectsOutput('OIDC is disabled.')->assertSuccessful();

    expect(Schema::hasTable('user_identities'))->toBeTrue()
        ->and(Schema::hasTable('oidc_logout_revocations'))->toBeTrue()
        ->and(Route::has('oidc.redirect'))->toBeFalse();

    $settings = app(SsoSettingsContract::class);
    expect($settings)->toBeInstanceOf(UpstreamOidcSettingsService::class)
        ->and($settings->isEnabled())->toBeFalse()
        ->and($settings->isSsoOnlyEnabled())->toBeFalse();

    app(SettingsContract::class)->set([
        UpstreamOidcSettingsService::ENABLED => true,
        UpstreamOidcSettingsService::SSO_ONLY => true,
    ]);

    expect($settings->isEnabled())->toBeFalse();

    config(['oidc.routes.enabled' => true]);
    expect($settings->isEnabled())->toBeTrue()
        ->and($settings->isSsoOnlyEnabled())->toBeTrue()
        ->and($settings->isUserProvisioningEnabled())->toBeFalse()
        ->and($settings->isAutoLinkEnabled())->toBeFalse()
        ->and($settings->isFrontChannelLogoutEnabled())->toBeFalse();
});

test('oidc configure cannot write upstream credentials over the provider issuer', function () {
    Event::dispatch(new CommandStarting('oidc:configure', new ArrayInput(['--write-env' => true]), new NullOutput));
})->throws(InvalidArgumentException::class, 'OIDC_ISSUER is reserved for the Signaculum provider.');

test('upstream back-channel logout records a valid Logout Token in the revocation ledger', function (?string $type) {
    $identityProvider = FakeIdentityProvider::fake();
    config(['oidc.routes.enabled' => true]);
    app(SettingsContract::class)->set([UpstreamOidcSettingsService::ENABLED => true]);
    $claims = $identityProvider->logoutTokenClaims(['jti' => 'conformance-logout-token']);
    $headers = $type === null ? [] : ['typ' => $type];

    app(BackChannelLogoutService::class)->handle($identityProvider->sign($claims, $headers, isTypeOmitted: $type === null));

    expect(OidcLogoutRevocation::query()->sole()->jti)->toBe('conformance-logout-token');
})->with(['explicit Logout Token type' => ['logout+jwt'], 'optional type omitted' => [null]]);

test('upstream back-channel logout refuses an incompatible JWT type without recording a revocation', function () {
    $identityProvider = FakeIdentityProvider::fake();
    config(['oidc.routes.enabled' => true]);
    app(SettingsContract::class)->set([UpstreamOidcSettingsService::ENABLED => true]);
    $token = $identityProvider->sign($identityProvider->logoutTokenClaims(), ['typ' => 'JWT']);

    expect(fn () => app(BackChannelLogoutService::class)->handle($token))
        ->toThrow(InvalidTokenException::class, 'logout_token header [typ] is not logout+jwt.');
    expect(OidcLogoutRevocation::query()->count())->toBe(0);
});

test('linked identities are case-exact and scoped to their owner for export and erasure', function () {
    [$user, $bystander] = User::factory()->count(2)->create();
    $issuer = 'https://upstream.example.test';
    $ownedIdentity = UserIdentity::query()->create(['issuer' => $issuer, 'subject' => 'Person', 'user_id' => $user->getKey()]);
    $otherIdentity = UserIdentity::query()->create(['issuer' => $issuer, 'subject' => 'person', 'user_id' => $bystander->getKey()]);
    UserIdentity::query()->create(['issuer' => $issuer.'/Org', 'subject' => 'Person', 'user_id' => $bystander->getKey()]);
    UserIdentity::query()->create(['issuer' => $issuer.'/org', 'subject' => 'Person', 'user_id' => $bystander->getKey()]);

    expect(fn () => DB::transaction(fn () => UserIdentity::query()->create([
        'issuer' => $issuer,
        'subject' => 'Person',
        'user_id' => $bystander->getKey(),
    ])))->toThrow(UniqueConstraintViolationException::class);

    $export = app(AccountExportService::class)->exportFor($user, 'test-session');
    expect(array_column($export['upstream_oidc']['user_identities']['rows'], 'public_id'))->toBe([$ownedIdentity->public_id]);

    $eraser = app(ErasureOrchestratorService::class);
    expect($eraser->run($eraser->begin($user)))->toBeTrue()
        ->and($ownedIdentity->refresh()->user_id)->toBeNull()
        ->and($ownedIdentity->issuer)->toBe('erased')
        ->and($otherIdentity->refresh()->user_id)->toBe($bystander->getKey());
});

test('SSO-only mode answers a correct password like a wrong one', function (string $password) {
    FakeIdentityProvider::fake();
    config(['oidc.routes.enabled' => true]);
    app(SettingsContract::class)->set([
        UpstreamOidcSettingsService::ENABLED => true,
        UpstreamOidcSettingsService::SSO_ONLY => true,
    ]);
    $user = User::factory()->withTwoFactor()->create();
    $this->post(route('login.store'), ['email' => $user->email, 'password' => $password])
        ->assertSessionHasErrors(['email' => __('auth.failed')])
        ->assertSessionMissing('login.id');

    $this->assertGuest();
    // The lockout counts both, or it would tell them apart after a few tries.
    expect($user->refresh()->failed_login_attempts)->toBe(1);
})->with(['correct' => 'password', 'wrong' => 'wrong-password']);
