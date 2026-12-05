<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Named route for the single Account → API keys console after issue, rotate or revoke.
 * Perimeter (installation vs organisation) is a filter on that page, not a separate home.
 */
enum ApiKeyManagementAreaEnum: string
{
    case Account = 'settings.api-keys.index';

    /**
     * @param  ?string  $organisationId  Kept so call sites stay stable; the console is one page.
     */
    public static function forOrganisation(?string $organisationId): self
    {
        return self::Account;
    }

    /**
     * Query string that keeps the admin on the matching perimeter filter after a write.
     *
     * @return array{perimeter: string}
     */
    public static function perimeterQuery(?string $organisationId): array
    {
        return [
            'perimeter' => $organisationId === null ? 'installation' : 'organisation',
        ];
    }
}
