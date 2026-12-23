<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\ActivityEventEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ActivityLogRequest;
use App\Http\Resources\ActivityLogResource;
use App\Models\User;
use App\Services\Access\OrganisationPerimeterService;
use App\Services\ActivityLogService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Qiick\Audit\Models\Activity;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Activity log browser with user, action, log and date filters, for instance admins
 * (ActivityPolicy). Copied from qiick-io/excubia-app and adapted to Signaculum admin.
 */
final class ActivityLogController extends Controller
{
    /**
     * ponytail: sync stream cap — queue/zip export if product needs more than 10k rows.
     */
    private const EXPORT_ROW_LIMIT = 10_000;

    public function index(ActivityLogRequest $request, ActivityLogService $activityLogs, OrganisationPerimeterService $perimeter): Response
    {
        Gate::authorize('viewAny', Activity::class);

        /** @var User $actor */
        $actor = $request->user();
        $filters = $request->activityFilters();

        return Inertia::render('admin/activity-logs/index', [
            'activityLogs' => ActivityLogResource::collection($activityLogs->filteredQuery($actor, $filters)
                ->paginate($request->perPage())
                ->withQueryString()),
            // Options for the user filter (NativeSelect). Cap keeps the page light.
            'users' => $perimeter->visibleUsers($actor, 'manage')
                ->orderBy('first_name')
                ->orderBy('last_name')
                ->limit(100)
                ->get(['id', 'first_name', 'last_name', 'email'])
                ->map(fn (User $user): array => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email]),
            'events' => ActivityEventEnum::values(),
            'logNames' => ActivityLogRequest::LOG_NAMES,
            'filters' => $filters,
            'exportRowLimit' => self::EXPORT_ROW_LIMIT,
        ]);
    }

    /**
     * Stream filtered activity logs as CSV or JSON (same filters and perimeter as index).
     *
     * Side effects: writes an `activity_exported` audit row after the stream finishes
     * (who, filters, format, exported row count).
     */
    public function export(ActivityLogRequest $request, ActivityLogService $activityLogs): StreamedResponse
    {
        Gate::authorize('viewAny', Activity::class);

        /** @var User $actor */
        $actor = $request->user();
        $format = strtolower($request->string('format')->toString());

        if (! in_array($format, ['csv', 'json'], true)) {
            $format = 'csv';
        }

        $filters = $request->activityFilters();
        // lazyByIdDesc (not cursor): MorphTo causer/subject eager loads must stay hydrated under Model::shouldBeStrict,
        // and descending order keeps the newest rows when the 10k cap truncates the result.
        $activities = $activityLogs->filteredQuery($actor, $filters)
            ->limit(self::EXPORT_ROW_LIMIT)
            ->lazyByIdDesc(200);
        $stamp = now('UTC')->format('Y-m-d-His');
        $filename = "activity-logs-{$stamp}.{$format}";

        $logExport = function (int $rowCount) use ($actor, $format, $filters): void {
            activity()
                ->causedBy($actor)
                ->event(ActivityEventEnum::ActivityExported->value)
                ->withProperties([
                    'format' => $format,
                    'filters' => $filters,
                    'row_count' => $rowCount,
                ])
                ->useLog('default')
                ->log('Activity log exported');
        };

        if ($format === 'json') {
            return response()->streamDownload(function () use ($activities, $logExport): void {
                echo '[';
                $isFirst = true;
                $rowCount = 0;

                foreach ($activities as $activity) {
                    /** @var Activity $activity */
                    if (! $isFirst) {
                        echo ',';
                    }

                    $isFirst = false;
                    $rowCount++;
                    echo json_encode($this->exportRow($activity), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }

                echo ']';
                $logExport($rowCount);
            }, $filename, [
                'Content-Type' => 'application/json; charset=UTF-8',
            ]);
        }

        return response()->streamDownload(function () use ($activities, $logExport): void {
            $output = fopen('php://output', 'w');

            if ($output === false) {
                return;
            }

            // UTF-8 BOM for Excel
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, [
                'id',
                'created_at',
                'log_name',
                'event',
                'description',
                'causer_id',
                'causer_email',
                'subject_type',
                'subject_id',
                'changes',
                'properties',
            ]);

            $rowCount = 0;

            foreach ($activities as $activity) {
                /** @var Activity $activity */
                $row = $this->exportRow($activity);
                $rowCount++;
                fputcsv($output, [
                    $this->csvSafeCell($row['id']),
                    $this->csvSafeCell($row['created_at']),
                    $this->csvSafeCell($row['log_name']),
                    $this->csvSafeCell($row['event']),
                    $this->csvSafeCell($row['description']),
                    $this->csvSafeCell($row['causer_id']),
                    $this->csvSafeCell($row['causer_email']),
                    $this->csvSafeCell($row['subject_type']),
                    $this->csvSafeCell($row['subject_id']),
                    $this->csvSafeCell($row['changes']),
                    $this->csvSafeCell($row['properties']),
                ]);
            }

            fclose($output);
            $logExport($rowCount);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @return array{
     *     id: string,
     *     created_at: string|null,
     *     log_name: string|null,
     *     event: string|null,
     *     description: string|null,
     *     causer_id: string|null,
     *     causer_email: string|null,
     *     subject_type: string|null,
     *     subject_id: string|null,
     *     changes: string,
     *     properties: string
     * }
     */
    private function exportRow(Activity $activity): array
    {
        // Ids come from the loaded relations so organisation-perimeter MorphTo constraints
        // hide the same outsiders the index already shows as null.
        $causer = $activity->causer;
        $subject = $activity->subject;
        $email = $causer instanceof User ? $causer->email : null;

        return [
            'id' => $activity->public_id,
            'created_at' => $activity->created_at?->toIso8601String(),
            'log_name' => $activity->log_name,
            'event' => $activity->event,
            'description' => $activity->description,
            'causer_id' => $this->publicId($causer),
            'causer_email' => $email,
            'subject_type' => $subject !== null ? $activity->subject_type : null,
            'subject_id' => $this->publicId($subject),
            'changes' => $this->jsonCell($activity->attribute_changes?->toArray() ?? []),
            'properties' => $this->jsonCell($activity->properties?->toArray() ?? []),
        ];
    }

    /** The UUID that names the record outside the database: internal numbers stay out of the file. */
    private function publicId(?Model $record): ?string
    {
        return match (true) {
            $record === null => null,
            $record instanceof User => $record->subject,
            is_string($record->getKey()) => $record->getKey(),
            default => (string) $record->getAttribute('public_id'),
        };
    }

    /** @param  array<array-key, mixed>  $values */
    private function jsonCell(array $values): string
    {
        return json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
    }

    /**
     * Neutralise Excel / LibreOffice CSV formula injection (=, +, -, @, tab, CR).
     */
    private function csvSafeCell(mixed $value): string
    {
        $string = match (true) {
            $value === null => '',
            is_string($value) => $value,
            is_scalar($value) => (string) $value,
            default => '',
        };

        if ($string !== '' && preg_match('/^[=+\-@\t\r]/', $string) === 1) {
            return "'{$string}";
        }

        return $string;
    }
}
