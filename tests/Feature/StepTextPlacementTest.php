<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tapp\FilamentLms\Contracts\FilamentLmsUserInterface;
use Tapp\FilamentLms\Enums\TextPlacement;
use Tapp\FilamentLms\Livewire\CourseCurriculum;
use Tapp\FilamentLms\Mcp\LmsServer;
use Tapp\FilamentLms\Mcp\Tools\UpdateStep;
use Tapp\FilamentLms\Models\Course;
use Tapp\FilamentLms\Models\Lesson;
use Tapp\FilamentLms\Models\Step;
use Tapp\FilamentLms\Models\Video;
use Tapp\FilamentLms\Pages\Step as StepPage;
use Tapp\FilamentLms\Resources\StepResource;
use Tapp\FilamentLms\Resources\StepResource\Pages\CreateStep;
use Tapp\FilamentLms\Resources\StepResource\Pages\EditStep;
use Tapp\FilamentLms\Tests\TestUser;

class StepTextPlacementLearner extends TestUser implements FilamentLmsUserInterface, FilamentUser
{
    public function canAccessPanel(Panel $panel): bool
    {
        return true;
    }
}

function stepTextPlacementLearner(): StepTextPlacementLearner
{
    return StepTextPlacementLearner::query()->create([
        'name' => 'Placement Learner',
        'email' => 'placement-learner-'.uniqid().'@example.com',
        'password' => bcrypt('password'),
    ]);
}

function stepTextPlacementAdmin(): StepTextPlacementLearner
{
    return StepTextPlacementLearner::query()->create([
        'name' => 'Placement Admin',
        'email' => 'placement-admin-'.uniqid().'@example.com',
        'password' => bcrypt('password'),
    ]);
}

/**
 * @return array{0: Course, 1: Lesson, 2: Step}
 */
function courseWithVideoTextStep(array $stepAttributes = []): array
{
    $suffix = uniqid();
    $course = Course::factory()->create([
        'name' => 'Placement course '.$suffix,
        'slug' => 'placement-course-'.$suffix,
        'external_id' => 'placement_course_'.$suffix,
    ]);
    $lesson = Lesson::factory()->create([
        'course_id' => $course->id,
        'name' => 'Placement lesson',
        'slug' => 'placement-lesson-'.$suffix,
        'order' => 1,
    ]);
    $video = Video::factory()->create();
    $step = Step::factory()->withText('Equivalent chart text '.$suffix)->create(array_merge([
        'lesson_id' => $lesson->id,
        'name' => 'Placement step',
        'slug' => 'placement-step-'.$suffix,
        'order' => 1,
        'material_type' => 'video',
        'material_id' => $video->id,
    ], $stepAttributes));

    return [$course, $lesson, $step];
}

function learnerStepHtml(Course $course, Lesson $lesson, Step $step): string
{
    test()->actingAs(stepTextPlacementLearner());

    return test()->get(StepPage::getUrl([
        $course->slug,
        $lesson->slug,
        $step->slug,
    ], isAbsolute: false))
        ->assertOk()
        ->getContent();
}

it('defaults new steps to text above the material and expanded', function () {
    $course = Course::factory()->create();
    $lesson = Lesson::factory()->create(['course_id' => $course->id]);
    $step = Step::query()->create([
        'lesson_id' => $lesson->id,
        'order' => 1,
        'name' => 'Default placement step',
        'slug' => 'default-placement-step',
        'text' => 'Instructions stay visible.',
    ]);

    $stored = $step->fresh();

    expect($stored->textPlacement())->toBe(TextPlacement::Above)
        ->and($stored->text_collapsed)->toBeFalse()
        ->and($stored->shouldCollapseText())->toBeFalse();

    $factoryStep = Step::factory()->create([
        'lesson_id' => $lesson->id,
        'order' => 2,
    ]);

    expect($factoryStep->fresh()->textPlacement())->toBe(TextPlacement::Above)
        ->and($factoryStep->fresh()->text_collapsed)->toBeFalse();
});

it('renders default step text above the material and expanded', function () {
    [$course, $lesson, $step] = courseWithVideoTextStep();

    $html = learnerStepHtml($course, $lesson, $step);
    $textPosition = strpos($html, $step->text);
    $materialPosition = strpos($html, 'id="target"');

    expect($textPosition)->not->toBeFalse()
        ->and($materialPosition)->not->toBeFalse()
        ->and($textPosition)->toBeLessThan($materialPosition)
        ->and($html)->not->toContain('lms-step-text-disclosure')
        ->and($html)->not->toContain('Show step text');
});

