<?php

declare(strict_types=1);

namespace App\Services;

use Closure;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Stores validated branding files on the configured disk. Existing paths can
 * still be resolved on the legacy local disk after operators move to shared storage.
 */
final class BrandingStorageService
{
    /** Remove generated organisation files from both the configured and legacy disks. */
    public function deleteOrganisationFiles(string $organisationId): void
    {
        $directory = 'branding/organisations/'.$organisationId;

        foreach (array_unique([config()->string('filesystems.default'), 'local']) as $disk) {
            Storage::disk($disk)->deleteDirectory($directory);
        }
    }

    public function diskFor(string $path): ?FilesystemAdapter
    {
        $disk = Storage::disk();
        if ($disk->exists($path)) {
            return $disk;
        }

        $legacy = Storage::disk('local');

        return $legacy->exists($path) ? $legacy : null;
    }

    /**
     * Publish replacements before saving references. Keep old files available
     * until the reference commits and remove unpublished files if a write fails.
     *
     * @param  array<string, mixed>  $current
     * @param  array<string, UploadedFile>  $uploads
     * @param  list<string>  $removals
     * @param  Closure(array<string, string|null>): void  $save
     * @return array<string, string|null>
     */
    public function replace(string $directory, array $current, array $uploads, array $removals, Closure $save): array
    {
        $diskName = config()->string('filesystems.default');
        $disk = Storage::disk($diskName);
        $changes = [];

        try {
            foreach (array_keys($current) as $key) {
                if (! isset($uploads[$key]) && ! in_array($key, $removals, true)) {
                    continue;
                }

                $upload = $uploads[$key] ?? null;
                $path = $upload?->storeAs($directory, Str::random(20).'.'.strtolower($upload->getClientOriginalExtension()), $diskName);
                if ($path === false) {
                    throw new RuntimeException('The branding file could not be stored.');
                }

                $changes[$key] = $path;
            }

            $save($changes);
        } catch (Throwable $exception) {
            foreach (array_filter($changes, 'is_string') as $path) {
                rescue(fn () => $disk->delete($path));
            }

            throw $exception;
        }

        DB::afterCommit(function () use ($current, $changes): void {
            foreach (array_intersect_key($current, $changes) as $path) {
                if (is_string($path) && $path !== '') {
                    rescue(fn () => $this->diskFor($path)?->delete($path));
                }
            }
        });

        return $changes;
    }
}
