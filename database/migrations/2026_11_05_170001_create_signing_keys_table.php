<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage signing keys before activation. A unique nullable flag allows one signing
 * key and any number of staged or retired public keys.
 */
return new class extends Migration
{
    public function up(): void
    {
        $connection = DB::connection();
        $collation = $connection instanceof MySqlConnection
            ? ($connection->isMaria() ? 'utf8mb4_nopad_bin' : 'utf8mb4_0900_bin')
            : null;

        Schema::create('signing_keys', function (Blueprint $table) use ($collation): void {
            $table->id();
            $kid = $table->string('kid', 191)->unique();
            if ($collation !== null) {
                $kid->collation($collation);
            }
            $table->string('kid_hash_algorithm', 64)->default('sha256');
            $table->string('algorithm', 64);
            $table->unsignedSmallInteger('schema_version')->default(1);
            $table->text('public_key');
            $table->text('private_key')->nullable();
            $table->boolean('is_active')->nullable()->unique();
            $table->dateTime('activated_at')->nullable();
            $table->dateTime('retired_at')->nullable()->index();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('signing_keys');
    }
};
