<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Passport\ClientRepository;
use Qiick\McpOAuth\Erasure\McpOAuthEraser;
use Qiick\McpOAuth\Exceptions\AmbiguousSubjectAttributionException;
use Qiick\McpOAuth\Export\McpOAuthExporter;

const PASSPORT_CLIENT_PROVIDER_MIGRATION = 'database/migrations/2027_01_01_150000_bind_legacy_passport_client_providers.php';

it('defaults new clients to the configured subject provider and preserves explicit bindings', function (): void {
    config(['mcp-oauth.subject_provider' => 'password-recovery']);

    $application = createOidcClient();
    $explicitClient = app(ClientRepository::class)->createPersonalAccessGrantClient('Explicit provider', 'users');

    expect($application->refresh()->provider)->toBe('password-recovery')
        ->and($explicitClient->refresh()->provider)->toBe('users');
});

it('makes legacy Passport credentials available for export and erasure', function (): void {
    // Load the MCP OAuth stores in a disposable connection without booting its route provider.
    config([
        'mcp-oauth' => require base_path('vendor/qiick/laravel-mcp-oauth/config/mcp-oauth.php'),
        'database.connections.oauth_attribution_test' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'foreign_key_constraints' => true,
        ],
    ]);

    DB::usingConnection('oauth_attribution_test', function (): void {
        $this->artisan('migrate')->assertSuccessful();
        $this->artisan('migrate', ['--path' => ['vendor/qiick/laravel-mcp-oauth/database/migrations']])->assertSuccessful();

        $user = User::factory()->create();
        $application = createOidcClient();
        $machine = app(ClientRepository::class)->createClientCredentialsGrantClient('Legacy service');
        $existing = app(ClientRepository::class)->createPersonalAccessGrantClient('Existing binding', 'users');

        DB::table('oauth_clients')->whereIn('id', [$application->id, $machine->id])->update(['provider' => null]);
        DB::table('oauth_access_tokens')->insert([
            ['id' => 'legacy-user-token', 'user_id' => $user->id, 'client_id' => $application->id, 'revoked' => false],
            ['id' => 'legacy-service-token', 'user_id' => null, 'client_id' => $machine->id, 'revoked' => false],
        ]);

        $export = fn () => app(McpOAuthExporter::class)->export((string) $user->id, $user->subject);
        $erase = fn () => app(McpOAuthEraser::class)->erase((string) $user->id, $user->subject, McpOAuthEraser::DELETE);
        expect($export)->toThrow(AmbiguousSubjectAttributionException::class)
            ->and($erase)->toThrow(AmbiguousSubjectAttributionException::class);

        Log::spy();
        app(Migrator::class)->getRepository()->delete((object) ['migration' => pathinfo(PASSPORT_CLIENT_PROVIDER_MIGRATION, PATHINFO_FILENAME)]);
        $this->artisan('migrate', ['--path' => [PASSPORT_CLIENT_PROVIDER_MIGRATION]])->assertSuccessful();
        (require base_path(PASSPORT_CLIENT_PROVIDER_MIGRATION))->up();

        expect($application->refresh()->provider)->toBe('users')
            ->and($machine->refresh()->provider)->toBe('users')
            ->and($existing->refresh()->provider)->toBe('users');
        Log::shouldHaveReceived('info')->with('Passport client provider backfill completed.', ['updated_count' => 2])->once();
        Log::shouldHaveReceived('info')->with('Passport client provider backfill completed.', ['updated_count' => 0])->once();

        expect(array_column($export()['oauth_access_tokens']['rows'], 'client_id'))->toBe([$application->id])
            ->and($erase()->stores['oauth_access_tokens']['deleted'])->toBe(1);
        expect(DB::table('oauth_access_tokens')->pluck('id')->all())->toBe(['legacy-service-token']);
    });
});

it('leaves legacy provider bindings alone when attribution is ambiguous', function (array $configuration): void {
    $application = createOidcClient();
    DB::table('oauth_clients')->where('id', $application->id)->update(['provider' => null]);
    config($configuration);
    Log::spy();

    (require base_path(PASSPORT_CLIENT_PROVIDER_MIGRATION))->up();

    expect($application->refresh()->provider)->toBeNull();
    Log::shouldHaveReceived('warning')->with('Passport client provider backfill skipped because the user provider is ambiguous.', ['updated_count' => 0])->once();
})->with([
    'additional provider' => [['auth.providers.customers' => ['driver' => 'database', 'table' => 'customers']]],
    'second Passport guard' => [['auth.guards.other' => ['driver' => 'passport', 'provider' => 'password-recovery']]],
    'different recovery model' => [['auth.providers.password-recovery.model' => 'App\\Models\\Customer']],
    'different subject provider' => [['mcp-oauth.subject_provider' => 'password-recovery']],
]);
