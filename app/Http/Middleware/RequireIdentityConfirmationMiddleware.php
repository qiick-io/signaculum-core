<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\StepUp\SignaculumStepUpActionService;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Qiick\Access\Contracts\StepUpProductContract;
use Qiick\Access\StepUp\StepUpProtectionService;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Protects the execution route and issues a browser challenge only for a permitted action. */
final readonly class RequireIdentityConfirmationMiddleware
{
    public function __construct(
        private SignaculumStepUpActionService $actions,
        private StepUpProtectionService $protection,
        private StepUpProductContract $product,
    ) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('web');
        abort_unless($user instanceof User, 403);

        if (! $this->actions->requiresConfirmation($request, $user)) {
            return $next($request);
        }

        abort_unless($this->product->allowsBrowserSession($request), 403);
        $action = $this->actions->forRequest($request, $user);
        abort_if($action === null, 403);

        if (! $action->needsProof() && $this->protection->hasRecentConfirmation($request)) {
            return $next($request);
        }

        $proof = $request->header('X-Step-Up-Proof');
        if ($action->needsProof() && is_string($proof) && $proof !== '') {
            try {
                return $this->protection->consume($request, $proof, fn (): Response => $next($request));
            } catch (HttpException $exception) {
                if ($exception->getStatusCode() !== 423) {
                    throw $exception;
                }
            }
        }

        $challenge = [
            'code' => 'identity_confirmation_required',
            'context' => $this->actions->remember($request, $user, $action),
            'purpose' => $action->purpose,
            'typedName' => $action->typedName,
        ];

        if ($request->isMethod('GET') && in_array('text/html', $request->getAcceptableContentTypes(), true)
            && ! $request->expectsJson() && ! $request->headers->has('X-Inertia')) {
            return Inertia::render('auth/confirm-sensitive-action', [
                'challenge' => $challenge,
            ])->toResponse($request);
        }

        return response()->json($challenge, 423, ['Cache-Control' => 'no-store']);
    }
}
