<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use Illuminate\Foundation\Http\FormRequest;

final class ConfirmFactorRecoveryRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'context' => ['required', 'string', 'size:48'],
            'code' => ['required', 'string', 'max:128'],
        ];
    }
}
