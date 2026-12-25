<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Http\Requests\Concerns\ValidatesUsernameTrait;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Qiick\Access\Passwords\PasswordPolicyService;

/**
 * Validates an IdP user edit from the admin drawer. Empty password keeps the current hash.
 * LDAP-sourced users cannot receive a local password (#187).
 */
final class UpdateUserRequest extends FormRequest
{
    use ValidatesUsernameTrait;

    public function authorize(): bool
    {
        /** @var User $user */
        $user = $this->route('user');

        return Gate::allows('update', $user);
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
        /** @var User $user */
        $user = $this->route('user');

        return [
            'first_name' => ['required', 'string', 'max:'.User::NAME_PART_MAX_LENGTH],
            'last_name' => ['nullable', 'string', 'max:'.User::NAME_PART_MAX_LENGTH],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique(User::class)->ignore($user->id)],
            'username' => $this->usernameRules($user->id),
            'password' => ['nullable', 'string', app(PasswordPolicyService::class)->forAccount(User::passwordOwner($this->input('first_name'), $this->input('last_name'), $this->input('email'), $this->input('username')))],
        ];
    }

    /**
     * @param  Validator  $validator
     */
    public function withValidator($validator): void
    {
        $validator->after(function (Validator $validator): void {
            /** @var User $user */
            $user = $this->route('user');
            $password = $this->input('password');

            if ($user->isLdapSourced() && is_string($password) && $password !== '') {
                $validator->errors()->add(
                    'password',
                    __('This account\'s password is managed by the directory. Contact your administrator.'),
                );
            }
        });
    }
}
