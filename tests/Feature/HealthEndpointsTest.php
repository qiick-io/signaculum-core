<?php

declare(strict_types=1);

test('liveness returns 200 when the app responds', function () {
    $this->getJson('/health/live')
        ->assertOk()
        ->assertJson(['status' => 'ok']);
});

test('the framework up probe still returns 200', function () {
    $this->get('/up')->assertOk();
});

test('readiness returns 200 when the database and authentication configuration are ready', function () {
    $this->getJson('/health/ready')
        ->assertOk()
        ->assertJsonPath('status', 'ok')
        ->assertJsonPath('checks.database', 'ok')
        ->assertJsonPath('checks.OIDC_TOKEN_ENCRYPTION_KEY', 'ok')
        ->assertJsonPath('checks.PASSKEYS_USER_HANDLE_SECRET', 'ok');

    $this->artisan('signaculum:check')->assertSuccessful();
});

test('readiness and startup identify an absent or invalid authentication secret by name', function (string $configKey, string $environmentName, mixed $value) {
    config([$configKey => $value]);

    $this->getJson('/health/live')->assertOk();
    $response = $this->getJson('/health/ready')
        ->assertServiceUnavailable()
        ->assertJsonPath('status', 'fail')
        ->assertJsonPath('checks.database', 'ok')
        ->assertJsonPath('checks.'.$environmentName, 'fail');

    if (is_string($value) && $value !== '') {
        $response->assertDontSee($value);
    }

    $this->artisan('signaculum:check')
        ->expectsOutput("{$environmentName} must be set to a secret of at least 32 bytes.")
        ->assertFailed();
})->with([
    'missing OAuth key' => ['oidc.token_encryption_key', 'OIDC_TOKEN_ENCRYPTION_KEY', null],
    'short OAuth key' => ['oidc.token_encryption_key', 'OIDC_TOKEN_ENCRYPTION_KEY', 'test-short-oidc-secret'],
    'missing passkey secret' => ['fortify.passkeys.user_handle_secret', 'PASSKEYS_USER_HANDLE_SECRET', null],
    'short passkey secret' => ['fortify.passkeys.user_handle_secret', 'PASSKEYS_USER_HANDLE_SECRET', 'test-short-passkey-secret'],
]);
