<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Tapp\FilamentLms\Mcp\Support\OptionalAbilityGroup;

$vendorDir = dirname(__DIR__, 2).'/vendor';

require $vendorDir.'/composer/platform_check.php';
require $vendorDir.'/composer/ClassLoader.php';

$loader = new ClassLoader($vendorDir);

foreach (require $vendorDir.'/composer/autoload_namespaces.php' as $prefix => $paths) {
    $loader->set($prefix, $paths);
}

$psr4 = require $vendorDir.'/composer/autoload_psr4.php';
unset($psr4['Tapp\\FilamentMcp\\']);

foreach ($psr4 as $prefix => $paths) {
    $loader->setPsr4($prefix, $paths);
}

$classMap = array_filter(
    require $vendorDir.'/composer/autoload_classmap.php',
    fn (string $class): bool => ! str_starts_with($class, 'Tapp\\FilamentMcp\\'),
    ARRAY_FILTER_USE_KEY,
);
$loader->addClassMap($classMap);
$loader->register(true);

// Rely on the package Composer files autoload entry to register the fallback.
foreach (require $vendorDir.'/composer/autoload_files.php' as $file) {
    require_once $file;
}

if (! class_exists(OptionalAbilityGroup::ATTRIBUTE, false)) {
    fwrite(STDERR, "Fallback AbilityGroup was not registered by Composer autoload.\n");
    exit(1);
}

$abilityGroupFile = (new ReflectionClass(OptionalAbilityGroup::ATTRIBUTE))->getFileName();

if (! is_string($abilityGroupFile) || ! str_contains($abilityGroupFile, 'filament-mcp-ability-group-fallback.php')) {
    fwrite(STDERR, "Expected the fallback AbilityGroup class, got [{$abilityGroupFile}].\n");
    exit(1);
}

return $loader;
