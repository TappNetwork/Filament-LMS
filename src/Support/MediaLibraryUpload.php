<?php

declare(strict_types=1);

namespace Tapp\FilamentLms\Support;

use Filament\Forms\Components\SpatieMediaLibraryFileUpload;

final class MediaLibraryUpload
{
    /**
     * Spatie Media Library's default maximum file size, in bytes.
     */
    public const int DEFAULT_MAX_FILE_SIZE_BYTES = 1024 * 1024 * 10;

    /**
     * Filament `maxSize()` expects kilobytes. Read the media-library byte
     * limit at call time so a consuming app can raise the config after boot.
     */
    public static function maxSizeInKilobytes(): int
    {
        $bytes = (int) config('media-library.max_file_size', self::DEFAULT_MAX_FILE_SIZE_BYTES);

        if ($bytes < 1) {
            $bytes = self::DEFAULT_MAX_FILE_SIZE_BYTES;
        }

        return max(1, intdiv($bytes, 1024));
    }

    public static function constrain(SpatieMediaLibraryFileUpload $field): SpatieMediaLibraryFileUpload
    {
        return $field->maxSize(fn (): int => self::maxSizeInKilobytes());
    }
}
