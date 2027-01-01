<?php

namespace Tapp\FilamentLms\Resources\ImageResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use Tapp\FilamentLms\Concerns\CreatesRecordsInTransaction;
use Tapp\FilamentLms\Resources\ImageResource;

class CreateImage extends CreateRecord
{
    use CreatesRecordsInTransaction;

    protected static string $resource = ImageResource::class;
}
