<?php

declare(strict_types=1);

use App\Enums\ActivityEventEnum;
use Illuminate\Support\Facades\File;
use Qiick\Settings\Data\SettingChangeData;

/**
 * The activity log shows events and log names through `activityLog.events.*` and
 * `activityLog.logs.*`; a missing key leaks the raw snake_case name into the UI (#150).
 */
function activityLogTranslations(string $locale): array
{
    $translations = json_decode(File::get(resource_path("js/locales/{$locale}.json")), true, flags: JSON_THROW_ON_ERROR);

    return $translations['activityLog'];
}

/**
 * Literal arguments of `->event('…')`, `useLog('…')`, `activity('…')` and `useLogName('…')` in app/.
 *
 * @return array{events: list<string>, logs: list<string>}
 */
function activityNamesWrittenByTheApp(): array
{
    $events = [];
    $logs = [];

    foreach (File::allFiles(app_path()) as $sourceFile) {
        $source = $sourceFile->getContents();

        preg_match_all("/->event\\('([a-z][a-z0-9_.-]*)'\\)/", $source, $eventMatches);
        preg_match_all("/(?:useLog|useLogName|activity)\\('([a-z_-]+)'\\)/", $source, $logMatches);

        $events = [...$events, ...$eventMatches[1]];
        $logs = [...$logs, ...$logMatches[1]];
    }

    return ['events' => array_values(array_unique($events)), 'logs' => array_values(array_unique($logs))];
}

test('every event the app writes is offered in the activity log filter', function () {
    expect(ActivityEventEnum::values())->toContain(...activityNamesWrittenByTheApp()['events']);
});

test('every activity event and log name has a label in each locale', function (string $locale) {
    $translations = activityLogTranslations($locale);

    foreach (ActivityEventEnum::values() as $eventName) {
        $label = data_get($translations['events'], $eventName);

        expect($label)->toBeString()->not->toBeIn(['', $eventName]);
    }

    foreach ([SettingChangeData::CREATED, SettingChangeData::UPDATED, SettingChangeData::CLEARED] as $operation) {
        expect(data_get($translations, 'descriptions.settings.'.$operation))->toBeString()->not->toBeEmpty();
    }

    foreach ([...activityNamesWrittenByTheApp()['logs'], 'default'] as $logName) {
        expect($translations['logs'])->toHaveKey($logName);
    }
})->with(fn (): array => array_map(
    static fn (string $catalogue): string => basename($catalogue, '.json'),
    glob(dirname(__DIR__, 3).'/resources/js/locales/*.json') ?: [],
));
