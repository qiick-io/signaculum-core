<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Fortify\Contracts\RecoveryCodesGeneratedResponse;
use Laravel\Fortify\Http\Controllers\RecoveryCodeController;

/** Fortify's recovery-code endpoints also serve accounts with passkeys only. */
final class RecoveryCodesController extends RecoveryCodeController
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->hasRecoveryFactor(), 403);

        return response()->json($user->recoveryCodes(), headers: ['Cache-Control' => 'no-store']);
    }

    public function store(Request $request, GenerateNewRecoveryCodes $generate): RecoveryCodesGeneratedResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $user->getConnection()->transaction(function () use ($user, $generate): void {
            $live = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_unless($live->hasRecoveryFactor(), 403);
            $generate($live);
        });

        return app(RecoveryCodesGeneratedResponse::class);
    }
}
