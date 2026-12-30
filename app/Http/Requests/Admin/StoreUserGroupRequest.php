<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\User;
use App\Models\UserGroup;
use App\Services\Access\OrganisationPerimeterService;
use App\Services\Authorization\SuperAdminGuardService;
use App\Services\RecordIdParserService;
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
            'user_ids' => ['nullable', RecordIdParserService::listRule()],
            'user_ids.*' => ['bail', 'required', RecordIdParserService::rule(), 'exists:users,id'],
            'role_ids' => ['nullable', RecordIdParserService::listRule()],
            'role_ids.*' => ['bail', 'required', RecordIdParserService::rule(), Rule::exists('roles', 'id')->where('is_assignable', true)],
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
     * Block attaching the super-admin role unless the actor is a super-admin.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $roleIds = $this->input('role_ids', []);

            if (! is_array($roleIds) || $roleIds === []) {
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
