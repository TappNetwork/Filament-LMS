<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Tapp\FilamentLms\Enums\CompletionMode;
use Tapp\FilamentLms\Models\Course;
use Tapp\FilamentLms\Models\Document;
use Tapp\FilamentLms\Models\Lesson;
use Tapp\FilamentLms\Models\ScormRuntime;
use Tapp\FilamentLms\Models\Step;
use Tapp\FilamentLms\Services\CommonCartridge\CommonCartridgeImportService;
use Tapp\FilamentLms\Services\CommonCartridge\ManifestParser;
use Tapp\FilamentLms\Services\CommonCartridge\ScormPackageStorage;
use Tapp\FilamentLms\Tests\TestUser;

test('authenticated user can load scorm package entry file', function () {
    config([
        'filament-lms.common_cartridge_import.retain_extracted_packages' => true,
        'filament-lms.user_model' => TestUser::class,
    ]);

    $user = TestUser::query()->create([
        'name' => 'Learner',
        'first_name' => 'Learner',
        'last_name' => 'User',
        'email' => 'learner@example.com',
        'password' => bcrypt('password'),
    ]);

    $fixturePath = realpath(__DIR__.'/../fixtures/articulate-rise');
    $service = new CommonCartridgeImportService(new ManifestParser, new ScormPackageStorage);
    $result = $service->import($fixturePath);
    $course = $result['course'];

    $this->actingAs($user);

    $document = Document::query()->first();
    expect($document)->not->toBeNull();

    $response = $this->get(route('filament-lms.scorm-package.show', [
        'document' => $document->id,
        'entry' => 'scormcontent/index.html',
    ]));

    $response->assertSuccessful();
});

test('serves scorm package stored under legacy storage path when local disk uses private root', function () {
    config([
        'filament-lms.user_model' => TestUser::class,
        'filesystems.disks.local.root' => storage_path('app/private'),
    ]);

    $user = TestUser::query()->create([
        'name' => 'Learner',
        'first_name' => 'Learner',
        'last_name' => 'User',
        'email' => 'legacy-learner@example.com',
        'password' => bcrypt('password'),
    ]);

    $packageId = (string) Str::uuid();
    $relativePath = 'lms-scorm-packages/'.$packageId;
    $legacyRoot = storage_path('app/'.$relativePath);
    if (! is_dir($legacyRoot)) {
        mkdir($legacyRoot, 0755, true);
    }
    file_put_contents($legacyRoot.'/index.html', '<html><body>Legacy package</body></html>');

    $course = Course::factory()->create([
        'name' => 'Legacy SCORM Course',
        'slug' => 'legacy-scorm-course',
        'is_private' => false,
    ]);
    $lesson = Lesson::factory()->create(['course_id' => $course->id]);
    $document = Document::query()->create([
        'name' => 'Home',
        'package_disk' => 'local',
        'package_path' => $relativePath,
        'package_launch_path' => 'index.html',
    ]);
    Step::factory()->create([
        'lesson_id' => $lesson->id,
        'material_type' => 'document',
        'material_id' => $document->id,
    ]);

    $this->actingAs($user);

    $response = $this->get(route('filament-lms.scorm-package.show', [
        'document' => $document->id,
        'entry' => 'index.html',
    ]));

    $response->assertSuccessful();
    expect($response->headers->get('content-type'))->toContain('text/html');
});

