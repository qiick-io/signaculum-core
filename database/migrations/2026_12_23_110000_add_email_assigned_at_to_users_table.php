<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When the account got its current email. Failed sign-ins name an email and no account, so the
 * personal data export needs it to leave out attempts from when the address was someone else's.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dateTime('email_assigned_at')->nullable();
        });

        // Unknown for existing accounts: only attempts from now on are certainly about them.
        DB::table('users')->whereNull('deleted_at')->update(['email_assigned_at' => now('UTC')]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('email_assigned_at');
        });
    }
};
