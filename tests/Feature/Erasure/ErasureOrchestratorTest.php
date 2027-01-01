<?php

declare(strict_types=1);

use App\Actions\AcceptOrganisationInvitationAction;
use App\Actions\AddOrganisationMemberAction;
use App\Actions\DeleteOrganisationAction;
use App\Actions\DeleteUserAction;
use App\Actions\EraseActivityAction;
use App\Actions\InviteOrganisationMemberAction;
use App\Actions\ReactivateUserAction;
use App\Actions\UpdateOwnProfileAction;
use App\Actions\UpdateUserAction;
use App\Enums\ActivityEventEnum;
use App\Enums\OrganisationRoleEnum;
use App\Enums\WebhookEventEnum;
use App\Ldap\DirectoryUser;
use App\Models\ApiKey;
use App\Models\ErasureRequest;
use App\Models\HeldActivityErasure;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\OrganisationMembership;
use App\Models\User;
use App\Services\ActivityAnonymiserService;
use App\Services\ErasureOrchestratorService;
use App\Services\LdapUserSyncService;
use App\Services\SignInIdentifierService;
use App\Services\WebhookDispatcherService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\Passport;
use LdapRecord\Laravel\Testing\DirectoryEmulator;
use Qiick\Access\EffectivePermissionResolver;
use Qiick\Audit\Data\ErasureSubjectData;
use Qiick\Audit\Data\MorphReferenceData;
use Qiick\Audit\Models\Activity;
use Qiick\Outbound\Models\WebhookDelivery;

/*
 * The resumable user erasure (#220, C17): one request per case, every step from the encrypted
 * snapshot, a failed step resumed by signaculum:resume-erasures, the case closed without the
 * person.
 */

beforeEach(function (): void {
    syncPermissions();
    // Never the last super-admin, so every deletion here is allowed.
    User::factory()->instanceAdmin()->create();
});

/**
 * Makes every statement on `passkeys` (the product step) fail while the flag is set, on any
 * engine and without DDL, which would end the test's transaction on MySQL.
 */
function failPasskeysWhile(ArrayObject $flag): void
{
    DB::connection()->beforeExecuting(function (string $query) use ($flag): void {
        if ($flag['down'] && str_contains($query, 'passkeys')) {
            throw new RuntimeException('passkeys unavailable');
        }
    });
}

function erasableUser(): User
{
    $created = adminApiKey();
    /** @var User $user */
    $user = $created['admin'];
    $user->forceFill(['email' => 'erase-me@example.test', 'username' => 'erase-me', 'first_name' => 'Erasmus', 'last_name' => 'Gone'])->save();

    return $user;
}

it('erases a user in every step and closes the case without the person', function (): void {
    $user = erasableUser();
    $apiKey = ApiKey::query()->sole();
    $originalKeyUuid = $apiKey->public_id;
    DB::table('email_login_codes')->insert(['email' => $user->email, 'code_hash' => 'x', 'expires_at' => now()->addMinutes(5), 'created_at' => now(), 'updated_at' => now()]);
    DB::table('password_reset_tokens')->insert(['email' => $user->email, 'token' => 'x', 'created_at' => now()]);

    app(DeleteUserAction::class)->execute($user);

    $erasureRequest = ErasureRequest::query()->sole();
    $apiKey->refresh();

    expect($erasureRequest->status)->toBe(ErasureRequest::STATUS_COMPLETED)
        ->and($erasureRequest->getRawOriginal('subject'))->toBeNull()
        ->and($erasureRequest->user_id)->toBeNull()
        ->and(collect($erasureRequest->steps)->pluck('status')->unique()->all())->toBe(['done'])
        // MySQL's JSON type stores object keys in its own order; run() follows STEPS.
        ->and(array_keys($erasureRequest->steps))->toEqualCanonicalizing(ErasureOrchestratorService::STEPS)
        ->and($apiKey->isRevoked())->toBeTrue()
        ->and($apiKey->public_id)->not->toBe($originalKeyUuid)
        ->and($apiKey->name)->toBe('[erased]')
        ->and(DB::table('email_login_codes')->count())->toBe(0)
        ->and(DB::table('password_reset_tokens')->count())->toBe(0)
        ->and(DB::table('model_has_roles')->where('model_id', $user->id)->where('model_type', $user->getMorphClass())->count())->toBe(0)
        ->and(User::withTrashed()->findOrFail($user->id)->trashed())->toBeTrue();

    $audit = Activity::query()->where('event', ActivityEventEnum::ErasureCompleted->value)->sole();

    expect($audit->properties['erasure_request_id'])->toBe($erasureRequest->id)
        ->and($audit->causer_id)->toBeNull()
        ->and(json_encode($audit->properties))->not->toContain('erase-me');
});

it('leaves no reset link or sign-in code of an address the account had before', function (): void {
    $user = erasableUser();
    DB::table('email_login_codes')->insert(['email' => $user->email, 'code_hash' => 'x', 'expires_at' => now()->addMinutes(5), 'created_at' => now(), 'updated_at' => now()]);
    DB::table('password_reset_tokens')->insert([
        ['email' => $user->email, 'token' => 'x', 'created_at' => now()],
        ['email' => 'someone@example.test', 'token' => 'y', 'created_at' => now()],
    ]);

    $user->update(['email' => 'moved@example.test']);

    expect(DB::table('email_login_codes')->count())->toBe(0)
        ->and(DB::table('password_reset_tokens')->pluck('email')->all())->toBe(['someone@example.test']);
});

