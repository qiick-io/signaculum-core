<?php

declare(strict_types=1);

use App\Enums\OrganisationRoleEnum;
use App\Jobs\DeliverOrganisationInvitationJob;
use App\Jobs\DeliverSignInCodeJob;
use App\Jobs\SyncLdapUsersJob;
use App\Models\EmailLoginCode;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\User;
use App\Notifications\EmailLoginCodeNotification;
use App\Notifications\OrganisationInvitationNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/** Queue the job as a killed worker leaves it: attempted once, and available again after `retry_after`. */
function queueInterruptedJob(ShouldQueue $job): void
{
    config(['queue.default' => 'database']);
    dispatch($job)->beforeCommit();
    DB::table('jobs')->update(['attempts' => 1]);
}

test('an invitation mail is sent after the worker was killed in mid-job', function (): void {
    Notification::fake();
    $invitation = OrganisationInvitation::query()->forceCreate([
        'public_id' => (string) Str::uuid(),
        'organisation_id' => Organisation::factory()->create()->id,
        'email' => 'invitee@example.test',
        'roles' => [OrganisationRoleEnum::Member->value],
        'token_hash' => hash('sha256', 'invitation-token'),
        'invited_by_user_id' => User::factory()->create()->id,
        'expires_at' => now()->addDay(),
        'delivery_secret' => 'invitation-token',
        'delivery_encryption' => OrganisationInvitation::DELIVERY_ENCRYPTION,
    ]);
    queueInterruptedJob(new DeliverOrganisationInvitationJob($invitation->id));

    $this->artisan('queue:work', ['connection' => 'database', '--once' => true])->assertSuccessful();

    Notification::assertSentOnDemandTimes(OrganisationInvitationNotification::class, 1);
    expect(DB::table('failed_jobs')->count())->toBe(0);
});

test('a sign-in code mail is sent after the worker was killed in mid-job', function (): void {
    Notification::fake();
    $user = User::factory()->create();
    $code = EmailLoginCode::query()->forceCreate([
        'email' => $user->email,
        'code_hash' => hash('sha256', '123456'),
        'expires_at' => now()->addMinutes(10),
        'delivery_secret' => '123456',
        'delivery_encryption' => EmailLoginCode::DELIVERY_ENCRYPTION,
    ]);
    queueInterruptedJob(new DeliverSignInCodeJob($code->id));

    $this->artisan('queue:work', ['connection' => 'database', '--once' => true])->assertSuccessful();

    Notification::assertSentToTimes($user, EmailLoginCodeNotification::class, 1);
    expect(DB::table('failed_jobs')->count())->toBe(0);
});

test('no second worker takes a directory sync that is still running', function (string $connection): void {
    expect(config("queue.connections.{$connection}.retry_after"))->toBeGreaterThan((new SyncLdapUsersJob)->timeout);
})->with(['database', 'redis', 'beanstalkd']);
