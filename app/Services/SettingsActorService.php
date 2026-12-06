<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Qiick\Settings\Contracts\SettingsActorResolverContract;

/** Signaculum's public user UUID is named subject. */
final class SettingsActorService implements SettingsActorResolverContract
{
    public function actorPublicId(): ?string
    {
        $user = Auth::user();

        return $user instanceof User ? $user->subject : null;
    }
}