it('erases email-addressed records only for a verified address', function (bool $isVerified): void {
    Notification::fake();
    $user = User::factory()->create(['email_verified_at' => $isVerified ? now() : null]);
    $email = $user->email;
    $invitation = app(InviteOrganisationMemberAction::class)->execute(
        Organisation::factory()->create(),
        $email,
        [OrganisationRoleEnum::Member->value],
        User::factory()->instanceAdmin()->create(),
    );
    DB::table('email_login_codes')->insert(['email' => $email, 'code_hash' => 'code', 'expires_at' => now()->addMinutes(5), 'created_at' => now(), 'updated_at' => now()]);
    DB::table('password_reset_tokens')->insert(['email' => $email, 'token' => 'token', 'created_at' => now()]);

    app(DeleteUserAction::class)->execute($user);

    expect(ErasureRequest::query()->sole()->status)->toBe(ErasureRequest::STATUS_COMPLETED)
        ->and(DB::table('email_login_codes')->where('email', $email)->exists())->toBe(! $isVerified)
        ->and(DB::table('password_reset_tokens')->where('email', $email)->exists())->toBe(! $isVerified)
        ->and(OrganisationInvitation::query()->whereKey($invitation->id)->exists())->toBe(! $isVerified);
})->with([true, false]);

it('deletes expired password reset tokens every day', function (): void {
    $clearResets = collect(app(Schedule::class)->events())->sole(fn ($event): bool => str_contains((string) $event->command, 'auth:clear-resets'));
    DB::table('password_reset_tokens')->insert([
        ['email' => 'expired@example.test', 'token' => 'x', 'created_at' => now()->subDay()],
        ['email' => 'pending@example.test', 'token' => 'y', 'created_at' => now()],
    ]);

    $this->artisan('auth:clear-resets')->assertSuccessful();

    expect($clearResets->expression)->toBe('0 0 * * *')
        ->and(DB::table('password_reset_tokens')->pluck('email')->all())->toBe(['pending@example.test']);
});

it('deletes the OAuth tokens and OIDC sessions and scrubs failed logins under the email', function (): void {
    $user = erasableUser();
    $client = Passport::client()->newQuery()->create(['name' => 'App', 'secret' => null, 'redirect_uris' => ['https://app.example.com/cb'], 'grant_types' => ['authorization_code'], 'revoked' => false]);
    DB::table('oauth_access_tokens')->insert(['id' => 'token-1', 'user_id' => $user->id, 'client_id' => $client->getKey(), 'scopes' => '[]', 'revoked' => false, 'created_at' => now(), 'updated_at' => now(), 'expires_at' => now()->addHour()]);
    DB::table('oauth_refresh_tokens')->insert(['id' => 'refresh-1', 'access_token_id' => 'token-1', 'revoked' => false, 'expires_at' => now()->addDay()]);
    // Attempts in the second the account got its email are ambiguous.
    $this->travel(1)->minutes();
    $identifierHash = app(SignInIdentifierService::class)->hash('erase-me@example.test');
    recordAuditHttpRequest($this, ['REMOTE_ADDR' => '203.0.113.5', 'HTTP_USER_AGENT' => 'Test browser'], function () use ($identifierHash): void {
        activity()->causedByAnonymous()->useLog('auth')->event('failed')->withProperties(['identifier' => 'Erase-Me@example.test'])->log('Failed login attempt');
        activity()->causedByAnonymous()->useLog('auth')->event('failed')->withProperties(['identifier' => 'someone@example.test'])->log('Failed login attempt');
        // New attempts have a pseudonym, which only the retention removes.
        activity()->causedByAnonymous()->useLog('auth')->event('failed')->withProperties(['identifier_hash' => $identifierHash])->log('Failed login attempt');
    });

    app(DeleteUserAction::class)->execute($user);

    $failedLogins = Activity::query()->where('event', 'failed')->orderBy('id')->get();

    expect(DB::table('oauth_access_tokens')->count())->toBe(0)
        ->and(DB::table('oauth_refresh_tokens')->count())->toBe(0)
        ->and($failedLogins[0]->properties['identifier'])->toBe('[erased]')
        ->and($failedLogins[0]->properties['ip'])->toBe('[erased]')
        ->and($failedLogins[0]->properties['user_agent'])->toBe('[erased]')
        ->and($failedLogins[1]->properties['identifier'])->toBe('someone@example.test')
        ->and($failedLogins[1]->properties['user_agent'])->toBe('Test browser')
        ->and($failedLogins[2]->properties['identifier_hash'])->toBe($identifierHash)
        ->and($failedLogins[2]->anonymised_at)->toBeNull();
});

