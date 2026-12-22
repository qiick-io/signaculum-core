<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\SettingsRepositoryService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Sleep;
use Tests\Support\FakeTimeboxClock;

require_once __DIR__.'/../../Support/FakeTimeboxClock.php';

beforeEach(function (): void {
    app(SettingsRepositoryService::class)->save([
        'login_lockout_threshold' => 3,
        'login_lockout_minutes' => 30,
        'login_max_attempts' => 100,
    ]);
});

test('failed logins lock the account after the configured threshold', function (): void {
    $user = User::factory()->create([
        'email' => 'locked@example.test',
        'password' => Hash::make('correct-horse'),
    ]);

    foreach (range(1, 2) as $attempt) {
        $this->from('/login')
            ->post('/login', [
                'email' => 'locked@example.test',
                'password' => 'wrong-password',
            ])
            ->assertRedirect('/login');

        expect($user->fresh()->failed_login_attempts)->toBe($attempt);
        expect($user->fresh()->locked_until)->toBeNull();
    }

    $this->from('/login')
        ->post('/login', [
            'email' => 'locked@example.test',
            'password' => 'wrong-password',
        ])
        ->assertRedirect('/login');

    $user->refresh();

    expect($user->failed_login_attempts)->toBe(0);
    expect($user->locked_until)->not->toBeNull();
    expect($user->locked_until->isFuture())->toBeTrue();

    $this->from('/login')
        ->post('/login', [
            'email' => 'locked@example.test',
            'password' => 'correct-horse',
        ])
        ->assertRedirect('/login')
        ->assertSessionHasErrors('email');

    expect(auth()->check())->toBeFalse();
});

test('a successful login clears the failure counter', function (): void {
    $user = User::factory()->create([
        'email' => 'ok@example.test',
        'password' => Hash::make('correct-horse'),
        'failed_login_attempts' => 2,
    ]);

    $this->post('/login', [
        'email' => 'ok@example.test',
        'password' => 'correct-horse',
    ])->assertRedirect();

    expect(auth()->check())->toBeTrue();
    expect($user->fresh()->failed_login_attempts)->toBe(0);
    expect($user->fresh()->locked_until)->toBeNull();
});

test('an instance admin can clear a lockout', function (): void {
    $admin = User::factory()->instanceAdmin()->create();
    $user = User::factory()->create([
        'locked_until' => Carbon::now()->addHour(),
        'failed_login_attempts' => 0,
    ]);

    $this->actingAs($admin)
        ->delete(route('admin.users.lockout.destroy', $user))
        ->assertRedirect(route('admin.users.index'));

    expect($user->fresh()->locked_until)->toBeNull();
});

test('a rejected sign-in takes the configured minimum time once, whether or not the account exists', function (string $email): void {
    User::factory()->create(['email' => 'known@example.test']);
    $clock = FakeTimeboxClock::start();

    try {
        $this->from('/login')
            ->post('/login', ['email' => $email, 'password' => 'wrong-password'])
            ->assertSessionHasErrors('email');
    } finally {
        FakeTimeboxClock::stop();
    }

    // Fortify wraps the authenticator in its own timebox, which has nothing left to wait for.
    Sleep::assertSequence([Sleep::usleep(500_000)]);
    expect($clock->seconds)->toBe(0.5);
})->with(['known account' => 'known@example.test', 'unknown account' => 'nobody@example.test']);

test('the failed sign-in duration stays within the bounds of the Access timebox', function (string $configured, int $expected): void {
    Env::getRepository()->set('AUTH_TIMEBOX_DURATION', $configured);

    try {
        expect((require config_path('auth.php'))['timebox_duration'])->toBe($expected);
    } finally {
        Env::getRepository()->clear('AUTH_TIMEBOX_DURATION');
    }
})->with([
    'in range' => ['750000', 750_000],
    'too long' => ['9000000', 5_000_000],
    'too short' => ['1', 500_000],
    'blank' => ['', 500_000],
]);
