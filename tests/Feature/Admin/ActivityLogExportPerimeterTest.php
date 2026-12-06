<?php

declare(strict_types=1);

use App\Enums\ActivityEventEnum;
use App\Models\Activity;
use App\Models\User;
use App\Notifications\SecondFactorChangedNotification;
use Illuminate\Support\Facades\DB;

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
    $own = createOrganizationWithOwner($actor);
    $foreignUser = User::factory()->create();
    $foreign = createOrganizationWithOwner($foreignUser);
    $visible = activity()->performedOn($own)->causedBy($actor)->log('own');
    $hidden = activity()->performedOn($foreign)->causedBy($foreignUser)->log('foreign');
    $instance = activity()->causedBy($foreignUser)->log('instance-level');

    $this->actingAs($actor);
    $ids = array_column(activityExportRows($this), 'id');

    expect($ids)->toContain($visible->id)
        ->not->toContain($hidden->id)
        ->not->toContain($instance->id);
});

it('masks causer and subject ids the index already hides outside the perimeter', function () {
    $actor = permissionAdmin();
    $own = createOrganizationWithOwner($actor);
    $outsider = User::factory()->create(['email' => 'outsider@example.test']);
    createOrganizationWithOwner($outsider);
    $causerMasked = activity()->performedOn($own)->causedBy($outsider)->log('outsider touched own org');
    $subjectMasked = activity()
        ->performedOn($outsider)
        ->causedBy($actor)
        ->withProperties(['organisation_id' => $own->id])
        ->log('outsider as subject on own org');

    $this->actingAs($actor);

    $indexRows = collect($this->get(route('admin.activity-logs.index'))->assertOk()->viewData('page')['props']['activityLogs']['data']);
    $exportRows = collect(activityExportRows($this));

    $indexCauserRow = $indexRows->firstWhere('id', $causerMasked->id);
    $exportCauserRow = $exportRows->firstWhere('id', $causerMasked->id);
    $indexSubjectRow = $indexRows->firstWhere('id', $subjectMasked->id);
    $exportSubjectRow = $exportRows->firstWhere('id', $subjectMasked->id);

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
    $rows = array_fill(0, 10_005, ['log_name' => 'default', 'description' => 'bulk', 'created_at' => $now, 'updated_at' => $now]);

    foreach (array_chunk($rows, 500) as $chunk) {
        DB::table('activity_log')->insert($chunk);
    }

    $newestId = (int) Activity::query()->max('id');

    $this->actingAs($admin);
    $ids = array_column(activityExportRows($this), 'id');

    expect($ids)->toHaveCount(10_000)
        ->and($ids[0])->toBeGreaterThan($ids[1])
        ->and($ids)->toContain($newestId);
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
