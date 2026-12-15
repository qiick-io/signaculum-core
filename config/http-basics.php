<?php

declare(strict_types=1);

return [
    'security' => [
        'hsts' => [
            // Use 0 when the reverse proxy owns the header.
            'max_age_seconds' => filter_var(env('HTTP_BASICS_HSTS_MAX_AGE_SECONDS'), FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 0, 'default' => 31_536_000],
            ]),
        ],
    ],
];
