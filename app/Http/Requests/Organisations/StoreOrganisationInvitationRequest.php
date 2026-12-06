<?php

declare(strict_types=1);

namespace App\Http\Requests\Organisations;

use App\Enums\OrganisationRoleEnum;
use App\Models\Organisation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Invite someone by email to an organisation with one or more roles.
 */
final class StoreOrganisationInvitationRequest extends FormRequest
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
            'email' => ['required', 'string', 'email', 'max:255'],
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['string', Rule::in(OrganisationRoleEnum::values())],
        ];
    }

    /**
     * @return list<string>
     */
    public function roles(): array
    {
        /** @var list<string> $roles */
        $roles = array_values(array_unique($this->validated('roles')));

        return $roles;
    }
}
