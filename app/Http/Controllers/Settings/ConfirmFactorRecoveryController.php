<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Requests\Settings\ConfirmFactorRecoveryRequest;
use Illuminate\Http\JsonResponse;
use Qiick\Access\StepUp\StepUpService;

final class ConfirmFactorRecoveryController
{
    public function __invoke(ConfirmFactorRecoveryRequest $request, StepUpService $stepUp): JsonResponse
    {
        $confirmation = $stepUp->confirmFactorRecovery($request, $request->string('context')->toString(), $request->string('code')->toString());

        abort_if($confirmation->status !== 200, $confirmation->status);

        return response()->json($confirmation->body, headers: ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }
}
