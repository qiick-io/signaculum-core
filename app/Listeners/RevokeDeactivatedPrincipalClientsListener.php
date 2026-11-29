<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Models\Client;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Laravel\Passport\Passport;
use Qiick\Access\Events\PrincipalDeactivatedEvent;

/**
 * Suspending an agent or service principal is instant (#317): its client_credentials client and
 * every access token issued to it are revoked, for the principal and every principal it owns.
 * The package cascades deactivation down the owner chain, so offboarding or erasing an owner, or
 * deleting the organisation, stops their agents the same way. Already revoked clients are
 * skipped, so a replayed event logs nothing twice.
 *
 * Side effects: sets `revoked` on the `oauth_clients` row and its `oauth_access_tokens`, and
 * writes a `suspended` entry in the `agents` activity log per principal, caused by the signed-in
 * user when there is one.
 */
final class RevokeDeactivatedPrincipalClientsListener
{
    public function handle(PrincipalDeactivatedEvent $event): void
    {
        $principalIds = [(string) $event->principal->getKey(), ...$event->ownedIds];
        $actor = Auth::user();

        $clients = Client::query()
            ->whereIn('principal_id', $principalIds)
            ->where('revoked', false)
            ->with('principal')
            ->get();

        foreach ($clients as $client) {
            $client->forceFill(['revoked' => true])->saveQuietly();
            Passport::token()->newQuery()->where('client_id', $client->getKey())->update(['revoked' => true]);

            $activity = activity('agents')
                ->performedOn($client->principal ?? $client)
                ->event('suspended')
                ->withProperties(['client_id' => $client->getKey(), 'reason' => $event->reason->value]);

            if ($actor instanceof User) {
                $activity->causedBy($actor);
            }

            $activity->log('Agent suspended');
        }
    }
}
