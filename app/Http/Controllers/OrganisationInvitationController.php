<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\InviteOrganisationMemberAction;
use App\Actions\ResendOrganisationInvitationAction;
use App\Actions\RevokeOrganisationInvitationAction;
use App\Http\Requests\Concerns\ValidatesListPerPageTrait;
use App\Http\Requests\Concerns\ValidatesSearchQueryTrait;
use App\Http\Requests\Organisations\StoreOrganisationInvitationRequest;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\User;
use App\Support\InertiaFlashToast;
use App\Support\LiteralSearch;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Organisation invitations view: list, create, resend and revoke.
 */
final class OrganisationInvitationController extends Controller
{
    use ValidatesListPerPageTrait;
    use ValidatesSearchQueryTrait;

    public function index(Request $request, Organisation $organisation): Response
    {
        Gate::authorize('view', $organisation);

        $search = $this->validatedSearch($request);
        $invitations = $organisation->invitations()
            ->whereNull('accepted_at')
            ->tap(fn (Builder $query) => LiteralSearch::apply($query, ['email'], $search))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($this->validatedListPerPage($request))
            ->withQueryString();

        return Inertia::render('organisations/invitations', [
            'organisation' => [
                'id' => $organisation->id,
                'name' => $organisation->name,
                'slug' => $organisation->slug,
            ],
            'invitations' => $invitations->through(fn (OrganisationInvitation $invitation): array => [
                'id' => $invitation->id,
                'email' => $invitation->email,
                'roles' => $invitation->roles,
                'expires_at' => $invitation->expires_at->toIso8601String(),
                'is_expired' => $invitation->isExpired(),
            ]),
            'search' => $search,
            'can' => [
                'manageMembers' => $request->user()?->can('manageMembers', $organisation) ?? false,
            ],
            'view' => 'invitations',
        ]);
    }

    public function store(
        StoreOrganisationInvitationRequest $request,
        Organisation $organisation,
        InviteOrganisationMemberAction $inviteOrganisationMemberAction,
    ): RedirectResponse {
        /** @var User $user */
        $user = $request->user();

        $inviteOrganisationMemberAction->execute(
            $organisation,
            (string) $request->validated('email'),
            $request->roles(),
            $user,
        );

        InertiaFlashToast::flash('success', __('Invitation sent.'));

        return to_route('organisations.invitations.index', $organisation);
    }

    public function destroy(
        Organisation $organisation,
        OrganisationInvitation $invitation,
        RevokeOrganisationInvitationAction $revokeOrganisationInvitationAction,
    ): RedirectResponse {
        Gate::authorize('manageMembers', $organisation);

        $revokeOrganisationInvitationAction->execute($organisation, $invitation);

        InertiaFlashToast::flash('success', __('Invitation revoked.'));

        return to_route('organisations.invitations.index', $organisation);
    }

    public function update(
        Request $request,
        Organisation $organisation,
        OrganisationInvitation $invitation,
        ResendOrganisationInvitationAction $resendOrganisationInvitationAction,
    ): RedirectResponse {
        Gate::authorize('manageMembers', $organisation);

        /** @var User $user */
        $user = $request->user();

        $resendOrganisationInvitationAction->execute($organisation, $invitation, $user);

        InertiaFlashToast::flash('success', __('Invitation resent.'));

        return to_route('organisations.invitations.index', $organisation);
    }
}
