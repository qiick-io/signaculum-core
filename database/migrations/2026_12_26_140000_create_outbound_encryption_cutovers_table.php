<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Keeps the legacy conversion closed after the database passes its first strict Outbound check. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outbound_encryption_cutovers', function (Blueprint $table): void {
            $table->unsignedSmallInteger('version')->primary();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outbound_encryption_cutovers');
    }
};
