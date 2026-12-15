<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const array TABLES = ['oauth_auth_codes', 'oauth_access_tokens', 'oauth_refresh_tokens'];

    public function up(): void
    {
        Schema::connection($this->getConnection())->table('oauth_clients', function (Blueprint $table): void {
            $table->json('scopes')->nullable();
        });

        foreach (self::TABLES as $tableName) {
            Schema::connection($this->getConnection())->table($tableName, function (Blueprint $table): void {
                $table->text('resource_indicator')->nullable();
            });
        }
    }

    public function getConnection(): ?string
    {
        return $this->connection ?? config('passport.connection');
    }
};
