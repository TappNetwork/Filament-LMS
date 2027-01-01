<?php

namespace Tapp\FilamentLms\Resources\DocumentResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use Tapp\FilamentLms\Concerns\CreatesRecordsInTransaction;
use Tapp\FilamentLms\Resources\DocumentResource;

class CreateDocument extends CreateRecord
{
    use CreatesRecordsInTransaction;

    protected static string $resource = DocumentResource::class;
}
