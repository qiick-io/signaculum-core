<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Str;
use Inertia\Inertia;

/**
 * Flash a toast with a per-delivery id so identical messages from separate
 * operations both announce (notifications.md FB1 / ADR 0021).
 */
final class InertiaFlashToast
{
    /**
     * @return array{type: string, message: string, id: string}
     */
    public static function payload(string $type, string $message): array
    {
        return [
            'type' => $type,
            'message' => $message,
            'id' => (string) Str::ulid(),
        ];
    }

    public static function flash(string $type, string $message): void
    {
        Inertia::flash('toast', self::payload($type, $message));
    }
}
