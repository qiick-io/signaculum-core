<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Services\SetupTokenService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;

/** Verifies the URL fragment via a CSRF-protected POST before the browser shows the form. */
class ValidateSetupLinkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return app(SetupTokenService::class)->isValid(self::tokenFromBody($this));
    }

    public static function tokenFromBody(Request $request): mixed
    {
        // Request::input() also reads the query string, so use the POST body explicitly.
        $payload = $request->isJson() ? $request->json() : $request->request;

        return $payload->all()['setup_token'] ?? null;
    }
}
