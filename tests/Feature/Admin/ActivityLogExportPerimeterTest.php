<?php

declare(strict_types=1);

use App\Enums\ActivityEventEnum;
use App\Models\User;
use App\Notifications\SecondFactorChangedNotification;
use Illuminate\Support\Facades\DB;
use Qiick\Audit\Models\Activity;

/**
 * Review probes for activity export perimeter, newest-first truncation, and notification isolation.
 */
function activityExportRows($test, string $format = 'json'): array
{
    $body = $test->get(route('admin.activity-logs.export', ['format' => $format]))->assertOk()->streamedContent();

    return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
}

it('exports only activity rows inside the organisation perimeter', function () {
    $actor = permissionAdmin();
    $own = createOrganisationWithOwner($actor);
    $foreignUser = User::factory()->create();
    $foreign = createOrganisationWithOwner($foreignUser);
    $visible = activity()->performedOn($own)->causedBy($actor)->log('own');
    $hidden = activity()->performedOn($foreign)->causedBy($foreignUser)->log('foreign');
    $instance = activity()->causedBy($foreignUser)->log('instance-level');

    $this->actingAs($actor);
    $ids = array_column(activityExportRows($this), 'id');

    expect($ids)->toContain($visible->public_id)
        ->not->toContain($hidden->public_id)
        ->not->toContain($instance->public_id);

    $filtered = $this->get(route('admin.activity-logs.export', ['format' => 'json', 'user_id' => $foreignUser->id]))
        ->assertOk()
        ->streamedContent();

    expect(json_decode($filtered, true, flags: JSON_THROW_ON_ERROR))->toBe([]);
});

it('masks causer and subject ids the index already hides outside the perimeter', function () {
    $actor = permissionAdmin();
    $own = createOrganisationWithOwner($actor);
    $outsider = User::factory()->create(['email' => 'outsider@example.test']);
    createOrganisationWithOwner($outsider);
    $causerMasked = activity()->performedOn($own)->causedBy($outsider)->log('outsider touched own org');
    $subjectMasked = activity()
        ->performedOn($outsider)
        ->causedBy($actor)
        ->withProperties(['organisation_id' => $own->id])
        ->log('outsider as subject on own org');

    $this->actingAs($actor);

    $indexRows = collect($this->get(route('admin.activity-logs.index'))->assertOk()->viewData('page')['props']['activityLogs']['data']);
    $exportRows = collect(activityExportRows($this));

    $indexCauserRow = $indexRows->firstWhere('id', $causerMasked->public_id);
    $exportCauserRow = $exportRows->firstWhere('id', $causerMasked->public_id);
    $indexSubjectRow = $indexRows->firstWhere('id', $subjectMasked->public_id);
    $exportSubjectRow = $exportRows->firstWhere('id', $subjectMasked->public_id);

    expect($indexCauserRow['causer'])->toBeNull()
        ->and($exportCauserRow['causer_email'])->toBeNull()
        ->and($exportCauserRow['causer_id'])->toBeNull()
        ->and($indexSubjectRow['subject'])->toBeNull()
        ->and($exportSubjectRow['subject_id'])->toBeNull()
        ->and($exportSubjectRow['subject_type'])->toBeNull();
});

it('prefixes CSV cells that look like spreadsheet formulas', function () {
    $admin = User::factory()->instanceAdmin()->create();
    activity()->causedBy($admin)->log('=HYPERLINK("http://evil.test")');

    $csv = $this->actingAs($admin)
        ->get(route('admin.activity-logs.export', ['format' => 'csv']))
        ->assertOk()
        ->streamedContent();

    expect($csv)->toContain("\"'=HYPERLINK(\"\"http://evil.test\"\")\"")
        ->and($csv)->not->toContain(',=HYPERLINK');
});

it('records who exported the activity log with filters and row count', function () {
    $admin = User::factory()->instanceAdmin()->create();
    activity()->causedBy($admin)->event('login')->log('export-audit-source');

    $this->actingAs($admin)
        ->get(route('admin.activity-logs.export', ['format' => 'json', 'event' => 'login']))
        ->assertOk()
        ->streamedContent();

    $exportAudit = Activity::query()
        ->where('event', ActivityEventEnum::ActivityExported->value)
        ->latest('id')
        ->first();

    expect($exportAudit)->not->toBeNull()
        ->and($exportAudit->causer_id)->toBe((string) $admin->id)
        ->and($exportAudit->properties['format'])->toBe('json')
        ->and($exportAudit->properties['row_count'])->toBeGreaterThan(0)
        ->and($exportAudit->properties['filters']['event'])->toBe('login');
});

it('keeps the newest activity rows when the export hits the row cap', function () {
    $admin = User::factory()->instanceAdmin()->create();
    $now = now()->toDateTimeString();
    $rows = [];
    for ($index = 0; $index < 10_005; $index++) {
        $rows[] = ['public_id' => (string) str()->uuid(), 'log_name' => 'default', 'description' => 'bulk', 'created_at' => $now, 'updated_at' => $now];
    }

    foreach (array_chunk($rows, 500) as $chunk) {
        DB::table('activity_log')->insert($chunk);
    }

    $newestIds = Activity::query()->latest('id')->limit(2)->pluck('public_id')->all();

    $this->actingAs($admin);
    $ids = array_column(activityExportRows($this), 'id');

    expect($ids)->toHaveCount(10_000)
        ->and(array_slice($ids, 0, 2))->toBe($newestIds);
});

it('refuses to read or change another user\'s notifications', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $owner->notifyNow(new SecondFactorChangedNotification(ActivityEventEnum::TwoFactorConfirmed));
    $id = (string) $owner->notifications()->firstOrFail()->id;

    $this->actingAs($other)->getJson(route('notifications.index'))->assertOk()->assertJsonPath('total', 0);
    $this->actingAs($other)->postJson(route('notifications.read'), ['ids' => [$id]])->assertOk();
    $this->actingAs($other)->postJson(route('notifications.read'), ['all' => true])->assertOk();

    expect($owner->unreadNotifications()->count())->toBe(1);

    $owner->notifications()->update(['read_at' => now()]);
    $this->actingAs($other)->postJson(route('notifications.unread'), ['ids' => [$id]])->assertOk();

    expect($owner->unreadNotifications()->count())->toBe(0);
});

it('refuses activity export without the activity-log permission', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('admin.activity-logs.export'))
        ->assertForbidden();
});

it('caps notification mark-read ids at 100 and rejects non-uuid ids', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->postJson(route('notifications.read'), ['ids' => array_fill(0, 101, (string) str()->uuid())])
        ->assertUnprocessable();
    $this->actingAs($user)->postJson(route('notifications.read'), ['ids' => ['1 OR 1=1']])
        ->assertUnprocessable();
});