test('serves nested package assets via path-based urls', function () {
    config([
        'filament-lms.user_model' => TestUser::class,
    ]);

    $user = TestUser::query()->create([
        'name' => 'Learner',
        'first_name' => 'Learner',
        'last_name' => 'User',
        'email' => 'nested-assets@example.com',
        'password' => bcrypt('password'),
    ]);

    $packageId = (string) Str::uuid();
    $relativePath = 'lms-scorm-packages/'.$packageId;
    $packageRoot = storage_path('app/'.$relativePath);
    if (! is_dir($packageRoot)) {
        mkdir($packageRoot, 0755, true);
    }
    mkdir($packageRoot.'/story_content', 0755, true);
    file_put_contents($packageRoot.'/index.html', '<html><script src="story_content/triggers.js"></script></html>');
    file_put_contents($packageRoot.'/story_content/triggers.js', 'window.triggersLoaded = true;');

    $course = Course::factory()->create([
        'name' => 'Nested Assets Course',
        'slug' => 'nested-assets-course',
        'is_private' => false,
    ]);
    $lesson = Lesson::factory()->create(['course_id' => $course->id]);
    $document = Document::query()->create([
        'name' => 'Home',
        'package_disk' => 'local',
        'package_path' => $relativePath,
        'package_launch_path' => 'index.html',
    ]);
    Step::factory()->create([
        'lesson_id' => $lesson->id,
        'material_type' => 'document',
        'material_id' => $document->id,
    ]);

    $this->actingAs($user);

    $this->get(route('filament-lms.scorm-package.show', [
        'document' => $document->id,
        'entry' => 'index.html',
    ]))->assertSuccessful();

    $launchUrl = route('filament-lms.scorm-package.show', [
        'document' => $document->id,
        'entry' => 'index.html',
    ]);
    expect($launchUrl)->toContain('/lms/scorm-package/'.$document->id.'/index.html');
    expect($launchUrl)->not->toContain('?entry=');

    $this->get(route('filament-lms.scorm-package.show', [
        'document' => $document->id,
        'entry' => 'story_content/triggers.js',
    ]))
        ->assertSuccessful()
        ->assertHeader('content-type', 'application/javascript');
});

test('serves svg package assets with script-blocking security headers', function () {
    config([
        'filament-lms.user_model' => TestUser::class,
    ]);

    $user = TestUser::query()->create([
        'name' => 'Learner',
        'first_name' => 'Learner',
        'last_name' => 'User',
        'email' => 'svg-assets@example.com',
        'password' => bcrypt('password'),
    ]);

    $packageId = (string) Str::uuid();
    $relativePath = 'lms-scorm-packages/'.$packageId;
    $packageRoot = storage_path('app/'.$relativePath);
    if (! is_dir($packageRoot)) {
        mkdir($packageRoot, 0755, true);
    }
    file_put_contents($packageRoot.'/icon.svg', '<svg><script>alert(1)</script></svg>');

    $course = Course::factory()->create([
        'name' => 'SVG Assets Course',
        'slug' => 'svg-assets-course',
        'is_private' => false,
    ]);
    $lesson = Lesson::factory()->create(['course_id' => $course->id]);
    $document = Document::query()->create([
        'name' => 'Home',
        'package_disk' => 'local',
        'package_path' => $relativePath,
        'package_launch_path' => 'index.html',
    ]);
    Step::factory()->create([
        'lesson_id' => $lesson->id,
        'material_type' => 'document',
        'material_id' => $document->id,
    ]);

    $this->actingAs($user);

    $this->get(route('filament-lms.scorm-package.show', [
        'document' => $document->id,
        'entry' => 'icon.svg',
    ]))
        ->assertSuccessful()
        ->assertHeader('content-type', 'image/svg+xml')
        ->assertHeader('content-security-policy', "script-src 'none'; sandbox")
        ->assertHeader('x-content-type-options', 'nosniff');
});

test('serves html5 package index with injected bridge for embedded player courses', function () {
    config([
        'filament-lms.user_model' => TestUser::class,
    ]);

    $user = TestUser::query()->create([
        'name' => 'Learner',
        'first_name' => 'Learner',
        'last_name' => 'User',
        'email' => 'html5-bridge@example.com',
        'password' => bcrypt('password'),
    ]);

    $packageId = (string) Str::uuid();
    $relativePath = 'lms-scorm-packages/'.$packageId;
    $packageRoot = storage_path('app/'.$relativePath);
    if (! is_dir($packageRoot)) {
        mkdir($packageRoot, 0755, true);
    }
    file_put_contents($packageRoot.'/index.html', '<html><body>Player</body></html>');

    $course = Course::factory()->create([
        'name' => 'HTML5 Bridge Course',
        'slug' => 'html5-bridge-course',
        'is_private' => false,
        'embedded_player' => true,
        'completion_mode' => CompletionMode::Html5,
    ]);
    $lesson = Lesson::factory()->create(['course_id' => $course->id]);
    $document = Document::query()->create([
        'name' => 'Home',
        'package_disk' => 'local',
        'package_path' => $relativePath,
        'package_launch_path' => 'index.html',
    ]);
    Step::factory()->create([
        'lesson_id' => $lesson->id,
        'material_type' => 'document',
        'material_id' => $document->id,
    ]);

    $this->actingAs($user);

    $response = $this->get(route('filament-lms.scorm-package.show', [
        'document' => $document->id,
        'entry' => 'index.html',
    ]));

    $response->assertSuccessful();
    expect($response->getContent())->toContain('lms-html5-progress')
        ->and($response->getContent())->toContain('hasSeenSlideChange')
        ->and($response->getContent())->toContain('count === 1 && isBeforeUnload');
});

