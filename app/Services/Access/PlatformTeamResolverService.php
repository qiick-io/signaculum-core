<?php

declare(strict_types=1);

namespace App\Services\Access;

use Spatie\Permission\DefaultTeamResolver;

/** Keeps instance roles in a reserved Spatie team. Organisation roles come from membership grants. */
final class PlatformTeamResolverService extends DefaultTeamResolver
{
    public const string TEAM_ID = '00000000-0000-4000-8000-000000000001';

    protected int|string|null $teamId = self::TEAM_ID;
}