it('renders step text below the material when placement is below', function () {
    [$course, $lesson, $step] = courseWithVideoTextStep([
        'text_placement' => TextPlacement::Below,
    ]);

    $html = learnerStepHtml($course, $lesson, $step);
    $textPosition = strpos($html, $step->text);
    $materialPosition = strpos($html, 'id="target"');

    expect($textPosition)->not->toBeFalse()
        ->and($materialPosition)->not->toBeFalse()
        ->and($materialPosition)->toBeLessThan($textPosition);
});

it('starts collapsed step text in a disclosure and keeps the text in the DOM', function () {
    [$course, $lesson, $step] = courseWithVideoTextStep([
        'text_collapsed' => true,
    ]);

    $html = learnerStepHtml($course, $lesson, $step);

    expect($html)
        ->toContain('<details class="lms-step-text-disclosure">')
        ->toContain('<summary class="lms-step-text-disclosure__summary">Show step text</summary>')
        ->toContain($step->text)
        ->toContain('id="lms-step-text-'.$step->id.'"')
        ->not->toContain('<details class="lms-step-text-disclosure" open');

    preg_match('/<details class="lms-step-text-disclosure">.*?<\/details>/s', $html, $disclosure);

    expect($disclosure[0] ?? '')
        ->toContain($step->text)
        ->not->toContain('aria-hidden')
        ->not->toContain('display:none')
        ->not->toContain('display: none');
});

it('keeps text-only steps expanded even when collapse is set', function () {
    $suffix = uniqid();
    $course = Course::factory()->create([
        'slug' => 'text-only-course-'.$suffix,
        'external_id' => 'text_only_course_'.$suffix,
    ]);
    $lesson = Lesson::factory()->create([
        'course_id' => $course->id,
        'slug' => 'text-only-lesson-'.$suffix,
    ]);
    $step = Step::factory()->withoutMaterial()->withText('Only lesson text '.$suffix)->create([
        'lesson_id' => $lesson->id,
        'slug' => 'text-only-step-'.$suffix,
        'text_collapsed' => true,
        'text_placement' => TextPlacement::Below,
    ]);

    $html = learnerStepHtml($course, $lesson, $step);

    expect($step->fresh()->shouldCollapseText())->toBeFalse()
        ->and($html)->toContain('Only lesson text '.$suffix)
        ->and($html)->not->toContain('lms-step-text-disclosure')
        ->and($html)->not->toContain('Show step text');
});

it('adds placement columns with above and expanded defaults', function () {
    Schema::table('lms_steps', function (Blueprint $table): void {
        $table->dropColumn(['text_placement', 'text_collapsed']);
    });

    $migration = require __DIR__.'/../../database/migrations/add_text_placement_to_lms_steps_table.php.stub';
    $migration->up();

    expect(Schema::hasColumn('lms_steps', 'text_placement'))->toBeTrue()
        ->and(Schema::hasColumn('lms_steps', 'text_collapsed'))->toBeTrue();

    $course = Course::factory()->create();
    $lesson = Lesson::factory()->create(['course_id' => $course->id]);
    $step = Step::query()->create([
        'lesson_id' => $lesson->id,
        'order' => 1,
        'name' => 'Migrated defaults',
        'slug' => 'migrated-defaults',
        'text' => 'Existing copy',
    ]);

    expect($step->fresh()->textPlacement())->toBe(TextPlacement::Above)
        ->and($step->fresh()->text_collapsed)->toBeFalse();
});

it('adds placement and collapse controls to the library step form', function () {
    $libraryFields = collect(StepResource::getFormComponents())
        ->filter(fn (mixed $component): bool => $component instanceof Select || $component instanceof Toggle)
        ->map(fn (Select|Toggle $component): string => $component->getName())
        ->all();

    expect($libraryFields)->toContain('text_placement')
        ->and($libraryFields)->toContain('text_collapsed');

    $libraryForm = file_get_contents(__DIR__.'/../../src/Resources/StepResource.php');

    expect($libraryForm)->toContain('above or below')
        ->and($libraryForm)->not->toContain('at the top of the step page');
});

