<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Upgrade\LegacyMcpOAuthEnvironmentService;
use App\Services\Upgrade\UpgradeCacheWorkflow;
use App\Traits\EnsuresFreshConfigurationForUpgradeTrait;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Console\OutputStyle;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Process\Exception\ProcessSignaledException;

/**
 * Post-update steps for a tree that already has the new code and its dependencies.
 *
 * Does not run Composer or npm. `--sync-upstream` is opt-in and can overwrite
 * local files with a tag from the official repository. A build-time config cache
 * is cleared before any step and never rebuilt here (fleet convention F35).
 * Concurrent runs take one cache lock so MySQL migrations cannot deadlock each other.
 * The lock is taken only after F35 clears a stale configuration cache, so the lock
 * store and table come from the files this process is about to migrate against.
 * `--sync-upstream` fetch and merge run only after that lock is held.
 * Preview and confirmation stay on the operator terminal: the silent F35 worker
 * neither relays output nor reads stdin. After a merge, a cache worker re-runs
 * without --sync-upstream so migrate boots from the merged release files.
 * That migrate worker inherits the upgrade lock and never relays stdio (F35).
 */
#[Signature('signaculum:upgrade {--force : Allow production and a dirty git working tree} {--no-migrate : Skip migrations} {--convert-legacy-outbound : Convert trusted rc.5 webhook ciphertext during the first cutover} {--sync-upstream= : Merge a release tag from the official repository} {--dry-run : With --sync-upstream, list files and do not merge} {--yes : Skip the confirmation before merging upstream}')]
#[Description('Migrate, check packages and restart queues after an update')]
final class UpgradeCommand extends Command
{
    use EnsuresFreshConfigurationForUpgradeTrait;

    public const string UPSTREAM_REMOTE = 'upstream';

    public const string UPSTREAM_URL = 'https://github.com/qiick-io/signaculum-core.git';

    /** Cache lock shared by every upgrade process on this installation. */
    public const string LOCK_NAME = 'signaculum:upgrade';

    /** Longer than a slow migrate on a populated instance; expires if the process is killed. */
    public const int LOCK_SECONDS = 3600;

    /** Verifying every chain of a large audit log can take minutes; Laravel's 60-second default is too short. */
    public const int AUDIT_VERIFY_TIMEOUT_SECONDS = 1800;

    /** The exit code of `audit:verify` (laravel-audit 1.0.0-rc.17) when the chains verify but an initialisation awaits review. */
    public const int AUDIT_PENDING_INITIALISATION = 2;

    /** Brief wait so a finishing upgrade can release the lock before the next run starts. */
    public const int LOCK_WAIT_SECONDS = 5;

    /** Owner token passed to the post-merge worker so the lock stays held across both phases. */
    public const string LOCK_OWNER_ENVIRONMENT_VARIABLE = 'SIGNACULUM_UPGRADE_LOCK_OWNER';

    private ?Lock $upgradeLock = null;

