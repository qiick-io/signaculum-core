<?php

declare(strict_types=1);

namespace App\Services\StepUp;

use App\Enums\OrganisationRoleEnum;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\User;
use App\Models\UserGroup;
use App\Rules\GroupAssignmentIdRule;
use App\Services\Authorization\SuperAdminGuardService;
use App\Services\SettingsRepositoryService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Laravel\Passkeys\Passkey;
use Qiick\Access\Data\StepUpActionData;
use Qiick\Access\Enums\StepUpRequirementEnum as Requirement;
use Qiick\Access\StepUp\StepUpService;
use Qiick\Audit\Models\Activity;
use Qiick\Settings\Models\Setting;

/**
 * Resolves the assurance and target from the protected route and binds proofs
 * to the exact draft without keeping passwords or other submitted values in the session.
 */
final class SignaculumStepUpActionService
{
    public const string SECURITY_SETTINGS_REVISION = 'signaculum.security_settings_revision';

    public const array RECENT = [
        'admin.activity-logs.export',
        'profile.export',
    ];

    public const array PROOF = [
        'admin.applications.update',
        'admin.applications.secret.update',
        'admin.api-keys.store',
        'admin.api-keys.secret.update',
        'admin.groups.store',
        'admin.groups.update',
        'admin.groups.restore',
        'admin.groups.bulk',
        'instance.security.update',
        'instance.webhooks.store',
        'instance.webhooks.update',
        'instance.webhooks.private-urls.update',
        'settings.mail.update',
        'instance.email-templates.update',
        'profile.update',
        'profile.destroy',
        'organisations.destroy',
        'organisations.update',
        'organisations.members.store',
        'organisations.members.update',
        'organisations.members.destroy',
        'organisations.invitations.store',
        'organisations.invitations.update',
        'admin.users.update',
        'admin.users.activation.update',
        'admin.users.impersonation.store',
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
            'admin.users.activation.update' => ! $request->boolean('is_active'),
            'admin.groups.store', 'admin.groups.update', 'admin.groups.restore', 'admin.groups.bulk' => $this->isGroupRoleWrite($request),
            'instance.security.update' => $this->isInstanceMfaRequirementRemoval($request),
            'organisations.update' => $this->isMfaRequirementRemoval($request),
            'organisations.members.destroy' => $this->isOwnershipWrite($request),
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
            'admin.users.update', 'admin.users.two-factor.destroy', 'admin.users.activation.update' => $gate->allows('update', $request->route('user')),
            'admin.users.impersonation.store' => $gate->allows('impersonate', $request->route('user')),
            'admin.users.instance-admin.update' => app(SuperAdminGuardService::class)->canManageSuperAdmins($actor)
                && $gate->allows('update', $request->route('user')),
            'admin.applications.update', 'admin.applications.secret.update' => $gate->allows('update', $request->route('application')),
            'admin.groups.store' => $gate->allows('create', UserGroup::class),
            'admin.groups.update' => $gate->allows('update', $request->route('group')),
            'admin.groups.restore' => $gate->allows('restoreAny', UserGroup::class)
                && ($group = $this->group($request)) !== null && $gate->allows('restore', $group),
            'admin.groups.bulk' => $gate->allows('restoreAny', UserGroup::class)
                && UserGroup::onlyTrashed()->whereKey($this->ids($request, 'ids') ?? [])->get()->every(fn (UserGroup $group): bool => $gate->allows('restore', $group)),
            'admin.api-keys.store' => $gate->allows('create', ApiKey::class),
            'admin.api-keys.secret.update' => $gate->allows('update', $request->route('apiKey')),
            'instance.security.update' => $gate->allows('update', Setting::class),
            'organisations.update' => $organisation instanceof Organisation && $gate->allows('update', $organisation),
            'organisations.destroy' => $organisation instanceof Organisation && $gate->allows('delete', $organisation),
            'organisations.members.store', 'organisations.members.update', 'organisations.members.destroy',
            'organisations.invitations.store', 'organisations.invitations.update' => $organisation instanceof Organisation
                && $gate->allows($this->isOwnershipWrite($request) ? 'delete' : 'manageMembers', $organisation),
            'passkey.destroy' => $request->route('passkey') instanceof Passkey
                && $request->route('passkey')->user_id === $actor->id,
            'two-factor.recovery-codes', 'two-factor.regenerate-recovery-codes' => $actor->hasRecoveryFactor(),
            'profile.destroy' => ! $actor->isLdapSourced(),
            default => true,
        };

