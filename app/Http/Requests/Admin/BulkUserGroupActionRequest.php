<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\PermissionEnum;
use App\Models\UserGroup;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Qiick\Access\Http\Concerns\AuthorizesWithPermissionTrait;

/**
 * Validate bulk restore / force-delete of soft-deleted user groups.
 */
class BulkUserGroupActionRequest extends FormRequest
{
    use AuthorizesWithPermissionTrait;

    public function authorize(): bool
    {
        $action = $this->input('action');

        if ($action === 'restore') {
            $this->authorizePermission(PermissionEnum::CanRestoreGroups->value);
        } elseif ($action === 'force_delete') {
            $this->authorizePermission(PermissionEnum::CanForceDeleteGroups->value);
        } else {
            return false;
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'action' => ['required', 'string', Rule::in(['restore', 'force_delete'])],
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['bail', 'required', 'uuid', 'distinct:ignore_case', 'exists:user_groups,public_id'],
            'confirmation' => [
                Rule::requiredIf(fn (): bool => $this->input('action') === 'force_delete'),
                'nullable',
                'string',
            ],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->input('action') !== 'force_delete') {
                return;
            }

            if ($validator->errors()->hasAny(['action', 'ids']) || $this->hasIdsItemErrors($validator)) {
                return;
            }

            /** @var list<string> $ids */
            $ids = $this->input('ids', []);
            $groups = UserGroup::withTrashed()->whereIn('public_id', $ids)->get();

            // Per-target policy before stale-target or typed-confirmation checks, so a mixed
            // batch answers 403 even when confirmation is missing or wrong.
            foreach ($groups as $group) {
                Gate::authorize('forceDelete', $group);
            }

            $trashed = $groups->filter(fn (UserGroup $group): bool => $group->trashed());

            if ($trashed->count() !== count($ids)) {
                $validator->errors()->add('ids', __('confirm_destructive.stale_targets'));

                return;
            }

            $expected = __('confirm_destructive.bulk_force_phrase', [
                'count' => $trashed->count(),
            ]);

            // Literal match: TrimStrings excludes `confirmation`.
            $enteredConfirmation = $this->input('confirmation');

            if (! is_string($enteredConfirmation) || $enteredConfirmation !== $expected) {
                if (! $validator->errors()->has('confirmation')) {
                    $validator->errors()->add(
                        'confirmation',
                        __('confirm_destructive.type_bulk_phrase'),
                    );
                }
            }
        });
    }

    private function hasIdsItemErrors(Validator $validator): bool
    {
        foreach (array_keys($validator->errors()->messages()) as $key) {
            if (str_starts_with($key, 'ids.')) {
                return true;
            }
        }

        return false;
    }
}
