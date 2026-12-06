<?php

declare(strict_types=1);

return [
    'erasure_tombstone' => '[erased]',
    'personal_keys' => ['identifier', 'last_login_ip', 'ldap_dn', 'ldap_guid'],

    // The product schedule delegates to the package's two-floor clean action,
    // passing the instance setting as an additional minimum.
    'prune' => ['schedule' => false],
];
