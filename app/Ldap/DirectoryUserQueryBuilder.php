<?php

declare(strict_types=1);

namespace App\Ldap;

use LDAP\Result;
use LdapRecord\LdapInterface;
use LdapRecord\LdapRecordException;
use LdapRecord\Query\Builder;

/**
 * LdapRecord's pager can interpret failed or truncated searches as an exhausted cookie.
 * A directory sync must confirm a successful response for every page before deactivating users.
 */
final class DirectoryUserQueryBuilder extends Builder
{
    public function run(string $filter): mixed
    {
        $result = parent::run($filter);

        if (! $result && $this->hasControl(LDAP_CONTROL_PAGEDRESULTS)) {
            throw new LdapRecordException('LDAP directory page search failed.');
        }

        return $result;
    }

    /** @return array<array-key, mixed> */
    public function parse(mixed $resource): array
    {
        if (! $this->hasControl(LDAP_CONTROL_PAGEDRESULTS)) {
            return parent::parse($resource);
        }

        return $this->getConnection()->run(function (LdapInterface $ldap) use ($resource): array {
            try {
                $response = $ldap->parseResult($resource);
                $cookie = $response->controls[LDAP_CONTROL_PAGEDRESULTS]['value']['cookie'] ?? null;

                if ($response === false || $response->failed() || ! is_string($cookie)) {
                    throw new LdapRecordException('LDAP directory page did not return a successful paging response.');
                }

                return $ldap->getEntries($resource);
            } finally {
                if ($resource instanceof Result) {
                    $ldap->freeResult($resource);
                }
            }
        });
    }
}
