<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Data\FirstOwnerData;
use App\Data\OrganisationData;
use App\Rules\ReservedOrganisationSlugRule;
use App\Services\SetupTokenService;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Applies Signaculum's password and organisation rules to a verified setup request. */
final class StoreFirstOwnerRequest extends ValidateSetupLinkRequest
{
    use PasswordValidationRules, ProfileValidationRules;

    protected function prepareForValidation(): void
    {
        $name = $this->input('organisation_name') ?? app(SetupTokenService::class)->defaultOrganisationName();
        $slug = OrganisationData::slugOrDerived(null, $name);

        // The instance name may itself be reserved (for example Signaculum).
        if (is_string($slug) && ReservedOrganisationSlugRule::isReserved($slug)) {
            $slug = $slug === '' ? 'first-organisation' : Str::limit($slug, 242, '').'-organisation';
        }

        $this->merge([
            'organisation_name' => $name,
            'organisation_slug' => $slug,
        ]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'setup_token' => ['required', 'string', 'size:48'],
            'organisation_name' => ['nullable', 'string', 'max:255'],
            'organisation_slug' => ['required', 'string', 'max:255', 'alpha_dash', Rule::unique('organisations', 'slug'), new ReservedOrganisationSlugRule],
            'first_name' => $this->nameRules(),
            'last_name' => ['nullable', 'string', 'max:255'],
            'email' => $this->emailRules(),
            'password' => $this->passwordRules(),
        ];
    }

    public function owner(): FirstOwnerData
    {
        return new FirstOwnerData(
            organisation: new OrganisationData(
                name: $this->string('organisation_name')->toString(),
                slug: $this->string('organisation_slug')->toString(),
            ),
            firstName: $this->string('first_name')->toString(),
            lastName: $this->filled('last_name') ? $this->string('last_name')->toString() : null,
            email: $this->string('email')->toString(),
            password: $this->string('password')->toString(),
        );
    }
}
