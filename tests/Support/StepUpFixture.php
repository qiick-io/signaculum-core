<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use Closure;
use Illuminate\Auth\SessionGuard;
use Illuminate\Cache\NullStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\Repository;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Mockery;
use PHPUnit\Framework\Assert;
use Qiick\Access\Contracts\StepUpProductContract;
use Qiick\Access\Data\StepUpActionData;
use Qiick\Access\Data\StepUpFactorsData;
use Qiick\Access\Data\StepUpResponseData;
use Qiick\Access\Enums\StepUpMethodEnum;
use Qiick\Access\Enums\StepUpRequirementEnum;
use Qiick\Access\StepUp\StepUpService;

/** Drive the public ceremony while keeping credential fixtures and lockout setup away from the real sign-in guard. */
final readonly class StepUpFixture
{
    private const string GUARD = 'step-up-fixture';

    private const int MAX_LOCKOUT_ATTEMPTS = 200;

    public function __construct(private User $user) {}

    /** Let tests of an authorized action supply credentials without depending on the user's actual secrets. */
    public static function confirm(Request $request, string $context, ?string $typedName): string
    {
        $product = app(StepUpProductContract::class);
        $fixture = Mockery::mock(StepUpProductContract::class)->shouldIgnoreMissing();
        $fixture->shouldReceive('allowsBrowserSession')->andReturnUsing($product->allowsBrowserSession(...));
        $fixture->shouldReceive('action')->andReturnUsing($product->action(...));
        $fixture->shouldReceive('factors')->andReturnUsing($product->factors(...));
        $fixture->shouldReceive('verifiesPassword', 'verifiesPasskey', 'consumeRecoveryCode')->andReturnTrue();
        $fixture->shouldReceive('totpReplayUntil')->andReturnUsing(static fn (): int => now()->addMinute()->timestamp);
        $fixture->shouldReceive('passkeyOptions')->andReturn([]);

        return self::usingProduct($fixture, static function (StepUpService $stepUp) use ($request, $context, $typedName): string {
            $payload = ['context' => $context, 'typed_name' => $typedName];
            $confirmation = Request::create(route('access.step-up.begin'), 'POST', $payload);
            $confirmation->setLaravelSession($request->session());
            $confirmation->setUserResolver($request->getUserResolver());
            $discovery = $stepUp->begin($confirmation);
            Assert::assertSame(200, $discovery->status);
            $method = StepUpMethodEnum::from($discovery->body['methods'][0]);

            $confirmation->request->replace([...$payload, 'method' => $method->value]);
            $attempt = $stepUp->begin($confirmation);
            Assert::assertSame(200, $attempt->status);
            $verification = [
                'attempt' => $attempt->body['attempt'],
                'typed_name' => $typedName,
                'password' => 'fixture-password',
                'code' => (string) random_int(100000, 999999),
            ];
            if ($method === StepUpMethodEnum::Passkey) {
                $verification['assertion'] = self::passkeyAssertion($attempt->body['public_key']['allowCredentials'][0]['id']);
            }

            $confirmation->request->replace($verification);
            $result = $stepUp->verify($confirmation);
            Assert::assertSame(200, $result->status);

            return $result->body['proof'] ?? '';
        });
    }

    /** Spend the durable failure budget across fixture sessions, without waiting on the request rate limiter. */
    public function lock(StepUpMethodEnum $method, ?string $credentialId = null): void
    {
        $this->withAuthenticator($method, $credentialId, static function (StepUpService $stepUp, Request $request, Store $session) use ($method, $credentialId): void {
            for ($failure = 0; $failure < self::MAX_LOCKOUT_ATTEMPTS; $failure++) {
                $session->migrate();
                $request->request->replace(['method' => $method->value]);
                $attempt = $stepUp->begin($request);
                if (self::hasLockout($attempt)) {
                    return;
                }

                $verification = ['attempt' => $attempt->body['attempt'], 'password' => 'incorrect', 'code' => '000000'];
                if ($credentialId !== null) {
                    $verification['assertion'] = self::passkeyAssertion($credentialId);
                }

                $request->request->replace($verification);
                Assert::assertSame(422, $stepUp->verify($request)->status);
            }

            Assert::fail('The authenticator did not lock after repeated failed confirmations.');
        });
    }

    public function isLocked(StepUpMethodEnum $method, ?string $credentialId = null): bool
    {
        return $this->withAuthenticator($method, $credentialId, static function (StepUpService $stepUp, Request $request) use ($method): bool {
            $request->request->replace(['method' => $method->value]);

            return self::hasLockout($stepUp->begin($request));
        });
    }

    private static function hasLockout(StepUpResponseData $response): bool
    {
        if ($response->status === 429) {
            Assert::assertSame('step_up_begin_authenticator_locked', $response->body['code']);

            return true;
        }

        Assert::assertSame(200, $response->status);

        return false;
    }

    /**
     * @template Result
     *
     * @param  Closure(StepUpService, Request, Store): Result  $run
     * @return Result
     */
    private function withAuthenticator(StepUpMethodEnum $method, ?string $credentialId, Closure $run): mixed
    {
        $guardName = self::GUARD;
        Auth::extend($guardName, static fn () => new SessionGuard(
            $guardName, Auth::createUserProvider('users'), new Store($guardName, new ArraySessionHandler(config()->integer('session.lifetime'))),
        ));
        config(['auth.guards.'.self::GUARD => ['driver' => self::GUARD]]);
        $guard = Auth::guard(self::GUARD);
        Assert::assertInstanceOf(SessionGuard::class, $guard);
        $guard->setUser($this->user);
        $session = $guard->getSession();
        $session->migrate();
        $session->put($guard->getName(), $this->user->getKey());
        $request = Request::create(route('access.step-up.begin'), 'POST');
        $request->setLaravelSession($session);
        $request->setUserResolver(fn (): User => $this->user);

        $fixture = Mockery::mock(StepUpProductContract::class)->shouldIgnoreMissing();
        $fixture->shouldReceive('allowsBrowserSession')->andReturnTrue();
        $fixture->shouldReceive('action')->andReturn(new StepUpActionData('fixture', 'fixture',
            $method === StepUpMethodEnum::RecoveryCode ? StepUpRequirementEnum::ReplacePasskey : StepUpRequirementEnum::Recent));
        $fixture->shouldReceive('factors')->andReturn(new StepUpFactorsData(
            credentialVersion: 'fixture',
            hasPassword: true,
            hasTotp: $method === StepUpMethodEnum::Totp,
            passkeyIds: $credentialId !== null ? [$credentialId] : ($method === StepUpMethodEnum::RecoveryCode ? ['fixture-key'] : []),
            hasRecoveryCode: $method === StepUpMethodEnum::RecoveryCode,
            totpGeneration: 'fixture',
        ));
        $fixture->shouldReceive('passkeyOptions')->andReturn([]);
        $fixture->shouldReceive('verifiesPassword', 'verifiesPasskey', 'consumeRecoveryCode')->andReturnFalse();
        $fixture->shouldReceive('totpReplayUntil')->andReturnNull();

        $previousGuard = config('access.step_up.guard');
        config(['access.step_up.guard' => self::GUARD]);

        try {
            return self::usingProduct($fixture, fn (StepUpService $stepUp): mixed => $run($stepUp, $request, $session),
                new RateLimiter(new Repository(new NullStore)));
        } finally {
            config(['access.step_up.guard' => $previousGuard]);
        }
    }

    /**
     * @template Result
     *
     * @param  Closure(StepUpService): Result  $run
     * @return Result
     */
    private static function usingProduct(StepUpProductContract $fixture, Closure $run, ?RateLimiter $fixtureLimiter = null): mixed
    {
        $product = app(StepUpProductContract::class);
        $service = app(StepUpService::class);
        $limiter = app(RateLimiter::class);
        app()->instance(StepUpProductContract::class, $fixture);
        app()->forgetInstance(StepUpService::class);
        if ($fixtureLimiter !== null) {
            app()->instance(RateLimiter::class, $fixtureLimiter);
        }

        try {
            return $run(app(StepUpService::class));
        } finally {
            app()->instance(StepUpProductContract::class, $product);
            app()->instance(StepUpService::class, $service);
            app()->instance(RateLimiter::class, $limiter);
        }
    }

    /**
     * Only the package's structural check runs here. The credential verifier is stubbed.
     *
     * @return array{id: string, rawId: string, response: array{authenticatorData: string}}
     */
    private static function passkeyAssertion(string $credentialId): array
    {
        $userPresentAndVerified = "\x05";
        $rpIdHash = str_repeat("\0", 32);

        return [
            'id' => $credentialId,
            'rawId' => $credentialId,
            'response' => ['authenticatorData' => base64_encode($rpIdHash.$userPresentAndVerified)],
        ];
    }
}