    public function handle(): int
    {
        $force = (bool) $this->option('force');
        $syncTag = $this->normalizedSyncTag();
        $isDryRun = (bool) $this->option('dry-run');

        if ($isDryRun && $syncTag === null) {
            $this->components->error('--dry-run requires --sync-upstream=vX.Y.Z.');

            return self::FAILURE;
        }

        if ($this->syncFlagPresentWithoutTag()) {
            $this->components->error('Pass a release tag: --sync-upstream=vX.Y.Z');

            return self::FAILURE;
        }

        if (app()->environment('production') && ! $force) {
            $this->components->error('Refusing to run in production without --force.');

            return self::FAILURE;
        }

        if ($syncTag === null && ! $force && $this->gitTreeIsDirty()) {
            $this->components->error('Git working tree is dirty. Commit or stash changes, or pass --force.');

            return self::FAILURE;
        }

        // A cached parent must not send --sync-upstream into the silent F35 worker:
        // that child drops the file list and cannot read a confirmation from stdin.
        if (
            $syncTag !== null
            && $this->laravel->configurationIsCached()
            && ! UpgradeCacheWorkflow::isCacheWorker()
        ) {
            $cachedConfigurationPath = $this->laravel->getCachedConfigPath();
            $targetEnvironment = $this->targetEnvironmentForUpgrade();

            if (! $this->clearConfigurationCacheForUpgrade($cachedConfigurationPath, $targetEnvironment)) {
                return self::FAILURE;
            }

            $this->warn('The configuration was cached at the start of this upgrade: cleared it and continuing in a fresh process.');

            return $this->runInteractiveUpgradeWithUpstreamSync($targetEnvironment, $syncTag);
        }

        // F35: clear a stale cache (and re-run in a fresh process) before reading cache.default
        // for the lock. A parent that booted from cache returns the worker's exit code here.
        if (($exitCode = $this->beginUpgradeWithFreshConfiguration()) !== null) {
            return $exitCode;
        }

        if (! $this->waitForUpgradeLock()) {
            return self::FAILURE;
        }

        try {
            if ($syncTag !== null) {
                $syncExitCode = $this->syncFromUpstream($syncTag, $isDryRun, $force);

                if ($syncExitCode !== self::SUCCESS) {
                    return $syncExitCode;
                }

                if ($isDryRun) {
                    return self::SUCCESS;
                }

                // This worker booted from the files that existed before the merge.
                // A fresh process loads the merged release, including provider boot.
                // The lock stays held until that worker finishes.
                if (UpgradeCacheWorkflow::isCacheWorker()) {
                    return $this->runUpgradeFromMergedConfiguration($this->targetEnvironmentForUpgrade());
                }
            }

            // api-keys:check only warns about a store that counts per process.
            if ($this->laravel->isProduction() && ! $this->isSharedCacheStore(config('api-keys.cache_store') ?? config('cache.default') ?? 'null')) {
                $this->components->error('The API key quotas use a cache store that is not defined or not shared between processes, so they do not hold. Unset API_KEYS_CACHE_STORE to use CACHE_STORE, and set the store that applies to database or redis.');

                return self::FAILURE;
            }

            $this->components->warn('signaculum:upgrade does not run Composer or npm.');
            $this->line('After the new code is in place: composer install --no-dev --optimize-autoloader && npm ci && npm run build');
            $this->newLine();

            if (! $this->option('no-migrate')) {
                $this->components->info('Running migrations…');
                $code = $this->call('migrate', ['--force' => true]);

                if ($code !== self::SUCCESS) {
                    return $code;
                }
            }

            $this->components->info('Syncing permissions…');
            $syncCode = $this->call('signaculum:sync-permissions');

            if ($syncCode !== self::SUCCESS) {
                return $syncCode;
            }

            $outboundCode = $this->call('signaculum:upgrade-outbound', [
                '--convert-legacy' => $this->option('convert-legacy-outbound'),
            ]);

            if ($outboundCode !== self::SUCCESS) {
                return $outboundCode;
            }

            // F2: qiick/laravel-access checks its config, the permission resolver and its tables,
            // and lists accounts holding super-admin with another role (no bypass since beta.3).
            $this->components->info('Checking access…');
            $accessCode = $this->call('access:check');

            if ($accessCode !== self::SUCCESS) {
                return $accessCode;
            }

            $versionCode = $this->runVersionSteps();

            if ($versionCode !== self::SUCCESS) {
                return $versionCode;
            }

            $this->components->info('Checking API keys…');
            $checkCode = $this->call('api-keys:check');

            if ($checkCode !== self::SUCCESS) {
                return $checkCode;
            }

            $this->components->info('Clearing caches…');
            $this->call('optimize:clear');

            $this->components->info('Restarting queue workers…');
            $this->call('queue:restart');

            $this->newLine();
            $this->components->info('Upgrade complete.');

            return self::SUCCESS;
        } finally {
            $this->upgradeLock?->release();
            $this->upgradeLock = null;
        }
    }

    /**
     * Take the upgrade lock when the default cache store exists.
     *
     * A missing store is left for the later quota check, which already fails closed.
     */
    private function waitForUpgradeLock(): bool
    {
        $defaultStore = config('cache.default');
        $definedStores = config('cache.stores', []);

        if (! is_string($defaultStore) || ! is_array($definedStores) || ! array_key_exists($defaultStore, $definedStores)) {
            return true;
        }

        $restoredOwner = $this->upgradeLockOwnerFromEnvironment();

        if ($restoredOwner !== null) {
            $upgradeLock = Cache::restoreLock(self::LOCK_NAME, $restoredOwner);

            if (! method_exists($upgradeLock, 'isOwnedByCurrentProcess') || ! $upgradeLock->isOwnedByCurrentProcess()) {
                $this->components->error('Could not restore the upgrade lock for the post-merge worker.');

                return false;
            }

            $this->upgradeLock = $upgradeLock;

            return true;
        }

        $upgradeLock = Cache::lock(self::LOCK_NAME, self::LOCK_SECONDS);

        try {
            $upgradeLock->block(self::LOCK_WAIT_SECONDS);
        } catch (LockTimeoutException) {
            $this->components->error('Another signaculum:upgrade is already running. Wait for it to finish, then retry.');

            return false;
        }

        $this->upgradeLock = $upgradeLock;

        return true;
    }

