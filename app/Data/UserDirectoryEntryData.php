<?php

declare(strict_types=1);

namespace App\Data;

use App\Models\User;

/** A user and the read-time facts projected for their admin directory row. */
final readonly class UserDirectoryEntryData
{
    public function __construct(
        public User $user,
        public bool $isWithinManagedPerimeter,
        public bool $hasAccessAssignments,
        public bool $holdsSuperAdminRole,
    ) {}
}
