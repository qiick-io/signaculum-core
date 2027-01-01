<?php

declare(strict_types=1);

namespace App\Services\StepUp;

use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\Authorization\SuperAdminGuardService;
use App\Services\RecordIdParserService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Laravel\Passkeys\Passkey;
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
    public const array PROOF = [
        'admin.activity-logs.export',
        'profile.export',
        'admin.applications.update',
        'admin.applications.secret.update',
        'admin.api-keys.store',
        'admin.api-keys.secret.update',
        'admin.groups.store',
        'admin.groups.update',
        'admin.groups.restore',
        'admin.groups.bulk',
        'instance.webhooks.store',
        'instance.webhooks.update',
        'instance.webhooks.private-urls.update',
        'settings.mail.update',
        'instance.email-templates.update',
        'profile.update',
        'user-password.update',
        'profile.destroy',
        'organisations.destroy',
        'organisations.update',
        'organisations.members.store',
        'organisations.members.update',
        'organisations.members.destroy',
        'organisations.invitations.store',
        'organisations.invitations.update',
        'admin.users.update',
        'admin.users.two-factor.destroy',
        'admin.users.instance-admin.update',
        'passkey.destroy',
        'passkey.registration-options',
        'two-factor.enable',
        'two-factor.disable',
        'two-factor.regenerate-recovery-codes',
        'two-factor.recovery-codes',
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
            'admin.groups.store', 'admin.groups.update', 'admin.groups.restore', 'admin.groups.bulk' => $this->isSuperAdminGroupWrite($request),
            'organisations.update' => $this->isMfaRequirementRemoval($request),
            'organisations.members.store', 'organisations.members.update', 'organisations.members.destroy',
            'organisations.invitations.store', 'organisations.invitations.update' => $this->isOwnershipWrite($request),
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
            'admin.applications.update', 'admin.applications.secret.update' => $gate->allows('update', $request->route('application')),
            'admin.groups.store' => $gate->allows('create', UserGroup::class),
            'admin.groups.update' => $gate->allows('update', $request->route('group')),
            'admin.groups.restore' => $gate->allows('restoreAny', UserGroup::class)
                && ($group = $this->group($request)) !== null && $gate->allows('restore', $group),
            'admin.api-keys.store' => $gate->allows('create', ApiKey::class),
            'admin.api-keys.secret.update' => $gate->allows('update', $request->route('apiKey')),
            'organisations.update' => $organisation instanceof Organisation && $gate->allows('update', $organisation),
            'organisations.destroy', 'organisations.members.store', 'organisations.members.update',
            'organisations.members.destroy', 'organisations.invitations.store', 'organisations.invitations.update' => $organisation instanceof Organisation && $gate->allows('delete', $organisation),
            'passkey.destroy' => $request->route('passkey') instanceof Passkey
                && $request->route('passkey')->user_id === $actor->id,
            'two-factor.recovery-codes', 'two-factor.regenerate-recovery-codes' => $actor->hasRecoveryFactor(),
            'profile.destroy' => ! $actor->isLdapSourced(),
            default => true,
        };

        if (! $allowed) {
            return null;
        }

        if (! in_array($name, self::PROOF, true)) {
            return null;
        }

        // Keep the available verification methods for exports while requiring their own proof.
        $requirement = in_array($name, ['admin.activity-logs.export', 'profile.export'], true)
            && ! $actor->passkeys()->useWritePdo()->exists()
            ? Requirement::Recent
            : Requirement::StrongOrPasswordOnly;

        $parameters = array_map(static fn (mixed $value): mixed => $value instanceof Model
            ? [$value->getKey(), $value->getRawOriginal('updated_at')]
            : $value, $request->route()->parameters());
        $fingerprint = hash_hmac('sha256', serialize([
            $actor->id, $request->method(), $parameters, $request->except(['_token', '_method']),
        ]), Crypt::getKey());

        return new StepUpActionData(
            purpose: $name,
            fingerprint: $fingerprint,
            requirement: $requirement,
            requiresSingleUse: true,
            typedName: match (true) {
                $name === 'profile.destroy' => $actor->name,
                $name === 'organisations.destroy' && $organisation instanceof Organisation => $organisation->name,
                default => null,
            },
        );
    }

    private function isSuperAdminGroupWrite(Request $request): bool
    {
        $roleIds = [];

        // Only create and edit take member and role lists. There a malformed list is no change at
        // all: the form request answers it with a field error before anything is written, so it
        // never gets an identity challenge first. Restore ignores these fields, so they never
        // affect its confirmation.
        if ($request->routeIs('admin.groups.store', 'admin.groups.update')) {
            $roleIds = $this->submittedRecordIds($request, 'role_ids');

            if ($roleIds === null || $this->submittedRecordIds($request, 'user_ids') === null) {
                return false;
            }
        }

        $guard = app(SuperAdminGuardService::class);
        $group = $this->group($request);

        if ($guard->hasSuperAdminRole($roleIds) || ($group instanceof UserGroup && $guard->hasSuperAdminRole($group->roles()->pluck('roles.id')->all()))) {
            return true;
        }

        return $request->routeIs('admin.groups.bulk') && $request->input('action') === 'restore';
    }

    /**
     * The ids of a submitted list, read by the parser the form request and the write use, without
     * Laravel's coercion of a scalar into a list. An absent or null field is an empty list.
     *
     * @return list<int>|null null when the field is not a list of record ids
     */
    private function submittedRecordIds(Request $request, string $field): ?array
    {
        $value = $request->input($field);

        if ($value === null) {
            return [];
        }

        return is_array($value) ? RecordIdParserService::parseList($value) : null;
    }

    private function group(Request $request): ?UserGroup
    {
        $group = $request->route('group');

        if ($request->routeIs('admin.groups.restore') && is_string($group)) {
            return UserGroup::onlyTrashed()->useWritePdo()->where('public_id', $group)->first();
        }

        return $group instanceof UserGroup ? $group : null;
    }

    /** Turning the requirement off weakens every member's sign-in; turning it on does not. */
    private function isMfaRequirementRemoval(Request $request): bool
    {
        $organisation = $request->route('organisation');

        return $organisation instanceof Organisation && $organisation->is_mfa_required && ! $request->boolean('is_mfa_required');
    }

    private function isOwnershipWrite(Request $request): bool
    {
        if (in_array('owner', $request->array('roles'), true)) {
            return true;
        }

        $organisation = $request->route('organisation');
        $member = $request->route('user');
        $invitation = $request->route('invitation');

        return ($invitation instanceof OrganisationInvitation && in_array('owner', $invitation->roles, true))
            || ($organisation instanceof Organisation && $member instanceof User
                && $organisation->memberships()->where('user_id', $member->id)->whereJsonContains('roles', 'owner')->exists());
    }

    /** One pending browser action is enough because the dialog replaces any previous one. */
    public function remember(Request $request, User $actor, StepUpActionData $action): string
    {
        $reference = bin2hex(random_bytes(24));
        $request->session()->put(self::PENDING, [
            'reference' => $reference,
            'user' => $actor->id,
            'expires' => now()->getTimestamp() + StepUpService::FRESHNESS,
            'purpose' => $action->purpose,
            'fingerprint' => $action->fingerprint,
            'requirement' => $action->requirement->name,
            'single_use' => $action->requiresSingleUse,
            'typed_name' => $action->typedName,
            'freshness' => $action->freshness,
            'continuation' => $action->continuation,
        ]);

        return $reference;
    }

    public function fromReference(Request $request, User $actor, string $reference): ?StepUpActionData
    {
        $pending = $request->session()->get(self::PENDING);

        if (! is_array($pending) || ($pending['reference'] ?? null) !== $reference || ($pending['user'] ?? null) !== $actor->id
            || ! is_int($pending['expires'] ?? null) || $pending['expires'] <= now()->getTimestamp()
            || ! is_string($pending['purpose'] ?? null) || ! is_string($pending['fingerprint'] ?? null)
            || ! is_bool($pending['single_use'] ?? null) || ! is_int($pending['freshness'] ?? null)) {
            return null;
        }

        $requirements = array_column(Requirement::cases(), null, 'name');
        $requirement = $requirements[$pending['requirement'] ?? ''] ?? null;

        return $requirement instanceof Requirement ? new StepUpActionData(
            purpose: $pending['purpose'],
            fingerprint: $pending['fingerprint'],
            requirement: $requirement,
            requiresSingleUse: $pending['single_use'],
            typedName: is_string($pending['typed_name'] ?? null) ? $pending['typed_name'] : null,
            freshness: $pending['freshness'],
            continuation: is_string($pending['continuation'] ?? null) ? $pending['continuation'] : null,
        ) : null;
    }
}
