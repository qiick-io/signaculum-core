<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * RFC 9126 PAR: store pushed authorization requests until single-use redeem.
 *
 * Named `signaculum_pushed_authorization_requests` so the standard
 * `oauth_pushed_authorization_requests` stays free for qiick/laravel-mcp-oauth
 * (decision 2026-11-22 standard names in base packages / #238).
 */
return new class extends Migration
{
    public function up(): void
    {
        $connection = DB::connection();
        $collation = $connection instanceof MySqlConnection
            ? ($connection->isMaria() ? 'utf8mb4_nopad_bin' : 'utf8mb4_0900_bin')
            : null;

        Schema::create('signaculum_pushed_authorization_requests', function (Blueprint $table) use ($collation): void {
            $table->uuid('id')->primary();
            $requestUri = $table->string('request_uri')->unique();
            if ($collation !== null) {
                $requestUri->collation($collation);
            }
            $table->foreignUuid('client_id')->index()->constrained('oauth_clients')->cascadeOnDelete();
            $table->json('parameters');
            $table->dateTime('expires_at');
            $table->dateTime('used_at')->nullable();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('signaculum_pushed_authorization_requests');
    }
};
