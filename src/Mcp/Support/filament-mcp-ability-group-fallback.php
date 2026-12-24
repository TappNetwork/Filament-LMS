<?php

declare(strict_types=1);

namespace Tapp\FilamentMcp\Attributes;

use Attribute;

if (class_exists(AbilityGroup::class, false)) {
    return;
}

/**
 * Stand-in for the optional tapp/filament-mcp attribute so MCP reflection can
 * instantiate tool tags when that package is not installed.
 *
 * This class lives in tapp/filament-mcp's namespace on purpose: the LMS tools
 * are tagged with that package's AbilityGroup, and laravel/mcp instantiates
 * every attribute class while listing or calling a tool.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class AbilityGroup
{
    public function __construct(
        public string $name,
    ) {}
}
