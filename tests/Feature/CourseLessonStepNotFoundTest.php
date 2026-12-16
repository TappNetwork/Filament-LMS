<?php

declare(strict_types=1);

use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Tapp\FilamentLms\Contracts\FilamentLmsUserInterface;
use Tapp\FilamentLms\Models\Course;
use Tapp\FilamentLms\Models\Lesson;
use Tapp\FilamentLms\Models\Step;
use Tapp\FilamentLms\Pages\CourseCompleted;
use Tapp\FilamentLms\Pages\Dashboard;
use Tapp\FilamentLms\Pages\Step as StepPage;
use Tapp\FilamentLms\Tests\TestUser;

class StepSlugLmsUser extends TestUser implements FilamentLmsUserInterface, FilamentUser
{
    public function canAccessPanel(Panel $panel): bool
    {
        return true;
    }
}

function stepSlugLearner(): StepSlugLmsUser
{
    return StepSlugLmsUser::query()->create([
        'name' => 'Step Learner',
        'email' => 'step-learner-'.uniqid().'@example.com',
        'password' => bcrypt('password'),
    ]);
}

/**
 * @return array{0: Course, 1: Lesson, 2: Step}
 */
function courseWithTextStep(): array
{
    $suffix = uniqid();
    $course = Course::factory()->create([
        'name' => 'Example course '.$suffix,
        'slug' => 'example-course-'.$suffix,
        'external_id' => 'example_course_'.$suffix,
    ]);
    $lesson = Lesson::factory()->create([
        'course_id' => $course->id,
        'name' => 'Example lesson',
        'slug' => 'example-lesson-'.$suffix,
        'order' => 1,
    ]);
    $step = Step::factory()->withoutMaterial()->withText('Example step text')->create([
        'lesson_id' => $lesson->id,
        'name' => 'Example step',
        'slug' => 'example-step-'.$suffix,
        'order' => 1,
    ]);

    return [$course, $lesson, $step];
}

it('returns 404 when the lesson slug does not exist', function () {
    [$course, , $step] = courseWithTextStep();
    $this->actingAs(stepSlugLearner());

    // /courses/{course}/steps/{step} matches courses/{course}/{lesson}/{step},
    // so "steps" is a lesson slug and must not 500.
    $this->get(StepPage::getUrl([
        $course->slug,
        'steps',
        $step->slug,
    ], isAbsolute: false))->assertNotFound();
});

it('returns 404 when the step slug does not exist', function () {
    [$course, $lesson] = courseWithTextStep();
    $this->actingAs(stepSlugLearner());

    $this->get(StepPage::getUrl([
        $course->slug,
        $lesson->slug,
        'missing-step',
    ], isAbsolute: false))->assertNotFound();
});

it('returns 404 when the course slug does not exist', function () {
    [, $lesson, $step] = courseWithTextStep();
    $this->actingAs(stepSlugLearner());

    $this->get(StepPage::getUrl([
        'missing-course',
        $lesson->slug,
        $step->slug,
    ], isAbsolute: false))->assertNotFound();
});

it('renders a valid course lesson and step', function () {
    [$course, $lesson, $step] = courseWithTextStep();
    $this->actingAs(stepSlugLearner());

    $this->get(StepPage::getUrl([
        $course->slug,
        $lesson->slug,
        $step->slug,
    ], isAbsolute: false))
        ->assertOk()
        ->assertSee($course->name)
        ->assertSee($lesson->name)
        ->assertSee($step->name)
        ->assertSee('Example step text');
});

it('returns 404 for an unknown course on the completed page', function () {
    $this->actingAs(stepSlugLearner());

    $this->get(CourseCompleted::getUrl(['missing-course'], isAbsolute: false))
        ->assertNotFound();
});

it('keeps the completed page for a real course slug', function () {
    $course = Course::factory()->create([
        'slug' => 'completed-real-course',
        'external_id' => 'completed_real_course',
    ]);
    $this->actingAs(stepSlugLearner());

    $this->get(CourseCompleted::getUrl([$course->slug], isAbsolute: false))
        ->assertRedirect(Dashboard::getUrl());
});
