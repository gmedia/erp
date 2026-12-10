<?php

namespace App\Support;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;

/**
 * Resolves the disk that stores and serves public branding assets (company
 * logo, entity logo, favicon).
 *
 * Branding files must be readable by the browser without authentication, so on
 * object storage they live in the public bucket (`public_assets`), separate
 * from the private bucket (`s3`) that holds exports, backups and attachments.
 * Setting BRANDING_DISK overrides the resolution; otherwise `public_assets`
 * is used when the upload disk is `s3`, and the upload disk itself on
 * local/public setups so existing installs and tests keep working unchanged.
 */
final class BrandingStorage
{
    public static function diskName(): string
    {
        $configured = config('filesystems.branding_disk');

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        $uploadDisk = (string) config('uploads.disk', config('filesystems.default', 'local'));

        if ($uploadDisk === 's3' && config('filesystems.disks.public_assets') !== null) {
            return 'public_assets';
        }

        return $uploadDisk;
    }

    public static function disk(): FilesystemAdapter
    {
        return Storage::disk(self::diskName());
    }

    public static function url(string $path): string
    {
        return self::disk()->url($path);
    }

    public static function deleteIfExists(?string $path): void
    {
        if ($path === null || $path === '') {
            return;
        }

        self::disk()->delete($path);
    }
}
