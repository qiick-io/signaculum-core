<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The beta columns can remain during rollback, but RC signers refuse legacy keys.
        if (Schema::hasColumn('webhook_endpoint_secrets', 'is_legacy_raw')
            && DB::table('webhook_endpoint_secrets')->where('is_legacy_raw', true)->exists()) {
            throw new RuntimeException('Rotate or convert legacy raw webhook signing secrets before upgrading.');
        }

        if (Schema::getConnection()->getDriverName() !== 'sqlite'
            && ! in_array(Schema::getColumnType('webhook_endpoint_secrets', 'scheme', true), ['varchar(64)', 'character varying(64)'], true)) {
            Schema::table('webhook_endpoint_secrets', function (Blueprint $table): void {
                $table->string('scheme', 64)->default('v1')->change();
            });
        }

        if (Schema::getColumnType('webhook_endpoint_secrets', 'key_ref') !== 'text') {
            Schema::table('webhook_endpoint_secrets', function (Blueprint $table): void {
                $table->text('key_ref')->nullable()->change();
            });
        }

        if (Schema::getColumnType('webhook_delivery_attempts', 'signature_schemes') !== 'text') {
            Schema::table('webhook_delivery_attempts', function (Blueprint $table): void {
                $table->text('signature_schemes')->change();
            });
        }
    }

    public function down(): void
    {
        // The old application can read widened columns. Narrowing could destroy RC data.
    }
};