it('preserves failed sign-ins for values outside the verified login email', function (bool $isVerified): void {
    $user = erasableUser();
    $user->forceFill([
        'email_verified_at' => null,
        'first_name' => 'colleague@example.test',
        'last_name' => null,
        'last_login_ip' => '203.0.113.5',
    ])->save();
    $failedSignIn = fn (string $identifier) => recordAuditHttpRequest(
        $this,
        ['REMOTE_ADDR' => '203.0.113.8'],
        fn () => activity('auth')->causedByAnonymous()->event('failed')->withProperties(['identifier' => $identifier])->log('Failed login attempt'),
    );
    $this->travel(1)->minutes();
    $beforeVerification = $failedSignIn($user->email);

    if ($isVerified) {
        $user->markEmailAsVerified();
    }

    $this->travel(1)->minutes();
    $ownSignIn = $failedSignIn($user->email);
    $otherSignIns = [$failedSignIn('colleague@example.test'), $failedSignIn($user->username), $failedSignIn($user->last_login_ip), $beforeVerification];
    $email = $user->email;

    app(DeleteUserAction::class)->execute($user);

    foreach ($otherSignIns as $signIn) {
        expect($signIn->fresh()->properties)->toEqual($signIn->properties)
            ->and($signIn->fresh()->anonymised_at)->toBeNull();
    }

    expect($ownSignIn->refresh()->properties['identifier'])->toBe($isVerified ? '[erased]' : $email);
})->with([true, false]);

it('redacts verified identifiers only on API keys linked to the account', function (): void {
    $user = erasableUser();
    $user->forceFill(['username' => 'release', 'first_name' => 'Production', 'last_name' => null, 'last_login_ip' => '203.0.113.5'])->save();
    $unlinked = adminApiKey()['apiKey'];
    $created = adminApiKey()['apiKey'];
    $revoked = adminApiKey()['apiKey'];
    $description = "Erase-Me@EXAMPLE.TEST, 203.0.113.5. {$user->subject}; billing.erase-me@example.test, 203.0.113.50, ::ffff:203.0.113.5";
    $text = ['name' => 'Production release', 'description' => $description, 'revocation_note' => 'Check erase-me@example.test'];
    $unlinked->forceFill($text)->saveQuietly();
    $created->forceFill([...$text, 'created_by' => $user->id, 'metadata' => [
        $user->subject => 'remove this key',
        'note' => ['Production', 'erase-me@example.test'],
    ]])->saveQuietly();
    $revoked->forceFill([...$text, 'revoked_at' => now(), 'revoked_by' => $user->id])->saveQuietly();

    app(DeleteUserAction::class)->execute($user);

    expect($unlinked->fresh()->only(array_keys($text)))->toBe($text)
        ->and($created->refresh()->name)->toBe('Production release')
        ->and($created->description)->toBe('*, *. *; billing.erase-me@example.test, 203.0.113.50, ::ffff:203.0.113.5')
        ->and($created->revocation_note)->toBe('Check *')
        ->and($created->metadata)->toBe(['note' => ['Production', '*']])
        ->and($created->created_by)->toBeNull()
        ->and($revoked->refresh()->revoked_by)->toBeNull()
        ->and($revoked->revocation_note)->toBeNull()
        ->and($revoked->created_by)->not->toBeNull();
});

it('preserves change details about another audit subject while scrubbing account identifiers', function (): void {
    $user = erasableUser();
    $user->forceFill(['username' => 'viewer', 'first_name' => 'Production', 'last_name' => null, 'last_login_ip' => '203.0.113.5'])->save();
    $other = User::factory()->create();
    $description = 'Changed Production to viewer';
    $log = fn (User $causer) => activity('default')->causedBy($causer)->performedOn($other)->event('updated')
        ->withProperties(['note' => 'Production viewer', 'request_ip' => '203.0.113.5'])
        ->withChanges(['attributes' => ['role' => 'viewer', 'note' => "{$user->email}, {$user->subject}, 203.0.113.5, 203.0.113.50, ref-{$user->subject}"]])
        ->log($description);
    $linked = $log($user);
    $unlinked = $log($other);

    app(DeleteUserAction::class)->execute($user);

    expect($linked->refresh()->description)->toBe($description)
        ->and($linked->properties['note'])->toBe('Production viewer')
        ->and($linked->properties['request_ip'])->toBe('[erased]')
        ->and($linked->attribute_changes['attributes'])->toEqual(['role' => 'viewer', 'note' => "[erased], [erased], [erased], 203.0.113.50, ref-{$user->subject}"])
        ->and($unlinked->fresh()->attribute_changes)->toEqual($unlinked->attribute_changes)
        ->and($unlinked->fresh()->anonymised_at)->toBeNull();
});

