<?php

declare(strict_types=1);

use App\Http\Middleware\SetSecurityHeadersMiddleware;
use App\Models\User;
use Illuminate\Support\Facades\Vite;
use Inertia\Testing\AssertableInertia;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * Run the middleware on a bare HTML response and return its headers.
 */
function securityHeadersForWebPage(): ResponseHeaderBag
{
    return app(SetSecurityHeadersMiddleware::class)
        ->handle(request()->create('/login', 'GET'), fn () => response('<html></html>'))
        ->headers;
}

beforeEach(function (): void {
    Vite::useHotFile(storage_path('framework/testing/missing-vite-hot-file'));
});

test('defense headers are set on web HTML responses', function (): void {
    $response = $this->get('/login');

    $response->assertOk();
    $response->assertHeader('X-Content-Type-Options', 'nosniff');
    $response->assertHeader('X-Frame-Options', 'DENY');
    $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    expect($response->headers->get('Permissions-Policy'))->toContain('camera=()')
        ->and($response->headers->get('Permissions-Policy'))->toContain('microphone=()')
        ->and($response->headers->get('Content-Security-Policy'))->toContain("default-src 'self'")
        ->and($response->headers->get('Content-Security-Policy'))->toContain("frame-ancestors 'none'");
});

test('the login script and its CSP use a fresh request nonce', function (): void {
    $first = $this->get('/login')->assertOk();
    $policy = (string) $first->headers->get('Content-Security-Policy');
    preg_match("/script-src 'nonce-([^']+)' 'strict-dynamic';/", $policy, $matches);

    expect($matches)->toHaveCount(2)
        ->and($policy)->not->toContain("'unsafe-eval'")
        ->and($policy)->toContain("connect-src 'self';");
    $first->assertSee('nonce="'.$matches[1].'"', escape: false);

    $second = $this->get('/login')->assertOk();
    expect($second->headers->get('Content-Security-Policy'))->not->toContain($matches[1]);
});

test('HSTS is sent only over production HTTPS and can be disabled', function (): void {
    $this->app['env'] = 'production';

    $response = $this->get('https://id.example.test/login');
    $response->assertOk();
    expect($response->headers->all('Strict-Transport-Security'))->toBe(['max-age=31536000']);

    config(['oidc.provider_issuer' => 'https://id.example.test']);
    $this->getJson('https://id.example.test/.well-known/openid-configuration')
        ->assertOk()
        ->assertHeader('Strict-Transport-Security', 'max-age=31536000');

    $this->get('http://id.example.test/login')
        ->assertOk()
        ->assertHeaderMissing('Strict-Transport-Security');

    $this->app['env'] = 'local';
    $this->get('https://id.example.test/login')->assertHeaderMissing('Strict-Transport-Security');

    $this->app['env'] = 'production';
    config(['security.hsts_max_age_seconds' => 0]);
    $this->get('https://id.example.test/login')->assertHeaderMissing('Strict-Transport-Security');
});

test('defense headers are not applied to oidc discovery json', function (): void {
    config(['oidc.provider_issuer' => 'https://id.example.test']);

    $response = $this->getJson('/.well-known/openid-configuration');

    $response->assertOk();
    expect($response->headers->has('Content-Security-Policy'))->toBeFalse()
        ->and($response->headers->has('X-Frame-Options'))->toBeFalse();
    $response->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Request-Id');
});

test('an existing Content-Security-Policy header is not overwritten', function (): void {
    $response = response('bytes', 200, [
        'Content-Security-Policy' => "default-src 'none'",
    ]);

    $out = app(SetSecurityHeadersMiddleware::class)->handle(
        request()->create('/login', 'GET'),
        fn () => $response,
    );

    expect($out->headers->get('Content-Security-Policy'))->toBe("default-src 'none'")
        ->and($out->headers->get('X-Frame-Options'))->toBe('DENY');
});

test('The configured CSP override is returned verbatim', function (): void {
    config(['security.csp' => "  default-src 'none'  "]);

    expect(securityHeadersForWebPage()->get('Content-Security-Policy'))->toBe("default-src 'none'");
});

test('security headers have no off switch', function (): void {
    config(['security.enabled' => false]);

    expect(securityHeadersForWebPage()->get('X-Frame-Options'))->toBe('DENY')
        ->and(require config_path('security.php'))->not->toHaveKey('enabled');
});

test('browser headers ignore retired environment overrides', function (): void {
    $_ENV['SECURITY_CSP'] = 'default-src *';

    try {
        expect(require config_path('security.php'))->toHaveKey('csp', null);
    } finally {
        unset($_ENV['SECURITY_CSP']);
    }
});

test('the browser may not store the pages of a signed-in person', function (): void {
    $user = User::factory()->create();

    expect($this->get('/login')->headers->get('Cache-Control'))->not->toContain('no-store');

    foreach (['/dashboard', '/settings/profile', '/organisations'] as $path) {
        $response = $this->actingAs($user)->get($path)->assertOk()
            ->assertHeaderContains('Cache-Control', 'no-store')
            ->assertInertia(fn (AssertableInertia $page) => expect($page->toArray())->toHaveKey('encryptHistory', true)->not->toHaveKey('clearHistory'));

        $this->get($path, [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => $response->inertiaPage()['version'],
        ])->assertOk()
            ->assertHeader('X-Inertia', 'true')
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    $this->actingAs($user)->post(route('logout'))->assertHeaderContains('Cache-Control', 'no-store');
});

test('a cookie-session logout is not stored by the browser', function (): void {
    // Rebuild the session and web guard on the database driver so login writes
    // login_web into a store the next request can reload from the cookie alone.
    config(['session.driver' => 'database']);
    $this->app->forgetInstance('session');
    $this->app->forgetInstance('session.store');
    $this->app->make('auth')->forgetGuards();

    $user = User::factory()->create();

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ])->assertRedirect();

    $this->assertAuthenticated();

    $sessionCookieName = (string) config('session.cookie');
    $sessionIdentifier = session()->getId();
    session()->save();

    // Drop the in-memory guard and leftover session attributes. Logout then
    // authenticates only after StartSession reads the cookie.
    $this->app->make('session')->forgetDrivers();
    $this->app->forgetInstance('session.store');
    $this->app->make('auth')->forgetGuards();

    $this->withCredentials()
        ->withCookie($sessionCookieName, $sessionIdentifier)
        ->post(route('logout'))
        ->assertRedirect()
        ->assertHeaderContains('Cache-Control', 'no-store');
});

test('the first signed-out page clears the encrypted browser history', function (): void {
    $this->get('/login')->assertInertia(fn (AssertableInertia $page) => expect($page->toArray())->toHaveKey('clearHistory', true));
});
