<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passkeys\Passkey;

test('guests are redirected to the login page', function () {
    $this->get(route('dashboard'))->assertRedirect(route('login'));
});

test('home shows the key numbers of the account', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('dashboard')
            ->where('activeSessionCount', 1)
            ->where('hasTwoFactor', false)
            ->where('passkeyCount', 0)
            ->has('connectedApplications', 0));
});

test('home counts only the viewer\'s own sessions and passkeys', function () {
    config(['session.driver' => 'database']);

    $viewer = User::factory()->create();
    $otherUser = User::factory()->create();

    foreach ([[$viewer, 'viewer-key'], [$otherUser, 'other-key-1'], [$otherUser, 'other-key-2']] as [$owner, $credentialId]) {
        $passkey = new Passkey([
            'name' => $credentialId,
            'credential_id' => $credentialId,
            'credential' => ['transports' => ['usb'], 'aaguid' => '00000000-0000-0000-0000-000000000000'],
        ]);
        $passkey->user_id = $owner->getKey();
        $passkey->save();
    }

    // Two foreign sessions, so a missing owner filter would report 2 rather than the floor of 1.
    foreach (['other-session-1', 'other-session-2'] as $sessionId) {
        DB::table('sessions')->insert([
            'id' => $sessionId,
            'user_id' => $otherUser->getKey(),
            'ip_address' => '203.0.113.7',
            'user_agent' => 'Other browser',
            'payload' => '',
            'last_activity' => now()->getTimestamp(),
        ]);
    }

    $this->actingAs($viewer)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('activeSessionCount', 1)
            ->where('passkeyCount', 1));
});

test('home caps active sessions and distinct connected apps and exposes both lower bounds', function () {
    config(['session.driver' => 'database']);
    $viewer = User::factory()->create();
    $lastActivity = now()->getTimestamp();
    $issuedAt = now()->startOfSecond();
    $expiresAt = $issuedAt->copy()->addHour();
    $clientIds = array_map(fn (): string => (string) Str::uuid7(), range(1, 1001));

    foreach (array_chunk($clientIds, 100) as $clientBatch) {
        DB::table('sessions')->insert(array_map(fn (string $clientId): array => [
            'id' => $clientId,
            'user_id' => $viewer->id,
            'payload' => '',
            'last_activity' => $lastActivity,
        ], $clientBatch));
        DB::table('oauth_access_tokens')->insert(array_map(fn (string $clientId): array => [
            'id' => Str::random(80),
            'user_id' => $viewer->id,
            'client_id' => $clientId,
            'scopes' => '["openid"]',
            'revoked' => false,
            'created_at' => $issuedAt,
            'expires_at' => $expiresAt,
        ], $clientBatch));
    }

    $this->actingAs($viewer)->get(route('dashboard'))->assertInertia(fn ($page) => $page
        ->where('activeSessionCount', 1000)
        ->where('isActiveSessionCountCapped', true)
        ->where('connectedApplicationCount', 1000)
        ->where('isConnectedApplicationCountCapped', true)
        ->has('connectedApplications', 5));

    $this->get(route('connected-applications.index'))->assertInertia(fn ($page) => $page
        ->has('applications', 20)
        ->where('pagination.total', 1000)
        ->where('pagination.is_total_capped', true));
});