it('adds placement and collapse controls to the course editor step form', function () {
    $editorFields = collect(StepResource::getFormComponents(inCourseEditor: true))
        ->filter(fn (mixed $component): bool => $component instanceof Select || $component instanceof Toggle)
        ->map(fn (Select|Toggle $component): string => $component->getName())
        ->all();

    expect($editorFields)->toContain('text_placement')
        ->and($editorFields)->toContain('text_collapsed')
        ->and(__('filament-lms::course-editor.step.content_helper'))->toContain('above or below')
        ->and(__('filament-lms::course-editor.step.content_helper'))->not->toContain('at the top of the step page');
});

it('renders the library create and edit step forms with the new controls', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(stepTextPlacementAdmin());

    [$course, $lesson, $step] = courseWithVideoTextStep();

    $this->get(StepResource::getUrl('create', panel: 'admin'))
        ->assertOk()
        ->assertSee('Text placement')
        ->assertSee('Start text collapsed')
        ->assertSee('above or below');

    $this->get(StepResource::getUrl('edit', ['record' => $step], panel: 'admin'))
        ->assertOk()
        ->assertSee('Text placement')
        ->assertSee('Start text collapsed')
        ->assertSee('above or below');

    Livewire::test(CreateStep::class)
        ->assertSuccessful()
        ->assertSee('Text placement')
        ->assertSee('Start text collapsed')
        ->assertSee('above or below');

    Livewire::test(EditStep::class, ['record' => $step->getRouteKey()])
        ->assertSuccessful()
        ->assertSee('Text placement')
        ->assertSee('Start text collapsed')
        ->assertSee('above or below')
        ->fillForm([
            'name' => $step->name,
            'slug' => $step->slug,
            'lesson_id' => $lesson->id,
            'text' => $step->text,
            'text_placement' => 'below',
            'text_collapsed' => true,
            'material_type' => 'video',
            'material_id' => $step->material_id,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $step->refresh();

    expect($step->textPlacement())->toBe(TextPlacement::Below)
        ->and($step->text_collapsed)->toBeTrue();
});

it('shows placement and collapse controls on the course editor step form', function () {
    config(['filament-lms.course_editor.mode' => 'builder']);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(stepTextPlacementAdmin());

    [$course, $lesson, $step] = courseWithVideoTextStep();

    $component = Livewire::test(CourseCurriculum::class, ['record' => $course])
        ->mountAction('editStep', arguments: [
            'lesson' => $lesson->getKey(),
            'step' => $step->getKey(),
        ]);

    $schema = $component->instance()->getSchema('mountedActionSchema0');
    $fieldNames = collect($schema->getComponents())
        ->map(fn (mixed $component): ?string => method_exists($component, 'getName') ? $component->getName() : null)
        ->filter()
        ->all();

    expect($fieldNames)->toContain('text_placement')
        ->and($fieldNames)->toContain('text_collapsed')
        ->and($component->instance()->mountedActions[0]['data']['text_placement'] ?? null)->toBe('above')
        ->and($component->instance()->mountedActions[0]['data']['text_collapsed'] ?? null)->toBeFalse();
});

it('saves placement and collapse from the course editor', function () {
    config(['filament-lms.course_editor.mode' => 'builder']);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(stepTextPlacementAdmin());

    [$course, $lesson, $step] = courseWithVideoTextStep();

    Livewire::test(CourseCurriculum::class, ['record' => $course])
        ->callAction('editStep', data: [
            'id' => $step->id,
            'lesson_id' => $lesson->id,
            'name' => $step->name,
            'slug' => $step->slug,
            'slug_is_locked' => true,
            'is_optional' => false,
            'text' => $step->text,
            'text_placement' => 'below',
            'text_collapsed' => true,
            'material_type' => 'video',
            'material_id' => $step->material_id,
            'require_perfect_score' => false,
        ], arguments: [
            'lesson' => $lesson->getKey(),
            'step' => $step->getKey(),
        ]);

    $step->refresh();

    expect($step->textPlacement())->toBe(TextPlacement::Below)
        ->and($step->text_collapsed)->toBeTrue();
});

it('lets update_step set placement and collapse', function () {
    if (! class_exists(LmsServer::class)) {
        $this->markTestSkipped('laravel/mcp is required to run LMS MCP tests.');
    }

    [, , $step] = courseWithVideoTextStep();

    LmsServer::tool(UpdateStep::class, [
        'id' => $step->id,
        'text_placement' => 'below',
        'text_collapsed' => true,
    ])->assertOk();

    $step->refresh();

    expect($step->textPlacement())->toBe(TextPlacement::Below)
        ->and($step->text_collapsed)->toBeTrue();
});
