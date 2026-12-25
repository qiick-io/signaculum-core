<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Http\Requests\Concerns\ValidatesUsernameTrait;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Qiick\Access\Passwords\PasswordPolicyService;

/**
 * Validates a new IdP user from the admin create drawer.
 */
final class StoreUserRequest extends FormRequest
{
    use ValidatesUsernameTrait;

    public function authorize(): bool
    {
        return Gate::allows('create', User::class);
    }

    /**
     * Canonicalize username and email before the unique rule runs (SQLite unique is case-sensitive).
     */
    protected function prepareForValidation(): void
    {
        $this->merge($this->withCanonicalUsername($this->all()));

        if (is_string($this->input('email'))) {
            $this->merge(['email' => User::normaliseEmail($this->input('email'))]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'first_name' => ['required', 'string', 'max:'.User::NAME_PART_MAX_LENGTH],
            'last_name' => ['nullable', 'string', 'max:'.User::NAME_PART_MAX_LENGTH],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique(User::class)],
            'username' => $this->usernameRules(),
            'password' => ['required', 'string', app(PasswordPolicyService::class)->forAccount(User::passwordOwner($this->input('first_name'), $this->input('last_name'), $this->input('email'), $this->input('username')))],
        ];
    }
}
