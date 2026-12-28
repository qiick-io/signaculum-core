<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\User;
use App\Models\UserGroup;
use App\Rules\GroupAssignmentIdRule;
use App\Services\Access\OrganisationPerimeterService;
use App\Services\Authorization\RoleGrantService;
use App\Services\Authorization\SuperAdminGuardService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * Validate creating a user group with memberships and roles.
 */
class StoreUserGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('create', UserGroup::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255', Rule::unique(UserGroup::class, 'name')
                ->where('organisation_id', $this->organisationBoundary())->withoutTrashed()],
            'description' => ['nullable', 'string', 'max:2000'],
            'user_ids' => ['nullable', 'array'],
            'user_ids.*' => ['bail', 'required', new GroupAssignmentIdRule, 'exists:users,id'],
            'role_ids' => ['nullable', 'array'],
            'role_ids.*' => ['bail', 'required', new GroupAssignmentIdRule, Rule::exists('roles', 'id')->where('is_assignable', true)],
        ];
    }

    public function organisationBoundary(): ?string
    {
        /** @var User $actor */
        $actor = $this->user();
        $perimeter = app(OrganisationPerimeterService::class);
        $requested = $this->input('organisation_id');

        if ($requested === null && $perimeter->hasInstanceAccess($actor)) {
            return null;
        }

        $managed = $perimeter->organisations($actor, 'manage');

        if ($requested === null) {
            $boundaries = $managed->limit(2)->pluck('id');

            if ($boundaries->count() === 1) {
                return $boundaries->first();
            }
        } elseif (is_string($requested) && Str::isUuid($requested) && $managed->whereKey($requested)->exists()) {
            return strtolower($requested);
        }

        throw ValidationException::withMessages(['organisation_id' => __('Select an organisation you manage.')]);
    }

    /**
     * Validate the grant ceiling separately from role availability and exclusivity.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $roleIds = $this->input('role_ids', []);

            if (! is_array($roleIds) || $roleIds === [] || $validator->errors()->hasAny(['role_ids', 'role_ids.*'])) {
                return;
            }

            $guard = app(SuperAdminGuardService::class);

            if ($guard->hasSuperAdminRole($roleIds) && ! $guard->canManageSuperAdmins($this->user())) {
                $validator->errors()->add('role_ids', __('Only a super-admin may attach the super-admin role to a group.'));
            }

            foreach ($guard->exclusiveRoleErrors($roleIds) as $message) {
                $validator->errors()->add('role_ids', $message);
            }

            /** @var User $actor */
            $actor = $this->user();

            if (! $validator->errors()->hasAny(['role_ids', 'role_ids.*'])
                && ! app(RoleGrantService::class)->canGrantRoles($actor, array_values($roleIds), $this->organisationBoundary())) {
                $validator->errors()->add('role_ids', __('You can only grant roles whose permissions you hold.'));
            }
        });
    }
}
