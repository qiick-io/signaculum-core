<?php

declare(strict_types=1);

namespace App\Http\Requests\Organisations;

use App\Data\OrganisationData;
use App\Models\Organisation;
use App\Rules\ReservedOrganisationSlugRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Create organisation: name and slug (slug from name when omitted).
 */
final class StoreOrganisationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Organisation::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255', 'alpha_dash', Rule::unique('organisations', 'slug'), new ReservedOrganisationSlugRule],
        ];
    }

    /**
     * Derive the slug from the name only when the client omitted it. An explicit
     * blank or null (cleared field) must reach the required rule, not invent a slug.
     */
    protected function prepareForValidation(): void
    {
        if ($this->exists('slug')) {
            return;
        }

        $this->merge(['slug' => OrganisationData::slugOrDerived(null, $this->input('name'))]);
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