it('resumes snapshots that predate verified identifiers using structured links', function (): void {
    $user = erasableUser();
    $other = User::factory()->create();
    $email = $other->email;
    $this->travel(1)->minutes();
    $signIn = activity('auth')->causedByAnonymous()->event('failed')->withProperties(['identifier' => $email])->log('Failed login attempt');
    $heldChange = activity('default')->causedBy($user)->performedOn($other)->event('updated')
        ->withChanges(['attributes' => ['email' => $email]])->log('Updated email');
    DB::table('activity_log')->where('id', $heldChange->id)->update(['retain_until' => now('UTC')->addHour()]);
    $orchestrator = app(ErasureOrchestratorService::class);
    $request = DB::transaction(fn () => $orchestrator->begin($user));
    $snapshot = $request->readSubject();
    unset($snapshot['verifiedEmail'], $snapshot['emailOwnedSince']);
    $snapshot['identifiers'] = [$email];
    $snapshot['emailAssignedAt'] = $user->email_assigned_at->toIso8601String();
    $request->forceFill(['subject' => $snapshot])->save();

    expect($orchestrator->run($request))->toBeTrue()
        ->and($signIn->refresh()->properties['identifier'])->toBe($email);

    $held = HeldActivityErasure::query()->sole();
    $heldSnapshot = $held->subject;
    unset($heldSnapshot['verifiedEmail'], $heldSnapshot['emailOwnedSince']);
    $heldSnapshot['identifiers'] = [$email];
    $heldSnapshot['emailAssignedAt'] = $snapshot['emailAssignedAt'];
    $held->forceFill(['subject' => $heldSnapshot])->save();
    $this->travel(2)->hours();

    app(EraseActivityAction::class)->resume();

    expect($heldChange->refresh()->anonymised_at)->not->toBeNull()
        ->and($heldChange->attribute_changes['attributes']['email'])->toBe($email)
        ->and($signIn->refresh()->properties['identifier'])->toBe($email)
        ->and(HeldActivityErasure::query()->exists())->toBeFalse();
});

it('cancels pending deliveries about the person and sends user.deleted with the subject only', function (): void {
    existingWebhook(['events' => [WebhookEventEnum::UserUpdated->value, WebhookEventEnum::UserDeleted->value]]);
    $user = erasableUser();
    $subject = $user->subject;
    app(WebhookDispatcherService::class)->dispatch(WebhookEventEnum::UserUpdated, ['id' => $subject, 'email' => $user->email]);

    $this->actingAs($user)
        ->delete(route('profile.destroy'), ['password' => 'password'])
        ->assertRedirect('/');

    $updated = WebhookDelivery::query()->where('event_type', 'user.updated')->sole();
    $deleted = WebhookDelivery::query()->where('event_type', 'user.deleted')->sole();

    expect($updated->status->value)->toBe('cancelled')
        ->and($updated->getRawOriginal('payload'))->toBeNull()
        ->and($deleted->subject_public_id)->toBe($subject)
        ->and($deleted->payload)->not->toContain('erase-me');
});

it('locks the person out when a step fails and finishes the case on resume', function (): void {
    $user = erasableUser();
    $flag = new ArrayObject(['down' => true]);
    failPasskeysWhile($flag);

    app(DeleteUserAction::class)->execute($user);

    $erasureRequest = ErasureRequest::query()->sole();
    $lockedOut = User::withTrashed()->findOrFail($user->id);

    expect($erasureRequest->status)->toBe(ErasureRequest::STATUS_FAILED)
        ->and($erasureRequest->last_error_code)->toBe('step_failed:product')
        ->and($erasureRequest->steps['api-keys']['status'])->toBe('done')
        ->and($erasureRequest->steps['access']['status'])->toBe('pending')
        ->and($lockedOut->is_active)->toBeFalse()
        ->and($lockedOut->trashed())->toBeFalse();

    $this->artisan('signaculum:resume-erasures', ['--dry-run' => true])->assertSuccessful();

    expect($erasureRequest->fresh()?->status)->toBe(ErasureRequest::STATUS_FAILED);

    $flag['down'] = false;
    $this->artisan('signaculum:resume-erasures')->assertSuccessful();

    expect($erasureRequest->fresh()?->status)->toBe(ErasureRequest::STATUS_COMPLETED)
        ->and($erasureRequest->fresh()?->attempts)->toBe(2)
        ->and(User::withTrashed()->findOrFail($user->id)->email)->toBe('deleted+'.$user->subject.'@example.invalid');
});

it('marks an unreadable snapshot and never retries it', function (): void {
    $user = erasableUser();
    $erasureRequest = DB::transaction(fn (): ErasureRequest => app(ErasureOrchestratorService::class)->begin($user));
    DB::table('erasure_requests')->where('id', $erasureRequest->id)->update(['subject' => 'not-encrypted']);

    expect(app(ErasureOrchestratorService::class)->run($erasureRequest->fresh()))->toBeFalse()
        ->and($erasureRequest->fresh()?->last_error_code)->toBe(ErasureRequest::ERROR_SNAPSHOT_UNREADABLE);

    $this->artisan('signaculum:resume-erasures')->assertFailed();

    expect($erasureRequest->fresh()?->attempts)->toBe(0);
});

it('keeps one open case per user', function (): void {
    $user = erasableUser();
    $orchestrator = app(ErasureOrchestratorService::class);

    $first = DB::transaction(fn (): ErasureRequest => $orchestrator->begin($user));
    $second = DB::transaction(fn (): ErasureRequest => $orchestrator->begin($user));

    expect($second->id)->toBe($first->id)
        ->and(ErasureRequest::query()->count())->toBe(1);
});