test('serves scorm 1.2 package index with injected storyline bridge for embedded player courses', function () {
    config([
        'filament-lms.user_model' => TestUser::class,
    ]);

    $user = TestUser::query()->create([
        'name' => 'Learner',
        'first_name' => 'Learner',
        'last_name' => 'User',
        'email' => 'scorm12-bridge@example.com',
        'password' => bcrypt('password'),
    ]);

    $packageId = (string) Str::uuid();
    $relativePath = 'lms-scorm-packages/'.$packageId;
    $packageRoot = storage_path('app/'.$relativePath);
    if (! is_dir($packageRoot)) {
        mkdir($packageRoot, 0755, true);
    }
    file_put_contents($packageRoot.'/index_lms.html', '<html><head><script src="lms/scormdriver.js"></script></head><body>Storyline player<script src="html5/lib/scripts/bootstrapper.min.js"></script></body></html>');

    $course = Course::factory()->create([
        'name' => 'Storyline SCORM Course',
        'slug' => 'storyline-scorm-course',
        'is_private' => false,
        'embedded_player' => true,
        'completion_mode' => CompletionMode::Scorm12,
    ]);
    $lesson = Lesson::factory()->create(['course_id' => $course->id]);
    $document = Document::query()->create([
        'name' => 'Home',
        'package_disk' => 'local',
        'package_path' => $relativePath,
        'package_launch_path' => 'index_lms.html',
    ]);
    Step::factory()->create([
        'lesson_id' => $lesson->id,
        'material_type' => 'document',
        'material_id' => $document->id,
    ]);

    $this->actingAs($user);

    $response = $this->get(route('filament-lms.scorm-package.show', [
        'document' => $document->id,
        'entry' => 'index_lms.html',
    ]));

    $response->assertSuccessful();
    expect($response->getContent())->toContain('data-lms-storyline-scorm-bridge')
        ->and($response->getContent())->toContain('data-lms-scorm-api-bridge')
        ->and($response->getContent())->toContain('data-lms-storyline-rustici-driver-hook')
        ->and($response->getContent())->toContain('getCurrentWindowSlide')
        ->and($response->getContent())->toContain('loadTracker')
        ->and($response->getContent())->toContain('lms-scorm-lessons-ready')
        ->and($response->getContent())->toContain('scorm-commit');
});

test('serves rise scorm content pages with injected progress bridge for embedded player courses', function () {
    config([
        'filament-lms.user_model' => TestUser::class,
    ]);

    $user = TestUser::query()->create([
        'name' => 'Learner',
        'first_name' => 'Learner',
        'last_name' => 'User',
        'email' => 'rise-content-bridge@example.com',
        'password' => bcrypt('password'),
    ]);

    $packageId = (string) Str::uuid();
    $relativePath = 'lms-scorm-packages/'.$packageId;
    $packageRoot = storage_path('app/'.$relativePath);
    if (! is_dir($packageRoot)) {
        mkdir($packageRoot, 0755, true);
    }
    mkdir($packageRoot.'/scormcontent', 0755, true);
    file_put_contents($packageRoot.'/scormcontent/index.html', '<html><body>Rise content</body></html>');

    $course = Course::factory()->create([
        'name' => 'Rise SCORM Course',
        'slug' => 'rise-scorm-course',
        'is_private' => false,
        'embedded_player' => true,
        'completion_mode' => CompletionMode::Scorm12,
    ]);
    $lesson = Lesson::factory()->create(['course_id' => $course->id]);
    $document = Document::query()->create([
        'name' => 'Home',
        'package_disk' => 'local',
        'package_path' => $relativePath,
        'package_launch_path' => 'scormdriver/indexAPI.html',
    ]);
    Step::factory()->create([
        'lesson_id' => $lesson->id,
        'material_type' => 'document',
        'material_id' => $document->id,
    ]);

    $this->actingAs($user);

    $response = $this->get(route('filament-lms.scorm-package.show', [
        'document' => $document->id,
        'entry' => 'scormcontent/index.html',
    ]));

    $response->assertSuccessful();
    expect($response->getContent())->toContain('data-lms-rise-scorm-content-bridge')
        ->and($response->getContent())->toContain('data-lms-scorm-api-bridge')
        ->and($response->getContent())->not->toContain('data-lms-storyline-scorm-bridge')
        ->and($response->getContent())->toContain('lms-scorm-lessons-ready')
        ->and($response->getContent())->toContain('scormcontent/');
});

