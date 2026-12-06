<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\AddOrganisationMemberAction;
use App\Actions\RemoveOrganisationMemberAction;
use App\Actions\UpdateOrganisationMemberRolesAction;
use App\Exceptions\LastOrganisationOwnerException;
use App\Http\Requests\Organisations\StoreOrganisationMemberRequest;
use App\Http\Requests\Organisations\UpdateOrganisationMemberRequest;
use App\Models\Organisation;
use App\Models\User;
use App\Services\Access\OrganisationPerimeterService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * Organisation members: add, update roles, remove (never the last owner).
 */
final class OrganisationMemberController extends Controller
{
    public function store(
        StoreOrganisationMemberRequest $request,
        Organisation $organisation,
        AddOrganisationMemberAction $addOrganisationMemberAction,
    ): RedirectResponse {
        /** @var User $actor */
        $actor = $request->user();
        $user = app(OrganisationPerimeterService::class)->visibleUsers($actor, 'manage')->whereKey($request->integer('user_id'))->firstOrFail();

        $addOrganisationMemberAction->execute($organisation, $user, $request->roles());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Member added.')]);

        return to_route('organisations.show', $organisation);
    }

    public function update(
        UpdateOrganisationMemberRequest $request,
        Organisation $organisation,
        User $user,
        UpdateOrganisationMemberRolesAction $updateOrganisationMemberRolesAction,
    ): RedirectResponse {
        try {
            $updateOrganisationMemberRolesAction->execute($organisation, $user, $request->roles());
        } catch (LastOrganisationOwnerException) {
            return back()->withErrors(['roles' => __('An organisation must keep at least one owner.')]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Member roles updated.')]);

        return to_route('organisations.show', $organisation);
    }

    public function destroy(
        Organisation $organisation,
        User $user,
        RemoveOrganisationMemberAction $removeOrganisationMemberAction,
    ): RedirectResponse {
        Gate::authorize('manageMembers', $organisation);

        try {
            $removeOrganisationMemberAction->execute($organisation, $user);
        } catch (LastOrganisationOwnerException) {
            return back()->withErrors(['member' => __('An organisation must keep at least one owner.')]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Member removed.')]);

        return to_route('organisations.show', $organisation);
    }
}
