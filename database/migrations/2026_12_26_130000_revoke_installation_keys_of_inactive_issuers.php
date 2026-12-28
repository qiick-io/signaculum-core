<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Revokes existing installation keys before their inactive issuers can reactivate. */
return new class extends Migration
{
    public function up(): void
    {
        $revokedAt = now();

        DB::table('api_keys')
            ->whereNull('organisation_id')
            ->whereNull('revoked_at')
            ->whereIn('created_by', DB::table('users')->select('id')->where('is_active', false))
            ->update([
                'revoked_at' => $revokedAt,
                'revocation_reason' => 'admin',
                'previous_key_hash' => null,
                'previous_key_valid_until' => null,
                'updated_at' => $revokedAt,
            ]);
    }

    public function down(): void
    {
        // Rolling back the code must not restore revoked credentials.
    }
};
