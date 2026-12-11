<?php

declare(strict_types=1);

namespace Tapp\FilamentLms\Forms;

use Filament\Forms\Components\Field;
use Filament\Forms\Components\FileUpload;
use SpykApp\UppyUpload\Forms\Components\UppyUpload;
use Tapp\FilamentLms\Services\CommonCartridge\CartridgeImportStarter;

final class ScormPackageUploadField
{
    public static function make(int $maxUploadSizeKb): Field
    {
        $helperText = 'Upload a SCORM 1.2 or Articulate Storyline / Rise ZIP export. Large packages may take a minute to upload.';
        $acceptedFileTypes = [
            'application/zip',
            'application/x-zip-compressed',
            'application/octet-stream',
        ];

        if (CartridgeImportStarter::usesMultipartUpload()) {
            return self::uppyField($maxUploadSizeKb, $helperText, $acceptedFileTypes);
        }

        return FileUpload::make('file')
            ->label('ZIP package')
            ->required()
            ->storeFiles(false)
            ->acceptedFileTypes($acceptedFileTypes)
            ->rules(['mimes:zip'])
            ->maxSize($maxUploadSizeKb)
            ->helperText($helperText);
    }

    /**
     * @param  list<string>  $acceptedFileTypes
     */
    private static function uppyField(int $maxUploadSizeKb, string $helperText, array $acceptedFileTypes): Field
    {
        $importStarter = app(CartridgeImportStarter::class);
        $chunkSize = (int) config('filament-lms.common_cartridge_import.multipart_upload.chunk_size', 5 * 1024 * 1024);

        return UppyUpload::make('file')
            ->label('ZIP package')
            ->required()
            ->disk($importStarter->storageDisk())
            ->directory($importStarter->storageDirectory())
            ->acceptedFileTypes($acceptedFileTypes)
            ->maxFileSize($maxUploadSizeKb * 1024)
            ->chunkSize($chunkSize)
            ->single()
            ->webcam(false)
            ->screenCapture(false)
            ->audio(false)
            ->imageEditor(false)
            ->note($helperText)
            ->helperText($helperText);
    }
}
