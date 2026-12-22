<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Organisation;
use App\Services\BrandingStorageService;
use Illuminate\Http\UploadedFile;

/** Saves organisation overlay colours and branding files on the configured storage disk. */
final class UpdateOrganisationBrandingAction
{
    public function __construct(private readonly BrandingStorageService $storage) {}

    /**
     * @param  array{brand_color: string|null, brand_color_dark: string|null}  $colours
     * @param  array{logo?: UploadedFile, logo_dark?: UploadedFile}  $uploads
     * @param  list<'logo'|'logo_dark'>  $removals
     */
    public function execute(Organisation $organisation, array $colours, array $uploads, array $removals): Organisation
    {
        $current = ['logo' => $organisation->logo_path, 'logo_dark' => $organisation->logo_dark_path];

        $this->storage->replace('branding/organisations/'.$organisation->getKey(), $current, $uploads, $removals, function (array $changes) use ($organisation, $colours): void {
            foreach ($changes as $key => $path) {
                $colours[$key.'_path'] = $path;
            }

            $organisation->forceFill($colours)->save();
        });

        return $organisation->refresh();
    }
}
