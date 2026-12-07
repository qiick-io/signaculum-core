<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\ApiKeyScopeEnum;
use App\Models\ApiKey;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Validate an issuing selection without requiring the key's name, expiry or secret. */
final class PreviewApiKeyAccessRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('create', ApiKey::class);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'organisation_id' => ['nullable', 'uuid', 'lowercase'],
            'scopes' => ['sometimes', 'array', 'list', 'max:'.count(ApiKeyScopeEnum::cases())],
            'scopes.*' => ['required', 'string', 'distinct', Rule::enum(ApiKeyScopeEnum::class)],
        ];
    }
}