it('leaves a case another executor holds alone', function (): void {
    $user = erasableUser();
    $erasureRequest = DB::transaction(fn (): ErasureRequest => app(ErasureOrchestratorService::class)->begin($user));
    DB::table('erasure_requests')->where('id', $erasureRequest->id)->update(['status' => ErasureRequest::STATUS_RUNNING, 'claim_token' => 'other', 'claimed_until' => now()->addMinutes(5)]);

    expect(app(ErasureOrchestratorService::class)->run($erasureRequest->fresh()))->toBeTrue()
        ->and($erasureRequest->fresh()?->claim_token)->toBe('other')
        ->and(collect($erasureRequest->fresh()?->steps)->pluck('status')->unique()->all())->toBe(['pending']);
});

it('scrubs the person from their own model events and keeps the rows', function (): void {
    $user = erasableUser();
    $user->update(['first_name' => 'Renamed']);
    $ownEventIds = Activity::query()->where('subject_type', $user->getMorphClass())->where('subject_id', (string) $user->id)->pluck('id');

    app(DeleteUserAction::class)->execute($user);

    $payloads = Activity::query()->whereKey($ownEventIds)->get()->map(fn (Activity $activity): string => json_encode([$activity->properties, $activity->attribute_changes], JSON_THROW_ON_ERROR))->implode(' ');

    expect($ownEventIds)->not->toBeEmpty()
        ->and(Activity::query()->whereKey($ownEventIds)->count())->toBe($ownEventIds->count())
        ->and($payloads)->not->toContain('Erasmus')
        ->and($payloads)->not->toContain('Renamed')
        ->and($payloads)->not->toContain('erase-me');
});

/*
 * Review of #314: the case commits with the lock-out, an open case keeps the account locked and
 * frozen, the deletion is announced only when the case closes, and stores outside the person's
 * own rows are scrubbed too.
 */

/**
 * Makes every insert into `$table` fail while the flag is set, whatever the engine's quoting.
 */
function failInsertsIntoWhile(string $table, ArrayObject $flag): void
{
    DB::connection()->beforeExecuting(function (string $query) use ($table, $flag): void {
        if ($flag['down'] && str_starts_with(strtolower($query), 'insert into') && str_contains($query, $table)) {
            throw new RuntimeException('store unavailable');
        }
    });
}

it('rolls the deactivation back when the case cannot be written', function (): void {
    $user = erasableUser();
    $flag = new ArrayObject(['down' => true]);
    failInsertsIntoWhile('erasure_requests', $flag);

    expect(fn () => app(DeleteUserAction::class)->execute($user))->toThrow(RuntimeException::class);

    $flag['down'] = false;

    expect($user->fresh()?->is_active)->toBeTrue()
        ->and(ErasureRequest::query()->count())->toBe(0)
        ->and(ApiKey::query()->sole()->isRevoked())->toBeFalse();
});

it('keeps an account with an open case locked and frozen, and announces nothing until it closes', function (): void {
    existingWebhook(['events' => [WebhookEventEnum::UserUpdated->value, WebhookEventEnum::UserDeleted->value]]);
    $user = erasableUser();
    $flag = new ArrayObject(['down' => true]);
    failPasskeysWhile($flag);

    expect(app(DeleteUserAction::class)->execute($user))->toBeFalse();

    expect(fn () => app(ReactivateUserAction::class)->execute($user))->toThrow(ValidationException::class)
        ->and(fn () => app(UpdateUserAction::class)->execute($user, 'Back', null, 'back@example.test', null))->toThrow(ValidationException::class)
        ->and(fn () => app(AddOrganisationMemberAction::class)->execute(Organisation::factory()->create(), $user, [OrganisationRoleEnum::Member->value]))->toThrow(ValidationException::class)
        ->and($user->fresh()?->is_active)->toBeFalse()
        ->and($user->fresh()?->email)->toBe('erase-me@example.test')
        ->and(WebhookDelivery::query()->where('event_type', 'user.deleted')->count())->toBe(0);

    $flag['down'] = false;
    $this->artisan('signaculum:resume-erasures')->assertSuccessful();

    expect(WebhookDelivery::query()->where('event_type', 'user.deleted')->sole()->subject_public_id)->toBe($user->subject)
        ->and(WebhookDelivery::query()->where('event_type', 'user.updated')->count())->toBe(0);
});

