<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\CreateOrganisationAction;
use App\Actions\DeleteOrganisationAction;
use App\Actions\UpdateOrganisationAction;
use App\Http\Requests\Concerns\ValidatesListPerPageTrait;
use App\Http\Requests\Concerns\ValidatesSearchQueryTrait;
use App\Http\Requests\Organisations\StoreOrganisationRequest;
use App\Http\Requests\Organisations\UpdateOrganisationRequest;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use App\Models\User;
use App\Services\Access\OrganisationPerimeterService;
use App\Support\InertiaFlashToast;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Organisations the signed-in user belongs to (or all for instance admins).
 */
final class OrganisationController extends Controller
{
    use ValidatesListPerPageTrait;
    use ValidatesSearchQueryTrait;

    public function index(Request $request, OrganisationPerimeterService $perimeter): Response
    {
        Gate::authorize('viewAny', Organisation::class);

        /** @var User $user */
        $user = $request->user();

        $search = $this->validatedSearch($request);
        $organisations = $perimeter->organisations($user)
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $matches) => $matches
                ->whereLike('name', "%{$search}%")
                ->orWhereLike('slug', "%{$search}%")))
            ->orderBy('name')->orderBy('id')
            ->paginate($this->validatedListPerPage($request), ['id', 'name', 'slug'])
            ->withQueryString();

        return Inertia::render('organisations/index', [
            'organisations' => $organisations,
            'editableOrganisationIds' => $perimeter->organisations($user, 'manage')
                ->whereKey($organisations->pluck('id'))->pluck('organisations.id'),
            'search' => $search,
        ]);
    }

    public function store(StoreOrganisationRequest $request, CreateOrganisationAction $createOrganisationAction): RedirectResponse
    {
        Gate::authorize('create', Organisation::class);

        /** @var User $user */
        $user = $request->user();
        $organisation = $createOrganisationAction->execute($request->toData(), $user);

        InertiaFlashToast::flash('success', __('Organisation created.'));

        return to_route('organisations.show', $organisation);
    }

    public function show(Request $request, Organisation $organisation): Response
    {
        Gate::authorize('view', $organisation);

        $search = $this->validatedSearch($request);
        $members = $organisation->memberships()->with('user:id,first_name,last_name,email')
            ->when($search !== '', fn (Builder $query) => $query->whereIn('user_id', User::query()->matchingSearch($search)->select('id')))
            ->orderBy('id')->paginate($this->validatedListPerPage($request))->withQueryString();

        return Inertia::render('organisations/show', [
            'organisation' => [
                'id' => $organisation->id,
                'name' => $organisation->name,
                'slug' => $organisation->slug,
            ],
            'members' => $members->through(function (OrganisationMembership $membership): array {
                $member = $membership->user;

                return [
                    'user_id' => $membership->user_id,
                    'name' => $member === null ? '' : trim("{$member->first_name} {$member->last_name}"),
                    'email' => $member?->email,
                    'roles' => $membership->roles,
                ];
            }),
            'can' => [
                'manageMembers' => $request->user()?->can('manageMembers', $organisation) ?? false,
            ],
            'search' => $search,
            'view' => 'members',
        ]);
    }

    public function update(
        UpdateOrganisationRequest $request,
        Organisation $organisation,
        UpdateOrganisationAction $updateOrganisationAction,
    ): RedirectResponse {
        $updateOrganisationAction->execute($organisation, $request->toData(), $request->user());

        InertiaFlashToast::flash('success', __('Organisation updated.'));

        return to_route('organisations.settings', $organisation);
    }

    public function destroy(Organisation $organisation, DeleteOrganisationAction $deleteOrganisationAction): RedirectResponse
    {
        Gate::authorize('delete', $organisation);

        $deleteOrganisationAction->execute($organisation);

        InertiaFlashToast::flash('success', __('Organisation deleted.'));

        return to_route('organisations.index');
    }
}
