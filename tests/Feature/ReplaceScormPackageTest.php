<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use RuntimeException;
use Tapp\FilamentFormBuilder\Models\FilamentForm;
use Tapp\FilamentFormBuilder\Models\FilamentFormUser;
use Tapp\FilamentLms\Models\Course;
use Tapp\FilamentLms\Models\Document;
use Tapp\FilamentLms\Models\Lesson;
use Tapp\FilamentLms\Models\ScormRuntime;
use Tapp\FilamentLms\Models\Step;
use Tapp\FilamentLms\Models\StepUser;
use Tapp\FilamentLms\Resources\CourseResource\Pages\EditCourse;
use Tapp\FilamentLms\Resources\CourseResource\Pages\ListCourses;
use Tapp\FilamentLms\Services\ReplaceScormPackageService;
use Tapp\FilamentLms\Tests\TestUser;

beforeEach(function (): void {
    config(['filament-lms.user_model' => TestUser::class]);
    config(['filament-lms.common_cartridge_import.retain_extracted_packages' => true]);
});

test('replacing a package keeps completed learners and restarts everyone else', function (): void {
    [$course, $document, $step] = packageCourse();
    $completed = packageLearner('completed-replace@example.com');
    $inProgress = packageLearner('progress-replace@example.com');
    $packageOnly = packageLearner('package-only-replace@example.com');

    $course->users()->attach($completed->id, [
        'completed_at' => now(),
        'completed_package_version' => 1,
        'is_explicitly_assigned' => true,
    ]);
    packageProgress($completed, $course, $step, completed: true);
    packageProgress($inProgress, $course, $step, completed: false);
    packageProgress($packageOnly, $course, $step, completed: true);

    $evaluation = Course::factory()->create(['name' => 'Evaluation', 'slug' => 'evaluation', 'external_id' => 'evaluation']);
    $course->update(['evaluation_course_id' => $evaluation->id]);
    $evaluationLesson = Lesson::factory()->create(['course_id' => $evaluation->id, 'order' => 1]);
    $evaluationStep = Step::factory()->withoutMaterial()->create([
        'lesson_id' => $evaluationLesson->id,
        'order' => 1,
    ]);
    $form = FilamentForm::query()->create(['name' => 'Evaluation form']);
    $keptEntry = FilamentFormUser::query()->create([
        'filament_form_id' => $form->id,
        'user_id' => $completed->id,
        'entry' => ['answer' => 'kept'],
    ]);
    $resetEntry = FilamentFormUser::query()->create([
        'filament_form_id' => $form->id,
        'user_id' => $packageOnly->id,
        'entry' => ['answer' => 'reset'],
    ]);
    StepUser::query()->create([
        'user_id' => $completed->id,
        'step_id' => $evaluationStep->id,
        'evaluation_primary_course_id' => $course->id,
        'filament_form_user_id' => $keptEntry->id,
        'completed_at' => now(),
    ]);
    StepUser::query()->create([
        'user_id' => $packageOnly->id,
        'step_id' => $evaluationStep->id,
        'evaluation_primary_course_id' => $course->id,
        'filament_form_user_id' => $resetEntry->id,
        'completed_at' => now(),
    ]);

    $replaced = app(ReplaceScormPackageService::class)->replace(
        $course,
        dirname(__DIR__).'/fixtures/common-cartridge.zip',
    );

    $document->refresh();

    expect($replaced->currentPackageVersion())->toBe(2)
        ->and($document->package_version)->toBe(2)
        ->and($document->package_path)->not->toBe('lms-scorm-packages/original')
        ->and($document->package_launch_path)->not->toBeNull()
        ->and($course->users()->where('user_id', $completed->id)->first()?->getRelationValue('pivot')?->completed_at)->not->toBeNull()
        ->and((int) $course->users()->where('user_id', $completed->id)->first()?->getRelationValue('pivot')?->completed_package_version)->toBe(1)
        ->and(StepUser::query()->where('user_id', $completed->id)->where('step_id', $step->id)->exists())->toBeTrue()
        ->and(StepUser::query()->where('user_id', $completed->id)->where('step_id', $evaluationStep->id)->exists())->toBeTrue()
        ->and(FilamentFormUser::query()->whereKey($keptEntry->id)->exists())->toBeTrue()
        ->and(StepUser::query()->where('user_id', $inProgress->id)->exists())->toBeFalse()
        ->and(StepUser::query()->where('user_id', $packageOnly->id)->exists())->toBeFalse()
        ->and(FilamentFormUser::query()->whereKey($resetEntry->id)->exists())->toBeFalse()
        ->and(ScormRuntime::query()->where('course_id', $course->id)->exists())->toBeFalse();

    $storedPath = Storage::disk($document->package_disk ?: 'local')->path((string) $document->package_path);
    if (is_dir($storedPath)) {
        File::deleteDirectory($storedPath);
    }
});

