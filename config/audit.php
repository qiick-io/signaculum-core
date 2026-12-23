<?php

declare(strict_types=1);

return [
    'erasure_tombstone' => '[erased]',
    'personal_keys' => ['identifier', 'last_login_ip', 'ldap_dn', 'ldap_guid'],

    // routes/console.php schedules the purge instead, to record the result of each run.
    'prune' => ['schedule' => false],
];