test('does not inject storyline bridge into rise scormdriver launch pages', function () {
    config([
        'filament-lms.user_model' => TestUser::class,
    ]);

    $user = TestUser::query()->create([
        'name' => 'Learner',
        'first_name' => 'Learner',
        'last_name' => 'User',
        'email' => 'rise-launch-bridge@example.com',
        'password' => bcrypt('password'),
    ]);

    $packageId = (string) Str::uuid();
    $relativePath = 'lms-scorm-packages/'.$packageId;
    $packageRoot = storage_path('app/'.$relativePath);
    if (! is_dir($packageRoot)) {
        mkdir($packageRoot, 0755, true);
    }
    mkdir($packageRoot.'/scormdriver', 0755, true);
    file_put_contents(
        $packageRoot.'/scormdriver/indexAPI.html',
        '<html><head><script src="scormdriver.js"></script></head><body>Rise launch</body></html>',
    );

    $course = Course::factory()->create([
        'name' => 'Rise Launch SCORM Course',
        'slug' => 'rise-launch-scorm-course',
        'is_private' => false,
        'embedded_player' => true,
        'completion_mode' => CompletionMode::Scorm12,
    ]);
    $lesson = Lesson::factory()->create(['course_id' => $course->id]);
    $document = Document::query()->create([
        'name' => 'Home',
        'package_disk' => 'local',
        'package_path' => $relativePath,
        'package_launch_path' => 'scormdriver/indexAPI.html',
    ]);
    Step::factory()->create([
        'lesson_id' => $lesson->id,
        'material_type' => 'document',
        'material_id' => $document->id,
    ]);

    $this->actingAs($user);

    $response = $this->get(route('filament-lms.scorm-package.show', [
        'document' => $document->id,
        'entry' => 'scormdriver/indexAPI.html',
    ]));

    $response->assertSuccessful();
    expect($response->getContent())->toContain('data-lms-scorm-api-bridge')
        ->and($response->getContent())->not->toContain('data-lms-storyline-scorm-bridge')
        ->and($response->getContent())->not->toContain('data-lms-storyline-rustici-driver-hook');
});

test('embedded scorm parent bridge listens for iframe course completion messages', function () {
    $html = view('filament-lms::components.scorm-api-bridge', [
        'commitUrl' => 'https://example.test/scorm-commit',
    ])->render();

    expect($html)->toContain('lms-scorm-lessons-ready')
        ->and($html)->toContain('scorm-lessons-ready')
        ->and($html)->toContain('lms-scorm-course-complete')
        ->and($html)->toContain('scorm-course-complete');
});

