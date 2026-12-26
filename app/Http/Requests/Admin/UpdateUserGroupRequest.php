<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\User;
use App\Models\UserGroup;
use App\Rules\GroupAssignmentIdRule;
use App\Services\Authorization\RoleGrantService;
use App\Services\Authorization\SuperAdminGuardService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validate updating a user group with memberships and roles.
 */
class UpdateUserGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var UserGroup $group */
        $group = $this->route('group');

        return Gate::allows('update', $group);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var UserGroup $group */
        $group = $this->route('group');

        return [
            'name' => ['required', 'string', 'max:255', Rule::unique(UserGroup::class, 'name')->where('organisation_id', $group->organisation_id)->withoutTrashed()->ignore($group->id)],
            'description' => ['nullable', 'string', 'max:2000'],
            'user_ids' => ['sometimes', 'nullable', 'array'],
            'user_ids.*' => ['bail', 'required', new GroupAssignmentIdRule, 'exists:users,id'],
            'role_ids' => ['sometimes', 'nullable', 'array'],
            'role_ids.*' => ['bail', 'required', new GroupAssignmentIdRule, Rule::exists('roles', 'id')->where('is_assignable', true)],
        ];
    }

    /**
     * Existing roles are checked by the policy. Validate proposed roles here.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (! $this->exists('role_ids')) {
                return;
            }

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

            /** @var UserGroup $group */
            $group = $this->route('group');
            /** @var User $actor */
            $actor = $this->user();

            if (! $validator->errors()->hasAny(['role_ids', 'role_ids.*'])
                && ! app(RoleGrantService::class)->canGrantRoles($actor, array_values($roleIds), $group->organisation_id)) {
                $validator->errors()->add('role_ids', __('You can only grant roles whose permissions you hold.'));
            }
        });
    }
}
