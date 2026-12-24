<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Concerns\ValidatesSearchQueryTrait;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\Access\OrganisationPerimeterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Returns a bounded set of active accounts in the group editor's management perimeter. */
final class GroupMemberOptionsController extends Controller
{
    use ValidatesSearchQueryTrait;

    private const int RESULT_LIMIT = 20;

    public function __invoke(Request $request, OrganisationPerimeterService $perimeter): JsonResponse
    {
        Gate::authorize('viewAny', UserGroup::class);

        $search = $this->validatedSearch($request);
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        $users = $perimeter->visibleUsers($actor, 'manage')
            ->where('is_active', true)
            ->matchingSearch($search)
            ->orderBy('first_name')->orderBy('last_name')->orderBy('id')
            ->paginate(self::RESULT_LIMIT, ['id', 'first_name', 'last_name', 'email'])
            ->through(static fn (User $user): array => [
                'id' => $user->id,
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'email' => $user->email,
            ]);

        return response()->json($users);
    }
}
