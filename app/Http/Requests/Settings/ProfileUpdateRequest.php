<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Concerns\ProfileValidationRules;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates profile name, email, username, locale and timezone updates for the signed-in user.
 * Username is canonicalised here (and on admin user requests) so the unique rule is
 * case-insensitive on SQLite; the field rules themselves live on {@see ProfileValidationRules}.
 */
class ProfileUpdateRequest extends FormRequest
{
    use ProfileValidationRules;

    /**
     * Canonicalize username before the unique rule runs (SQLite unique is case-sensitive).
     */
    protected function prepareForValidation(): void
    {
        $this->merge($this->withCanonicalUsername($this->all()));
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        /** @var User $user */
        $user = $this->user();

        return $this->profileRules($user->id);
    }
}
