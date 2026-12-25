<?php

declare(strict_types=1);

return [
    'erasure_tombstone' => '[erased]',
    'personal_keys' => ['identifier', 'last_login_ip', 'ldap_dn', 'ldap_guid'],

    // routes/console.php schedules the purge instead, to record the result of each run.
    'prune' => ['schedule' => false],

    // An empty list keeps the IP address, user agent and sign-in identifier of old entries, which the purge removes for good.
    'retention' => filter_var(env('AUDIT_KEEP_VISITOR_DETAILS', false), FILTER_VALIDATE_BOOL) ? ['context_keys' => []] : [],
];
