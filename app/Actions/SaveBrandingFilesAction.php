<?php

declare(strict_types=1);

namespace App\Actions;

use App\Services\BrandingStorageService;
use App\Services\SettingsRepositoryService;
use Illuminate\Http\UploadedFile;

/** Saves instance branding after the new files are available for readers. */
final class SaveBrandingFilesAction
{
    public function __construct(
        private readonly SettingsRepositoryService $settings,
        private readonly BrandingStorageService $storage,
    ) {}

    /**
     * @param  array<string, UploadedFile>  $uploads  setting key to new file
     * @param  list<string>  $removals
     * @return array<string, string|null>
     */
    public function execute(array $uploads, array $removals): array
    {
        $settings = $this->settings->all();
        $current = [];

        foreach (SettingsRepositoryService::BRANDING_ASSETS as $key) {
            $current[$key] = $settings[$key] ?? null;
        }

        return $this->storage->replace('branding', $current, $uploads, $removals, function (array $changes): void {
            if ($changes !== []) {
                $this->settings->save($changes);
            }
        });
    }
}
