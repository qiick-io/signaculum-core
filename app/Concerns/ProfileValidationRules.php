<?php

declare(strict_types=1);

namespace App\Concerns;

use App\Http\Requests\Concerns\ValidatesUsernameTrait;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;
use Illuminate\Validation\Rules\Unique;

/**
 * Shared name, email and username validation rules for profile forms (Fortify and Settings).
 * Lives under Concerns to keep the starter-kit trait name and location.
 */
trait ProfileValidationRules
{
    use ValidatesUsernameTrait;

    /**
     * Get the validation rules used to validate user profiles.
     *
     * @return array<string, array<int, Unique|In|ValidationRule|array<mixed>|string>>
     */
    protected function profileRules(?int $userId = null): array
    {
        return [
            'first_name' => $this->nameRules(),
            'last_name' => ['nullable', 'string', 'max:'.User::NAME_PART_MAX_LENGTH],
            'email' => $this->emailRules($userId),
            'username' => $this->usernameRules($userId),
            // Fleet Account → Profile contract: locale and timezone live on the shared trait
            // (same shape as Excubia / Instituta), not only on the settings FormRequest.
            'locale' => ['required', 'string', Rule::in(array_keys((array) config('i18n.available_locales', ['en' => 'English'])))],
            'timezone' => ['required', 'string', 'timezone:all'],
        ];
    }

    /**
     * Get the validation rules used to validate user names.
     *
     * @return array<int, Unique|ValidationRule|array<mixed>|string>
     */
    protected function nameRules(): array
    {
        return ['required', 'string', 'max:'.User::NAME_PART_MAX_LENGTH];
    }

    /**
     * Get the validation rules used to validate user emails.
     *
     * @return array<int, Unique|ValidationRule|array<mixed>|string>
     */
    protected function emailRules(?int $userId = null): array
    {
        return [
            'required',
            'string',
            'email',
            'max:255',
            $userId === null
                ? Rule::unique(User::class)
                : Rule::unique(User::class)->ignore($userId),
        ];
    }
}