test('embedded scorm parent bridge seeds the api from the saved bookmark', function () {
    config([
        'filament-lms.user_model' => TestUser::class,
    ]);

    $user = TestUser::query()->create([
        'name' => 'Learner User',
        'email' => 'parent-bridge-resume@example.com',
        'password' => bcrypt('password'),
    ]);

    $course = Course::factory()->create([
        'name' => 'Parent Bridge SCORM Course',
        'slug' => 'parent-bridge-scorm-course',
        'is_private' => false,
        'embedded_player' => true,
        'completion_mode' => CompletionMode::Scorm12,
    ]);

    $this->actingAs($user);

    $renderParentBridge = fn (): string => view('filament-lms::components.scorm-api-bridge', [
        'course' => $course,
        'commitUrl' => 'https://example.test/scorm-commit',
    ])->render();

    $freshHtml = $renderParentBridge();

    expect($freshHtml)->toContain('data-lms-scorm-api-bridge')
        ->and($freshHtml)->toContain('"cmi.core.entry":"ab-initio"')
        ->and($freshHtml)->toContain('"cmi.core.lesson_location":""')
        ->and($freshHtml)->toContain('"cmi.suspend_data":""');

    ScormRuntime::query()->create([
        'course_id' => $course->id,
        'user_id' => $user->id,
        'lesson_status' => 'incomplete',
        'lesson_location' => 'slide-4',
        'suspend_data' => 'rise-bookmark-4',
        'score' => '40',
        'exit_mode' => 'suspend',
    ]);

    $resumedHtml = $renderParentBridge();

    expect($resumedHtml)->toContain('"cmi.suspend_data":"rise-bookmark-4"')
        ->and($resumedHtml)->toContain('"cmi.core.lesson_location":"slide-4"')
        ->and($resumedHtml)->toContain('"cmi.core.score.raw":"40"')
        ->and($resumedHtml)->toContain('"cmi.core.lesson_status":"incomplete"')
        ->and($resumedHtml)->toContain('"cmi.core.entry":"resume"')
        ->and($resumedHtml)->not->toContain('"cmi.core.entry":"ab-initio"');
});

test('a saved scorm bookmark is returned to the player on the next launch', function () {
    config([
        'filament-lms.user_model' => TestUser::class,
    ]);

    $user = TestUser::query()->create([
        'name' => 'Learner User',
        'first_name' => 'Learner',
        'last_name' => 'User',
        'email' => 'scorm-resume@example.com',
        'password' => bcrypt('password'),
    ]);

    $packageId = (string) Str::uuid();
    $relativePath = 'lms-scorm-packages/'.$packageId;
    $packageRoot = storage_path('app/'.$relativePath);
    if (! is_dir($packageRoot)) {
        mkdir($packageRoot, 0755, true);
    }
    file_put_contents($packageRoot.'/index_lms.html', '<html><head></head><body>Player</body></html>');

    $course = Course::factory()->create([
        'name' => 'Resumable SCORM Course',
        'slug' => 'resumable-scorm-course',
        'is_private' => false,
        'embedded_player' => true,
        'completion_mode' => CompletionMode::Scorm12,
    ]);
    $lesson = Lesson::factory()->create(['course_id' => $course->id]);
    $document = Document::query()->create([
        'name' => 'Home',
        'package_disk' => 'local',
        'package_path' => $relativePath,
        'package_launch_path' => 'index_lms.html',
    ]);
    Step::factory()->create([
        'lesson_id' => $lesson->id,
        'material_type' => 'document',
        'material_id' => $document->id,
    ]);

    $this->actingAs($user);

    $this->postJson(route('filament-lms.scorm-commit.store', ['course' => $course]), [
        'lesson_status' => 'incomplete',
        'lesson_location' => 'slide-4',
        'suspend_data' => 'rise-bookmark-4',
        'score' => '40',
        'exit' => 'suspend',
    ])->assertSuccessful();

    $runtime = ScormRuntime::query()->where('course_id', $course->id)->where('user_id', $user->id)->first();

    expect($runtime)->not->toBeNull()
        ->and($runtime?->lesson_location)->toBe('slide-4')
        ->and($runtime?->suspend_data)->toBe('rise-bookmark-4')
        ->and($runtime?->score)->toBe('40')
        ->and($runtime?->exit_mode)->toBe('suspend');

    $this->postJson(route('filament-lms.scorm-commit.store', ['course' => $course]), [
        'lesson_status' => 'incomplete',
        'lesson_location' => 'slide-5',
    ])->assertSuccessful();

    expect($runtime?->fresh()?->suspend_data)->toBe('rise-bookmark-4')
        ->and($runtime?->fresh()?->lesson_location)->toBe('slide-5');

    $this->postJson(route('filament-lms.scorm-commit.store', ['course' => $course]), [
        'lesson_status' => 'passed',
        'suspend_data' => 'rise-bookmark-4',
    ])->assertSuccessful();

    $this->postJson(route('filament-lms.scorm-commit.store', ['course' => $course]), [
        'lesson_status' => 'incomplete',
        'lesson_location' => 'slide-5',
    ])->assertSuccessful();

    expect($runtime?->fresh()?->lesson_status)->toBe('passed');

    $response = $this->get(route('filament-lms.scorm-package.show', [
        'document' => $document->id,
        'entry' => 'index_lms.html',
    ]));

    $response->assertSuccessful();
    $content = $response->getContent();

    expect($content)->toContain('data-lms-scorm-api-bridge')
        ->and($content)->toContain('"cmi.suspend_data":"rise-bookmark-4"')
        ->and($content)->toContain('"cmi.core.lesson_location":"slide-5"')
        ->and($content)->toContain('"cmi.core.entry":"resume"')
        ->and($content)->toContain('"cmi.core.lesson_status":"passed"')
        ->and($content)->toContain('"cmi.core.student_name":"Learner User"');
});

