<?php

declare(strict_types=1);

namespace Tests;

use App\Models\OidcSession;
use App\Models\User;
use App\Services\OidcSessionService;
use App\Services\StepUp\SignaculumStepUpActionService;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Laravel\Fortify\Features;
use Laravel\Passport\Passport;
use Qiick\Access\Contracts\StepUpProductContract;
use Qiick\Access\Data\StepUpConfirmationData;
use Qiick\Access\Enums\StepUpMethodEnum;
use Qiick\Access\StepUp\StepUpService;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

abstract class TestCase extends BaseTestCase
{
    /** @var list<string> The installed registry revision must survive concurrency test cleanup. */
    protected array $exceptTables = ['resource_grant_registry'];

    /**
     * When true (see {@see BrowserTestCase}), Playwright loads the built Vite assets.
     * Feature tests leave this false and stub Vite so they need no frontend build.
     */
    protected bool $usesViteAssets = false;

    private bool $hasIdentityFixture = false;

    /**
     * Opt in for tests of the behavior after confirmation. The dedicated workflow
     * tests use the real browser authentication endpoints instead.
     */
    public function withIdentityConfirmationFixture(): static
    {
        $this->hasIdentityFixture = true;

        return $this;
    }

    /**
     * actingAs() skips the sign-in listener that gives each signed-in browser its own `sid`,
     * so a `sid` still bound to an earlier user would read as an ended browser session.
     */
    public function actingAs(Authenticatable $user, $guard = null)
    {
        $oidcSessionId = session(OidcSessionService::SESSION_KEY);

        if (is_string($oidcSessionId) && OidcSession::query()->where('oidc_session_id', $oidcSessionId)
            ->where('user_id', '!=', $user->getAuthIdentifier())->exists()) {
            session()->forget(OidcSessionService::SESSION_KEY);
        }

        return parent::actingAs($user, $guard);
    }

    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        if (! $this->hasIdentityFixture || ! $this->isIdentityProtectedRequest($method, $this->prepareUrlForRequest($uri))) {
            return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
        }

        $guard = Auth::guard('web');
        $actor = $guard->user();
        $probeHeaders = $server;

        if ($actor instanceof User) {
            $this->withSession([$guard->getName() => $actor->id]);
            if ($method === 'GET') {
                $probeHeaders['HTTP_ACCEPT'] = 'application/json';
            }
        }

        $response = parent::call($method, $uri, $parameters, $cookies, $files, $probeHeaders, $content);

        if (! $actor instanceof User || $response->getStatusCode() !== 423
            || $response->json('code') !== 'identity_confirmation_required') {
            return $response;
        }

        $request = app(Request::class);
        $proof = $this->confirmedActionFixture($request, $actor, $response->json('context'));
        $cookie = $request->session()->getName();
        $this->withCookie($cookie, $request->session()->getId());
        $cookies[$cookie] = $this->prepareCookiesForRequest()[$cookie];

        return parent::call($method, $uri, $parameters, $cookies, $files, [
            ...$server,
            'HTTP_X_STEP_UP_PROOF' => $proof,
        ], $content);
    }

    private function isIdentityProtectedRequest(string $method, string $uri): bool
    {
        try {
            $route = app('router')->getRoutes()->match(Request::create($uri, $method));
        } catch (HttpExceptionInterface) {
            return false;
        }

        return in_array($route->getName(), [
            ...SignaculumStepUpActionService::RECENT, ...SignaculumStepUpActionService::PROOF,
        ], true);
    }

    /** A fixture supplies assurance only when the production route permits the action. */
    private function confirmedActionFixture(Request $request, User $actor, string $context): string
    {
        $action = app(SignaculumStepUpActionService::class)->forRequest($request, $actor);
        self::assertNotNull($action);
        $confirmationRequest = Request::create(route('access.step-up.begin'), 'POST', ['context' => $context]);
        $confirmationRequest->setLaravelSession($request->session());
        $confirmationRequest->setUserResolver($request->getUserResolver());

        $discovery = app(StepUpService::class)->begin($confirmationRequest);
        self::assertSame(200, $discovery->status);
        $method = StepUpMethodEnum::tryFrom($discovery->body['methods'][0] ?? '');
        self::assertNotNull($method);

        $factors = app(StepUpProductContract::class)->factors($request, $actor);
        $verifiedAt = now()->timestamp;
        $proof = $action->needsProof() ? bin2hex(random_bytes(32)) : '';
        $sessionKey = 'session:'.hash_hmac('sha256', $request->session()->getId(), Crypt::getKey());
        $entryKey = $action->needsProof() ? 'proof:'.hash('sha256', $proof) : 'recent';
        writeStepUpFixture($actor, [
            $sessionKey.':'.$entryKey => [
                'value' => new StepUpConfirmationData($method, $factors->credentialVersion, $verifiedAt, $action),
                'expires' => $verifiedAt + $action->freshness,
            ],
        ]);

        return $proof;
    }

    /**
     * Passport signs access tokens with `storage/oauth-*.key`. They are git-ignored, so a
     * fresh checkout (and CI) generates them once on the first test.
     */
    protected function setUp(): void
    {
        parent::setUp();

        // A test that forgets its fake fails instead of calling the network or a binary.
        Http::preventStrayRequests();
        Process::preventStrayProcesses();

        if (! $this->usesViteAssets) {
            $this->withoutVite();
        }

        if (! file_exists(Passport::keyPath('oauth-private.key'))) {
            Artisan::call('passport:keys');
        }
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
