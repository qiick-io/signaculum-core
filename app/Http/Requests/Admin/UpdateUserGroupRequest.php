<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\UserGroup;
use App\Services\Authorization\SuperAdminGuardService;
use App\Services\RecordIdParserService;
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
            'user_ids' => ['sometimes', 'nullable', RecordIdParserService::listRule()],
            'user_ids.*' => ['bail', 'required', RecordIdParserService::rule(), 'exists:users,id'],
            'role_ids' => ['sometimes', 'nullable', RecordIdParserService::listRule()],
            'role_ids.*' => ['bail', 'required', RecordIdParserService::rule(), Rule::exists('roles', 'id')->where('is_assignable', true)],
        ];
    }

    /**
     * Block attaching the super-admin role unless the actor is a super-admin.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (! $this->exists('role_ids')) {
                return;
            }

            $roleIds = $this->input('role_ids', []);

            if (! is_array($roleIds)) {
                return;
            }

            $guard = app(SuperAdminGuardService::class);

            if ($guard->hasSuperAdminRole($roleIds) && ! $guard->canManageSuperAdmins($this->user())) {
                $validator->errors()->add('role_ids', __('Only a super-admin may attach the super-admin role to a group.'));
            }

            foreach ($guard->exclusiveRoleErrors($roleIds) as $message) {
                $validator->errors()->add('role_ids', $message);
            }
        });
    }

    /**
     * The validated ids of `user_ids` or `role_ids`, read by the same parser as the
     * super-admin guard and identity confirmation; null when the field was not sent.
     *
     * @return list<int>|null
     */
    public function recordIds(string $field): ?array
    {
        $validated = $this->validated();

        return array_key_exists($field, $validated) ? RecordIdParserService::parseList($validated[$field] ?? []) : null;
    }
}