it('scrubs the email from the invitations the person accepted, and from no other', function (bool $isOrganisationDeleted, bool $isAcceptancePurged): void {
    Notification::fake();
    $organisation = Organisation::factory()->create();
    $inviter = User::factory()->instanceAdmin()->create();
    $invite = fn (): OrganisationInvitation => recordAuditHttpRequest($this, ['REMOTE_ADDR' => '203.0.113.8'], function () use ($organisation, $inviter): OrganisationInvitation {
        $invitation = app(InviteOrganisationMemberAction::class)->execute($organisation, 'erase-me@example.test', [OrganisationRoleEnum::Member->value], $inviter);
        $invitation->forceFill(['token_hash' => hash('sha256', $invitation->public_id)])->save();

        return $invitation;
    });
    $accept = fn (OrganisationInvitation $invitation, User $user) => app(AcceptOrganisationInvitationAction::class)->execute($invitation->public_id, $user);
    $entry = fn (OrganisationInvitation $invitation): Activity => Activity::query()->where('event', 'organisation_invitation_created')->where('properties->invitation_id', $invitation->public_id)->sole();

    // The previous owner of the address accepted one, then moved to another address and stays.
    $previousOwner = User::factory()->create(['email' => 'erase-me@example.test']);
    $previousInvitation = $invite();
    $accept($previousInvitation, $previousOwner);
    $previousOwner->update(['email' => 'moved@example.test']);
    OrganisationMembership::query()->where('user_id', $previousOwner->id)->delete();

    // This one came before the account of the person who accepted it.
    $ownInvitation = $invite();
    $this->travel(1)->minutes();
    $user = erasableUser();
    $accept($ownInvitation, $user);

    if ($isOrganisationDeleted) {
        app(DeleteOrganisationAction::class)->execute($organisation);
    }
    if ($isAcceptancePurged) {
        DB::table('activity_log')->where('event', 'organisation_invitation_accepted')->delete();
    }

    app(DeleteUserAction::class)->execute($user);

    expect($entry($ownInvitation)->properties['email'])->toBe('[erased]')
        // The request data belongs to whoever acted.
        ->and($entry($ownInvitation)->properties['ip'])->toBe('203.0.113.8')
        ->and($entry($previousInvitation)->properties['email'])->toBe('erase-me@example.test')
        ->and(OrganisationInvitation::query()->pluck('public_id')->all())->toBe($isOrganisationDeleted ? [] : [$previousInvitation->public_id]);
})->with([
    'organisation and log intact' => [false, false],
    'organisation deleted' => [true, false],
    'acceptance purged from the log' => [false, true],
]);

it('scrubs anonymous login references without breaking the audit chain and respects legal holds', function (): void {
    $user = User::factory()->createQuietly();
    $subject = new ErasureSubjectData([MorphReferenceData::of($user)], '[erased]', [$user->email]);
    $emailOwnedSince = now();
    $this->travel(1)->minutes();
    $held = activity('auth')->causedByAnonymous()->event('failed')
        ->withProperties(['identifier' => $user->email])->log('Held failed login');
    $eligible = activity('auth')->causedByAnonymous()->event('failed')
        ->withProperties(['identifier' => $user->email])->log('Failed login');
    DB::table($held->getTable())->where('id', $held->id)->update(['retain_until' => now()->addDay()]);
    $this->artisan('audit:seal')->assertSuccessful();

    $anonymiser = app(ActivityAnonymiserService::class)->forErasure($user->email, $emailOwnedSince, $eligible->id, []);

    expect($anonymiser->anonymise($subject)->rows)->toBe(1)
        ->and($held->refresh()->properties['identifier'])->toBe($user->email)
        ->and($eligible->refresh()->properties['identifier'])->toBe('[erased]')
        ->and($anonymiser->anonymise($subject)->rows)->toBe(0);

    $this->artisan('audit:seal')->assertSuccessful();
    $this->artisan('audit:verify')->assertSuccessful();
});

it('removes memberships and LDAP staging and survives a taken tombstone value', function (): void {
    $user = erasableUser();
    $organisation = Organisation::factory()->create();
    app(AddOrganisationMemberAction::class)->execute($organisation, $user, [OrganisationRoleEnum::Owner->value]);
    User::factory()->create(['email' => 'deleted+'.$user->subject.'@example.invalid', 'username' => 'deleted_'.str_replace('-', '', $user->subject)]);
    DB::table('ldap_sync_seen_users')->insert(['run_id' => (string) Str::uuid(), 'user_id' => $user->id, 'seen_at' => now()]);

    expect(app(DeleteUserAction::class)->execute($user))->toBeTrue();

    $tombstone = User::withTrashed()->findOrFail($user->id);

    expect(OrganisationMembership::query()->where('user_id', $user->id)->count())->toBe(0)
        ->and(DB::table('ldap_sync_seen_users')->where('user_id', $user->id)->exists())->toBeFalse()
        ->and($tombstone->email)->toStartWith('deleted+'.$user->subject.'.')
        ->and($tombstone->email)->toEndWith('@example.invalid')
        ->and($tombstone->username)->toStartWith('deleted_'.str_replace('-', '', $user->subject).'_');
});

it('fails a case whose close fails and closes it on resume, counting a committed step once more', function (): void {
    $user = erasableUser();
    $erasureRequest = DB::transaction(fn (): ErasureRequest => app(ErasureOrchestratorService::class)->begin($user));
    // A crash after the api-keys step committed: its rows changed, `done` was never written.
    DB::table('erasure_requests')->where('id', $erasureRequest->id)->update(['steps' => json_encode([
        'api-keys' => ['status' => 'committed', 'changed' => 5],
        'outbound' => ['status' => 'pending'],
        'product' => ['status' => 'pending'],
        'access' => ['status' => 'pending'],
    ], JSON_THROW_ON_ERROR)]);
    $flag = new ArrayObject(['down' => true]);
    DB::connection()->beforeExecuting(function (string $query, array $bindings) use ($flag): void {
        if ($flag['down'] && str_contains($query, 'activity_log') && in_array(ActivityEventEnum::ErasureCompleted->value, $bindings, true)) {
            throw new RuntimeException('completion entry unavailable');
        }
    });

    expect(app(ErasureOrchestratorService::class)->run($erasureRequest->fresh()))->toBeFalse()
        ->and($erasureRequest->fresh()?->last_error_code)->toBe('close_failed');

    $flag['down'] = false;
    $this->artisan('signaculum:resume-erasures')->assertSuccessful();

    $audit = Activity::query()->where('event', ActivityEventEnum::ErasureCompleted->value)->sole();

    expect($erasureRequest->fresh()?->status)->toBe(ErasureRequest::STATUS_COMPLETED)
        ->and($audit->properties['changed']['api-keys'])->toBeGreaterThanOrEqual(5);
});

