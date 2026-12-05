<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\CreateApiKeyAction;
use App\Actions\RevokeApiKeyAction;
use App\Enums\ApiKeyManagementAreaEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreApiKeyRequest;
use App\Http\Requests\Concerns\ValidatesListPerPageTrait;
use App\Http\Requests\Concerns\ValidatesSearchQueryTrait;
use App\Models\ApiKey;
use App\Models\User;
use App\Services\Access\OrganisationPerimeterService;
use App\Services\ApiKeyLifetimeService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The session-only API key console lists each key in its instance or organisation area.
 */
final class ApiKeyController extends Controller
{
    use ValidatesListPerPageTrait;
    use ValidatesSearchQueryTrait;

    public function __construct(
        private readonly OrganisationPerimeterService $perimeter,
        private readonly ApiKeyLifetimeService $apiKeyLifetimeService,
    ) {}

    public function index(Request $request): Response|RedirectResponse
    {
        Gate::authorize('viewAny', ApiKey::class);

        /** @var User $actor */
        $actor = $request->user();

        if (! $this->perimeter->hasInstanceAccess($actor)) {
            return to_route(ApiKeyManagementAreaEnum::Organisation->value, $request->query());
        }

        return $this->renderIndex($request, $actor, ApiKeyManagementAreaEnum::Instance);
    }

    public function organisationIndex(Request $request): Response
    {
        Gate::authorize('viewAny', ApiKey::class);

        /** @var User $actor */
        $actor = $request->user();

        return $this->renderIndex($request, $actor, ApiKeyManagementAreaEnum::Organisation);
    }

    private function renderIndex(Request $request, User $actor, ApiKeyManagementAreaEnum $area): Response
    {
        $isOrganisationArea = $area === ApiKeyManagementAreaEnum::Organisation;
        $keys = $isOrganisationArea
            ? ApiKey::query()->whereNotNull('organisation_id')
            : ApiKey::query()->whereNull('organisation_id');

        if ($isOrganisationArea && ! $this->perimeter->hasInstanceAccess($actor)) {
            $keys->where('owner_id', $actor->id)
                ->whereIn('organisation_id', $this->perimeter->organisations($actor, 'manage')->select('organizations.id'));
        }

        $search = $this->validatedSearch($request);
        $apiKeys = (clone $keys)
            ->when($search !== '', fn ($query) => $query->whereLike('name', '%'.$search.'%'))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($this->validatedListPerPage($request))
            ->withQueryString()
            ->through(static fn (ApiKey $apiKey): array => [
                'uuid' => $apiKey->public_id,
                'name' => $apiKey->name,
                'key_prefix' => $apiKey->key_prefix,
                'scopes' => $apiKey->scopes,
                'is_active' => $apiKey->isActive(),
                'expires_at' => $apiKey->expires_at->toIso8601String(),
                'last_used_at' => $apiKey->last_used_at?->toIso8601String(),
                'last_used_ip' => $apiKey->last_used_ip,
                'previous_key_valid_until' => $apiKey->previous_key_valid_until?->toIso8601String(),
                'revoked_at' => $apiKey->revoked_at?->toIso8601String(),
                'created_at' => $apiKey->created_at?->toIso8601String(),
            ]);

        $issuedAt = CarbonImmutable::now();

        return Inertia::render('admin/api-keys/index', [
            'apiKeys' => $apiKeys,
            'search' => $search,
            'hasApiKeys' => $apiKeys->total() > 0 || ($search !== '' && $keys->exists()),
            'isOrganisationArea' => $isOrganisationArea,
            'organisations' => $isOrganisationArea
                ? $this->perimeter->organisations($actor, 'manage', shouldIncludeInstance: false)->orderBy('name')->get(['id', 'name'])
                : [],
            'availableScopes' => ApiKeyScopeEnum::values(),
            // A date-only expiry is midnight UTC, so the first future date is tomorrow.
            'earliestExpiryDate' => $issuedAt->addDay()->toDateString(),
            'defaultExpiryDate' => $this->apiKeyLifetimeService->defaultExpiryFor($issuedAt)->toDateString(),
            'latestExpiryDate' => $this->apiKeyLifetimeService->latestExpiryFor($issuedAt)->toDateString(),
        ]);
    }

    public function store(StoreApiKeyRequest $request, CreateApiKeyAction $createApiKeyAction): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $issuedApiKey = $createApiKeyAction->execute($user, $request->apiKeyData());

        Inertia::flash([
            'plain_text_api_key' => $issuedApiKey->plainTextToken,
            'issued_api_key' => ['name' => $issuedApiKey->apiKey->name, 'reason' => 'created'],
            'toast' => ['type' => 'success', 'message' => __('API key created.')],
        ]);

        return to_route(ApiKeyManagementAreaEnum::forOrganisation($issuedApiKey->apiKey->organisation_id)->value);
    }

    public function destroy(Request $request, ApiKey $apiKey, RevokeApiKeyAction $revokeApiKeyAction): RedirectResponse
    {
        // Checked here like every other admin route; RevokeApiKeyAction checks it again for the
        // surfaces that call it without a controller.
        Gate::authorize('delete', $apiKey);

        /** @var User $user */
        $user = $request->user();

        $revokeApiKeyAction->execute($apiKey, $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('API key revoked.')]);

        return to_route(ApiKeyManagementAreaEnum::forOrganisation($apiKey->organisation_id)->value);
    }
}