test('a course without a package cannot be replaced', function (): void {
    $course = Course::factory()->create();

    expect(fn () => app(ReplaceScormPackageService::class)->replace($course, dirname(__DIR__).'/fixtures/common-cartridge.zip'))
        ->toThrow(RuntimeException::class);
});

test('the course list shows the current package version', function (): void {
    [$course] = packageCourse(version: 4);

    $listed = Course::query()->withCurrentPackageVersion()->whereKey($course->id)->first();

    expect((int) $listed?->current_package_version)->toBe(4);

    ensurePackageCourseCreditTables();
    config(['filament-lms.integrations.certificate_builder.template_resource' => null]);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    test()->actingAs(packageLearner('list-admin@example.com'));

    Livewire::test(ListCourses::class)
        ->assertCanSeeTableRecords([$course])
        ->assertTableColumnStateSet('current_package_version', 4, $course);
});

test('the replace action explains who must start again', function (): void {
    [$course] = packageCourse();
    $plain = Course::factory()->create(['name' => 'Plain course', 'slug' => 'plain-course', 'external_id' => 'plain_course']);

    ensurePackageCourseCreditTables();

    config(['filament-lms.integrations.certificate_builder.template_resource' => null]);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    test()->actingAs(packageLearner('replace-admin@example.com'));

    $component = Livewire::test(EditCourse::class, ['record' => $course->getKey()])
        ->assertActionVisible('replace_scorm_package');

    $description = $component->instance()->getAction('replace_scorm_package')?->getModalDescription();

    expect($description)
        ->toContain('will have to start the course from the beginning')
        ->toContain('will stay completed');

    Livewire::test(EditCourse::class, ['record' => $plain->getKey()])
        ->assertActionHidden('replace_scorm_package');
});

/**
 * @return array{0: Course, 1: Document, 2: Step}
 */
function ensurePackageCourseCreditTables(): void
{
    if (Schema::hasTable('lms_credit_categories')) {
        return;
    }

    Schema::create('lms_credit_categories', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('slug')->unique();
        $table->text('description')->nullable();
        $table->string('color', 20)->default('blue');
        $table->timestamps();
    });

    Schema::create('lms_course_credit_category', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('course_id')->constrained('lms_courses')->cascadeOnDelete();
        $table->foreignId('credit_category_id')->constrained('lms_credit_categories')->cascadeOnDelete();
        $table->decimal('credits', 5, 2);
        $table->timestamps();
    });
}

function packageCourse(int $version = 1): array
{
    $document = Document::query()->create([
        'name' => 'Package '.$version,
        'package_disk' => 'local',
        'package_path' => 'lms-scorm-packages/original-'.$version,
        'package_launch_path' => 'index.html',
        'package_version' => $version,
    ]);
    $course = Course::factory()->create([
        'embedded_player' => true,
        'completion_mode' => 'scorm12',
    ]);
    $lesson = Lesson::factory()->create([
        'course_id' => $course->id,
        'order' => 1,
    ]);
    $step = Step::factory()->create([
        'lesson_id' => $lesson->id,
        'order' => 1,
        'material_type' => 'document',
        'material_id' => $document->id,
    ]);

    return [$course, $document, $step];
}

function packageLearner(string $email): TestUser
{
    return TestUser::query()->create([
        'name' => 'Learner',
        'email' => $email,
        'password' => bcrypt('password'),
    ]);
}

function packageProgress(TestUser $user, Course $course, Step $step, bool $completed): void
{
    StepUser::query()->create([
        'user_id' => $user->id,
        'step_id' => $step->id,
        'completed_at' => $completed ? now() : null,
    ]);

    ScormRuntime::query()->create([
        'course_id' => $course->id,
        'user_id' => $user->id,
        'lesson_status' => $completed ? 'completed' : 'incomplete',
        'suspend_data' => 'bookmark-'.$user->id,
    ]);
}
