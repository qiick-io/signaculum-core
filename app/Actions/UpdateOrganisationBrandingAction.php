<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Organisation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Saves per-organisation logo files and brand colours for login/consent overlays.
 *
 * @side-effect Writes/deletes files under `branding/organisations/{id}/` on the local disk.
 */
final class UpdateOrganisationBrandingAction
{
    /**
     * @param  array{brand_color: string|null, brand_color_dark: string|null}  $colours
     * @param  array{logo?: UploadedFile, logo_dark?: UploadedFile}  $uploads
     * @param  list<'logo'|'logo_dark'>  $removals
     */
    public function execute(Organisation $organisation, array $colours, array $uploads, array $removals): Organisation
    {
        $attributes = [
            'brand_color' => $colours['brand_color'],
            'brand_color_dark' => $colours['brand_color_dark'],
        ];

        if (isset($uploads['logo']) || in_array('logo', $removals, true)) {
            $this->deletePath($organisation->logo_path);
            $attributes['logo_path'] = isset($uploads['logo'])
                ? $this->store($organisation, $uploads['logo'])
                : null;
        }

        if (isset($uploads['logo_dark']) || in_array('logo_dark', $removals, true)) {
            $this->deletePath($organisation->logo_dark_path);
            $attributes['logo_dark_path'] = isset($uploads['logo_dark'])
                ? $this->store($organisation, $uploads['logo_dark'])
                : null;
        }

        $organisation->forceFill($attributes)->save();

        return $organisation->refresh();
    }

    /**
     * @throws RuntimeException when the disk refuses the file
     */
    private function store(Organisation $organisation, UploadedFile $upload): string
    {
        $directory = 'branding/organisations/'.$organisation->getKey();
        $path = $upload->storeAs($directory, Str::random(20).'.'.strtolower($upload->getClientOriginalExtension()), 'local');

        if ($path === false) {
            throw new RuntimeException('The organisation branding file could not be stored.');
        }

        return $path;
    }

    private function deletePath(mixed $path): void
    {
        if (is_string($path) && $path !== '') {
            Storage::disk('local')->delete($path);
        }
    }
}
