<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ldap_sync_seen_users', function (Blueprint $table): void {
            $table->uuid('run_id');
            $table->foreignId('user_id')->index()->constrained()->cascadeOnDelete();
            $table->dateTime('seen_at')->index();
            $table->primary(['run_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ldap_sync_seen_users');
    }
};