        if (! $allowed) {
            return null;
        }

        $isRecentRoute = in_array($name, self::RECENT, true);

        if ($isRecentRoute && ! $actor->passkeys()->useWritePdo()->exists()) {
            return new StepUpActionData('recent', 'recent', Requirement::Recent);
        }

        if (! $isRecentRoute && ! in_array($name, self::PROOF, true)) {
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

    /** Adding a member grants the roles the group will carry after the write. */
    private function isGroupRoleWrite(Request $request): bool
    {
        if ($request->routeIs('admin.groups.bulk')) {
            return $request->input('action') === 'restore';
        }

        $roleIds = $this->ids($request, 'role_ids');
        $userIds = $this->ids($request, 'user_ids');

        if ($roleIds === null || $userIds === null) {
            return true;
        }

        $group = $this->group($request);

        if ($group === null) {
            return $roleIds !== [];
        }

        $currentRoleIds = $group->roles()->useWritePdo()->pluck('roles.id')->all();

        if ($request->routeIs('admin.groups.restore') || app(SuperAdminGuardService::class)->hasSuperAdminRole($currentRoleIds)) {
            return $currentRoleIds !== [];
        }

        $nextRoleIds = $request->exists('role_ids') ? $roleIds : $currentRoleIds;

        return array_diff($nextRoleIds, $currentRoleIds) !== []
            || ($nextRoleIds !== [] && array_diff($userIds, $group->users()->useWritePdo()->pluck('users.id')->all()) !== []);
    }

    /** @return list<int>|null Null marks an unreadable draft that must never bypass confirmation. */
    private function ids(Request $request, string $key): ?array
    {
        $input = $request->input($key) ?? [];

        if (! is_array($input)) {
            return null;
        }

        $ids = [];

        foreach ($input as $value) {
            $id = GroupAssignmentIdRule::parse($value);

            if ($id === null) {
                return null;
            }

            $ids[] = $id;
        }

        return $ids;
    }

    private function group(Request $request): ?UserGroup
    {
        $group = $request->route('group');

        if ($request->routeIs('admin.groups.restore') && is_string($group)) {
            return UserGroup::onlyTrashed()->useWritePdo()->find($group);
        }

        return $group instanceof UserGroup ? $group : null;
    }

    /** Turning the requirement off weakens every member's sign-in; turning it on does not. */
    private function isMfaRequirementRemoval(Request $request): bool
    {
        $organisation = $request->route('organisation');

        return $organisation instanceof Organisation && $organisation->is_mfa_required && ! $request->boolean('is_mfa_required');
    }

    /** A concurrent enable must not turn a non-sensitive save into an unconfirmed disable. */
    private function isInstanceMfaRequirementRemoval(Request $request): bool
    {
        $settings = app(SettingsRepositoryService::class);
        $request->attributes->set(self::SECURITY_SETTINGS_REVISION, $settings->revision());

        return $settings->isTwoFactorRequired() && ! $request->boolean('two_factor_required');
    }

    private function isOwnershipWrite(Request $request): bool
    {
        if (in_array(OrganisationRoleEnum::Owner->value, $request->array('roles'), true)) {
            return true;
        }

        $organisation = $request->route('organisation');
        $member = $request->route('user');
        $invitation = $request->route('invitation');

        return ($invitation instanceof OrganisationInvitation && in_array(OrganisationRoleEnum::Owner->value, $invitation->roles, true))
            || ($organisation instanceof Organisation && $member instanceof User
                && $organisation->memberships()->where('user_id', $member->id)->whereJsonContains('roles', OrganisationRoleEnum::Owner->value)->exists());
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
