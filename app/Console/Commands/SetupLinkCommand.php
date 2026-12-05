<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\SetupTokenService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** Gives the server operator a one-time link to create the first browser owner. */
#[Signature('signaculum:setup-link')]
#[Description('Print a one-time link to create the first owner at /setup')]
final class SetupLinkCommand extends Command
{
    public function handle(SetupTokenService $setupTokens): int
    {
        $token = $setupTokens->issue();

        if ($token === null) {
            $this->error('The first-run wizard is closed because an account already exists.');

            return self::FAILURE;
        }

        $this->line(rtrim(config()->string('app.url'), '/').route('setup.show', absolute: false).'#token='.$token);
        $this->line('Open this link within one hour. It works once.');

        return self::SUCCESS;
    }
}
