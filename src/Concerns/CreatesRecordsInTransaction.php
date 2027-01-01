<?php

declare(strict_types=1);

namespace Tapp\FilamentLms\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * Filament panels leave database transactions off by default. Resource create
 * pages persist the record before attaching media, so a media failure would
 * otherwise leave an orphan row. Wrap create so the insert rolls back with it.
 */
trait CreatesRecordsInTransaction
{
    public function create(bool $another = false): void
    {
        DB::transaction(function () use ($another): void {
            parent::create($another);
        });
    }
}
