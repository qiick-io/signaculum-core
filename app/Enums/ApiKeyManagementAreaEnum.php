<?php

declare(strict_types=1);

namespace App\Enums;

/** Identifies the console that lists an issued key and shows its one-time credentials. */
enum ApiKeyManagementAreaEnum: string
{
    case Instance = 'admin.api-keys.index';
    case Organisation = 'settings.organisation-api-keys.index';

    public static function forOrganisation(?string $organisationId): self
    {
        return $organisationId === null ? self::Instance : self::Organisation;
    }
}
