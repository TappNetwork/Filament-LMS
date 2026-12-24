<?php

declare(strict_types=1);

namespace Tapp\FilamentLms\Mcp\Support;

/**
 * laravel/mcp instantiates every attribute on a tool while listing or calling it.
 * The LMS tools are tagged with AbilityGroup from the optional tapp/filament-mcp
 * package, so that class must exist even when the package is not installed.
 */
final class OptionalAbilityGroup
{
    public const ATTRIBUTE = 'Tapp\\FilamentMcp\\Attributes\\AbilityGroup';

    public static function ensureRegistered(): void
    {
        if (class_exists(self::ATTRIBUTE)) {
            return;
        }

        require __DIR__.'/filament-mcp-ability-group-fallback.php';
    }
}