it('records the webhook endpoints the person was sent to, for Art. 19', function (): void {
    $recipient = existingWebhook(['events' => [WebhookEventEnum::UserUpdated->value]]);
    existingWebhook(['url' => 'https://hooks.example.com/other', 'events' => [WebhookEventEnum::ApplicationCreated->value]]);
    $user = erasableUser();
    app(WebhookDispatcherService::class)->dispatch(WebhookEventEnum::UserUpdated, ['id' => $user->subject]);

    app(DeleteUserAction::class)->execute($user);

    $audit = Activity::query()->where('event', ActivityEventEnum::ErasureCompleted->value)->sole();

    expect($audit->properties['webhook_recipient_endpoint_ids'])->toBe([$recipient->public_id]);
});

it('ends the permissions of a user locked out for erasure within the same request', function (): void {
    $user = erasableUser();
    $resolver = app(EffectivePermissionResolver::class);

    expect($resolver->isSuperAdmin($user))->toBeTrue();

    DB::transaction(fn () => app(ErasureOrchestratorService::class)->begin($user));

    expect($resolver->isSuperAdmin($user))->toBeFalse();
});

it('finishes the erasure of held activity when the hold ends, without touching a new account with the same email', function (): void {
    $this->allowSyntheticActivityEvents('held');
    $user = erasableUser();
    $this->travel(1)->minutes();
    $this->freezeSecond();
    $email = 'erase-me@example.test';
    $failedSignIn = fn () => activity('auth')->causedByAnonymous()->event('failed')->withProperties(['identifier' => 'erase-me@example.test'])->log('Failed login attempt');
    $heldSignIn = $failedSignIn();
    $heldChange = activity('default')->causedBy($user)->event('held')->withProperties(['email' => $user->email])->log('held');
    DB::table('activity_log')->where('id', $heldSignIn->id)->update(['retain_until' => now('UTC')->addMonth()]);
    DB::table('activity_log')->where('id', $heldChange->id)->update(['retain_until' => now('UTC')->addYear()]);

    app(DeleteUserAction::class)->execute($user);

    expect(ErasureRequest::query()->sole()->status)->toBe(ErasureRequest::STATUS_COMPLETED)
        ->and($heldSignIn->refresh()->properties['identifier'])->toBe($email)
        ->and(HeldActivityErasure::query()->sole()->id)->toBe(ErasureRequest::query()->sole()->id)
        ->and((string) DB::table('held_activity_erasures')->sole()->subject)->not->toContain('erase-me');

    // The email is free again: its new owner mistypes a password in the very same second.
    $laterSignIn = $failedSignIn();
    $this->travel(2)->months();
    app(EraseActivityAction::class)->resume();

    expect($heldSignIn->refresh()->properties['identifier'])->toBe('[erased]')
        ->and($heldChange->refresh()->properties['email'])->toBe('erase-me@example.test')
        ->and($laterSignIn->refresh()->properties['identifier'])->toBe($email)
        ->and(HeldActivityErasure::query()->count())->toBe(1);

    $this->travel(1)->year();
    app(EraseActivityAction::class)->resume();

    expect($heldChange->refresh()->properties['email'])->toBe('[erased]')
        ->and($laterSignIn->refresh()->properties['identifier'])->toBe($email)
        ->and(HeldActivityErasure::query()->count())->toBe(0);
    $this->artisan('audit:seal')->assertSuccessful();
    // The first seal signs entries older than 65 minutes, so laravel-audit awaits a review of the chain start.
    acknowledgeAuditInitialisations();
    $this->artisan('audit:verify')->assertSuccessful();
});

it('keeps no record of an erasure when only activity of others is under legal hold', function (): void {
    $this->allowSyntheticActivityEvents('held');
    $user = erasableUser();
    $other = activity('default')->causedBy(User::factory()->create())->event('held')->log('held');
    DB::table('activity_log')->where('id', $other->id)->update(['retain_until' => now('UTC')->addYear()]);

    app(DeleteUserAction::class)->execute($user);

    expect(HeldActivityErasure::query()->count())->toBe(0);
});

