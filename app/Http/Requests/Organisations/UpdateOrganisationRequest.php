<?php

declare(strict_types=1);

namespace App\Http\Requests\Organisations;

use App\Data\OrganisationData;
use App\Models\Organisation;
use App\Rules\ReservedOrganisationSlugRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Update organisation name, slug and MFA requirement.
 */
final class UpdateOrganisationRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var Organisation $organisation */
        $organisation = $this->route('organisation');

        return $this->user()?->can('update', $organisation) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var Organisation $organisation */
        $organisation = $this->route('organisation');

        return [
            'name' => ['required', 'string', 'max:255'],
            'slug' => [
                'required',
                'string',
                'max:255',
                'alpha_dash',
                Rule::unique('organisations', 'slug')->ignore($organisation->getKey()),
                new ReservedOrganisationSlugRule(currentSlug: $organisation->slug),
            ],
            'is_mfa_required' => ['required', 'boolean'],
        ];
    }

    /**
     * The web form and the Admin REST API build the payload in one place (#186).
     */
    public function toData(): OrganisationData
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();

        return OrganisationData::fromValidated($validated);
    }
}
