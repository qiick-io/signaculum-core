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

        return Gate::allows('forceDelete', $this->userGroup());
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
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            // Literal match after authorize(): TrimStrings excludes `confirmation`.
            $enteredConfirmation = $this->input('confirmation');

            if (! is_string($enteredConfirmation) || $enteredConfirmation !== $this->userGroup()->name) {
                $validator->errors()->add(
                    'confirmation',
                    __('confirm_destructive.type_group_name'),
                );
            }
        });
    }

    public function userGroup(): UserGroup
    {
        return UserGroup::onlyTrashed()->where('public_id', $this->route('group'))->firstOrFail();
    }
}
