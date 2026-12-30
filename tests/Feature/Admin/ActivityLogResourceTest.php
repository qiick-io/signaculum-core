<?php

declare(strict_types=1);

use App\Actions\EnsureInstanceServicePrincipalAction;
use App\Http\Resources\ActivityLogResource;
use App\Models\OrganisationInvitation;
use App\Models\Principal;
use App\Models\User;
use App\Models\UserGroup;
use Qiick\Audit\Models\Activity;
use Qiick\Outbound\Models\WebhookEndpoint;

/**
 * The activity log row as the console receives it: who caused it (a user, the Admin API service
 * account, or the system), what it touched and what it recorded, field by field.
 */
function activityLogRow(Activity $activity): array
{
    return (new ActivityLogResource($activity->load(['causer', 'subject'])))->toArray(request());
}

function subjectLabelOf(object $subject): string
{
    return (new ReflectionMethod(ActivityLogResource::class, 'subjectLabel'))
        ->invoke(new ActivityLogResource(new Activity), $subject);
}

beforeEach(function (): void {
    $this->freezeSecond();
});

it('shows a user causer, the subject and every recorded field', function (): void {
    $admin = User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'ada@example.test']);
    $group = UserGroup::factory()->create(['name' => 'Operators']);
    recordAuditHttpRequest($this, ['REMOTE_ADDR' => '203.0.113.12', 'HTTP_USER_AGENT' => 'Audit fixture'], function () use ($admin, $group): void {
        activity()->causedBy($admin)->performedOn($group)->event('updated')->useLog('default')
            ->withProperties(['reason' => 'audit'])
            ->log('Group updated');
    });

    $row = activityLogRow(Activity::query()->latest('id')->firstOrFail());

    expect($row['causer'])->toBe(['id' => $admin->id, 'name' => 'Ada Admin', 'email' => 'ada@example.test'])
        ->and($row['subject'])->toBe(['type' => 'UserGroup', 'id' => $group->public_id, 'label' => 'Operators'])
        ->and($row['event'])->toBe('updated')
        ->and($row['description'])->toBe('Group updated')
        ->and($row['log_name'])->toBe('default')
        ->and($row['created_at'])->toBe(now()->toIso8601String())
        ->and($row['changes'])->toBe([])
        ->and($row['properties']['ip'])->toBe('203.0.113.12')
        ->and($row['properties']['user_agent'])->toBe('Audit fixture')
        ->and($row['properties']['meta'])->toEqual(['reason' => 'audit', 'group_id' => $group->public_id, 'actor_kind' => 'unattended']);
});

it('reads a historical group subject recorded with its numeric morph key', function (): void {
    $group = UserGroup::factory()->create(['name' => 'Operators']);
    $activity = Activity::query()->create([
        'description' => 'Historical group entry',
        'subject_type' => $group->getMorphClass(),
        'subject_id' => (string) $group->id,
    ]);

    expect($activity->refresh()->properties?->get('group_id'))->toBeNull()
        ->and(activityLogRow($activity)['subject'])->toBe(['type' => 'UserGroup', 'id' => $group->public_id, 'label' => 'Operators']);
});

it('shows the Admin API service account as the causer, without an email', function (): void {
    $principal = app(EnsureInstanceServicePrincipalAction::class)->execute();

    activity()->causedBy($principal)->event('created')->log('Created through the API');

    expect(activityLogRow(Activity::query()->latest('id')->firstOrFail())['causer'])
        ->toBe(['id' => $principal->id, 'name' => 'Instance Admin API', 'email' => null]);
});

it('shows no causer for a causer that is neither a user nor the service account', function (): void {
    activity()->causedBy(UserGroup::factory()->create())->log('Odd causer');

    expect(activityLogRow(Activity::query()->latest('id')->firstOrFail())['causer'])->toBeNull();
});

it('shows the attribute changes a model event recorded', function (): void {
    $group = UserGroup::factory()->create(['name' => 'Before']);
    $created = Activity::query()->where('event', 'created')->forSubject($group)->sole();
    $group->update(['name' => 'After']);

    $changes = activityLogRow(Activity::query()->where('event', 'updated')->latest('id')->firstOrFail())['changes'];

    expect($created->properties?->get('group_id'))->toBe($group->public_id)
        ->and($created->attribute_changes?->get('attributes'))->not->toHaveKey('id')
        ->and($changes['attributes']['name'] ?? null)->toBe('After')
        ->and($changes['old']['name'] ?? null)->toBe('Before');
});

it('gives a bare system entry a timestamp and leaves request and model properties empty', function (): void {
    activity()->causedByAnonymous()->log('Bare entry');

    $row = activityLogRow(Activity::query()->latest('id')->firstOrFail());

    expect($row['causer'])->toBeNull()
        ->and($row['subject'])->toBeNull()
        ->and($row['created_at'])->toBe(now()->toIso8601String())
        ->and($row['changes'])->toBe([])
        ->and($row['properties'])->toBe(['ip' => null, 'user_agent' => null, 'meta' => ['actor_kind' => 'unattended']]);
});

it('labels a subject by its trimmed name or url, and by its id when that is empty', function (): void {
    $group = UserGroup::factory()->create();
    expect(subjectLabelOf((new Principal)->forceFill(['name' => 'Agent'])))->toBe('Agent')
        ->and(subjectLabelOf((new UserGroup)->forceFill(['id' => 5, 'name' => '  Operators  '])))->toBe('Operators')
        ->and(subjectLabelOf($group->forceFill(['name' => '   '])))->toBe('#'.$group->public_id)
        ->and(subjectLabelOf($group->forceFill(['name' => null])))->toBe('#'.$group->public_id)
        ->and(subjectLabelOf((new WebhookEndpoint)->forceFill(['id' => 7, 'url' => ' https://hooks.example.test/in '])))->toBe('https://hooks.example.test/in')
        ->and(subjectLabelOf((new WebhookEndpoint)->forceFill(['id' => 8, 'url' => null])))->toBe('#8');
});

it('refuses to label a subject it has no arm for', function (): void {
    subjectLabelOf(new OrganisationInvitation);
})->throws(LogicException::class, 'No activity subject label for App\Models\OrganisationInvitation; add an arm in ActivityLogResource::subjectLabel().');
