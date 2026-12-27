<?php

declare(strict_types=1);

use App\Enums\AuthenticationMethodEnum;
use App\Enums\OrganisationRoleEnum;
use App\Jobs\DeliverSignInCodeJob;
use App\Models\EmailLoginCode;
use App\Models\User;
use App\Notifications\EmailLoginCodeNotification;
use App\Services\AuthenticationContextService;
use App\Services\SettingsRepositoryService;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;
use PragmaRX\Google2FA\Google2FA;
use Qiick\Access\StepUp\StepUpStateService;
use Qiick\Access\StepUp\StepUpStoreService;

beforeEach(function () {
    app(SettingsRepositoryService::class)->save(['email_code_login_enabled' => true]);
});

test('email code login is hidden when the instance setting is off', function () {
    app(SettingsRepositoryService::class)->save(['email_code_login_enabled' => false]);

    $this->get(route('login'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('canEmailCodeLogin', false));

    $this->post(route('login.email-code.store'), ['email' => 'a@example.com'])
        ->assertForbidden();
});

test('a one-time email code signs the user in at the password assurance level', function () {
    Notification::fake();
    config(['oidc.provider_issuer' => 'https://id.example.test']);

    $user = User::factory()->create(['email' => 'otp@example.test']);

    $this->post(route('login.email-code.store'), ['email' => 'otp@example.test'])
        ->assertRedirect(route('login.email-code.show', ['email' => 'otp@example.test']));

    $plainCode = '';
    Notification::assertSentTo(
        $user,
        EmailLoginCodeNotification::class,
        function (EmailLoginCodeNotification $notification) use (&$plainCode): bool {
            $plainCode = $notification->plainCode;

            return strlen($plainCode) === 6;
        },
    );

    $row = EmailLoginCode::query()->where('email', 'otp@example.test')->latest('id')->firstOrFail();

    $this->post(route('login.email-code.verify'), [
        'email' => 'otp@example.test',
        'code' => $plainCode,
    ])->assertRedirect(route('dashboard'));

    $this->assertAuthenticatedAs($user);

    expect(app(AuthenticationContextService::class)->methodsFor($user->getKey()))
        ->toBe([AuthenticationMethodEnum::EmailCode->value]);

    $client = createOidcClient();
    $pkce = pkcePair();
    $code = approveAuthorization($client, $pkce['challenge'], ['acr_values' => 'urn:qiick:loa:mfa'])['code'];
    $claims = verifiedIdToken(redeemCode($client, $code, $pkce['verifier'])->json('id_token'))->claims();

    expect($claims->get('amr'))->toBe(['pwd'])
        ->and($claims->get('acr'))->toBe('urn:qiick:loa:pwd');

    expect($row->refresh()->consumed_at)->not->toBeNull();

    $this->post(route('logout'));

    $this->post(route('login.email-code.verify'), [
        'email' => 'otp@example.test',
        'code' => $plainCode,
    ])->assertSessionHasErrors('code');
});

test('expired and wrong codes are refused', function () {
    Notification::fake();
    $user = User::factory()->create(['email' => 'expire@example.test']);

    $this->post(route('login.email-code.store'), ['email' => 'expire@example.test']);

    $row = EmailLoginCode::query()->where('email', 'expire@example.test')->firstOrFail();
    $row->forceFill([
        'code_hash' => Hash::make('654321'),
        'expires_at' => Date::now()->subMinute(),
    ])->save();

    $this->post(route('login.email-code.verify'), [
        'email' => 'expire@example.test',
        'code' => '654321',
    ])->assertSessionHasErrors('code');

    $this->assertGuest();

    $row->forceFill([
        'expires_at' => Date::now()->addMinutes(10),
        'consumed_at' => null,
    ])->save();

    $this->post(route('login.email-code.verify'), [
        'email' => 'expire@example.test',
        'code' => '000000',
    ])->assertSessionHasErrors('code');
});

test('issuing or using a code ends every older code of the same account only', function () {
    Notification::fake();
    $user = User::factory()->create(['email' => 'older@example.test']);
    $unusedCode = fn (string $email, string $plainCode): EmailLoginCode => EmailLoginCode::query()->create([
        'email' => $email,
        'code_hash' => Hash::make($plainCode),
        'expires_at' => Date::now()->addMinutes(10),
        'delivery_secret' => $plainCode,
        'delivery_encryption' => EmailLoginCode::DELIVERY_ENCRYPTION,
    ]);
    $otherAccountCode = $unusedCode('other@example.test', '999999');
    $beforeIssue = $unusedCode($user->email, '111111');

    $this->post(route('login.email-code.store'), ['email' => $user->email])->assertRedirect();

    $issued = EmailLoginCode::query()->where('email', $user->email)->latest('id')->firstOrFail();
    expect($beforeIssue->refresh()->consumed_at)->not->toBeNull()
        ->and($beforeIssue->delivery_secret)->toBeNull()
        ->and($issued->consumed_at)->toBeNull();

    // Two requests at the same moment can leave more than one unused code.
    $unusedCode($user->email, '222222');
    $unusedCode($user->email, '333333');

    $this->post(route('login.email-code.verify'), ['email' => $user->email, 'code' => '333333'])
        ->assertRedirect(route('dashboard'));
    $this->post(route('logout'));

    $this->post(route('login.email-code.verify'), ['email' => $user->email, 'code' => '222222'])
        ->assertSessionHasErrors('code');
    $this->assertGuest();
    expect($otherAccountCode->refresh()->consumed_at)->toBeNull();
});

test('a code that another request consumed first does not sign in', function () {
    $user = User::factory()->create(['email' => 'race@example.test']);
    $code = EmailLoginCode::query()->create([
        'email' => $user->email,
        'code_hash' => Hash::make('444444'),
        'expires_at' => Date::now()->addMinutes(10),
    ]);
    Hash::partialMock()->shouldReceive('check')->once()->andReturnUsing(function () use ($code): bool {
        EmailLoginCode::query()->whereKey($code->id)->update(['consumed_at' => Date::now()]);

        return true;
    });

    $this->post(route('login.email-code.verify'), ['email' => $user->email, 'code' => '444444'])
        ->assertSessionHasErrors('code');
    $this->assertGuest();
});

test('locked accounts get the generic send response and still cannot redeem a code', function () {
    Notification::fake();

    User::factory()->create([
        'email' => 'locked@example.test',
        'locked_until' => Date::now()->addHour(),
    ]);

    $this->post(route('login.email-code.store'), ['email' => 'locked@example.test'])
        ->assertRedirect(route('login.email-code.show', ['email' => 'locked@example.test']))
        ->assertSessionHas('status')
        ->assertSessionDoesntHaveErrors();

    Notification::assertNothingSent();
    expect(EmailLoginCode::query()->count())->toBe(0);

    EmailLoginCode::query()->create([
        'email' => 'locked@example.test',
        'code_hash' => Hash::make('111111'),
        'expires_at' => Date::now()->addMinutes(10),
    ]);

    $this->post(route('login.email-code.verify'), [
        'email' => 'locked@example.test',
        'code' => '111111',
    ])->assertSessionHasErrors('code');

    $this->assertGuest();
});

test('unknown emails do not reveal whether the account exists', function () {
    Notification::fake();

    $this->post(route('login.email-code.store'), ['email' => 'missing@example.test'])
        ->assertRedirect(route('login.email-code.show', ['email' => 'missing@example.test']));

    Notification::assertNothingSent();
    expect(EmailLoginCode::query()->count())->toBe(0);
});

test('known and unknown email sends both perform the configured password hash', function () {
    Notification::fake();
    $user = User::factory()->create();
    Hash::spy()->shouldReceive('make')->twice()
        ->withArgs(fn (string $code): bool => ctype_digit($code) && strlen($code) === 6)
        ->andReturn('test-digest');

    foreach ([$user->email, 'unknown@example.test'] as $email) {
        $this->post(route('login.email-code.store'), ['email' => $email])
            ->assertRedirect(route('login.email-code.show', ['email' => $email]))
            ->assertSessionDoesntHaveErrors();
    }

    expect(EmailLoginCode::query()->sole()->email)->toBe($user->email);
});

test('sign-in code jobs contain only the row id and clear the encrypted code after delivery', function () {
    Queue::fake();
    Notification::fake();
    $user = User::factory()->create();

    $this->post(route('login.email-code.store'), ['email' => $user->email])->assertRedirect();

    $code = EmailLoginCode::query()->sole();
    $job = Queue::pushed(DeliverSignInCodeJob::class)->sole();
    expect($job->codeId)->toBe($code->id)
        ->and(serialize($job))->not->toContain($user->email)
        ->and($code->getRawOriginal('delivery_secret'))->not->toBe($code->delivery_secret);

    app()->call([$job, 'handle']);

    Notification::assertSentTo($user, EmailLoginCodeNotification::class);
    expect($code->refresh()->delivery_secret)->toBeNull();
});

test('a user with two-factor enabled is challenged after a valid email code', function () {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

    Features::twoFactorAuthentication([
        'confirm' => true,
        'confirmPassword' => true,
    ]);

    Notification::fake();
    config(['oidc.provider_issuer' => 'https://id.example.test']);

    $google2fa = app(Google2FA::class);
    $secret = $google2fa->generateSecretKey();
    $user = User::factory()->withTwoFactor()->create([
        'email' => 'mfa-otp@example.test',
        'two_factor_secret' => encrypt($secret),
    ]);

    $lockoutFailures = 100;
    $store = app(StepUpStoreService::class);
    $store->write((string) $user->id, function (StepUpStateService $state) use ($lockoutFailures): void {
        $state->put('factor:password', $lockoutFailures);
        $state->put('factor:totp', $lockoutFailures);
    });

    $this->post(route('login.email-code.store'), ['email' => 'mfa-otp@example.test']);

    $plainCode = '';
    Notification::assertSentTo(
        $user,
        EmailLoginCodeNotification::class,
        function (EmailLoginCodeNotification $notification) use (&$plainCode): bool {
            $plainCode = $notification->plainCode;

            return true;
        },
    );

    $this->post(route('login.email-code.verify'), [
        'email' => 'mfa-otp@example.test',
        'code' => $plainCode,
    ])
        ->assertRedirect(route('two-factor.login'))
        ->assertSessionHas('login.id', $user->id);

    $this->assertGuest();

    expect(app(AuthenticationContextService::class)->methodsFor($user->getKey()))
        ->toBe([AuthenticationMethodEnum::EmailCode->value]);

    $this->post('/two-factor-challenge', [
        'code' => $google2fa->getCurrentOtp($secret),
    ])->assertRedirect();

    $this->assertAuthenticatedAs($user);

    $failures = $store->write((string) $user->id, fn (StepUpStateService $state): array => [
        $state->get('factor:password'), $state->get('factor:totp'),
    ]);
    expect($failures)->toBe([$lockoutFailures, null]);

    expect(app(AuthenticationContextService::class)->methodsFor($user->getKey()))
        ->toBe([
            AuthenticationMethodEnum::EmailCode->value,
            AuthenticationMethodEnum::OneTimePassword->value,
        ]);

    $client = createOidcClient();
    $pkce = pkcePair();
    $code = approveAuthorization($client, $pkce['challenge'], ['acr_values' => 'urn:qiick:loa:mfa'])['code'];
    $claims = verifiedIdToken(redeemCode($client, $code, $pkce['verifier'])->json('id_token'))->claims();

    expect($claims->get('amr'))->toBe(['otp'])
        ->and($claims->get('acr'))->toBe('urn:qiick:loa:pwd');
});

test('an organisation member can step up from email code and TOTP to password and TOTP', function () {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());
    Notification::fake();
    config(['oidc.provider_issuer' => 'https://id.example.test']);

    // Both challenges use real TOTP verification on consecutive timesteps.
    $timeStep = 100_000;
    $authenticator = $this->partialMock(Google2FA::class);
    $authenticator->shouldReceive('getTimestamp')->andReturnUsing(function () use (&$timeStep): int {
        return $timeStep;
    });
    $secret = $authenticator->generateSecretKey();
    $user = User::factory()->withTwoFactor()->create(['two_factor_secret' => encrypt($secret)]);
    $organisation = createOrganisationWithOwner(User::factory()->create(), ['is_mfa_required' => true]);
    organisationMembershipFixture([
        'organisation_id' => $organisation->getKey(),
        'user_id' => $user->getKey(),
        'roles' => [OrganisationRoleEnum::Member->value],
    ]);

    $this->post(route('login.email-code.store'), ['email' => $user->email])->assertRedirect();
    $emailCode = Notification::sent($user, EmailLoginCodeNotification::class)->sole()->plainCode;
    $this->post(route('login.email-code.verify'), ['email' => $user->email, 'code' => $emailCode])
        ->assertRedirect(route('two-factor.login'));
    $this->post('/two-factor-challenge', ['code' => $authenticator->getCurrentOtp($secret)])->assertRedirect();
    $this->assertAuthenticatedAs($user);

    $client = createOidcClient();
    $pkce = pkcePair();
    $authorization = authorizeUrl($client, $pkce['challenge'], ['acr_values' => 'urn:qiick:loa:mfa']);
    $this->get($authorization)->assertRedirect(route('login'))
        ->assertInertiaFlash('toast.message', __('auth.organisation_mfa_step_up'));
    $this->assertGuest();
    $returnUrl = session('url.intended');
    $this->get(route('login'))->assertInertia(fn (Assert $page) => $page->where('canEmailCodeLogin', false));
    $this->post(route('login.email-code.store'), ['email' => $user->email])->assertRedirect(route('login'));
    $this->post(route('login.email-code.verify'), ['email' => $user->email, 'code' => $emailCode])
        ->assertRedirect(route('login'));

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('two-factor.login'));
    $timeStep++;
    $this->post('/two-factor-challenge', ['code' => $authenticator->getCurrentOtp($secret)])
        ->assertRedirect($returnUrl);

    $this->get($returnUrl)->assertOk();
    $approval = $this->post('/oauth/authorize', ['auth_token' => session('authToken')]);
    $code = redirectQuery($approval->headers->get('Location'))['code'];
    $claims = verifiedIdToken(redeemCode($client, $code, $pkce['verifier'])->json('id_token'))->claims();

    expect($claims->get('amr'))->toBe(['pwd', 'otp', 'mfa'])
        ->and($claims->get('acr'))->toBe('urn:qiick:loa:mfa');
});

