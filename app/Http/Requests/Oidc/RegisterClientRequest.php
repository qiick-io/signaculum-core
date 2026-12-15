<?php

declare(strict_types=1);

namespace App\Http\Requests\Oidc;

use App\Data\ApplicationData;
use App\Enums\OidcScopeEnum;
use App\Policies\DynamicClientRegistrationPolicy;
use App\Rules\RedirectUriRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

/**
 * RFC 7591 §2 and §3. Only this provider's interactive grant profile can be registered.
 */
final class RegisterClientRequest extends FormRequest
{
    public function authorize(DynamicClientRegistrationPolicy $policy): bool
    {
        if (! $policy->isEnabled()) {
            abort(404);
        }

        return $policy->canRegister($this->bearerToken());
    }

    /** @return array<string, mixed> */
    public function validationData(): array
    {
        return $this->json()->all();
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        if (! $this->isJson()) {
            throw new HttpResponseException(response()->json([
                'error' => 'invalid_client_metadata',
                'error_description' => 'Registration requires a JSON object.',
            ], 400)->header('Cache-Control', 'no-store'));
        }

        return [
            'client_name' => ['sometimes', 'required', 'string', 'max:255', 'not_regex:/[\p{Cc}\p{Cf}]/u'],
            'software_statement' => ['missing'],
            'jwks' => ['missing'],
            'jwks_uri' => ['missing'],
            'logo_uri' => ['missing'],
            'client_uri' => ['missing'],
            'redirect_uris' => ['required', 'array', 'list', 'min:1', 'max:20'],
            'redirect_uris.*' => ['bail', 'required', 'string', 'max:2048', new RedirectUriRule],
            'token_endpoint_auth_method' => ['sometimes', 'required', 'string', Rule::in(['none', 'client_secret_basic', 'client_secret_post'])],
            'grant_types' => ['sometimes', 'required', 'array', 'list', 'min:1', 'max:2'],
            'grant_types.*' => ['required', 'string', 'distinct', Rule::in(['authorization_code', 'refresh_token'])],
            'response_types' => ['sometimes', 'required', 'array', 'list', 'size:1'],
            'response_types.*' => ['required', 'string', Rule::in(['code'])],
            'scope' => ['sometimes', 'required', 'string', 'max:255'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (! in_array('authorization_code', $this->grantTypes(), true)) {
                $validator->errors()->add('grant_types', 'The authorization_code grant is required.');
            }

            $scopes = $this->scopes();

            if ($scopes !== null && array_diff($scopes, array_keys(OidcScopeEnum::descriptions())) !== []) {
                $validator->errors()->add('scope', 'The requested scope is unavailable.');
            }
        });
    }

    public function toData(): ApplicationData
    {
        return ApplicationData::fromValidated([
            'name' => $this->validated('client_name', 'Registered application'),
            'redirect_uris' => $this->validated('redirect_uris'),
            'is_confidential' => $this->authenticationMethod() !== 'none',
            'is_first_party' => false,
        ]);
    }

    public function authenticationMethod(): string
    {
        $method = $this->json('token_endpoint_auth_method');

        return is_string($method) ? $method : 'client_secret_basic';
    }

    /** @return list<string> */
    public function grantTypes(): array
    {
        $grantTypes = $this->json('grant_types', ['authorization_code']);

        return is_array($grantTypes) ? array_values(array_filter($grantTypes, is_string(...))) : [];
    }

    /** @return list<string>|null */
    public function scopes(): ?array
    {
        $scope = $this->json('scope');

        return is_string($scope) ? array_values(array_unique(explode(' ', $scope))) : null;
    }

    /** RFC 6750 §3 covers a missing or invalid initial bearer token. */
    protected function failedAuthorization(): never
    {
        throw new HttpResponseException(response()->json(['error' => 'invalid_token'], 401)
            ->header('WWW-Authenticate', 'Bearer realm="oauth"')
            ->header('Cache-Control', 'no-store'));
    }

    /** RFC 7591 §3.2.2 uses protocol error names instead of Laravel's validation response. */
    protected function failedValidation(Validator $validator): never
    {
        $isRedirectUriError = $validator->errors()->has('redirect_uris')
            || $validator->errors()->has('redirect_uris.*');

        throw new HttpResponseException(response()->json([
            'error' => $isRedirectUriError ? 'invalid_redirect_uri' : 'invalid_client_metadata',
            'error_description' => $validator->errors()->first(),
        ], 400)->header('Cache-Control', 'no-store'));
    }
}
