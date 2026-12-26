<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;

/** Commits the Outbound cutover record only after the rewritten rows pass the strict deploy check. */
#[Signature('signaculum:upgrade-outbound {--convert-legacy : Convert trusted rc.5 ciphertext during the first cutover} {--dry-run : Verify the eligible conversion without updating rows}')]
#[Description('Verify outbound webhook encryption and record the first successful cutover')]
final class UpgradeOutboundEncryptionCommand extends Command
{
    private const int ROW_BOUND_ENVELOPE_VERSION = 2;

    private const string LEGACY_ENCRYPTION_CONFIG = 'outbound.encryption.should_accept_legacy';

    public function handle(ConnectionInterface $connection): int
    {
        if (config(self::LEGACY_ENCRYPTION_CONFIG) === true) {
            $this->error('Remove OUTBOUND_ACCEPT_LEGACY_ENCRYPTION and clear the configuration cache before upgrading. See UPGRADING.md.');

            return self::FAILURE;
        }

        $isDryRun = $this->option('dry-run') === true;
        $transactionLevel = $connection->transactionLevel();
        $connection->beginTransaction();

        try {
            // The unique insert serializes competing upgrades before any can enable legacy reads.
            $isFirstCutover = $connection->table('outbound_encryption_cutovers')->insertOrIgnore([
                'version' => self::ROW_BOUND_ENVELOPE_VERSION,
            ]) === 1;
            $shouldConvertLegacy = $isFirstCutover && $this->option('convert-legacy') === true;

            if ($shouldConvertLegacy) {
                $conversionCode = $this->convertLegacyEncryption($isDryRun);

                if ($conversionCode !== self::SUCCESS || $isDryRun) {
                    return $conversionCode;
                }
            }

            $this->components->info('Checking outbound webhooks…');
            $checkCode = $this->call('outbound:check');

            if ($checkCode !== self::SUCCESS) {
                return $checkCode;
            }

            if (! $shouldConvertLegacy) {
                // Preserve APP_KEY rotation for row-bound ciphertext after the legacy cutover.
                $reencryptionCode = $this->call('outbound:reencrypt', ['--dry-run' => $isDryRun]);

                if ($reencryptionCode !== self::SUCCESS) {
                    return $reencryptionCode;
                }
            }

            if (! $isDryRun) {
                $connection->commit();
            }

            return self::SUCCESS;
        } finally {
            if ($connection->transactionLevel() > $transactionLevel) {
                $connection->rollBack();
            }
        }
    }

    /** Restricts unbound ciphertext reads to the explicitly authorized package command. */
    private function convertLegacyEncryption(bool $isDryRun): int
    {
        config([self::LEGACY_ENCRYPTION_CONFIG => true]);

        try {
            return $this->call('outbound:reencrypt', ['--dry-run' => $isDryRun]);
        } finally {
            config([self::LEGACY_ENCRYPTION_CONFIG => false]);
        }
    }
}
