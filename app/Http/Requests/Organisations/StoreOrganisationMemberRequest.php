<?php

declare(strict_types=1);

namespace App\Http\Requests\Organisations;

use App\Enums\OrganisationRoleEnum;
use App\Models\Organisation;
use App\Services\RecordIdParserService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Attach a user to an organisation with one or more roles.
 */
final class StoreOrganisationMemberRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var Organisation $organisation */
        $organisation = $this->route('organisation');

        return $this->user()?->can('manageMembers', $organisation) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'user_id' => ['required', RecordIdParserService::rule()],
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['required', 'string', Rule::in(OrganisationRoleEnum::values())],
        ];
    }

    /** The validated user id, read by the same parser as the validation rule. */
    public function userId(): int
    {
        return RecordIdParserService::parse($this->validated('user_id')) ?? 0;
    }

    /**
     * @return list<string>
     */
    public function roles(): array
    {
        /** @var list<string> $roles */
        $roles = array_values($this->validated('roles'));

        return $roles;
    }
}
