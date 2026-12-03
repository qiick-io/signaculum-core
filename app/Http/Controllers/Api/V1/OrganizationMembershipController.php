<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\AddOrganizationMemberAction;
use App\Actions\RemoveOrganizationMemberAction;
use App\Actions\UpdateOrganizationMemberRolesAction;
use App\Enums\OrganizationRoleEnum;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\OrganizationMembershipResource;
use App\Models\Organization;
use App\Models\OrganizationMembership;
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
final class OrganizationMembershipController extends Controller
{
    public function index(Organization $organization): AnonymousResourceCollection
    {
        Gate::authorize('view', $organization);

        $memberships = OrganizationMembership::query()
            ->with('user')
            ->where('organization_id', $organization->getKey())
            ->orderBy('id')
            ->get();

        return OrganizationMembershipResource::collection($memberships);
    }

    public function store(
        Request $request,
        Organization $organization,
        AddOrganizationMemberAction $addOrganizationMemberAction,
    ): JsonResponse {
        Gate::authorize('manageMembers', $organization);

        $validated = $request->validate([
            'user_id' => ['required', 'string', 'uuid'],
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['required', 'string', Rule::in(OrganizationRoleEnum::values())],
        ]);

        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        $member = app(OrganisationPerimeterService::class)->visibleUsers($actor, 'manage')
            ->where('subject', $validated['user_id'])->firstOrFail();

        /** @var list<string> $roles */
        $roles = array_values(array_unique($validated['roles']));

        $membership = $addOrganizationMemberAction->execute($organization, $member, $roles);
        $membership->load('user');

        return (new OrganizationMembershipResource($membership))
            ->response()
            ->setStatusCode(201);
    }

    public function update(
        Request $request,
        Organization $organization,
        string $userId,
        UpdateOrganizationMemberRolesAction $updateOrganizationMemberRolesAction,
    ): OrganizationMembershipResource {
        Gate::authorize('manageMembers', $organization);

        $validated = $request->validate([
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['required', 'string', Rule::in(OrganizationRoleEnum::values())],
        ]);

        $member = $this->memberBySubject($organization, $userId);

        /** @var list<string> $roles */
        $roles = array_values(array_unique($validated['roles']));

        $membership = $updateOrganizationMemberRolesAction->execute($organization, $member, $roles);
        $membership->load('user');

        return new OrganizationMembershipResource($membership);
    }

    public function destroy(
        Organization $organization,
        string $userId,
        RemoveOrganizationMemberAction $removeOrganizationMemberAction,
    ): JsonResponse {
        Gate::authorize('manageMembers', $organization);

        $member = $this->memberBySubject($organization, $userId);

        $removeOrganizationMemberAction->execute($organization, $member);

        return response()->json(null, 204);
    }

    /**
     * Resolve a member by OIDC subject, or 404 without querying a typed uuid column.
     *
     * @throws NotFoundHttpException
     */
    private function memberBySubject(Organization $organization, string $subject): User
    {
        if (! Str::isUuid($subject)) {
            abort(404);
        }

        return $organization->users()->where('subject', $subject)->firstOrFail();
    }
}
