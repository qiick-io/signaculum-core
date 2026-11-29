<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Fleet principal kinds (qiick/laravel-access `access.principals.types`).
 *
 * - `user`: one human principal per organisation membership (`organisation_id` required).
 * - `service` and `agent`: non-human principals of an organisation, optionally owned by a
 *   member's `user` principal (#317). They never sign in with a password: each has its own
 *   client_credentials client. `agent` is an AI or automation acting for its owner, `service` a
 *   system integration.
 * - `instance_service`: singleton Admin REST API owner; the only type allowed a NULL
 *   `organisation_id` (decision 2026-11-22 / #229).
 */
enum PrincipalTypeEnum: string
{
    case User = 'user';
    case Service = 'service';
    case Agent = 'agent';
    case InstanceService = 'instance_service';

    /**
     * The types an administrator can create as agents (#317).
     *
     * @return list<string>
     */
    public static function agentValues(): array
    {
        return [self::Agent->value, self::Service->value];
    }
}
