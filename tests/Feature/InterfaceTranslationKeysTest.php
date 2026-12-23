<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\SplFileInfo;

/** Whether the key names a text, alone or as an i18next plural (`key_one`, `key_other`). */
function hasInterfaceText(array $messages, string $key): bool
{
    return is_string(data_get($messages, $key)) || is_string(data_get($messages, "{$key}_other"));
}

// i18next shows the key itself when a text is missing, so the page prints `common.noResults`.
it('has a text for every literal translation key of the interface', function (string $locale): void {
    $messages = json_decode(File::get(resource_path("js/locales/{$locale}.json")), true, flags: JSON_THROW_ON_ERROR);
    $keys = collect(File::allFiles(resource_path('js')))
        ->filter(fn (SplFileInfo $file): bool => in_array($file->getExtension(), ['ts', 'tsx'], true))
        ->flatMap(function (SplFileInfo $file): array {
            preg_match_all('/\bt\(\s*\'([\w-]+(?:\.[\w-]+)+)\'/', $file->getContents(), $matches);

            return $matches[1];
        })
        ->unique();

    expect($keys->count())->toBeGreaterThan(500)
        ->and($keys->reject(fn (string $key): bool => hasInterfaceText($messages, $key))->values()->all())->toBe([]);
})->with(['en', 'it', 'de']);
