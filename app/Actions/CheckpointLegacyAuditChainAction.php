<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\ActivityEventEnum;
use DomainException;
use Illuminate\Config\Repository;
use Illuminate\Database\Query\Builder;
use Qiick\Audit\Models\Activity;
use Qiick\Audit\Services\ActivityChainService;
use Qiick\Audit\Services\ActivityHashService;

/** Rebuilds verified beta seals under the RC signing key during an offline upgrade. */
final readonly class CheckpointLegacyAuditChainAction
{
    private const string LEGACY_FORMAT = 'sha256:v1:%';

    public function __construct(private ActivityChainService $chain, private Repository $config) {}

    public function execute(): bool
    {
        $activity = Activity::newConfiguredModel();
        $connection = $activity->getConnection();

        return $connection->transaction(function () use ($activity, $connection): bool {
            $rows = $connection->table($activity->getTable())->useWritePdo();
            $legacy = (clone $rows)->whereLike('content_hash', self::LEGACY_FORMAT);

            if ((clone $rows)->where('is_erasure_record', true)->where(fn (Builder $query) => $query
                ->whereNull('personal_digest')->orWhereLike('personal_digest', self::LEGACY_FORMAT))->exists()) {
                throw new DomainException('Audit history contains beta erasure proofs. Preserve the existing ledger and arrange a verified transition before upgrading.');
            }

            if ((clone $legacy)->orderBy('id')->lockForUpdate()->first(['id']) === null) {
                return false;
            }

            if ((clone $rows)->where(fn (Builder $query) => $query
                ->whereNotNull('anonymised_at')
                ->orWhere('is_erasure_record', true)
                ->orWhereNotLike('content_hash', self::LEGACY_FORMAT))->exists()) {
                throw new DomainException('Audit history contains erasure evidence or mixed seal formats. Preserve the existing ledger and arrange a verified transition before upgrading.');
            }

            if ($this->config->get('audit.chain.keyed', true) !== true) {
                throw new DomainException('Keyed audit sealing must be enabled before upgrading a legacy chain.');
            }

            ActivityHashService::fromConfig($this->config);

            // Read-only validation of the old SHA-256 evidence. The application and
            // all writers keep the RC keyring and never use this local configuration.
            $legacyVerification = clone $this->config;
            $legacyVerification->set('audit.chain.keyed', false);
            $verification = $this->chain->verify($legacyVerification);

            if ($verification['breaks'] !== []) {
                throw new DomainException('Legacy audit verification failed. Run audit:verify on the previous build and investigate before upgrading.');
            }

            $heads = [];

            foreach ((clone $legacy)->distinct()->pluck('chain_key') as $chainKey) {
                $head = (clone $legacy)->where('chain_key', $chainKey)->orderByDesc('chain_position')
                    ->first(['public_id', 'content_hash', 'chain_position']);
                $heads[] = ['organisation_id' => $chainKey, 'head' => $head];
            }

            // The checkpoint must survive even when application activity logging is buffered.
            $activity->setAttribute('schema_version', Activity::currentSchemaVersion())->fill([
                'log_name' => 'audit',
                'event' => ActivityEventEnum::LegacyAuditChainCheckpoint->value,
                'description' => 'Verified legacy audit chain heads before keyed sealing',
                'properties' => collect([
                    'heads' => $heads,
                    'verified_rows' => $verification['verified'],
                    'retention_gaps' => $verification['gaps'],
                ]),
            ])->save();

            $legacy->update([
                'content_hash' => null,
                'previous_hash' => null,
                'chain_position' => null,
                'previous_created_at' => null,
                'personal_digest' => null,
                'personal_salt' => null,
            ]);

            return true;
        }, attempts: 3);
    }
}
