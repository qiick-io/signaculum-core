<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\HealthReadinessService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** Fail before serving traffic if authentication secrets are missing. */
#[Signature('signaculum:check')]
#[Description('Check the authentication secrets required before serving traffic')]
final class CheckCommand extends Command
{
    public function handle(HealthReadinessService $readiness): int
    {
        $isReady = true;

        foreach ($readiness->authenticationSecrets() as $name => $status) {
            if ($status === 'fail') {
                $this->error(sprintf('%s must be set to a secret of at least %d bytes.', $name, HealthReadinessService::MINIMUM_SECRET_BYTES));
                $isReady = false;
            }
        }

        if ($isReady) {
            $this->info('Authentication secrets are configured.');
        }

        return $isReady ? self::SUCCESS : self::FAILURE;
    }
}