test('rise packages missing ai_scenario get a manifest entry and a stub player', function () {
    config(['filament-lms.user_model' => TestUser::class]);

    $user = TestUser::query()->create([
        'name' => 'Learner',
        'first_name' => 'Learner',
        'last_name' => 'User',
        'email' => 'rise-ai-stub@example.com',
        'password' => bcrypt('password'),
    ]);

    $packageId = (string) Str::uuid();
    $relativePath = 'lms-scorm-packages/'.$packageId;
    $packageRoot = storage_path('app/'.$relativePath);
    mkdir($packageRoot.'/scormcontent', 0755, true);
    file_put_contents(
        $packageRoot.'/scormcontent/index.html',
        '<html><head><script type="application/json" id="__CONFIG__">{"remoteManifest":{"mondrian":{".js":["mondrian/entry.js"]}},"telemetry":{"uri":"https://metrics.articulate.com"}}</script></head><body>Rise</body></html>',
    );

    $course = Course::factory()->create([
        'embedded_player' => true,
        'completion_mode' => CompletionMode::Scorm12,
        'is_private' => false,
    ]);
    $lesson = Lesson::factory()->create(['course_id' => $course->id]);
    $document = Document::query()->create([
        'name' => 'Player',
        'package_disk' => 'local',
        'package_path' => $relativePath,
        'package_launch_path' => 'scormdriver/indexAPI.html',
    ]);
    Step::factory()->create([
        'lesson_id' => $lesson->id,
        'material_type' => 'document',
        'material_id' => $document->id,
    ]);

    $this->actingAs($user);

    $html = $this->get(route('filament-lms.scorm-package.show', [
        'document' => $document->id,
        'entry' => 'scormcontent/index.html',
    ]));

    $html->assertSuccessful();
    expect($html->getContent())->toContain('"ai_scenario":{".js":["ai-scenario/entry.js"]}')
        ->and($html->getContent())->toContain('"mondrian":{".js":["mondrian/entry.js"]}');

    $stub = $this->get(route('filament-lms.scorm-package.show', [
        'document' => $document->id,
        'entry' => 'scormcontent/lib/ai-scenario/entry.js',
    ]));

    $stub->assertSuccessful()
        ->assertHeader('content-type', 'application/javascript; charset=UTF-8');
    expect($stub->getContent())->toContain('window.ai_scenario');
});

