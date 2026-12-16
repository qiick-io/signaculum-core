<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\UserGroup;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Validator;

/**
 * Typed name confirmation before permanently deleting a soft-deleted group.
 */
final class ForceDeleteUserGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        Gate::authorize('forceDeleteAny', UserGroup::class);

        /** @var UserGroup $userGroup */
        $userGroup = UserGroup::onlyTrashed()->findOrFail((int) $this->route('group'));

        return Gate::allows('forceDelete', $userGroup);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'confirmation' => ['required', 'string'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            /** @var UserGroup $userGroup */
            $userGroup = UserGroup::onlyTrashed()->find((int) $this->route('group'));

            if ($userGroup === null) {
                $validator->errors()->add(
                    'confirmation',
                    __('The selected group is no longer in the trash.'),
                );

                return;
            }

            if ($this->string('confirmation')->toString() !== $userGroup->name) {
                $validator->errors()->add(
                    'confirmation',
                    __('Type the group name to confirm permanent deletion.'),
                );
            }
        });
    }

    public function userGroup(): UserGroup
    {
        /** @var UserGroup $userGroup */
        $userGroup = UserGroup::onlyTrashed()->findOrFail((int) $this->route('group'));

        return $userGroup;
    }
}