    /**
     * Owner token inherited from the merge process, if this is the post-merge worker.
     */
    private function upgradeLockOwnerFromEnvironment(): ?string
    {
        $owner = $_ENV[self::LOCK_OWNER_ENVIRONMENT_VARIABLE]
            ?? $_SERVER[self::LOCK_OWNER_ENVIRONMENT_VARIABLE]
            ?? getenv(self::LOCK_OWNER_ENVIRONMENT_VARIABLE);

        return is_string($owner) && $owner !== '' ? $owner : null;
    }

    /**
     * Artisan name used by the fresh-process upgrade worker (F35).
     */
    protected function upgradeCommandName(): string
    {
        return 'signaculum:upgrade';
    }

    /**
     * Boolean options forwarded to the fresh-process upgrade worker (F35).
     * `--sync-upstream` is never forwarded to that silent worker: the parent already
     * applied it, or an interactive child applies it with the operator terminal.
     *
     * @return list<string>
     */
    protected function upgradeRerunOptionNames(): array
    {
        return ['force', 'no-migrate', 'convert-legacy-outbound'];
    }

    /**
     * Re-runs a cached-config upgrade that still has to preview or merge upstream.
     * Stdin and stdout stay attached so the file list and confirmation work.
     */
    private function runInteractiveUpgradeWithUpstreamSync(?string $targetEnvironment, string $syncTag): int
    {
        $command = [PHP_BINARY, 'artisan', $this->upgradeCommandName()];

        // Keep the parent's interaction mode: a piped yes must not merge when the
        // uncached command would decline under --no-interaction.
        if (! $this->input->isInteractive() || $this->input->hasParameterOption(['--no-interaction', '-n'], true)) {
            $command[] = '--no-interaction';
        }

        if ($targetEnvironment !== null && $targetEnvironment !== '') {
            $command[] = '--env='.$targetEnvironment;
        }

        foreach (['force', 'no-migrate', 'convert-legacy-outbound', 'yes', 'dry-run'] as $optionName) {
            if ($this->option($optionName)) {
                $command[] = '--'.$optionName;
            }
        }

        $command[] = '--sync-upstream='.$syncTag;

        $this->info('Running '.$this->upgradeCommandName().'…');

        $result = Process::path(base_path())
            ->forever()
            ->env(UpgradeCacheWorkflow::workerEnvironment($targetEnvironment))
            ->inheritStdio()
            ->run($command);
        $exitCode = UpgradeCacheWorkflow::preserveExitCode($result->exitCode() ?? self::FAILURE);
        $this->line($this->upgradeCommandName().' exited '.$exitCode.'.');

        return $exitCode;
    }

    /**
     * Re-runs upgrade after a cache worker merged upstream, without --sync-upstream.
     * The child boots from the merged files and inherits the held lock. F35 forbids
     * relaying that child's stdout or stderr.
     */
    private function runUpgradeFromMergedConfiguration(?string $targetEnvironment): int
    {
        $command = UpgradeCacheWorkflow::buildUpgradeCommand(
            PHP_BINARY,
            $this->upgradeCommandName(),
            $this->upgradeRerunOptionNames(),
            fn (string $option) => $this->option($option),
            $targetEnvironment,
        );

        $environment = UpgradeCacheWorkflow::workerEnvironment($targetEnvironment);

        if ($this->upgradeLock !== null) {
            $environment[self::LOCK_OWNER_ENVIRONMENT_VARIABLE] = $this->upgradeLock->owner();
        }

        $exitCode = $this->runChildArtisanStep(
            $this->upgradeCommandName(),
            $command,
            $environment,
        );

        return $exitCode === self::SUCCESS ? $this->reportAuditReviewAfterWorker($targetEnvironment) : $exitCode;
    }

