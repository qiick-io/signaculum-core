<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\AddOrganisationMemberAction;
use App\Actions\RemoveOrganisationMemberAction;
use App\Actions\UpdateOrganisationMemberRolesAction;
use App\Enums\OrganisationRoleEnum;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\OrganisationMembershipResource;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use App\Models\User;
use App\Services\Access\OrganisationPerimeterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Admin REST API: organisation memberships list/add/update/remove.
 *
 * Members are addressed by `users.subject` (uuid). Non-UUID input must fail closed as
 * 422 (body) or 404 (path) before the typed column is queried (#197 / PostgreSQL).
 */
final class OrganisationMembershipController extends Controller
{
    public function index(Organisation $organisation): AnonymousResourceCollection
    {
        Gate::authorize('view', $organisation);

        $memberships = OrganisationMembership::query()
            ->with('user')
            ->where('organisation_id', $organisation->getKey())
            ->orderBy('id')
            ->get();

        return OrganisationMembershipResource::collection($memberships);
    }

    public function store(
        Request $request,
        Organisation $organisation,
        AddOrganisationMemberAction $addOrganisationMemberAction,
    ): JsonResponse {
        Gate::authorize('manageMembers', $organisation);

        $validated = $request->validate([
            'user_id' => ['required', 'string', 'uuid'],
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['required', 'string', Rule::in(OrganisationRoleEnum::values())],
        ]);

        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        $member = app(OrganisationPerimeterService::class)->visibleUsers($actor, 'manage')
            ->where('subject', $validated['user_id'])->firstOrFail();

        /** @var list<string> $roles */
        $roles = array_values(array_unique($validated['roles']));

        $membership = $addOrganisationMemberAction->execute($organisation, $member, $roles, $actor);
        $membership->load('user');

        return (new OrganisationMembershipResource($membership))
            ->response()
            ->setStatusCode(201);
    }

    public function update(
        Request $request,
        Organisation $organisation,
        string $userId,
        UpdateOrganisationMemberRolesAction $updateOrganisationMemberRolesAction,
    ): OrganisationMembershipResource {
        Gate::authorize('manageMembers', $organisation);
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        $validated = $request->validate([
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['required', 'string', Rule::in(OrganisationRoleEnum::values())],
        ]);

        $member = $this->memberBySubject($organisation, $userId);

        /** @var list<string> $roles */
        $roles = array_values(array_unique($validated['roles']));

        $membership = $updateOrganisationMemberRolesAction->execute($organisation, $member, $roles, $actor);
        $membership->load('user');

        return new OrganisationMembershipResource($membership);
    }

    public function destroy(
        Request $request,
        Organisation $organisation,
        string $userId,
        RemoveOrganisationMemberAction $removeOrganisationMemberAction,
    ): JsonResponse {
        Gate::authorize('manageMembers', $organisation);
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        $member = $this->memberBySubject($organisation, $userId);

        $removeOrganisationMemberAction->execute($organisation, $member, $actor);

        return response()->json(null, 204);
    }

    /**
     * Resolve a member by OIDC subject, or 404 without querying a typed uuid column.
     *
     * @throws NotFoundHttpException
     */
    private function memberBySubject(Organisation $organisation, string $subject): User
    {
        if (! Str::isUuid($subject)) {
            abort(404);
        }

        return $organisation->users()->where('subject', $subject)->firstOrFail();
    }
}
