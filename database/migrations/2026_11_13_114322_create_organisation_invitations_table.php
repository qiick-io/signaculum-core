<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pending organisation membership invitations (email + hashed token + roles).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organisation_invitations', function (Blueprint $table) {
            $table->id();
            // Names the invitation in the activity log.
            $table->uuid('public_id')->unique();
            $table->foreignUuid('organisation_id')->constrained('organisations')->cascadeOnDelete();
            $table->string('email');
            $table->json('roles');
            $table->string('token_hash', 255);
            $table->string('hash_algorithm', 64)->default('sha256');
            $table->unsignedSmallInteger('schema_version')->default(1);
            $table->text('delivery_secret')->nullable();
            $table->string('delivery_encryption', 64)->nullable();
            $table->unique(['hash_algorithm', 'schema_version', 'token_hash'], 'invitation_token_digest_unique');
            $table->foreignId('invited_by_user_id')->index()->constrained('users')->cascadeOnDelete();
            $table->dateTime('expires_at');
            $table->dateTime('accepted_at')->nullable();
            // The proof that activity about this invitation is about that account.
            $table->foreignId('accepted_by_user_id')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();

            $table->index(['organisation_id', 'email']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organisation_invitations');
    }
};