    /**
     * Whether the store, and every store a failover can fall back to at any depth, keeps one count
     * for all processes.
     *
     * @param  list<string>  $parentStores  the failover stores that lead here; a cycle has no usable store
     */
    private function isSharedCacheStore(string $storeName, array $parentStores = []): bool
    {
        // Laravel provides the store named null without an entry in cache.stores.
        $driver = $storeName === 'null' ? 'null' : config("cache.stores.{$storeName}.driver");

        if ($driver !== 'failover') {
            // A store without a definition cannot be used either: Laravel refuses its name.
            return ! in_array($driver, ['array', 'null', null], true);
        }

        $parentStores[] = $storeName;

        return array_all(
            config()->array("cache.stores.{$storeName}.stores"),
            fn (string $memberStore): bool => ! in_array($memberStore, $parentStores, true) && $this->isSharedCacheStore($memberStore, $parentStores),
        );
    }

    private function runVersionSteps(): int
    {
        foreach (['audit:check', 'audit:seal', 'audit:verify', 'settings:check', 'settings:reencrypt', 'settings:verify', 'oidc:check'] as $command) {
            $result = $command === 'audit:verify' ? $this->verifyAudit() : $this->call($command);

            if ($result !== self::SUCCESS) {
                return $result;
            }
        }

        app(LegacyMcpOAuthEnvironmentService::class)->preserveOptOuts();

        return self::SUCCESS;
    }

    /**
     * Breaks fail the upgrade. Historical gaps from purges before laravel-audit 1.0.0-rc.14 and chain
     * evidence initialisations (laravel-audit 1.0.0-rc.17) only await a trusted review, so the upgrade
     * completes and prints that step instead.
     */
    private function verifyAudit(): int
    {
        $buffer = new BufferedOutput;
        // An OutputStyle of its own keeps the JSON out of this command's output.
        $code = $this->runCommand('audit:verify', ['--json' => true], new OutputStyle(new ArrayInput([]), $buffer));

        return $this->reportAuditVerification($code, $buffer->fetch()) ?? $this->call('audit:verify');
    }

    /**
     * F35 never relays a silent worker's output, so a fresh process reads the audit report again for
     * the review step. The report holds chain IDs, positions and counts only. A break fails the
     * upgrade, as it does in the worker; a missing report fails it too, because its state is unknown.
     */
    protected function reportAuditReviewAfterWorker(?string $targetEnvironment): int
    {
        try {
            $result = Process::path(base_path())->timeout(self::AUDIT_VERIFY_TIMEOUT_SECONDS)
                ->env([
                    ...UpgradeCacheWorkflow::workerEnvironment($targetEnvironment),
                    // Like the worker, read the configuration files: a cache built since then may name another database.
                    'APP_CONFIG_CACHE' => sys_get_temp_dir().'/signaculum-upgrade-no-config-cache-'.bin2hex(random_bytes(8)).'.php',
                ])
                ->run([PHP_BINARY, 'artisan', 'audit:verify', '--json']);
            $exitCode = $result->exitCode() ?? self::FAILURE;
            $code = $this->reportAuditVerification($exitCode, $result->output());
        } catch (ProcessTimedOutException) {
            $exitCode = 'timeout after '.self::AUDIT_VERIFY_TIMEOUT_SECONDS.' s';
            $code = null;
        } catch (ProcessSignaledException $signaled) {
            $exitCode = 'signal '.$signaled->getSignal();
            $code = null;
        }

        if ($code === null) {
            $this->components->error("The audit verification after the upgrade gave no usable report (exit {$exitCode}). Run php artisan audit:verify yourself and resolve what it reports before you restart the workers.");

            return self::FAILURE;
        }

        return $code;
    }

