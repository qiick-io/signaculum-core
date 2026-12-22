<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Models\Organisation;
use App\Models\User;
use App\Services\ImpersonationService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Qiick\Access\Laravel\AccessContext;

/** Enforces the extra browser confirmation needed to exercise platform ownership authority. */
final readonly class OrganisationOwnerAuthorizationService
{
    public const string CONFIRMED_ATTRIBUTE = 'signaculum.confirmed_identity';

    private const int CONFIRMATION_SECONDS = 300;

    public function __construct(
        private OrganisationPerimeterService $perimeter,
        private ImpersonationService $impersonation,
        private Request $request,
    ) {}

    public function authorize(User $actor, Organisation $organisation): void
    {
        Gate::forUser($actor)->authorize('delete', $organisation);

        // The API route already enforces organisations:write and the live key ceiling.
        if (AccessContext::current()?->isApiActor()) {
            return;
        }

        abort_if($this->request->hasSession() && $this->impersonation->isImpersonating($this->request), 403);

        if (! $this->perimeter->hasInstanceAccess($actor)
            || $this->perimeter->organisations($actor, 'delete', shouldIncludeInstance: false)->whereKey($organisation->id)->exists()) {
            return;
        }

        abort_unless($this->request->hasSession(), 403);

        if ($this->request->attributes->get(self::CONFIRMED_ATTRIBUTE) === true) {
            return;
        }

        // Use the existing Fortify confirmation on installations without Laravel Access step-up.
        if (! config()->boolean('access.step_up.enabled', false)) {
            $confirmedAt = $this->request->session()->get('auth.password_confirmed_at');
            $age = is_int($confirmedAt) ? now()->getTimestamp() - $confirmedAt : null;

            if ($age !== null && $age >= 0 && $age < self::CONFIRMATION_SECONDS) {
                return;
            }

            if (! $this->request->expectsJson()) {
                throw new HttpResponseException(redirect()->guest(route('password.confirm')));
            }
        }

        abort(423, 'Identity confirmation required.');
    }
}
