<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Requests\Settings\ConfirmFactorRecoveryRequest;
use App\Services\StepUp\FactorRecoveryService;
use Illuminate\Http\JsonResponse;

final class ConfirmFactorRecoveryController
{
    public function __invoke(ConfirmFactorRecoveryRequest $request, FactorRecoveryService $recovery): JsonResponse
    {
        $confirmation = $recovery->confirm($request, $request->string('context')->toString(), $request->string('code')->toString());

        return response()->json($confirmation, headers: ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }
}
