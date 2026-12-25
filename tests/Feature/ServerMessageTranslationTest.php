<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Lang;

/**
 * The literal texts passed to `__()`, `trans()` or `Lang::get()` in PHP code, and to `__()` or `@lang()` in views.
 *
 * @return list<string>
 */
function translatedLiterals(string $contents): array
{
    preg_match_all('/(?:\b__|\btrans|\bLang::get|@lang)\(\s*(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\$]|\\\\.)*")\s*[,)]/', $contents, $matches);

    return array_map(static fn (string $literal): string => $literal[0] === '"'
        ? stripcslashes(substr($literal, 1, -1))
        : strtr(substr($literal, 1, -1), ["\\'" => "'", '\\\\' => '\\']), $matches[1]);
}

/** @return list<string> the placeholders of a text, such as `:name` */
function translationPlaceholders(string $text): array
{
    preg_match_all('/:[a-zA-Z]\w*/', $text, $matches);
    sort($matches[0]);

    return $matches[0];
}

// The person would read English next to translated text. The packages listed show their messages in the
// product's own pages and mails.
it('has a text for every server message', function (string $locale): void {
    $texts = collect([
        app_path(),
        resource_path('views'),
        base_path('vendor/laravel/framework/src/Illuminate/Notifications/resources/views'),
        base_path('vendor/laravel/fortify/src/Actions'),
        base_path('vendor/laravel/fortify/src/Http'),
        base_path('vendor/laravel/passkeys/src'),
        base_path('vendor/qiick/laravel-access/src'),
        base_path('vendor/qiick/laravel-oidc/src'),
    ])
        ->flatMap(fn (string $directory): array => File::allFiles($directory))
        ->filter(fn (SplFileInfo $file): bool => $file->getExtension() === 'php')
        ->flatMap(fn (SplFileInfo $file): array => translatedLiterals((string) file_get_contents($file->getPathname())))
        ->unique();

    $missing = $texts->reject(fn (string $text): bool => Lang::hasForLocale($text, $locale));
    $wrongPlaceholders = $texts
        ->filter(fn (string $text): bool => str_contains($text, ' ') && Lang::hasForLocale($text, $locale))
        ->reject(fn (string $text): bool => translationPlaceholders($text) === translationPlaceholders((string) Lang::get($text, [], $locale)));

    expect($texts->count())->toBeGreaterThan(150)
        ->and($missing->values()->all())->toBe([])
        ->and($wrongPlaceholders->values()->all())->toBe([]);
})->with(['it', 'de']);