    /** Prints the package warnings, breaks and the review step; null when the report is unreadable or does not match the exit code. */
    private function reportAuditVerification(int $code, string $json): ?int
    {
        $report = json_decode($json, true);

        if (! is_array($report) || ! is_array($report['breaks'] ?? null) || ! is_array($report['reviews'] ?? null) || ! is_array($report['warnings'] ?? null)) {
            return null;
        }

        $hasFindings = $report['breaks'] !== [] || $report['reviews'] !== [];
        $pendingInitialisations = self::pendingAuditInitialisations($report['initialisations'] ?? []);

        // audit:verify exits 1 with findings, else 2 while an initialisation awaits review, else 0:
        // any other pairing is not a report to trust.
        $expectedCode = $hasFindings ? self::FAILURE : ($pendingInitialisations !== [] ? self::AUDIT_PENDING_INITIALISATION : self::SUCCESS);
        if ($code !== $expectedCode) {
            return null;
        }

        foreach ($report['warnings'] as $warning) {
            $this->components->warn('Audit: '.$warning);
        }

        foreach ($report['breaks'] as $chainName => $break) {
            $this->components->error("Audit chain {$chainName}: {$break}");
        }

        if ($report['breaks'] !== []) {
            return self::FAILURE;
        }

        if ($report['reviews'] !== []) {
            $this->reportHistoricalGaps($report['reviews']);
        }

        if ($pendingInitialisations !== []) {
            $this->reportPendingInitialisations($pendingInitialisations);
        }

        return self::SUCCESS;
    }

    /**
     * @param  mixed  $initialisations  the `initialisations` of the report, by chain
     * @return list<array{chain: string, organisation_id: ?string, sequence: int, created_at: string}>
     */
    private static function pendingAuditInitialisations(mixed $initialisations): array
    {
        $pending = [];

        foreach (is_array($initialisations) ? $initialisations : [] as $chainName => $records) {
            foreach (is_array($records) ? $records : [] as $record) {
                if (is_array($record) && ($record['is_acknowledged'] ?? null) === false) {
                    $pending[] = [
                        'chain' => (string) $chainName,
                        'organisation_id' => isset($record['organisation_id']) ? (string) $record['organisation_id'] : null,
                        'sequence' => (int) ($record['sequence'] ?? 0),
                        'created_at' => (string) ($record['created_at'] ?? ''),
                    ];
                }
            }
        }

        return $pending;
    }

    /** @param array<array-key, mixed> $reviews */
    private function reportHistoricalGaps(array $reviews): void
    {
        $this->components->warn('The audit log has historical gaps from purges before this release. They await review:');

        foreach ($reviews as $chainName => $gaps) {
            foreach ($gaps as $gap) {
                $this->components->bulletList(["chain {$chainName}: seal positions {$gap['first_position']}-{$gap['last_position']}"]);
            }

            $organisation = $chainName === 'instance' ? 'null' : var_export((string) $chainName, true);
            $firstPositions = implode(', ', array_map(static fn (array $gap): string => (string) (int) $gap['first_position'], $gaps));
            // The reason stays empty on purpose: the package refuses a blank reason, so nothing runs until the reviewer writes one.
            $this->line("  Qiick\\Audit\\Audit::acknowledgeHistoricalGaps({$organisation}, [{$firstPositions}], '', \$reviewer);");
        }

        $this->components->info('Compare each range with the backup or export taken before the upgrade. Then, in php artisan tinker, set $reviewer to the stored user who reviewed it, write the reason of the review between the empty quotes and run the call. Run php artisan audit:verify again afterwards. See docs/upgrade.md#historical-audit-gaps.');
    }

    /** @param list<array{chain: string, organisation_id: ?string, sequence: int, created_at: string}> $initialisations */
    private function reportPendingInitialisations(array $initialisations): void
    {
        $this->components->warn('The audit chain evidence was initialised. Each initialisation awaits review:');

        foreach ($initialisations as $initialisation) {
            $this->components->bulletList(["chain {$initialisation['chain']}: initialised at {$initialisation['created_at']} (sequence {$initialisation['sequence']})"]);
            $organisation = $initialisation['organisation_id'] === null ? 'null' : var_export($initialisation['organisation_id'], true);
            // Empty reason on purpose, as for the gaps: the package refuses it until the reviewer writes one.
            $this->line("  Qiick\\Audit\\Audit::acknowledgeChainInitialisation({$organisation}, {$initialisation['sequence']}, '', \$reviewer);");
        }

        $this->components->info('Acknowledge only initialisations dated at this upgrade, after you compared the chain with the backup or export taken before it. Any other one means the chain was signed again: treat it as an incident. Run php artisan audit:verify again afterwards. See docs/upgrade.md#audit-chain-initialisations.');
    }

