<?php

declare(strict_types=1);

namespace App\Services\StepUp;

use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\User;
use App\Services\Authorization\SuperAdminGuardService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Qiick\Access\Data\StepUpActionData;
use Qiick\Access\Enums\StepUpRequirementEnum as Requirement;
use Qiick\Access\StepUp\StepUpService;
use Qiick\Audit\Models\Activity;

/**
 * Resolves the assurance and target from the protected route and binds proofs
 * to the exact draft without keeping passwords or other submitted values in the session.
 */
final class SignaculumStepUpActionService
{
    public const array RECENT = [
        'admin.activity-logs.export',
        'profile.export',
        'admin.applications.secret.update',
        'admin.api-keys.store',
        'admin.api-keys.secret.update',
        'instance.webhooks.store',
        'instance.webhooks.private-urls.update',
        'settings.mail.update',
        'instance.email-templates.update',
    ];

    public const array PROOF = [
        'profile.update',
        'profile.destroy',
        'organisations.destroy',
        'admin.users.update',
        'admin.users.two-factor.destroy',
        'admin.users.instance-admin.update',
    ];

    private const string PENDING = 'identity_confirmation.pending';

    public function requiresConfirmation(Request $request, User $user): bool
    {
        $email = $request->input('email');
        $target = $request->route('user');

        return match ($request->route()?->getName()) {
            'profile.update' => is_string($email) && $email !== $user->email,
            'admin.users.update' => $request->filled('password')
                || (is_string($email) && $target instanceof User && $email !== $target->email),
            default => true,
        };
    }

    public function forRequest(Request $request, User $actor): ?StepUpActionData
    {
        $name = $request->route()?->getName();
        $gate = Gate::forUser($actor);
        $organisation = $request->route('organisation');
        $allowed = match ($name) {
            'admin.activity-logs.export' => $gate->allows('viewAny', Activity::class),
            'admin.users.update', 'admin.users.two-factor.destroy' => $gate->allows('update', $request->route('user')),
            'admin.users.instance-admin.update' => app(SuperAdminGuardService::class)->canManageSuperAdmins($actor)
                && $gate->allows('update', $request->route('user')),
            'admin.applications.secret.update' => $gate->allows('update', $request->route('application')),
            'admin.api-keys.store' => $gate->allows('create', ApiKey::class),
            'admin.api-keys.secret.update' => $gate->allows('update', $request->route('apiKey')),
            'organisations.destroy' => $organisation instanceof Organisation && $gate->allows('delete', $organisation),
            'profile.destroy' => ! $actor->isLdapSourced(),
            default => true,
        };

        if (! $allowed) {
            return null;
        }

        if (in_array($name, self::RECENT, true)) {
            return new StepUpActionData('recent', 'recent', Requirement::Recent);
        }

        if (! in_array($name, self::PROOF, true)) {
            return null;
        }

        $parameters = array_map(static fn (mixed $value): mixed => $value instanceof Model
            ? [$value->getKey(), $value->getRawOriginal('updated_at')]
            : $value, $request->route()->parameters());
        $fingerprint = hash_hmac('sha256', serialize([
            $actor->id, $request->method(), $parameters, $request->except(['_token', '_method']),
        ]), Crypt::getKey());

        return new StepUpActionData(
            purpose: $name,
            fingerprint: $fingerprint,
            requirement: Requirement::StrongOrPasswordOnly,
            requiresSingleUse: true,
            typedName: match (true) {
                $name === 'profile.destroy' => $actor->name,
                $name === 'organisations.destroy' && $organisation instanceof Organisation => $organisation->name,
                default => null,
            },
        );
    }

    /** One pending browser action is enough because the dialog replaces any previous one. */
    public function remember(Request $request, User $actor, StepUpActionData $action): string
    {
        $reference = bin2hex(random_bytes(24));
        $request->session()->put(self::PENDING, [
            'reference' => $reference,
            'user' => $actor->id,
            'expires' => now()->getTimestamp() + StepUpService::FRESHNESS,
            'action' => $action,
        ]);

        return $reference;
    }

    public function fromReference(Request $request, User $actor, string $reference): ?StepUpActionData
    {
        $pending = $request->session()->get(self::PENDING);

        if (! is_array($pending) || $pending['reference'] !== $reference || $pending['user'] !== $actor->id
            || $pending['expires'] <= now()->getTimestamp()) {
            return null;
        }

        return $pending['action'] instanceof StepUpActionData ? $pending['action'] : null;
    }
}
