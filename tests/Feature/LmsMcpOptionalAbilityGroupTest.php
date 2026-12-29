<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;
use Tapp\FilamentLms\Mcp\LmsServer;
use Tapp\FilamentMcp\Discovery\ToolAbility;

beforeEach(function () {
    if (! class_exists(LmsServer::class)) {
        $this->markTestSkipped('laravel/mcp is required to run LMS MCP tests.');
    }
});

test('mcp tools can be listed and called when the optional ability group class is missing', function () {
    $root = dirname(__DIR__, 2);

    $process = new Process(
        [PHP_BINARY, $root.'/tests/Support/run-mcp-without-ability-group.php'],
        $root,
    );
    $process->setTimeout(120);
    $process->run();

    expect($process->isSuccessful())
        ->toBeTrue(trim($process->getOutput()."\n".$process->getErrorOutput()));
});

test('lms tools stay in the LMS ability group when filament-mcp is installed', function () {
    if (! class_exists(ToolAbility::class)) {
        $this->markTestSkipped('tapp/filament-mcp is required for ability groups.');
    }

    foreach (LmsServer::TOOLS as $tool) {
        expect(ToolAbility::group(app($tool)))->toBe('LMS', $tool);
    }
});
