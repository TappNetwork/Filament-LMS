<?php

declare(strict_types=1);

use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tapp\FilamentLms\Mcp\LmsServer;
use Tapp\FilamentLms\Mcp\Support\OptionalAbilityGroup;
use Tapp\FilamentLms\Tests\TestCase;
use Tapp\FilamentLms\Tests\TestUser;

require __DIR__.'/bootstrap-without-ability-group.php';

$case = new class('mcp-without-ability-group') extends TestCase
{
    public function bootApplication(): void
    {
        $this->setUp();
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $headers
     */
    public function postMcp(array $data, array $headers = []): TestResponse
    {
        return $this->postJson('/mcp/lms', $data, $headers);
    }
};

$case->bootApplication();

$admin = new class extends TestUser
{
    public function isLmsAdmin(): bool
    {
        return true;
    }
};
$admin->forceFill([
    'name' => 'Admin',
    'email' => 'optional-group@example.com',
    'password' => bcrypt('password'),
])->save();

Sanctum::actingAs($admin);

$list = $case->postMcp([
    'jsonrpc' => '2.0',
    'id' => 1,
    'method' => 'tools/list',
], ['Accept' => 'application/json, text/event-stream']);

if ($list->status() !== 200) {
    fwrite(STDERR, 'tools/list failed with HTTP '.$list->status()."\n".$list->getContent()."\n");
    exit(1);
}

$names = array_column($list->json('result.tools') ?? [], 'name');

if (! in_array('list_courses', $names, true) || count($names) !== count(LmsServer::TOOLS)) {
    fwrite(STDERR, 'tools/list did not return the LMS tools: '.json_encode($names)."\n");
    exit(1);
}

$call = $case->postMcp([
    'jsonrpc' => '2.0',
    'id' => 2,
    'method' => 'tools/call',
    'params' => [
        'name' => 'list_courses',
        'arguments' => [],
    ],
], ['Accept' => 'application/json, text/event-stream']);

if ($call->status() !== 200) {
    fwrite(STDERR, 'tools/call failed with HTTP '.$call->status()."\n".$call->getContent()."\n");
    exit(1);
}

if (! str_contains($call->getContent(), 'courses')) {
    fwrite(STDERR, "tools/call did not return courses.\n".$call->getContent()."\n");
    exit(1);
}

$abilityGroupFile = (new ReflectionClass(OptionalAbilityGroup::ATTRIBUTE))->getFileName();

if (! is_string($abilityGroupFile) || ! str_contains($abilityGroupFile, 'filament-mcp-ability-group-fallback.php')) {
    fwrite(STDERR, "AbilityGroup was not loaded from the package fallback.\n");
    exit(1);
}

fwrite(STDOUT, "listed and called LMS MCP tools without the optional ability group package\n");