test('a successful email code login regenerates the session id', function () {
    Notification::fake();

    $user = User::factory()->create(['email' => 'session@example.test']);

    $this->get(route('login.email-code.show', ['email' => 'session@example.test']));
    $sessionIdBefore = session()->getId();

    $this->post(route('login.email-code.store'), ['email' => 'session@example.test']);

    $plainCode = '';
    Notification::assertSentTo(
        $user,
        EmailLoginCodeNotification::class,
        function (EmailLoginCodeNotification $notification) use (&$plainCode): bool {
            $plainCode = $notification->plainCode;

            return true;
        },
    );

    $this->post(route('login.email-code.verify'), [
        'email' => 'session@example.test',
        'code' => $plainCode,
    ])->assertRedirect(route('dashboard'));

    expect(session()->getId())->not->toBe($sessionIdBefore);
    $this->assertAuthenticatedAs($user);
});

test('expired and consumed email login codes are pruned', function () {
    EmailLoginCode::query()->create([
        'email' => 'old@example.test',
        'code_hash' => Hash::make('111111'),
        'expires_at' => Date::now()->subHour(),
    ]);

    EmailLoginCode::query()->create([
        'email' => 'used@example.test',
        'code_hash' => Hash::make('222222'),
        'expires_at' => Date::now()->addMinutes(10),
        'consumed_at' => Date::now()->subMinute(),
    ]);

    $keep = EmailLoginCode::query()->create([
        'email' => 'keep@example.test',
        'code_hash' => Hash::make('333333'),
        'expires_at' => Date::now()->addMinutes(10),
    ]);

    $this->artisan('model:prune', ['--model' => EmailLoginCode::class])
        ->assertSuccessful();

    expect(EmailLoginCode::query()->pluck('id')->all())->toBe([$keep->id]);
});

test('an instance admin can enable email code login from security settings', function () {
    app(SettingsRepositoryService::class)->save(['email_code_login_enabled' => false]);

    $admin = User::factory()->instanceAdmin()->create();

    $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->put(route('instance.security.update'), securitySettingsPayload([
            'email_code_login_enabled' => '1',
        ]))
        ->assertRedirect(route('instance.security.edit'));

    expect(app(SettingsRepositoryService::class)->isEmailCodeLoginEnabled())->toBeTrue();
});

test('the email code mail carries the code and its lifetime', function () {
    $user = User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace', 'locale' => 'en']);

    $mail = (new EmailLoginCodeNotification('123456', 10))->toMail($user);
    $renderedMail = $mail->subject.' '.implode(' ', $mail->introLines).' '.implode(' ', $mail->outroLines).' '.$mail->greeting;

    expect($renderedMail)->toContain('is 123456.')
        ->and($renderedMail)->toContain('expires in 10 minutes');
});
