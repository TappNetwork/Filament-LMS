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
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class AbilityGroup
{
    public function __construct(
        public string $name,
    ) {}
}
