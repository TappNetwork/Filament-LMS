<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tapp\FilamentLms\Enums\CompletionMode;
use Tapp\FilamentLms\Models\Course;
use Tapp\FilamentLms\Models\Document;
use Tapp\FilamentLms\Models\Lesson;
use Tapp\FilamentLms\Models\ScormRuntime;
use Tapp\FilamentLms\Models\Step;
use Tapp\FilamentLms\Models\StepUser;
use Tapp\FilamentLms\Tests\TestUser;

test('scorm launch succeeds with no bookmark restored when the runtime table is missing', function () {
    Schema::drop('lms_scorm_runtimes');

    ['user' => $user, 'document' => $document] = resumableScormCourse('missing-table-launch@example.com');

    $this->actingAs($user);

    $response = $this->get(route('filament-lms.scorm-package.show', [
        'document' => $document->id,
        'entry' => 'index_lms.html',
    ]));

    $response->assertSuccessful();

    expect($response->getContent())->toContain('data-lms-scorm-api-bridge')
        ->and($response->getContent())->toContain('"cmi.core.entry":"ab-initio"')
        ->and($response->getContent())->toContain('"cmi.suspend_data":""')
        ->and($response->getContent())->toContain('"cmi.core.lesson_location":""')
        ->and($response->getContent())->toContain('"cmi.core.lesson_status":"not attempted"')
        ->and($response->getContent())->not->toContain('"cmi.core.entry":"resume"');
});

test('scorm commit succeeds and persists no bookmark when the runtime table is missing', function () {
    Schema::drop('lms_scorm_runtimes');

    ['user' => $user, 'course' => $course, 'document' => $document] = resumableScormCourse('missing-table-commit@example.com');

    $this->actingAs($user);

    $this->postJson(route('filament-lms.scorm-commit.store', ['course' => $course]), [
        'lesson_status' => 'incomplete',
        'lesson_location' => 'slide-9',
        'suspend_data' => 'should-not-save',
        'score' => '10',
        'exit' => 'suspend',
    ])->assertSuccessful()
        ->assertJson(['ok' => true]);

    expect(Schema::hasTable('lms_scorm_runtimes'))->toBeFalse();

    $response = $this->get(route('filament-lms.scorm-package.show', [
        'document' => $document->id,
        'entry' => 'index_lms.html',
    ]));

    $response->assertSuccessful();

    expect($response->getContent())->toContain('"cmi.core.entry":"ab-initio"')
        ->and($response->getContent())->not->toContain('should-not-save')
        ->and($response->getContent())->not->toContain('slide-9');
});

test('embedded scorm course progress stays readable when the runtime table is missing', function () {
    Schema::drop('lms_scorm_runtimes');

    ['user' => $user, 'course' => $course] = resumableScormCourse('missing-table-progress@example.com');

    $this->actingAs($user);

    expect((float) $course->fresh()->completion_percentage)->toEqual(0.0);

    $step = $course->steps()->first();

    StepUser::query()->create([
        'user_id' => $user->id,
        'step_id' => $step->id,
        'completed_at' => now(),
    ]);

    expect((float) $course->fresh()->completion_percentage)->toEqual(100.0);
});

test('a scorm commit still saves a bookmark and the next launch restores it', function () {
    ['user' => $user, 'course' => $course, 'document' => $document] = resumableScormCourse('runtime-present@example.com');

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

    $response = $this->get(route('filament-lms.scorm-package.show', [
        'document' => $document->id,
        'entry' => 'index_lms.html',
    ]));

    $response->assertSuccessful();

    expect($response->getContent())->toContain('"cmi.suspend_data":"rise-bookmark-4"')
        ->and($response->getContent())->toContain('"cmi.core.lesson_location":"slide-4"')
        ->and($response->getContent())->toContain('"cmi.core.entry":"resume"');
});

test('a first scorm commit that loses the unique key race updates the existing row', function () {
    ['user' => $user, 'course' => $course] = resumableScormCourse('runtime-race@example.com');

    $competingId = null;

    ScormRuntime::creating(function (ScormRuntime $runtime) use (&$competingId): void {
        if ($competingId !== null) {
            return;
        }

        $competingId = DB::table('lms_scorm_runtimes')->insertGetId([
            'course_id' => $runtime->course_id,
            'user_id' => $runtime->user_id,
            'lesson_location' => 'stale-location',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    });

    try {
        $this->actingAs($user);

        $this->postJson(route('filament-lms.scorm-commit.store', ['course' => $course]), [
            'lesson_status' => 'incomplete',
            'lesson_location' => 'slide-2',
            'suspend_data' => 'bookmark-2',
            'score' => '20',
            'exit' => 'suspend',
        ])->assertSuccessful()
            ->assertJson(['ok' => true]);
    } finally {
        ScormRuntime::flushEventListeners();
    }

    $runtime = ScormRuntime::query()->where('course_id', $course->id)->where('user_id', $user->id)->first();

    expect($competingId)->not->toBeNull()
        ->and(ScormRuntime::query()->count())->toBe(1)
        ->and($runtime)->not->toBeNull()
        ->and($runtime?->id)->toBe($competingId)
        ->and($runtime?->lesson_location)->toBe('slide-2')
        ->and($runtime?->suspend_data)->toBe('bookmark-2')
        ->and($runtime?->score)->toBe('20')
        ->and($runtime?->exit_mode)->toBe('suspend')
        ->and($runtime?->lesson_status)->toBe('incomplete');
});

/**
 * @return array{user: TestUser, course: Course, document: Document}
 */
function resumableScormCourse(string $email): array
{
    config([
        'filament-lms.user_model' => TestUser::class,
    ]);

    $user = TestUser::query()->create([
        'name' => 'Learner User',
        'email' => $email,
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
        'slug' => 'resumable-scorm-'.Str::slug($email),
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

    return [
        'user' => $user,
        'course' => $course,
        'document' => $document,
    ];
}
