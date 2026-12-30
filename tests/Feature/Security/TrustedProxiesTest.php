<?php

declare(strict_types=1);

use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * TRUSTED_PROXIES (config `app.trusted_proxies`) decides whether X-Forwarded-* headers from a
 * TLS terminator are honoured. Without it a client could spoof the scheme or host; with it the
 * issuer-facing URLs behind the proxy stay https (OIDC Core §3.1.2.1 requires TLS).
 */
function bootWithTrustedProxies(?string $trustedProxies): void
{
    if ($trustedProxies === null) {
        putenv('TRUSTED_PROXIES');
    } else {
        putenv("TRUSTED_PROXIES={$trustedProxies}");
    }

    test()->refreshApplication();

    Route::get('/_test/forwarded-scheme', fn (Request $request) => response()->json([
        'is_secure' => $request->isSecure(),
        'host' => $request->getHost(),
        'address' => $request->ip(),
    ]));
}

afterEach(function (): void {
    putenv('TRUSTED_PROXIES');
    TrustProxies::flushState();
});

test('forwarded headers are ignored when no proxy is trusted', function (): void {
    bootWithTrustedProxies(null);

    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])
        ->get('http://localhost/_test/forwarded-scheme', ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'spoofed.example', 'X-Forwarded-For' => '192.0.2.11'])
        ->assertJson(['is_secure' => false, 'address' => '192.0.2.10'])
        ->assertJsonMissing(['host' => 'spoofed.example']);
});

test('a configured proxy chain yields the first untrusted address', function (): void {
    bootWithTrustedProxies('10.0.0.0/24, 198.51.100.0/24');

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.10'])
        ->get('http://localhost/_test/forwarded-scheme', ['X-Forwarded-For' => '192.0.2.11, 192.0.2.10, 198.51.100.12'])
        ->assertJson(['address' => '192.0.2.10']);
});

test('forwarded scheme and host are honoured from a trusted proxy', function (string $trustedProxies): void {
    bootWithTrustedProxies($trustedProxies);

    // The test client connects from 127.0.0.1.
    $this->get('http://localhost/_test/forwarded-scheme', ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'idp.example'])
        ->assertJson(['is_secure' => true, 'host' => 'idp.example']);
})->with(['127.0.0.1', ' 127.0.0.1 ', '10.0.0.1, 127.0.0.0/8']);

test('a catch-all trusted proxy entry stops the boot with a clear message', function (string $trustedProxies): void {
    expect(fn () => bootWithTrustedProxies($trustedProxies))
        ->toThrow(RuntimeException::class, 'TRUSTED_PROXIES must list the reverse proxy addresses');
})->with(['*', ' * ', '**', '10.0.0.1, *', '0.0.0.0/0', '::/0']);

test('a proxy outside the trusted list is not honoured', function (): void {
    bootWithTrustedProxies('10.0.0.1, 10.0.0.2');

    $this->get('http://localhost/_test/forwarded-scheme', ['X-Forwarded-Proto' => 'https'])
        ->assertJson(['is_secure' => false]);
});