test('rise packages that ship ai_scenario keep their own player', function () {
    config(['filament-lms.user_model' => TestUser::class]);

    $user = TestUser::query()->create([
        'name' => 'Learner',
        'first_name' => 'Learner',
        'last_name' => 'User',
        'email' => 'rise-ai-real@example.com',
        'password' => bcrypt('password'),
    ]);

    $packageId = (string) Str::uuid();
    $relativePath = 'lms-scorm-packages/'.$packageId;
    $packageRoot = storage_path('app/'.$relativePath);
    mkdir($packageRoot.'/scormcontent/lib/ai-scenario', 0755, true);
    file_put_contents(
        $packageRoot.'/scormcontent/index.html',
        '<html><head><script type="application/json" id="__CONFIG__">{"remoteManifest":{"ai_scenario":{".js":["ai-scenario/entry.js"]}}}</script></head><body>Rise</body></html>',
    );
    file_put_contents($packageRoot.'/scormcontent/lib/ai-scenario/entry.js', 'window.ai_scenario = "real";');

    $course = Course::factory()->create([
        'embedded_player' => true,
        'completion_mode' => CompletionMode::Scorm12,
        'is_private' => false,
    ]);
    $lesson = Lesson::factory()->create(['course_id' => $course->id]);
    $document = Document::query()->create([
        'name' => 'Player',
        'package_disk' => 'local',
        'package_path' => $relativePath,
        'package_launch_path' => 'scormdriver/indexAPI.html',
    ]);
    Step::factory()->create([
        'lesson_id' => $lesson->id,
        'material_type' => 'document',
        'material_id' => $document->id,
    ]);

    $this->actingAs($user);

    $html = $this->get(route('filament-lms.scorm-package.show', [
        'document' => $document->id,
        'entry' => 'scormcontent/index.html',
    ]));

    $html->assertSuccessful();
    expect(substr_count((string) $html->getContent(), '"ai_scenario"'))->toBe(1);

    $entry = $this->get(route('filament-lms.scorm-package.show', [
        'document' => $document->id,
        'entry' => 'scormcontent/lib/ai-scenario/entry.js',
    ]));

    $entry->assertSuccessful();
    expect($entry->streamedContent())->toBe('window.ai_scenario = "real";');
});

test('rise content pages inline runtime data so the player does not wait on jsonp', function () {
    config(['filament-lms.user_model' => TestUser::class]);

    $user = TestUser::query()->create([
        'name' => 'Learner',
        'first_name' => 'Learner',
        'last_name' => 'User',
        'email' => 'rise-runtime-inline@example.com',
        'password' => bcrypt('password'),
    ]);

    $packageId = (string) Str::uuid();
    $relativePath = 'lms-scorm-packages/'.$packageId;
    $packageRoot = storage_path('app/'.$relativePath);
    mkdir($packageRoot.'/scormcontent', 0755, true);
    $runtimeData = '__jsonp("runtime-data.js","eyJmb28iOjF9");';
    file_put_contents(
        $packageRoot.'/scormcontent/index.html',
        '<html><head><script src="lib/dist/abc123.js"></script></head><body><div id="app"></div></body></html>',
    );
    file_put_contents($packageRoot.'/scormcontent/runtime-data.js', $runtimeData);

    $course = Course::factory()->create([
        'embedded_player' => true,
        'completion_mode' => CompletionMode::Scorm12,
        'is_private' => false,
    ]);
    $lesson = Lesson::factory()->create(['course_id' => $course->id]);
    $document = Document::query()->create([
        'name' => 'Player',
        'package_disk' => 'local',
        'package_path' => $relativePath,
        'package_launch_path' => 'scormdriver/indexAPI.html',
    ]);
    Step::factory()->create([
        'lesson_id' => $lesson->id,
        'material_type' => 'document',
        'material_id' => $document->id,
    ]);

    $this->actingAs($user);

    $html = $this->get(route('filament-lms.scorm-package.show', [
        'document' => $document->id,
        'entry' => 'scormcontent/index.html',
    ]));

    $html->assertSuccessful();
    $body = (string) $html->getContent();
    $runtimeMarker = '<script src="lib/dist/abc123.js"></script><script data-lms-rise-runtime-data="1">'.$runtimeData.'</script>';

    expect($body)->toContain($runtimeMarker)
        ->and(strpos($body, 'data-lms-rise-runtime-data'))->toBeLessThan(strpos($body, 'data-lms-scorm-api-bridge'));

    file_put_contents($packageRoot.'/scormcontent/runtime-data.js', '<script>alert(1)</script>');

    $rejected = $this->get(route('filament-lms.scorm-package.show', [
        'document' => $document->id,
        'entry' => 'scormcontent/index.html',
    ]));

    $rejected->assertSuccessful();
    expect($rejected->getContent())
        ->not->toContain('data-lms-rise-runtime-data')
        ->not->toContain('alert(1)');
});

