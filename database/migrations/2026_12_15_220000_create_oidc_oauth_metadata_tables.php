<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Keep metadata separate so installations can upgrade without changing Passport's tables. */
    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());

        foreach ([
            'oidc_auth_code_resources' => 'oauth_auth_codes',
            'oidc_device_code_resources' => 'oauth_device_codes',
            'oidc_access_token_resources' => 'oauth_access_tokens',
            'oidc_refresh_token_resources' => 'oauth_refresh_tokens',
        ] as $tableName => $passportTable) {
            $schema->create($tableName, function (Blueprint $table) use ($passportTable): void {
                $table->char('passport_id', 80)->primary();
                $table->text('resource');
                $table->foreign('passport_id')->references('id')->on($passportTable)->cascadeOnDelete();
            });
        }

        $schema->create('oidc_client_registrations', function (Blueprint $table): void {
            $table->uuid('client_id')->primary();
            $table->char('initial_access_token_id', 64)->index();
            $table->json('scopes')->nullable();
            $table->foreign('client_id')->references('id')->on('oauth_clients')->cascadeOnDelete();
        });
    }

    public function getConnection(): ?string
    {
        return $this->connection ?? config('passport.connection');
    }
};