    private function syncFromUpstream(string $tag, bool $isDryRun, bool $force): int
    {
        $this->components->warn('--sync-upstream may overwrite local files.');
        $this->newLine();

        if (! $this->isGitRepository()) {
            $this->components->error('Refusing --sync-upstream: not a git repository.');

            return self::FAILURE;
        }

        if ($this->gitTreeIsDirty() && ! $force) {
            $this->components->error('Git working tree is dirty. Commit or stash changes, or pass --force.');

            return self::FAILURE;
        }

        if (! $this->ensureUpstreamRemote()) {
            return self::FAILURE;
        }

        $fetch = $this->git(['fetch', '--tags', self::UPSTREAM_REMOTE]);

        if (! $fetch->successful()) {
            $this->components->error('git fetch failed: '.trim($fetch->errorOutput() !== '' ? $fetch->errorOutput() : $fetch->output()));

            return self::FAILURE;
        }

        $verify = $this->git(['rev-parse', '--verify', 'refs/tags/'.$tag]);

        if (! $verify->successful()) {
            $this->components->error("Tag not found after fetch: {$tag}.");

            return self::FAILURE;
        }

        $diff = $this->git(['diff', '--name-status', 'HEAD', $tag]);

        if (! $diff->successful()) {
            $this->components->error('Could not diff HEAD against '.$tag.'.');

            return self::FAILURE;
        }

        $lines = array_values(array_filter(array_map(trim(...), explode("\n", $diff->output()))));
        $count = count($lines);

        if ($count === 0) {
            $this->components->info("No file differences between HEAD and {$tag}.");
        } else {
            $this->components->info("{$count} file(s) differ from {$tag}:");

            foreach ($lines as $line) {
                $this->line('  '.$line);
            }
        }

        if ($isDryRun) {
            $this->newLine();
            $this->components->info('Dry-run only. No merge and no migrate.');

            return self::SUCCESS;
        }

        if ($count > 0 && ! $this->option('yes') && ! $this->confirm("{$count} files will change. Continue?", false)) {
            $this->components->warn('Aborted. Left the working tree untouched.');

            return self::FAILURE;
        }

        $merge = $this->git(['merge', '--no-edit', $tag]);

        if (! $merge->successful()) {
            $this->components->error('Merge failed. Resolve it before migrating.');
            $detail = trim($merge->errorOutput() !== '' ? $merge->errorOutput() : $merge->output());

            if ($detail !== '') {
                $this->line($detail);
            }

            return self::FAILURE;
        }

        $this->components->info('Synced tag '.$tag.' from '.self::UPSTREAM_REMOTE.'.');

        return self::SUCCESS;
    }

    private function ensureUpstreamRemote(): bool
    {
        $remotes = $this->git(['remote']);

        if (! $remotes->successful()) {
            $this->components->error('Could not list git remotes.');

            return false;
        }

        $names = array_filter(array_map(trim(...), explode("\n", $remotes->output())));

        if (in_array(self::UPSTREAM_REMOTE, $names, true)) {
            return true;
        }

        $this->line('Adding remote '.self::UPSTREAM_REMOTE.' → '.self::UPSTREAM_URL);
        $add = $this->git(['remote', 'add', self::UPSTREAM_REMOTE, self::UPSTREAM_URL]);

        if (! $add->successful()) {
            $this->components->error('Failed to add the upstream remote.');

            return false;
        }

        return true;
    }

    private function normalizedSyncTag(): ?string
    {
        $raw = $this->option('sync-upstream');

        if (! is_string($raw)) {
            return null;
        }

        $tag = trim($raw);

        return $tag === '' ? null : $tag;
    }

    private function syncFlagPresentWithoutTag(): bool
    {
        if ($this->normalizedSyncTag() !== null) {
            return false;
        }

        return $this->input->hasParameterOption('--sync-upstream', true);
    }

    private function isGitRepository(): bool
    {
        $result = $this->git(['rev-parse', '--is-inside-work-tree']);

        return $result->successful() && trim($result->output()) === 'true';
    }

    private function gitTreeIsDirty(): bool
    {
        if (! $this->isGitRepository()) {
            return false;
        }

        $result = $this->git(['status', '--porcelain']);

        return $result->successful() && trim($result->output()) !== '';
    }

    /**
     * @param  list<string>  $arguments
     */
    private function git(array $arguments): ProcessResult
    {
        return Process::path(base_path())->run(array_merge(['git'], $arguments));
    }
}
