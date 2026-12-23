<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Users table: every column of a Signaculum account, in one create_ migration before the
 * first stable release (#218). The earlier add_ migrations (subject, names, locale, 2FA,
 * status, lockout, LDAP) are folded in here; a database created by a beta is recreated.
 *
 * @see knowledge/decisions/2026-11-20-migrations-freeze-at-first-stable-release
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        Schema::create('users', function (Blueprint $table) use ($driver) {
            $table->id();
            // Opaque, never reassigned OpenID Connect subject (`sub`). Clients key their
            // identities on (iss, sub), so it must not leak the auto-increment id or ever change. NOT
            // NULL (users standard): a direct insert (LDAP sync, seed) cannot create a user without it.
            $table->uuid('subject')->unique();
            // First and last name, released as `given_name` / `family_name`; `name` is the
            // joined full name (User::name accessor), not a column.
            $table->string('first_name')->default('');
            $table->string('last_name')->nullable();
            // Users standard: stored lower-case and trimmed (NormalisesUserEmailTrait) and unique
            // case-insensitively: `_ci` collation on MySQL and MariaDB, NOCASE on SQLite, the
            // lower(email) index below on PostgreSQL.
            $emailColumn = $table->string('email')->unique();

            if ($driver === 'sqlite') {
                $emailColumn->collation('nocase');
            }
            // UI language, also released as the OIDC `locale` claim (profile scope).
            $table->string('locale', 10)->nullable();
            // Stable LDAP directory link for read-only sync (#77): the converted objectGUID /
            // entryUUID, null for a local-only account. Missing directory entries are
            // deactivated, never deleted.
            $table->string('ldap_guid')->nullable()->unique();
            $table->string('ldap_dn')->nullable();
            $table->string('username')->nullable()->unique();
            $table->dateTime('email_verified_at')->nullable();
            // When the account got its current email: failed sign-ins name an email and no account, so the
            // personal data export leaves out attempts from when the address was someone else's.
            $table->dateTime('email_assigned_at')->nullable();
            $table->boolean('is_active')->default(true);
            // Brute-force lockout: failed password logins and the moment the account unlocks.
            $table->unsignedInteger('failed_login_attempts')->default(0);
            $table->dateTime('locked_until')->nullable();
            // Nullable: LDAP-sourced accounts authenticate by bind, not a local hash (#187).
            $table->string('password')->nullable();
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->dateTime('two_factor_confirmed_at')->nullable();
            $table->string('timezone')->default('UTC');
            $table->dateTime('last_login_at')->nullable();
            $table->string('last_login_ip', 45)->nullable();
            $table->rememberToken();
            $table->softDeletesDatetime();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            // Serve the directory's default newest-first page without sorting active rows.
            $table->index(['deleted_at', 'created_at', 'id']);
        });

        if ($driver === 'pgsql') {
            DB::statement('CREATE UNIQUE INDEX users_email_lower_unique ON users (lower(email))');
        }

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->dateTime('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
            $table->index(['user_id', 'last_activity']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('users');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('sessions');
    }
};
