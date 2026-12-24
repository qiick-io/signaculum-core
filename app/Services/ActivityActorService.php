<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Qiick\Audit\Contracts\AuditActorResolverContract;
use Qiick\Audit\Data\AuditActorData;
use Qiick\Audit\Resolvers\RequestAttributeActorResolver;

/**
 * Names a person signed in to the browser session as the actor of an activity entry. Only API
 * credentials enter the access context, so without this the audit package would record a person's
 * own actions as `unattended`, the kind of jobs and commands.
 *
 * It decides attribution only: authorization keeps reading the access context.
 */
final readonly class ActivityActorService implements AuditActorResolverContract
{
    public function __construct(private RequestAttributeActorResolver $resolver) {}

    public function current(): AuditActorData
    {
        $actor = $this->resolver->current();

        // A console command or a queued job has a request without a session.
        if ($actor->actorKind !== 'unattended' || ! app(Request::class)->hasSession()) {
            return $actor;
        }

        $user = Auth::guard('web')->user();

        return $user instanceof User ? new AuditActorData($user, 'web_session') : $actor;
    }
}
