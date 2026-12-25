<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\ActivityEventEnum;
use App\Http\Requests\Concerns\ValidatesListPerPageTrait;
use App\Http\Requests\Concerns\ValidatesSearchQueryTrait;
use App\Support\RequestText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Qiick\Audit\Models\Activity;

/**
 * Validates the activity log filters (user, action, log, date range) on top of search and
 * pagination. An unknown action is ignored rather than rejected, as in qiick-io/excubia-app.
 */
final class ActivityLogRequest extends FormRequest
{
    use ValidatesListPerPageTrait;
    use ValidatesSearchQueryTrait;

    /**
     * Log names written by the app: models (`default`), logins (`auth`), settings, LDAP sync.
     *
     * @var list<string>
     */
    public const LOG_NAMES = ['default', 'auth', 'settings', 'ldap', 'access'];

    public function authorize(): bool
    {
        return Gate::allows('viewAny', Activity::class);
    }

    /**
     * The page soft-validates its query in {@see activityFilters()}. An export is a record, so a
     * filter it cannot apply is refused instead of giving an empty or an unfiltered file.
     *
     * @return array<string, array<mixed>|string>
     */
    public function rules(): array
    {
        if (! $this->routeIs('admin.activity-logs.export')) {
            return [];
        }

        return [
            'event' => ['nullable', Rule::enum(ActivityEventEnum::class)],
            'log_name' => ['nullable', Rule::in(self::LOG_NAMES)],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
            'search' => ['nullable', 'string', 'max:'.self::SEARCH_MAX_LENGTH],
            'format' => ['nullable', 'string'],
        ];
    }

    /**
     * The filters for ActivityLogService and the page, normalized.
     *
     * @return array{search: string, user_ids: list<int>, user_id: int|null, event: string, log_name: string, date_from: string, date_to: string}
     */
    public function activityFilters(): array
    {
        $userIds = $this->userIds();
        $event = RequestText::from($this, 'event');
        $logName = RequestText::from($this, 'log_name');

        return [
            'search' => $this->validatedSearch($this),
            'user_ids' => $userIds,
            'user_id' => count($userIds) === 1 ? $userIds[0] : null,
            'event' => ActivityEventEnum::tryFrom($event) !== null ? $event : '',
            'log_name' => in_array($logName, self::LOG_NAMES, true) ? $logName : '',
            'date_from' => RequestText::from($this, 'date_from'),
            'date_to' => RequestText::from($this, 'date_to'),
        ];
    }

    /** What the person typed in the user filter, to find its options. */
    public function userSearch(): string
    {
        return $this->validatedSearch($this, 'user_search');
    }

    public function perPage(): int
    {
        return $this->validatedListPerPage($this);
    }

    /**
     * Causer ids from `user_ids[]`, a comma-separated `user_ids` string (FilterBar), or the
     * single `user_id` of a deep link.
     *
     * @return list<int>
     */
    private function userIds(): array
    {
        $raw = $this->input('user_ids', $this->input('user_id'));

        if (is_string($raw)) {
            $ids = explode(',', $raw);
        } elseif (is_array($raw)) {
            $ids = $raw;
        } else {
            $ids = [$raw];
        }

        return array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): int => (int) $id, $ids),
            static fn (int $id): bool => $id > 0,
        )));
    }
}
