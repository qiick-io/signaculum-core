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
use App\Services\ApiKeyEffectiveAccessService;
use App\Services\ApiKeyLifetimeService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Account → API keys: one console for installation and organisation keys, with a perimeter filter.
 */
final class ApiKeyController extends Controller
{
    use ValidatesListPerPageTrait;
    use ValidatesSearchQueryTrait;

    private const string PERIMETER_ALL = 'all';

    private const string PERIMETER_INSTALLATION = 'installation';

    private const string PERIMETER_ORGANISATION = 'organisation';

    public function __construct(
        private readonly OrganisationPerimeterService $perimeter,
        private readonly ApiKeyLifetimeService $apiKeyLifetimeService,
        private readonly ApiKeyEffectiveAccessService $effectiveAccess,
    ) {}

    public function index(Request $request): RedirectResponse
    {
        Gate::authorize('viewAny', ApiKey::class);

        return redirect()->route(ApiKeyManagementAreaEnum::Account->value, $request->query());
    }

    public function settingsIndex(Request $request): Response
    {
        Gate::authorize('viewAny', ApiKey::class);

        /** @var User $actor */
        $actor = $request->user();

        return $this->renderIndex($request, $actor);
    }

    public function organisationIndex(Request $request): RedirectResponse
    {
        Gate::authorize('viewAny', ApiKey::class);

        return redirect()->route(ApiKeyManagementAreaEnum::Account->value, [
            ...$request->query(),
            'perimeter' => self::PERIMETER_ORGANISATION,
        ]);
    }

    private function renderIndex(Request $request, User $actor): Response
    {
        $hasInstanceAccess = $this->perimeter->hasInstanceAccess($actor);
        $perimeter = $this->resolvedPerimeter($request, $hasInstanceAccess);

        $keys = ApiKey::query()->with('ownerPrincipal');

        if (! $hasInstanceAccess) {
            $keys->whereNotNull('organisation_id')
                ->where('owner_id', $actor->id)
                ->whereIn('organisation_id', $this->perimeter->organisations($actor, 'manage')->select('organisations.id'));
        } elseif ($perimeter === self::PERIMETER_INSTALLATION) {
            $keys->whereNull('organisation_id');
        } elseif ($perimeter === self::PERIMETER_ORGANISATION) {
            $keys->whereNotNull('organisation_id');
        }

        $search = $this->validatedSearch($request);
        $apiKeys = (clone $keys)
            ->when($search !== '', fn ($query) => $query->whereLike('name', '%'.$search.'%'))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($this->validatedListPerPage($request))
            ->withQueryString()
            ->through(fn (ApiKey $apiKey): array => [
                'uuid' => $apiKey->public_id,
                'name' => $apiKey->name,
                'key_prefix' => $apiKey->key_prefix,
                'scopes' => $apiKey->scopes,
                'effective_access' => $this->effectiveAccess->forKey($apiKey),
                'is_active' => $apiKey->isActive(),
                'expires_at' => $apiKey->expires_at->toIso8601String(),
                'last_used_at' => $apiKey->last_used_at?->toIso8601String(),
                'last_used_ip' => $apiKey->last_used_ip,
                'previous_key_valid_until' => $apiKey->previous_key_valid_until?->toIso8601String(),
                'revoked_at' => $apiKey->revoked_at?->toIso8601String(),
                'created_at' => $apiKey->created_at?->toIso8601String(),
                'organisation_id' => $apiKey->organisation_id,
            ]);

        $issuedAt = CarbonImmutable::now();
        $organisations = $this->perimeter
            ->organisations($actor, 'manage', shouldIncludeInstance: false)
            ->orderBy('name')
            ->get(['id', 'name']);

        return Inertia::render('settings/api-keys', [
            'apiKeys' => $apiKeys,
            'search' => $search,
            'perimeter' => $perimeter,
            'hasInstanceAccess' => $hasInstanceAccess,
            'hasApiKeys' => $apiKeys->total() > 0 || ($search !== '' && $keys->exists()),
            'organisations' => $organisations,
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

        return to_route(
            ApiKeyManagementAreaEnum::Account->value,
            ApiKeyManagementAreaEnum::perimeterQuery($issuedApiKey->apiKey->organisation_id),
        );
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

        return to_route(
            ApiKeyManagementAreaEnum::Account->value,
            ApiKeyManagementAreaEnum::perimeterQuery($apiKey->organisation_id),
        );
    }

    private function resolvedPerimeter(Request $request, bool $hasInstanceAccess): string
    {
        if (! $hasInstanceAccess) {
            return self::PERIMETER_ORGANISATION;
        }

        $perimeter = $request->string('perimeter')->toString();

        return match ($perimeter) {
            self::PERIMETER_INSTALLATION, self::PERIMETER_ORGANISATION => $perimeter,
            default => self::PERIMETER_ALL,
        };
    }
}