it('leaves the sign-ins of a new account with the same email alone when a committed step runs again', function (string $interruptedStep): void {
    $user = erasableUser();
    $this->travel(1)->minutes();
    $this->freezeSecond();
    $email = 'erase-me@example.test';
    $failedSignIn = fn () => activity('auth')->causedByAnonymous()->event('failed')->withProperties(['identifier' => 'erase-me@example.test'])->log('Failed login attempt');
    $ownSignIn = $failedSignIn();
    $heldSignIn = $failedSignIn();
    DB::table('activity_log')->where('id', $heldSignIn->id)->update(['retain_until' => now('UTC')->addMonth()]);
    $erasureRequest = DB::transaction(fn (): ErasureRequest => app(ErasureOrchestratorService::class)->begin($user));

    // The step commits, but marking it `done` fails.
    $hasFailed = false;
    DB::connection()->beforeExecuting(function (string $query, array $bindings) use (&$hasFailed, $interruptedStep): void {
        if (! $hasFailed && str_starts_with(strtolower($query), 'update') && str_contains($query, 'erasure_requests')
            && array_any($bindings, static fn (mixed $binding): bool => is_string($binding) && (json_decode($binding, true)[$interruptedStep]['status'] ?? null) === 'done')) {
            $hasFailed = true;

            throw new RuntimeException('case unavailable');
        }
    });
    expect(app(ErasureOrchestratorService::class)->run($erasureRequest))->toBeFalse()
        ->and($erasureRequest->fresh()?->steps[$interruptedStep]['status'])->toBe('committed');

    $successor = User::factory()->create(['email' => 'erase-me@example.test']);
    $successorSignIn = $failedSignIn();
    $this->travel(1)->hours();
    $laterSignIn = $failedSignIn();
    $this->artisan('signaculum:resume-erasures')->assertSuccessful();

    expect($erasureRequest->fresh()?->status)->toBe(ErasureRequest::STATUS_COMPLETED)
        ->and($ownSignIn->refresh()->properties['identifier'])->toBe('[erased]')
        ->and($successorSignIn->refresh()->properties['identifier'])->toBe($email)
        ->and($laterSignIn->refresh()->properties['identifier'])->toBe($email)
        ->and($successor->fresh()?->email)->toBe('erase-me@example.test')
        ->and(HeldActivityErasure::query()->count())->toBe(1);

    $this->travel(2)->months();
    app(EraseActivityAction::class)->resume();

    expect($heldSignIn->refresh()->properties['identifier'])->toBe('[erased]')
        ->and($successorSignIn->refresh()->properties['identifier'])->toBe($email)
        ->and($laterSignIn->refresh()->properties['identifier'])->toBe($email)
        ->and(HeldActivityErasure::query()->count())->toBe(0);
})->with(['access', 'audit']);

it('keeps the failed sign-ins of the previous owner of the email', function (): void {
    $failedSignIn = fn () => activity('auth')->causedByAnonymous()->event('failed')->withProperties(['identifier' => 'erase-me@example.test'])->log('Failed login attempt');
    $previousOwner = User::factory()->create(['email' => 'erase-me@example.test']);
    $this->travel(1)->minutes();
    $previousSignIn = $failedSignIn();
    $this->travel(1)->minutes();
    $this->freezeSecond();
    $previousOwner->update(['email' => 'moved@example.test']);
    // In the second the address changes hands: it can be about either of them.
    $ambiguousSignIn = $failedSignIn();
    $user = erasableUser();
    $this->travel(1)->minutes();
    $ownSignIn = $failedSignIn();

    app(DeleteUserAction::class)->execute($user);

    expect($previousSignIn->refresh()->properties['identifier'])->toBe('erase-me@example.test')
        ->and($ambiguousSignIn->refresh()->properties['identifier'])->toBe('erase-me@example.test')
        ->and($ownSignIn->refresh()->properties['identifier'])->toBe('[erased]');
});

it('keeps the email taken while the erasure is open, whatever the directory or the person asks', function (): void {
    fakeLdapDirectory();
    enableLdapSettings();
    $guid = (string) Str::uuid();
    DirectoryUser::create(['cn' => 'Erasmus Gone', 'givenname' => 'Erasmus', 'sn' => 'Gone', 'mail' => 'moved@example.test', 'objectguid' => $guid]);
    $user = erasableUser();
    $user->forceFill(['ldap_guid' => Str::lower($guid)])->save();
    $flag = new ArrayObject(['down' => true]);
    failPasskeysWhile($flag);

    try {
        expect(app(DeleteUserAction::class)->execute($user))->toBeFalse();
        $result = app(LdapUserSyncService::class)->sync();
    } finally {
        DirectoryEmulator::tearDown();
    }

    expect($result->skipped)->toBe(1)
        ->and($result->updated)->toBe(0)
        ->and(fn () => app(UpdateOwnProfileAction::class)->execute($user->fresh(), ['email' => 'moved@example.test'], 'session'))->toThrow(ValidationException::class)
        ->and($user->fresh()?->email)->toBe('erase-me@example.test')
        ->and($user->fresh()?->is_active)->toBeFalse();

    $flag['down'] = false;
    $this->artisan('signaculum:resume-erasures')->assertSuccessful();
    $successorSignIn = activity('auth')->causedByAnonymous()->event('failed')->withProperties(['identifier' => 'erase-me@example.test'])->log('Failed login attempt');
    app(EraseActivityAction::class)->resume();

    expect(ErasureRequest::query()->sole()->status)->toBe(ErasureRequest::STATUS_COMPLETED)
        ->and($successorSignIn->refresh()->properties['identifier'])->toBe('erase-me@example.test');
});
