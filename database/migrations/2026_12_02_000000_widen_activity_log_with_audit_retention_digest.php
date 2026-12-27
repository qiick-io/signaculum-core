<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Qiick\Audit\Models\Activity;

/**
 * qiick/laravel-audit 1.0.0-rc.14 writes `activity_log.retention_digest` with every entry, but its
 * own migration is dated 2026-12-27. The installation access migration that follows logs activity,
 * so a new database needs the column first. Only the column is added here: the package migration
 * skips an existing column, then creates `audit_chain_evidence` and backfills it exactly once.
 */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return Activity::newConfiguredModel()->getConnectionName();
    }

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());
        $activityTable = Activity::newConfiguredModel()->getTable();

        if (! $schema->hasColumn($activityTable, 'retention_digest')) {
            $schema->table($activityTable, fn (Blueprint $table) => $table->string('retention_digest', 255)->nullable());
        }
    }

    /** Leaves the column: the package migration keeps its audit columns on rollback too. */
    public function down(): void {}
};
