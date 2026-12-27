<?php

declare(strict_types=1);

/**
 * Shared HTTP runtime headers from qiick/laravel-http-basics and the product
 * defense-header middleware: every response, including errors, carries them.
 */
test('api, oidc and error responses carry a request id', function (string $method, string $uri, int $status): void {
    $response = $this->call($method, $uri);

    $response->assertStatus($status);
    expect($response->headers->get('X-Request-Id'))->toBeString()->not->toBeEmpty();
})->with([
    'admin api unauthorized' => ['GET', '/api/v1/users', 401],
    'oidc discovery' => ['GET', '/.well-known/openid-configuration', 200],
    'api not found' => ['GET', '/api/v1/does-not-exist', 404],
    'web not found' => ['GET', '/does-not-exist', 302],
    'method not allowed' => ['POST', '/api/v1/openapi.json', 405],
]);

test('api, not found and method not allowed responses send nosniff', function (string $method, string $uri, int $status): void {
    $this->call($method, $uri)
        ->assertStatus($status)
        ->assertHeader('X-Content-Type-Options', 'nosniff');
})->with([
    'admin api unauthorized' => ['GET', '/api/v1/users', 401],
    'api not found' => ['GET', '/api/v1/does-not-exist', 404],
    'web not found' => ['GET', '/does-not-exist', 302],
    'method not allowed' => ['POST', '/api/v1/openapi.json', 405],
]);

test('an invalid inbound request id is replaced', function (): void {
    $response = $this->withHeader('X-Request-Id', 'bad id with spaces')
        ->getJson('/.well-known/openid-configuration');

    $response->assertOk();
    expect($response->headers->get('X-Request-Id'))
        ->toBeString()
        ->not->toBe('bad id with spaces')
        ->not->toBeEmpty();
});
