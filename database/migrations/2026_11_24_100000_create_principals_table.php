<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Qiick\Access\Laravel\MigrationSettings;

/**
 * Based on Laravel Access's principals migration.
 * https://github.com/qiick-io/laravel-access/blob/e14745a9b5f119cc1115feb08640b5356083d5d3/database/migrations/principals/2026_11_24_100000_create_principals_table.php
 *
 * Signaculum owns the tenant FK and permits a single instance API ceiling alongside
 * ordinary organisation-bound ceilings. Both tenant and instance API keys use the same evaluator.
 */
return new class extends Migration
{
    public function up(): void
    {
        $usersTable = MigrationSettings::usersTable();
        $connection = Schema::getConnection();

        // MySQL's migrate:fresh drops tables but keeps views unless --drop-views is set.
        $connection->statement('DROP VIEW IF EXISTS organisation_membership_access');
        // The key is text on every engine: MariaDB's native uuid type refuses ''.
        $uuidAsText = static fn (string $column): string => match ($connection->getDriverName()) {
            'pgsql' => "{$column}::text",
            'mysql', 'mariadb' => "CAST({$column} AS CHAR(36))",
            default => $column,
        };
        // NO PAD keeps both letter case and trailing spaces significant.
        $caseExactCollation = match (true) {
            $connection instanceof MySqlConnection => $connection->isMaria() ? 'utf8mb4_nopad_bin' : 'utf8mb4_0900_bin',
            default => null,
        };

        Schema::create('principals', function (Blueprint $table) use ($usersTable, $uuidAsText, $caseExactCollation): void {
            $table->uuid('id')->primary();
            $table->string('type', 32);
            $table->foreignId('user_id')->nullable()->index()->constrained($usersTable)->restrictOnDelete();
            $table->foreignUuid('organisation_id')->nullable()->index()->constrained('organisations')->restrictOnDelete();
            $table->uuid('owner_principal_id')->nullable()->index();
            $table->string('name');
            $table->foreignId('created_by')->nullable()->index()->constrained($usersTable)->nullOnDelete();
            $table->dateTime('expires_at')->nullable()->index();
            $table->dateTime('deactivated_at')->nullable()->index();
            $table->string('deactivation_reason', 32)->nullable();
            $table->string('source', 16)->nullable();
            $table->uuid('source_connection_public_id')->nullable();
            $externalId = $table->string('external_id')->nullable();

            if ($caseExactCollation !== null) {
                $externalId->collation($caseExactCollation);
            }
            $table->json('metadata')->nullable();
            $table->datetimes();
            $table->string('organisation_key', 36)->storedAs("COALESCE({$uuidAsText('organisation_id')}, '')");
            $table->string('source_connection_key', 36)->storedAs("COALESCE({$uuidAsText('source_connection_public_id')}, '')");
            $table->string('instance_type', 32)->nullable()
                ->storedAs('CASE WHEN organisation_id IS NULL AND user_id IS NULL THEN type END');

            $table->index(['organisation_id', 'type']);
            $table->unique(['organisation_key', 'user_id'], 'principals_membership_unique');
            $table->unique(['organisation_key', 'source', 'source_connection_key', 'external_id'], 'principals_organisation_source_external_unique');

            $table->unique('instance_type', 'principals_instance_singleton');
        });

        // After the create: PostgreSQL needs the primary key before a self-reference.
        Schema::table('principals', function (Blueprint $table): void {
            $table->foreign('owner_principal_id')->references('id')->on('principals')->restrictOnDelete();
        });

        $rule = static fn (string $prefix): string => "({$prefix}organisation_id IS NOT NULL AND {$prefix}type <> 'instance_service')
            OR ({$prefix}organisation_id IS NULL AND {$prefix}user_id IS NULL AND {$prefix}owner_principal_id IS NULL
                AND {$prefix}type IN ('instance_service', 'ceiling'))";

        if ($connection->getDriverName() === 'sqlite') {
            foreach (['INSERT', 'UPDATE'] as $operation) {
                $connection->statement('CREATE TRIGGER principals_organisation_rule_'.strtolower($operation)
                    ." BEFORE {$operation} ON principals WHEN NOT (".$rule('NEW.')
                    .") BEGIN SELECT RAISE(ABORT, 'principal organisation rule violated'); END");
            }
        } else {
            $connection->statement('ALTER TABLE principals ADD CONSTRAINT principals_organisation_rule CHECK ('.$rule('').')');
        }

        Schema::table('oauth_clients', function (Blueprint $table): void {
            $table->foreign('principal_id')->references('id')->on('principals')->restrictOnDelete();
        });

        // The live witness checks the authoritative JSON roles even if a stale projected grant survives.
        $containsRole = static fn (string $role): string => match (DB::connection()->getDriverName()) {
            'pgsql' => "membership.roles::jsonb @> '[\"{$role}\"]'::jsonb",
            'mysql', 'mariadb' => "JSON_CONTAINS(membership.roles, '[\"{$role}\"]')",
            default => "EXISTS (SELECT 1 FROM json_each(membership.roles) WHERE value = '{$role}')",
        };
        $membershipPublicId = $uuidAsText('membership.public_id');
        $owner = $containsRole('owner');
        $admin = $containsRole('admin');

        DB::statement("CREATE VIEW organisation_membership_access AS
            SELECT membership.public_id, membership.organisation_id AS organisation_id,
                membership.access_revision AS revision, principals.id AS principal_id,
                CASE WHEN {$owner} THEN 3 WHEN {$admin} THEN 2 ELSE 1 END AS slot
            FROM organisation_user AS membership
            JOIN principals ON principals.organisation_id = membership.organisation_id
                AND principals.user_id = membership.user_id AND principals.type = 'user'
                AND principals.source = 'membership' AND principals.external_id = {$membershipPublicId}");
    }

    public function down(): void
    {
        DB::statement('DROP VIEW IF EXISTS organisation_membership_access');
        Schema::table('oauth_clients', function (Blueprint $table): void {
            $table->dropForeign(['principal_id']);
        });

        // SQLite checks restrictive self-references while dropping a populated
        // table. This explicit rollback drops the entire ownership relation.
        Schema::withoutForeignKeyConstraints(static fn () => Schema::dropIfExists('principals'));
    }
};
