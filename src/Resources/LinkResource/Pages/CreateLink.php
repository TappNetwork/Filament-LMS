<?php

namespace Tapp\FilamentLms\Resources\LinkResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use Tapp\FilamentLms\Concerns\CreatesRecordsInTransaction;
use Tapp\FilamentLms\Resources\LinkResource;

class CreateLink extends CreateRecord
{
    use CreatesRecordsInTransaction;

    protected static string $resource = LinkResource::class;
}