test('rise bundles report in progress lessons in the course percent', function () {
    config(['filament-lms.user_model' => TestUser::class]);

    $user = TestUser::query()->create([
        'name' => 'Learner',
        'first_name' => 'Learner',
        'last_name' => 'User',
        'email' => 'rise-progress-script@example.com',
        'password' => bcrypt('password'),
    ]);

    $packageId = (string) Str::uuid();
    $relativePath = 'lms-scorm-packages/'.$packageId;
    $packageRoot = storage_path('app/'.$relativePath);
    mkdir($packageRoot.'/scormcontent/lib/rise', 0755, true);
    file_put_contents($packageRoot.'/scormcontent/index.html', '<html><head></head><body>Rise</body></html>');
    file_put_contents(
        $packageRoot.'/scormcontent/lib/rise/player.js',
        'function Zx(e){const{lessons:t={}}=e,n=Object.keys(t).length;if(n===0)return 0;const s=Object.values(t).filter(r=>r.isComplete).length;return Math.round(s/n*100)}'
        .'function Et({lessonId:e,nextCourseProgress:t,prevCourseProgress:n}){const s=t.lessons[e],r=n.lessons[e];if(s&&!OA()(s,r)&&(v7(s),BA({lessonId:e,courseProgress:t,prevCourseProgress:n})),DA({lessonId:e,prevCourseProgress:n,nextCourseProgress:t})){const i=Zx(n),a=Zx(t),c=a!==i,l={...t,percentComplete:a};return c&&(_A({courseProgress:l,lessonProgress:s}),l.percentComplete!=null&&x7(l.percentComplete)),l}return t}'
        .'Hj=(e,t)=>{const n=Sc("lessons",t),s=i=>{const a=Sc(String(i.index),n);return $t()(a)?i:Fj(a??{})(i)};if(cn()(n))return e;const r=Mj({lessons:i=>df(s,i)},e);return Dn()("percentComplete",qn()(0,"p",t),r)};',
    );

    $course = Course::factory()->create([
        'embedded_player' => true,
        'completion_mode' => CompletionMode::Scorm12,
        'is_private' => false,
    ]);
    $lesson = Lesson::factory()->create(['course_id' => $course->id]);
    $document = Document::query()->create([
        'name' => 'Player',
        'package_disk' => 'local',
        'package_path' => $relativePath,
        'package_launch_path' => 'scormdriver/indexAPI.html',
    ]);
    Step::factory()->create([
        'lesson_id' => $lesson->id,
        'material_type' => 'document',
        'material_id' => $document->id,
    ]);

    $this->actingAs($user);

    $script = $this->get(route('filament-lms.scorm-package.show', [
        'document' => $document->id,
        'entry' => 'scormcontent/lib/rise/player.js',
    ]));

    $script->assertSuccessful();
    $body = (string) $script->getContent();

    expect($body)->toContain('Number(r.percentComplete)')
        ->and($body)->toContain('if(!(i||o))return t')
        ->and($body)->toContain('const a=Zx(o)')
        ->and($body)->not->toContain('filter(r=>r.isComplete).length');

    $etag = $script->headers->get('ETag');
    $cacheControl = (string) $script->headers->get('Cache-Control');

    expect($etag)->not->toBeEmpty()
        ->and($cacheControl)->toContain('must-revalidate')
        ->and($cacheControl)->not->toContain('no-store');

    $this->withHeaders(['If-None-Match' => $etag])
        ->get(route('filament-lms.scorm-package.show', [
            'document' => $document->id,
            'entry' => 'scormcontent/lib/rise/player.js',
        ]))
        ->assertNotModified();
});

test('embedded scorm api bridge commits on LMSCommit when lesson status is terminal', function () {
    $html = view('filament-lms::components.scorm-api-bridge-script', [
        'commitUrl' => 'https://example.test/scorm-commit',
    ])->render();

    expect($html)->toContain("normalizedStatus === 'completed' || normalizedStatus === 'passed'")
        ->and($html)->toContain('payload?.course_complete')
        ->and($html)->toContain("postMessage({ type: 'lms-scorm-course-complete' }, origin)")
        ->and($html)->toContain("new CustomEvent('scorm-course-complete')");
});
