<?php

declare(strict_types=1);

namespace Tapp\FilamentLms\Tests\Feature;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use ReflectionMethod;
use Tapp\FilamentFormBuilder\Models\FilamentForm;
use Tapp\FilamentFormBuilder\Models\FilamentFormField;
use Tapp\FilamentFormBuilder\Models\FilamentFormUser;
use Tapp\FilamentLms\Contracts\FilamentLmsUserInterface;
use Tapp\FilamentLms\Enums\CompletionMode;
use Tapp\FilamentLms\Events\CourseCompleted as CourseCompletedEvent;
use Tapp\FilamentLms\Livewire\FormStep;
use Tapp\FilamentLms\Models\Course;
use Tapp\FilamentLms\Models\Lesson;
use Tapp\FilamentLms\Models\Step;
use Tapp\FilamentLms\Models\StepUser;
use Tapp\FilamentLms\Pages\CourseCompleted;
use Tapp\FilamentLms\Pages\Dashboard;
use Tapp\FilamentLms\Pages\Step as StepPage;
use Tapp\FilamentLms\Services\CourseEvaluationService;
use Tapp\FilamentLms\Tests\TestFilamentFormShow;
use Tapp\FilamentLms\Tests\TestFilamentFormUserShow;
use Tapp\FilamentLms\Tests\TestUser;

class CourseEvaluationLmsUser extends TestUser implements FilamentLmsUserInterface {}

class CourseEvaluationAdminUser extends CourseEvaluationLmsUser
{
    public function isLmsAdmin(): bool
    {
        return true;
    }
}

/**
 * Simulate a request to a step/course page, binding a `courseSlug` route
 * parameter the way the real Step and CourseCompleted routes do, so
 * evaluationPrimaryCourseIdFromRequest() can verify the current course.
 */
function fakeRequestForCourse(?int $primaryCourseId, string $courseSlug): void
{
    $request = Request::create('/', 'GET', $primaryCourseId !== null ? [
        'primaryCourse' => (string) $primaryCourseId,
    ] : []);

    $request->setRouteResolver(fn () => new class($courseSlug)
    {
        public function __construct(private readonly string $courseSlug) {}

        public function parameter($name, $default = null)
        {
            return $name === 'courseSlug' ? $this->courseSlug : $default;
        }
    });

    app()->instance('request', $request);
}

beforeEach(function () {
    config(['filament-lms.evaluations.enabled' => true]);

    Livewire::component('tapp.filament-form-builder.livewire.filament-form.show', TestFilamentFormShow::class);
    Livewire::component('tapp.filament-form-builder.livewire.filament-form-user.show', TestFilamentFormUserShow::class);
});

test('evaluation link validation rejects public courses and backwards configuration', function () {
    $trainingCourse = Course::factory()->create(['is_private' => false]);
    $evaluationCourse = Course::factory()->create(['is_private' => true]);

    $service = app(CourseEvaluationService::class);

    expect($service->canLinkEvaluationCourse($trainingCourse, $evaluationCourse))->toBeTrue()
        ->and($service->canLinkEvaluationCourse($evaluationCourse, $trainingCourse))->toBeFalse()
        ->and($service->canLinkEvaluationCourse($trainingCourse, $trainingCourse))->toBeFalse();
});

test('canSelectEvaluationCourse validates evaluation targets on create', function () {
    $service = app(CourseEvaluationService::class);

    $validTarget = Course::factory()->create(['is_private' => true]);
    $publicCourse = Course::factory()->create(['is_private' => false]);
    $nestedEvaluation = Course::factory()->create([
        'is_private' => true,
        'evaluation_course_id' => Course::factory()->create(['is_private' => true])->id,
    ]);

    expect($service->canSelectEvaluationCourse(null))->toBeTrue()
        ->and($service->canSelectEvaluationCourse($validTarget))->toBeTrue()
        ->and($service->canSelectEvaluationCourse($publicCourse))->toBeFalse()
        ->and($service->canSelectEvaluationCourse($nestedEvaluation))->toBeFalse();
});

test('evaluation link validation rejects missing course ids', function () {
    $service = app(CourseEvaluationService::class);

    $trainingCourse = Course::factory()->create(['is_private' => false]);
    $missingCourseId = (int) Course::query()->max('id') + 1000;

    expect($service->canUseEvaluationCourseId(null, null))->toBeTrue()
        ->and($service->canUseEvaluationCourseId(null, $missingCourseId))->toBeFalse()
        ->and($service->canUseEvaluationCourseId($trainingCourse, $missingCourseId))->toBeFalse();
});

test('primary course completion is deferred until evaluation is completed', function () {
    $user = TestUser::create([
        'name' => 'Test User',
        'email' => 'evaluation-test@example.com',
        'password' => bcrypt('password'),
    ]);

    $evaluationCourse = Course::factory()->create([
        'name' => 'Training Evaluation',
        'slug' => 'training-evaluation',
        'external_id' => 'training_evaluation',
        'is_private' => true,
    ]);

    $evaluationLesson = Lesson::factory()->create([
        'course_id' => $evaluationCourse->id,
        'order' => 1,
    ]);

    $evaluationStep = Step::factory()->create([
        'lesson_id' => $evaluationLesson->id,
        'order' => 1,
        'name' => 'Evaluation',
        'slug' => 'evaluation',
    ]);

    $primaryCourse = Course::factory()->create([
        'name' => 'Primary Training',
        'slug' => 'primary-training',
        'external_id' => 'primary_training',
        'evaluation_course_id' => $evaluationCourse->id,
        'is_private' => true,
    ]);

    $primaryCourse->users()->attach($user->id);

    $primaryLesson = Lesson::factory()->create([
        'course_id' => $primaryCourse->id,
        'order' => 1,
    ]);

    $primaryStep = Step::factory()->create([
        'lesson_id' => $primaryLesson->id,
        'order' => 1,
        'name' => 'Lesson Step',
        'slug' => 'lesson-step',
    ]);

    Event::fake([CourseCompletedEvent::class]);

    $primaryStep->complete($user);

    Event::assertNotDispatched(CourseCompletedEvent::class, function (CourseCompletedEvent $event) use ($primaryCourse): bool {
        return $event->course->is($primaryCourse);
    });

    expect($primaryCourse->fresh()->completedByUserAt($user->id))->toBeNull()
        ->and($evaluationCourse->users()->where('user_id', $user->id)->exists())->toBeTrue();

    $evaluationStep->complete($user, $primaryCourse->id);

    Event::assertDispatched(CourseCompletedEvent::class, function (CourseCompletedEvent $event) use ($user, $primaryCourse): bool {
        return $event->user->is($user) && $event->course->is($primaryCourse);
    });

    expect($primaryCourse->fresh()->completedByUserAt($user->id))->not->toBeNull()
        ->and($evaluationCourse->fresh()->completedByUserAt($user->id))->not->toBeNull();
});

test('shared evaluation course requires a separate evaluation completion for each primary course', function () {
    $user = TestUser::create([
        'name' => 'Shared Evaluation User',
        'email' => 'shared-evaluation@example.com',
        'password' => bcrypt('password'),
    ]);

    $evaluationCourse = Course::factory()->create(['is_private' => true]);
    $evaluationLesson = Lesson::factory()->create(['course_id' => $evaluationCourse->id]);
    $evaluationStep = Step::factory()->create(['lesson_id' => $evaluationLesson->id]);

    $firstPrimary = Course::factory()->create([
        'evaluation_course_id' => $evaluationCourse->id,
        'is_private' => true,
    ]);
    $firstPrimary->users()->attach($user->id);
    $firstLesson = Lesson::factory()->create(['course_id' => $firstPrimary->id]);
    $firstStep = Step::factory()->create(['lesson_id' => $firstLesson->id]);

    $secondPrimary = Course::factory()->create([
        'evaluation_course_id' => $evaluationCourse->id,
        'is_private' => true,
    ]);
    $secondPrimary->users()->attach($user->id);
    $secondLesson = Lesson::factory()->create(['course_id' => $secondPrimary->id]);
    $secondStep = Step::factory()->create(['lesson_id' => $secondLesson->id]);

    Event::fake([CourseCompletedEvent::class]);

    $firstStep->complete($user);
    $evaluationStep->complete($user, $firstPrimary->id);

    expect($firstPrimary->fresh()->completedByUserAt($user->id))->not->toBeNull()
        ->and($firstPrimary->fresh()->evaluationCompletedByUser($user->id))->toBeTrue()
        ->and($secondPrimary->fresh()->evaluationCompletedByUser($user->id))->toBeFalse();

    $secondStep->complete($user);

    Event::assertNotDispatched(CourseCompletedEvent::class, function (CourseCompletedEvent $event) use ($secondPrimary): bool {
        return $event->course->is($secondPrimary);
    });

    expect($secondPrimary->fresh()->completedByUserAt($user->id))->toBeNull();

    $evaluationStep->complete($user, $secondPrimary->id);

    Event::assertDispatched(CourseCompletedEvent::class, function (CourseCompletedEvent $event) use ($user, $secondPrimary): bool {
        return $event->user->is($user) && $event->course->is($secondPrimary);
    });

    expect($secondPrimary->fresh()->completedByUserAt($user->id))->not->toBeNull()
        ->and($secondPrimary->fresh()->evaluationCompletedByUser($user->id))->toBeTrue();
});

test('shared evaluation progress stays scoped to the active primary course', function () {
    $user = TestUser::create([
        'name' => 'Scoped Evaluation User',
        'email' => 'scoped-evaluation@example.com',
        'password' => bcrypt('password'),
    ]);

    $evaluationCourse = Course::factory()->create([
        'name' => 'Scoped Shared Evaluation',
        'slug' => 'scoped-shared-evaluation',
        'external_id' => 'scoped_shared_evaluation',
        'is_private' => true,
    ]);
    $evaluationLesson = Lesson::factory()->create(['course_id' => $evaluationCourse->id]);
    $evaluationStep = Step::factory()->create([
        'lesson_id' => $evaluationLesson->id,
        'name' => 'Scoped Evaluation Step',
        'slug' => 'scoped-evaluation-step',
    ]);

    $firstPrimary = Course::factory()->create([
        'name' => 'First Scoped Training',
        'slug' => 'first-scoped-training',
        'external_id' => 'first_scoped_training',
        'evaluation_course_id' => $evaluationCourse->id,
        'is_private' => true,
    ]);
    $firstPrimary->users()->attach($user->id);
    $firstLesson = Lesson::factory()->create(['course_id' => $firstPrimary->id]);
    $firstStep = Step::factory()->create(['lesson_id' => $firstLesson->id]);

    $secondPrimary = Course::factory()->create([
        'name' => 'Second Scoped Training',
        'slug' => 'second-scoped-training',
        'external_id' => 'second_scoped_training',
        'evaluation_course_id' => $evaluationCourse->id,
        'is_private' => true,
    ]);
    $secondPrimary->users()->attach($user->id);
    $secondLesson = Lesson::factory()->create(['course_id' => $secondPrimary->id]);
    $secondStep = Step::factory()->create(['lesson_id' => $secondLesson->id]);

    StepUser::create([
        'user_id' => $user->id,
        'step_id' => $firstStep->id,
        'completed_at' => now(),
    ]);
    StepUser::create([
        'user_id' => $user->id,
        'step_id' => $secondStep->id,
        'completed_at' => now(),
    ]);
    StepUser::create([
        'user_id' => $user->id,
        'step_id' => $evaluationStep->id,
        'evaluation_primary_course_id' => $firstPrimary->id,
        'completed_at' => now(),
    ]);

    $this->actingAs($user);

    fakeRequestForCourse($secondPrimary->id, $evaluationCourse->slug);

    expect($evaluationStep->fresh()->completed_at)->toBeNull()
        ->and((float) $evaluationCourse->fresh()->completion_percentage)->toBe(0.0);

    fakeRequestForCourse($firstPrimary->id, $evaluationCourse->slug);

    expect($evaluationStep->fresh()->completed_at)->not->toBeNull()
        ->and((float) $evaluationCourse->fresh()->completion_percentage)->toBe(100.0);

    $expectedSecondEvaluationUrl = StepPage::getUrlForStep($evaluationStep, [
        'primaryCourse' => $secondPrimary->id,
    ]);

    expect($evaluationCourse->fresh()->allStepsCompletedByUser($user->id))->toBeFalse()
        ->and($evaluationCourse->fresh()->allStepsCompletedByUser($user->id, $firstPrimary->id))->toBeTrue()
        ->and($evaluationCourse->fresh()->allStepsCompletedByUser($user->id, $secondPrimary->id))->toBeFalse()
        ->and($evaluationCourse->fresh()->linkToCurrentStep())->toBe($expectedSecondEvaluationUrl)
        ->and($evaluationCourse->fresh()->linkToCurrentStep($secondPrimary->id))->toBe($expectedSecondEvaluationUrl);

    $response = app(CourseCompleted::class)->mount($evaluationCourse->slug);

    expect($response)
        ->toBeInstanceOf(RedirectResponse::class)
        ->and($response->getTargetUrl())->toBe($expectedSecondEvaluationUrl);
});

test('evaluation step urls preserve requested primary course context', function () {
    $user = TestUser::create([
        'name' => 'Evaluation Url User',
        'email' => 'evaluation-url@example.com',
        'password' => bcrypt('password'),
    ]);

    $evaluationCourse = Course::factory()->create([
        'name' => 'Shared Url Evaluation',
        'slug' => 'shared-url-evaluation',
        'external_id' => 'shared_url_evaluation',
        'is_private' => true,
    ]);
    $evaluationLesson = Lesson::factory()->create(['course_id' => $evaluationCourse->id]);
    $evaluationStep = Step::factory()->create([
        'lesson_id' => $evaluationLesson->id,
        'name' => 'Shared Url Evaluation Step',
        'slug' => 'shared-url-evaluation-step',
    ]);

    $firstPrimary = Course::factory()->create([
        'name' => 'First Url Training',
        'slug' => 'first-url-training',
        'external_id' => 'first_url_training',
        'evaluation_course_id' => $evaluationCourse->id,
        'is_private' => true,
    ]);
    $firstPrimary->users()->attach($user->id);
    $firstLesson = Lesson::factory()->create(['course_id' => $firstPrimary->id]);
    $firstStep = Step::factory()->create([
        'lesson_id' => $firstLesson->id,
        'slug' => 'first-url-step',
    ]);

    $secondPrimary = Course::factory()->create([
        'name' => 'Second Url Training',
        'slug' => 'second-url-training',
        'external_id' => 'second_url_training',
        'evaluation_course_id' => $evaluationCourse->id,
        'is_private' => true,
    ]);
    $secondPrimary->users()->attach($user->id);
    $secondLesson = Lesson::factory()->create(['course_id' => $secondPrimary->id]);
    $secondStep = Step::factory()->create([
        'lesson_id' => $secondLesson->id,
        'slug' => 'second-url-step',
    ]);

    StepUser::create([
        'user_id' => $user->id,
        'step_id' => $firstStep->id,
        'completed_at' => now(),
    ]);
    StepUser::create([
        'user_id' => $user->id,
        'step_id' => $secondStep->id,
        'completed_at' => now(),
    ]);

    $this->actingAs($user);
    fakeRequestForCourse($secondPrimary->id, $evaluationCourse->slug);

    $expectedEvaluationUrl = StepPage::getUrl([
        $evaluationCourse->slug,
        $evaluationLesson->slug,
        $evaluationStep->slug,
        'primaryCourse' => $secondPrimary->id,
    ]);
    $expectedPrimaryUrl = StepPage::getUrl([
        $secondPrimary->slug,
        $secondLesson->slug,
        $secondStep->slug,
    ]);

    expect(app(CourseEvaluationService::class)->activePrimaryCourseForEvaluation($evaluationCourse, $user)?->id)->toBe($firstPrimary->id)
        ->and(StepPage::getUrlForStep($evaluationStep))->toBe($expectedEvaluationUrl)
        ->and($evaluationStep->fresh()->url)->toBe($expectedEvaluationUrl)
        ->and(StepPage::getUrlForStep($secondStep))->toBe($expectedPrimaryUrl)
        ->and($secondStep->fresh()->url)->toBe($expectedPrimaryUrl);
});

test('step page uses primary scoped evaluation progress for access checks', function () {
    $user = CourseEvaluationLmsUser::create([
        'name' => 'Scoped Step Access User',
        'email' => 'scoped-step-access@example.com',
        'password' => bcrypt('password'),
    ]);

    $evaluationCourse = Course::factory()->create([
        'name' => 'Scoped Step Access Evaluation',
        'slug' => 'scoped-step-access-evaluation',
        'external_id' => 'scoped_step_access_evaluation',
        'is_private' => true,
    ]);
    $evaluationLesson = Lesson::factory()->create([
        'course_id' => $evaluationCourse->id,
        'order' => 1,
    ]);
    $evaluationStepOne = Step::factory()->create([
        'lesson_id' => $evaluationLesson->id,
        'order' => 1,
        'name' => 'Evaluation Step One',
        'slug' => 'evaluation-step-one',
    ]);
    $evaluationStepTwo = Step::factory()->create([
        'lesson_id' => $evaluationLesson->id,
        'order' => 2,
        'name' => 'Evaluation Step Two',
        'slug' => 'evaluation-step-two',
    ]);

    $firstPrimary = Course::factory()->create([
        'name' => 'First Step Access Training',
        'slug' => 'first-step-access-training',
        'external_id' => 'first_step_access_training',
        'evaluation_course_id' => $evaluationCourse->id,
        'is_private' => true,
    ]);
    $firstPrimary->users()->attach($user->id);
    $firstLesson = Lesson::factory()->create(['course_id' => $firstPrimary->id]);
    $firstStep = Step::factory()->create(['lesson_id' => $firstLesson->id]);

    $secondPrimary = Course::factory()->create([
        'name' => 'Second Step Access Training',
        'slug' => 'second-step-access-training',
        'external_id' => 'second_step_access_training',
        'evaluation_course_id' => $evaluationCourse->id,
        'is_private' => true,
    ]);
    $secondPrimary->users()->attach($user->id);
    $secondLesson = Lesson::factory()->create(['course_id' => $secondPrimary->id]);
    $secondStep = Step::factory()->create(['lesson_id' => $secondLesson->id]);

    StepUser::create([
        'user_id' => $user->id,
        'step_id' => $firstStep->id,
        'completed_at' => now(),
    ]);
    StepUser::create([
        'user_id' => $user->id,
        'step_id' => $secondStep->id,
        'completed_at' => now(),
    ]);
    StepUser::create([
        'user_id' => $user->id,
        'step_id' => $evaluationStepOne->id,
        'evaluation_primary_course_id' => $secondPrimary->id,
        'completed_at' => now()->subMinute(),
        'created_at' => now()->subMinute(),
    ]);
    StepUser::create([
        'user_id' => $user->id,
        'step_id' => $evaluationStepOne->id,
        'evaluation_primary_course_id' => $firstPrimary->id,
        'completed_at' => null,
        'created_at' => now(),
    ]);

    Auth::login($user);
    fakeRequestForCourse($secondPrimary->id, $evaluationCourse->slug);

    $evaluationService = app(CourseEvaluationService::class);

    expect($evaluationService->activePrimaryCourseForEvaluation($evaluationCourse, $user, $secondPrimary->id)?->id)->toBe($secondPrimary->id)
        ->and($evaluationService->evaluationStepAvailableForPrimary($evaluationStepTwo, $user->id, $secondPrimary->id))->toBeTrue()
        ->and($user->canAccessStep($evaluationStepTwo))->toBeTrue();

    $page = app(StepPage::class);
    $response = $page->mount($evaluationCourse->slug, $evaluationLesson->slug, $evaluationStepTwo->slug);

    expect($response)->toBeNull()
        ->and($page->evaluationPrimaryCourseId)->toBe($secondPrimary->id);
});

test('shared evaluation completed page redirect uses the most recently completed primary course', function () {
    $user = TestUser::create([
        'name' => 'Shared Evaluation Redirect User',
        'email' => 'shared-evaluation-redirect@example.com',
        'password' => bcrypt('password'),
    ]);

    $evaluationCourse = Course::factory()->create([
        'name' => 'Shared Redirect Evaluation',
        'slug' => 'shared-redirect-evaluation',
        'external_id' => 'shared_redirect_evaluation',
        'is_private' => true,
    ]);
    $evaluationLesson = Lesson::factory()->create(['course_id' => $evaluationCourse->id]);
    $evaluationStep = Step::factory()->create(['lesson_id' => $evaluationLesson->id]);

    $firstPrimary = Course::factory()->create([
        'name' => 'First Shared Redirect Training',
        'slug' => 'first-shared-redirect-training',
        'external_id' => 'first_shared_redirect_training',
        'evaluation_course_id' => $evaluationCourse->id,
        'is_private' => true,
    ]);
    $firstPrimary->users()->attach($user->id);
    $firstLesson = Lesson::factory()->create(['course_id' => $firstPrimary->id]);
    $firstStep = Step::factory()->create(['lesson_id' => $firstLesson->id]);

    $secondPrimary = Course::factory()->create([
        'name' => 'Second Shared Redirect Training',
        'slug' => 'second-shared-redirect-training',
        'external_id' => 'second_shared_redirect_training',
        'evaluation_course_id' => $evaluationCourse->id,
        'is_private' => true,
    ]);
    $secondPrimary->users()->attach($user->id);
    $secondLesson = Lesson::factory()->create(['course_id' => $secondPrimary->id]);
    $secondStep = Step::factory()->create(['lesson_id' => $secondLesson->id]);

    $firstStep->complete($user);
    $evaluationStep->complete($user, $firstPrimary->id);

    $secondStep->complete($user);
    $evaluationStep->complete($user, $secondPrimary->id);

    $this->actingAs($user);

    $response = app(CourseCompleted::class)->mount($evaluationCourse->slug);

    expect($response)
        ->toBeInstanceOf(RedirectResponse::class)
        ->and($response->getTargetUrl())->toBe(CourseCompleted::getUrl([$secondPrimary->slug]));
});

test('completed page for evaluation course redirects to primary course certificate page', function () {
    $user = TestUser::create([
        'name' => 'Evaluation Certificate User',
        'email' => 'evaluation-certificate@example.com',
        'password' => bcrypt('password'),
    ]);

    $evaluationCourse = Course::factory()->create([
        'name' => 'Certificate Evaluation',
        'slug' => 'certificate-evaluation',
        'external_id' => 'certificate_evaluation',
        'is_private' => true,
    ]);
    $evaluationLesson = Lesson::factory()->create(['course_id' => $evaluationCourse->id]);
    $evaluationStep = Step::factory()->create(['lesson_id' => $evaluationLesson->id]);

    $primaryCourse = Course::factory()->create([
        'name' => 'Certificate Training',
        'slug' => 'certificate-training',
        'external_id' => 'certificate_training',
        'evaluation_course_id' => $evaluationCourse->id,
        'is_private' => true,
    ]);
    $primaryCourse->users()->attach($user->id);

    $primaryLesson = Lesson::factory()->create(['course_id' => $primaryCourse->id]);
    $primaryStep = Step::factory()->create(['lesson_id' => $primaryLesson->id]);

    StepUser::create([
        'user_id' => $user->id,
        'step_id' => $primaryStep->id,
        'completed_at' => now(),
    ]);

    $primaryCourse->maybeSetCompletedAtForUser($user->id);

    StepUser::create([
        'user_id' => $user->id,
        'step_id' => $evaluationStep->id,
        'evaluation_primary_course_id' => $primaryCourse->id,
        'completed_at' => now(),
    ]);

    $evaluationCourse->maybeSetCompletedAtForUser($user->id);

    $this->actingAs($user);

    $response = app(CourseCompleted::class)->mount($evaluationCourse->slug);

    expect($response)
        ->toBeInstanceOf(RedirectResponse::class)
        ->and($response->getTargetUrl())->toBe(CourseCompleted::getUrl([$primaryCourse->slug]));
});

test('evaluation course is never shown on the dashboard', function () {
    $user = TestUser::create([
        'name' => 'Dashboard User',
        'email' => 'dashboard-evaluation@example.com',
        'password' => bcrypt('password'),
    ]);

    $evaluationCourse = Course::factory()->create([
        'name' => 'Hidden Evaluation',
        'slug' => 'hidden-evaluation',
        'external_id' => 'hidden_evaluation',
        'is_private' => true,
    ]);

    $evaluationLesson = Lesson::factory()->create(['course_id' => $evaluationCourse->id]);
    Step::factory()->create(['lesson_id' => $evaluationLesson->id]);

    $primaryCourse = Course::factory()->create([
        'evaluation_course_id' => $evaluationCourse->id,
        'is_private' => true,
    ]);

    $primaryCourse->users()->attach($user->id);
    $evaluationCourse->users()->attach($user->id);

    $primaryLesson = Lesson::factory()->create(['course_id' => $primaryCourse->id]);
    $primaryStep = Step::factory()->create(['lesson_id' => $primaryLesson->id]);

    expect(Course::accessibleTo($user)->pluck('id'))->not->toContain($evaluationCourse->id);

    StepUser::create([
        'user_id' => $user->id,
        'step_id' => $primaryStep->id,
        'completed_at' => now(),
    ]);

    expect(Course::accessibleTo($user)->pluck('id'))->not->toContain($evaluationCourse->id)
        ->and(Course::accessibleTo($user)->pluck('id'))->toContain($primaryCourse->id);
});

test('pending evaluation replaces course card status badge conditions', function () {
    $user = TestUser::create([
        'name' => 'Course Card Evaluation User',
        'email' => 'course-card-evaluation@example.com',
        'password' => bcrypt('password'),
    ]);

    $evaluationCourse = Course::factory()->create([
        'name' => 'Course Card Evaluation',
        'slug' => 'course-card-evaluation',
        'is_private' => true,
    ]);

    $evaluationLesson = Lesson::factory()->create(['course_id' => $evaluationCourse->id]);
    Step::factory()->create(['lesson_id' => $evaluationLesson->id]);

    $primaryCourse = Course::factory()->create([
        'name' => 'Course Card Training',
        'slug' => 'course-card-training',
        'evaluation_course_id' => $evaluationCourse->id,
        'is_private' => true,
    ]);

    $primaryCourse->users()->attach($user->id);

    $primaryLesson = Lesson::factory()->create(['course_id' => $primaryCourse->id]);
    $primaryStep = Step::factory()->create(['lesson_id' => $primaryLesson->id]);

    $this->actingAs($user);

    $service = app(CourseEvaluationService::class);

    expect($service->hasPendingEvaluationForUser($primaryCourse, $user->id))->toBeFalse()
        ->and((float) $primaryCourse->fresh()->completion_percentage)->toBe(0.0);

    $primaryStep->complete($user);

    $primaryCourse = $primaryCourse->fresh();
    $evaluationUrl = $service->evaluationUrlForPrimaryCourse($primaryCourse);

    expect($service->hasPendingEvaluationForUser($primaryCourse, $user->id))->toBeTrue()
        ->and($evaluationUrl)->not->toBeNull()
        ->and($primaryCourse->completed_at)->toBeNull()
        ->and((float) $primaryCourse->completion_percentage)->toBe(100.0);

    $evaluationCourse->steps()->first()->complete($user, $primaryCourse->id);

    expect($service->hasPendingEvaluationForUser($primaryCourse->fresh(), $user->id))->toBeFalse()
        ->and($primaryCourse->fresh()->completed_at)->not->toBeNull();
});

test('public primary course unlocks evaluation without enrollment on the training course', function () {
    $user = TestUser::create([
        'name' => 'Public Primary User',
        'email' => 'public-primary-evaluation@example.com',
        'password' => bcrypt('password'),
    ]);

    $evaluationCourse = Course::factory()->create(['is_private' => true]);
    $evaluationLesson = Lesson::factory()->create(['course_id' => $evaluationCourse->id]);
    $evaluationStep = Step::factory()->create(['lesson_id' => $evaluationLesson->id]);

    $primaryCourse = Course::factory()->create([
        'evaluation_course_id' => $evaluationCourse->id,
        'is_private' => false,
    ]);

    $primaryLesson = Lesson::factory()->create(['course_id' => $primaryCourse->id]);
    $primaryStep = Step::factory()->create(['lesson_id' => $primaryLesson->id]);

    expect($primaryCourse->users()->where('user_id', $user->id)->exists())->toBeFalse()
        ->and($user->canAccessStep($evaluationStep))->toBeFalse();

    StepUser::create([
        'user_id' => $user->id,
        'step_id' => $primaryStep->id,
        'completed_at' => now(),
    ]);

    $primaryCourse->maybeSetCompletedAtForUser($user->id);

    expect($user->canAccessStep($evaluationStep))->toBeTrue()
        ->and($evaluationCourse->users()->where('user_id', $user->id)->exists())->toBeTrue()
        ->and(Course::accessibleTo($user)->pluck('id'))->not->toContain($evaluationCourse->id);
});

test('user cannot access evaluation step before primary course is finished', function () {
    $user = TestUser::create([
        'name' => 'Locked User',
        'email' => 'locked-evaluation@example.com',
        'password' => bcrypt('password'),
    ]);

    $evaluationCourse = Course::factory()->create(['is_private' => true]);
    $evaluationLesson = Lesson::factory()->create(['course_id' => $evaluationCourse->id]);
    $evaluationStep = Step::factory()->create(['lesson_id' => $evaluationLesson->id]);

    $primaryCourse = Course::factory()->create([
        'evaluation_course_id' => $evaluationCourse->id,
        'is_private' => true,
    ]);

    $primaryCourse->users()->attach($user->id);
    $evaluationCourse->users()->attach($user->id);

    expect($user->canAccessStep($evaluationStep))->toBeFalse();

    $primaryLesson = Lesson::factory()->create(['course_id' => $primaryCourse->id]);
    $primaryStep = Step::factory()->create(['lesson_id' => $primaryLesson->id]);

    StepUser::create([
        'user_id' => $user->id,
        'step_id' => $primaryStep->id,
        'completed_at' => now(),
    ]);

    expect($user->canAccessStep($evaluationStep))->toBeTrue();
});

test('required test percentage must be met before evaluation is unlocked', function () {
    $user = TestUser::create([
        'name' => 'Failed Test User',
        'email' => 'failed-test-evaluation@example.com',
        'password' => bcrypt('password'),
    ]);

    $evaluationCourse = Course::factory()->create(['is_private' => true]);
    $evaluationLesson = Lesson::factory()->create(['course_id' => $evaluationCourse->id]);
    $evaluationStep = Step::factory()->create(['lesson_id' => $evaluationLesson->id]);

    $primaryCourse = Course::factory()->create([
        'evaluation_course_id' => $evaluationCourse->id,
        'is_private' => true,
        'required_test_percentage' => 80,
    ]);

    $primaryCourse->users()->attach($user->id);

    $primaryLesson = Lesson::factory()->create(['course_id' => $primaryCourse->id]);
    $primaryStep = Step::factory()->create([
        'lesson_id' => $primaryLesson->id,
        'material_type' => 'test',
        'material_id' => null,
    ]);

    StepUser::create([
        'user_id' => $user->id,
        'step_id' => $primaryStep->id,
        'completed_at' => now(),
    ]);

    $service = app(CourseEvaluationService::class);

    expect($primaryCourse->allStepsCompletedByUser($user->id))->toBeTrue()
        ->and($primaryCourse->getOverallTestPercentageForUser($user->id))->toBe(0.0)
        ->and($service->hasPendingEvaluationForUser($primaryCourse, $user->id))->toBeFalse()
        ->and($user->canAccessStep($evaluationStep))->toBeFalse();

    $primaryCourse->ensureEvaluationAssigned($user->id);

    expect($evaluationCourse->users()->where('user_id', $user->id)->exists())->toBeFalse();

    $this->actingAs($user);

    $page = app(CourseCompleted::class);
    $page->mount($primaryCourse->slug);

    expect($page->pendingEvaluation)->toBeFalse()
        ->and($page->qualifiedForCertificate)->toBeFalse()
        ->and($page->overallPercent)->toBe(0.0)
        ->and($page->requiredPercent)->toBe(80);
});

test('only evaluation form steps allow multiple submissions', function () {
    if (! class_exists(FilamentForm::class)) {
        $this->markTestSkipped('Filament Form Builder is not installed.');
    }

    $user = TestUser::create([
        'name' => 'Multiple Submission User',
        'email' => 'multiple-submission-evaluation@example.com',
        'password' => bcrypt('password'),
    ]);

    $form = FilamentForm::create([
        'name' => 'Multiple Submission Form',
        'slug' => 'multiple-submission-form',
    ]);

    $trainingCourse = Course::factory()->create(['is_private' => false]);
    $trainingLesson = Lesson::factory()->create(['course_id' => $trainingCourse->id]);
    $trainingStep = Step::factory()->create([
        'lesson_id' => $trainingLesson->id,
        'material_type' => 'form',
        'material_id' => $form->id,
    ]);

    $evaluationCourse = Course::factory()->create(['is_private' => true]);
    $evaluationLesson = Lesson::factory()->create(['course_id' => $evaluationCourse->id]);
    $evaluationStep = Step::factory()->create([
        'lesson_id' => $evaluationLesson->id,
        'material_type' => 'form',
        'material_id' => $form->id,
    ]);

    Course::factory()->create([
        'evaluation_course_id' => $evaluationCourse->id,
        'is_private' => false,
    ]);

    $this->actingAs($user);

    $trainingComponent = app(FormStep::class);
    $trainingComponent->mount($trainingStep);

    $evaluationComponent = app(FormStep::class);
    $evaluationComponent->mount($evaluationStep);

    expect($trainingComponent->formComponentParameters()['allowMultipleSubmissions'])->toBeFalse()
        ->and($evaluationComponent->formComponentParameters()['allowMultipleSubmissions'])->toBeTrue();
});

test('evaluation form step hides next button and advances after submit', function () {
    if (! class_exists(FilamentForm::class)) {
        $this->markTestSkipped('Filament Form Builder is not installed.');
    }

    $user = TestUser::create([
        'name' => 'Form Next User',
        'email' => 'form-next-evaluation@example.com',
        'password' => bcrypt('password'),
    ]);

    $form = FilamentForm::create([
        'name' => 'Evaluation Form Next',
        'slug' => 'form-evaluation-next',
    ]);

    $evaluationCourse = Course::factory()->create(['is_private' => true]);
    $evaluationLesson = Lesson::factory()->create(['course_id' => $evaluationCourse->id]);
    $evaluationStep = Step::factory()->create([
        'lesson_id' => $evaluationLesson->id,
        'material_type' => 'form',
        'material_id' => $form->id,
    ]);

    Course::factory()->create([
        'evaluation_course_id' => $evaluationCourse->id,
        'is_private' => false,
    ]);

    $this->actingAs($user);

    $component = app(FormStep::class);
    $component->mount($evaluationStep);

    expect($component->shouldShowNextButton())->toBeFalse();

    $entry = FilamentFormUser::create([
        'filament_form_id' => $form->id,
        'user_id' => $user->id,
        'entry' => [
            ['field' => 'feedback', 'type' => 'Textarea', 'answer' => 'Great course'],
        ],
    ]);

    $component->entrySaved($entry);

    $stepUser = StepUser::query()
        ->where('user_id', $user->id)
        ->where('step_id', $evaluationStep->id)
        ->first();

    expect($component->entry?->id)->toBe($entry->id)
        ->and($stepUser?->completed_at)->not->toBeNull()
        ->and($stepUser?->filament_form_user_id)->toBe($entry->id);
});

test('primary course without evaluation has no evaluation submission url', function () {
    $primaryCourse = Course::factory()->create();

    expect($primaryCourse->evaluationSubmissionUrl())->toBeNull();
});

test('completing evaluation form step marks evaluation course complete and finalizes primary course', function () {
    if (! class_exists(FilamentForm::class)) {
        $this->markTestSkipped('Filament Form Builder is not installed.');
    }

    $user = TestUser::create([
        'name' => 'Form User',
        'email' => 'form-evaluation@example.com',
        'password' => bcrypt('password'),
    ]);

    $form = FilamentForm::create([
        'name' => 'Evaluation Form',
        'slug' => 'form-evaluation',
    ]);

    FilamentFormField::create([
        'filament_form_id' => $form->id,
        'field' => 'feedback',
        'label' => 'Feedback',
        'type' => 'TEXTAREA',
        'required' => true,
        'order' => 1,
    ]);

    $evaluationCourse = Course::factory()->create(['is_private' => true]);
    $evaluationLesson = Lesson::factory()->create(['course_id' => $evaluationCourse->id]);
    $evaluationStep = Step::factory()->create([
        'lesson_id' => $evaluationLesson->id,
        'material_type' => 'form',
        'material_id' => $form->id,
    ]);

    $primaryCourse = Course::factory()->create([
        'evaluation_course_id' => $evaluationCourse->id,
        'is_private' => true,
    ]);

    $primaryCourse->users()->attach($user->id);

    $primaryLesson = Lesson::factory()->create(['course_id' => $primaryCourse->id]);
    $primaryStep = Step::factory()->create(['lesson_id' => $primaryLesson->id]);

    StepUser::create([
        'user_id' => $user->id,
        'step_id' => $primaryStep->id,
        'completed_at' => now(),
    ]);

    $primaryCourse->maybeSetCompletedAtForUser($user->id);

    $this->actingAs($user);

    FilamentFormUser::create([
        'filament_form_id' => $form->id,
        'user_id' => $user->id,
        'entry' => [
            ['field' => 'feedback', 'type' => 'Textarea', 'answer' => 'Great course'],
        ],
    ]);

    $evaluationStep->complete($user, $primaryCourse->id);

    expect($primaryCourse->fresh()->completedByUserAt($user->id))->not->toBeNull()
        ->and($evaluationCourse->fresh()->completedByUserAt($user->id))->not->toBeNull();
});

test('evaluation redirect does not emit duplicate course completed events after form completion', function () {
    $user = TestUser::create([
        'name' => 'Duplicate Event User',
        'email' => 'duplicate-event-evaluation@example.com',
        'password' => bcrypt('password'),
    ]);

    $evaluationCourse = Course::factory()->create(['is_private' => true]);
    $evaluationLesson = Lesson::factory()->create(['course_id' => $evaluationCourse->id]);
    $evaluationStep = Step::factory()->create(['lesson_id' => $evaluationLesson->id]);

    $primaryCourse = Course::factory()->create([
        'evaluation_course_id' => $evaluationCourse->id,
        'is_private' => true,
    ]);

    $primaryCourse->users()->attach($user->id);

    $primaryLesson = Lesson::factory()->create(['course_id' => $primaryCourse->id]);
    $primaryStep = Step::factory()->create(['lesson_id' => $primaryLesson->id]);

    StepUser::create([
        'user_id' => $user->id,
        'step_id' => $primaryStep->id,
        'completed_at' => now(),
    ]);

    $primaryCourse->maybeSetCompletedAtForUser($user->id);

    $this->actingAs($user);

    Event::fake([CourseCompletedEvent::class]);

    $evaluationStep->complete($user, $primaryCourse->id);

    Event::assertDispatchedTimes(CourseCompletedEvent::class, 2);

    $page = app(StepPage::class);
    $page->course = $evaluationCourse->fresh();
    $page->course->loadProgress();
    $page->lesson = $page->course->lessons->first();
    $page->step = $page->lesson->steps->first();

    $response = $page->complete(false);

    expect($response)
        ->toBeInstanceOf(RedirectResponse::class);

    Event::assertDispatchedTimes(CourseCompletedEvent::class, 2);
});

test('form steps scope submissions per step when the same form is reused', function () {
    if (! class_exists(FilamentForm::class)) {
        $this->markTestSkipped('Filament Form Builder is not installed.');
    }

    $user = TestUser::create([
        'name' => 'Shared Form User',
        'email' => 'shared-form-evaluation@example.com',
        'password' => bcrypt('password'),
    ]);

    $form = FilamentForm::create([
        'name' => 'Shared Evaluation Form',
        'slug' => 'shared-evaluation-form',
    ]);

    $webdevEvaluation = Course::factory()->create(['is_private' => true, 'name' => 'Webdev Evaluation']);
    $webdevLesson = Lesson::factory()->create(['course_id' => $webdevEvaluation->id]);
    $webdevStep = Step::factory()->create([
        'lesson_id' => $webdevLesson->id,
        'material_type' => 'form',
        'material_id' => $form->id,
    ]);

    $testEvaluation = Course::factory()->create(['is_private' => true, 'name' => 'Test Evaluation']);
    $testLesson = Lesson::factory()->create(['course_id' => $testEvaluation->id]);
    $testStep = Step::factory()->create([
        'lesson_id' => $testLesson->id,
        'material_type' => 'form',
        'material_id' => $form->id,
    ]);

    $webdevEntry = FilamentFormUser::create([
        'filament_form_id' => $form->id,
        'user_id' => $user->id,
        'entry' => [
            ['field' => 'rating', 'type' => 'Radio', 'answer' => 'Agree'],
        ],
    ]);

    StepUser::create([
        'user_id' => $user->id,
        'step_id' => $webdevStep->id,
        'completed_at' => now()->subHour(),
        'filament_form_user_id' => $webdevEntry->id,
    ]);

    $this->actingAs($user);

    $component = app(FormStep::class);
    $component->mount($testStep);

    expect($component->entry)->toBeNull();

    $testEntry = FilamentFormUser::create([
        'filament_form_id' => $form->id,
        'user_id' => $user->id,
        'entry' => [
            ['field' => 'rating', 'type' => 'Radio', 'answer' => 'Disagree'],
        ],
    ]);

    $component->entrySaved($testEntry->id);

    expect($component->entry?->id)->toBe($testEntry->id);

    expect($webdevStep->fresh()->formEntryForUser($user->id)?->id)->toBe($webdevEntry->id)
        ->and($testStep->fresh()->formEntryForUser($user->id)?->id)->toBe($testEntry->id)
        ->and($webdevEntry->fresh()->entry[0]['answer'])->toBe('Agree')
        ->and($testEntry->fresh()->entry[0]['answer'])->toBe('Disagree');
});

test('embedded scorm exit course redirects to evaluation when training content is complete', function () {
    $user = CourseEvaluationLmsUser::create([
        'name' => 'Scorm Exit User',
        'email' => 'scorm-exit-evaluation@example.com',
        'password' => bcrypt('password'),
    ]);

    $evaluationCourse = Course::factory()->create(['is_private' => true]);
    $evaluationLesson = Lesson::factory()->create(['course_id' => $evaluationCourse->id]);
    Step::factory()->create([
        'lesson_id' => $evaluationLesson->id,
        'slug' => 'evaluation',
    ]);

    $primaryCourse = Course::factory()->create([
        'slug' => 'scorm-primary-training',
        'embedded_player' => true,
        'completion_mode' => CompletionMode::Scorm12,
        'evaluation_course_id' => $evaluationCourse->id,
        'is_private' => true,
    ]);
    $primaryCourse->users()->attach($user->id);

    $lesson = Lesson::factory()->create([
        'course_id' => $primaryCourse->id,
        'slug' => 'lesson-one',
    ]);
    $step = Step::factory()->create([
        'lesson_id' => $lesson->id,
        'slug' => 'launch',
        'order' => 0,
        'material_type' => null,
        'material_id' => null,
    ]);

    StepUser::create([
        'user_id' => $user->id,
        'step_id' => $step->id,
        'completed_at' => now(),
    ]);

    $expectedUrl = app(CourseEvaluationService::class)->evaluationUrlForPrimaryCourse($primaryCourse->fresh());

    $page = app(StepPage::class);
    $page->course = $primaryCourse->fresh();

    $method = new ReflectionMethod(StepPage::class, 'embeddedCourseExitUrl');
    $url = $method->invoke($page, $user);

    expect($url)->toBe($expectedUrl);

    $method->invoke($page, $user);

    expect($evaluationCourse->users()->where('user_id', $user->id)->exists())->toBeTrue();
});

test('embedded scorm exit course returns to dashboard when training is incomplete', function () {
    $user = CourseEvaluationLmsUser::create([
        'name' => 'Scorm Incomplete Exit User',
        'email' => 'scorm-incomplete-exit@example.com',
        'password' => bcrypt('password'),
    ]);

    $primaryCourse = Course::factory()->create([
        'slug' => 'scorm-incomplete-training',
        'embedded_player' => true,
        'completion_mode' => CompletionMode::Scorm12,
        'is_private' => true,
    ]);
    $primaryCourse->users()->attach($user->id);

    $lesson = Lesson::factory()->create([
        'course_id' => $primaryCourse->id,
        'slug' => 'lesson-one',
    ]);
    $step = Step::factory()->create([
        'lesson_id' => $lesson->id,
        'slug' => 'launch',
        'order' => 0,
        'material_type' => null,
        'material_id' => null,
    ]);

    $page = app(StepPage::class);
    $page->course = $primaryCourse->fresh();

    $method = new ReflectionMethod(StepPage::class, 'embeddedCourseExitUrl');
    $url = $method->invoke($page, $user);

    expect($url)->toBe(Dashboard::getUrl());
});

test('embedded scorm exit course redirects to course completed when evaluation is finished', function () {
    $user = CourseEvaluationLmsUser::create([
        'name' => 'Scorm Completed Exit User',
        'email' => 'scorm-completed-exit@example.com',
        'password' => bcrypt('password'),
    ]);

    $evaluationCourse = Course::factory()->create(['is_private' => true]);
    $evaluationLesson = Lesson::factory()->create(['course_id' => $evaluationCourse->id]);
    $evaluationStep = Step::factory()->create(['lesson_id' => $evaluationLesson->id]);

    $primaryCourse = Course::factory()->create([
        'slug' => 'scorm-finished-training',
        'embedded_player' => true,
        'completion_mode' => CompletionMode::Scorm12,
        'evaluation_course_id' => $evaluationCourse->id,
        'is_private' => true,
    ]);
    $primaryCourse->users()->attach($user->id);

    $lesson = Lesson::factory()->create([
        'course_id' => $primaryCourse->id,
        'slug' => 'lesson-one',
    ]);
    $step = Step::factory()->create([
        'lesson_id' => $lesson->id,
        'slug' => 'launch',
        'order' => 0,
        'material_type' => null,
        'material_id' => null,
    ]);

    StepUser::create([
        'user_id' => $user->id,
        'step_id' => $step->id,
        'completed_at' => now(),
    ]);

    $evaluationStep->complete($user, $primaryCourse->id);

    $page = app(StepPage::class);
    $page->course = $primaryCourse->fresh();

    $method = new ReflectionMethod(StepPage::class, 'embeddedCourseExitUrl');
    $url = $method->invoke($page, $user);

    expect($url)->toBe(CourseCompleted::getUrl([$primaryCourse->slug]));
});

test('step page mount resolves and syncs the implicit primary course for progress lookups', function () {
    $user = CourseEvaluationLmsUser::create([
        'name' => 'Implicit Primary User',
        'email' => 'implicit-primary@example.com',
        'password' => bcrypt('password'),
    ]);

    $evaluationCourse = Course::factory()->create([
        'name' => 'Implicit Primary Evaluation',
        'slug' => 'implicit-primary-evaluation',
        'external_id' => 'implicit_primary_evaluation',
        'is_private' => true,
    ]);
    $evaluationLesson = Lesson::factory()->create(['course_id' => $evaluationCourse->id]);
    $evaluationStep = Step::factory()->create([
        'lesson_id' => $evaluationLesson->id,
        'slug' => 'implicit-primary-evaluation-step',
    ]);

    $completedPrimary = Course::factory()->create([
        'name' => 'Completed Implicit Training',
        'slug' => 'completed-implicit-training',
        'external_id' => 'completed_implicit_training',
        'evaluation_course_id' => $evaluationCourse->id,
        'is_private' => true,
    ]);
    $completedPrimary->users()->attach($user->id);
    $completedLesson = Lesson::factory()->create(['course_id' => $completedPrimary->id]);
    $completedStep = Step::factory()->create(['lesson_id' => $completedLesson->id]);
    $completedStep->complete($user);

    $incompletePrimary = Course::factory()->create([
        'name' => 'Incomplete Implicit Training',
        'slug' => 'incomplete-implicit-training',
        'external_id' => 'incomplete_implicit_training',
        'evaluation_course_id' => $evaluationCourse->id,
        'is_private' => true,
    ]);
    $incompletePrimary->users()->attach($user->id);
    Lesson::factory()->create(['course_id' => $incompletePrimary->id]);

    // Only $completedPrimary has finished its training requirements, so
    // activePrimaryCourseForEvaluation() deterministically resolves to it.
    $evaluationStep->complete($user, $completedPrimary->id);

    Auth::login($user);
    fakeRequestForCourse(null, $evaluationCourse->slug);

    $page = app(StepPage::class);
    $page->mount($evaluationCourse->slug, $evaluationLesson->slug, $evaluationStep->slug);

    expect($page->evaluationPrimaryCourseId)->toBe($completedPrimary->id)
        ->and(app(CourseEvaluationService::class)->evaluationPrimaryCourseIdFromRequest())->toBe($completedPrimary->id)
        ->and($evaluationStep->fresh()->completed_at)->not->toBeNull()
        ->and((float) $evaluationCourse->fresh()->completion_percentage)->toBe(100.0);
});

test('lms admin evaluation completion stays scoped to the requested primary course', function () {
    $user = CourseEvaluationAdminUser::create([
        'name' => 'Evaluation Admin',
        'email' => 'evaluation-admin@example.com',
        'password' => bcrypt('password'),
    ]);

    $evaluationCourse = Course::factory()->create([
        'name' => 'Admin Scoped Evaluation',
        'slug' => 'admin-scoped-evaluation',
        'external_id' => 'admin_scoped_evaluation',
        'is_private' => true,
    ]);
    $evaluationLesson = Lesson::factory()->create(['course_id' => $evaluationCourse->id]);
    $evaluationStep = Step::factory()->create([
        'lesson_id' => $evaluationLesson->id,
        'slug' => 'admin-scoped-evaluation-step',
    ]);

    $primaryCourse = Course::factory()->create([
        'name' => 'Admin Scoped Training',
        'slug' => 'admin-scoped-training',
        'external_id' => 'admin_scoped_training',
        'evaluation_course_id' => $evaluationCourse->id,
        'is_private' => true,
    ]);
    $primaryCourse->users()->attach($user->id);
    $primaryLesson = Lesson::factory()->create(['course_id' => $primaryCourse->id]);
    $primaryStep = Step::factory()->create(['lesson_id' => $primaryLesson->id]);
    $primaryStep->complete($user);

    $service = app(CourseEvaluationService::class);

    expect($service->hasPendingEvaluationForUser($primaryCourse, $user->id))->toBeTrue();

    Auth::login($user);
    fakeRequestForCourse($primaryCourse->id, $evaluationCourse->slug);

    $page = app(StepPage::class);
    $response = $page->mount($evaluationCourse->slug, $evaluationLesson->slug, $evaluationStep->slug);

    expect($response)->toBeNull()
        ->and($page->evaluationPrimaryCourseId)->toBe($primaryCourse->id);

    $evaluationStep->complete($user, $page->evaluationPrimaryCourseId);

    $stepUser = StepUser::query()
        ->where('user_id', $user->id)
        ->where('step_id', $evaluationStep->id)
        ->first();

    expect($stepUser?->evaluation_primary_course_id)->toBe($primaryCourse->id)
        ->and($stepUser?->completed_at)->not->toBeNull()
        ->and($service->hasPendingEvaluationForUser($primaryCourse->fresh(), $user->id))->toBeFalse()
        ->and($primaryCourse->fresh()->completedByUserAt($user->id))->not->toBeNull();
});

test('complete evaluation claims an unscoped admin submission for the course that was opened', function () {
    $user = CourseEvaluationAdminUser::create([
        'name' => 'Claim Evaluation Admin',
        'email' => 'claim-evaluation-admin@example.com',
        'password' => bcrypt('password'),
    ]);

    $evaluationCourse = Course::factory()->create([
        'name' => 'Claim Evaluation',
        'slug' => 'claim-evaluation',
        'external_id' => 'claim_evaluation',
        'is_private' => true,
    ]);
    $evaluationLesson = Lesson::factory()->create(['course_id' => $evaluationCourse->id]);
    $evaluationStep = Step::factory()->create([
        'lesson_id' => $evaluationLesson->id,
        'slug' => 'claim-evaluation-step',
    ]);

    $primaryCourse = Course::factory()->create([
        'name' => 'Claim Training',
        'slug' => 'claim-training',
        'external_id' => 'claim_training',
        'evaluation_course_id' => $evaluationCourse->id,
        'is_private' => true,
    ]);
    $primaryCourse->users()->attach($user->id);
    $primaryLesson = Lesson::factory()->create(['course_id' => $primaryCourse->id]);
    $primaryStep = Step::factory()->create(['lesson_id' => $primaryLesson->id]);
    $primaryStep->complete($user);

    $otherPrimary = Course::factory()->create([
        'name' => 'Other Claim Training',
        'slug' => 'other-claim-training',
        'external_id' => 'other_claim_training',
        'evaluation_course_id' => $evaluationCourse->id,
        'is_private' => true,
    ]);
    $otherPrimary->users()->attach($user->id);
    $otherLesson = Lesson::factory()->create(['course_id' => $otherPrimary->id]);
    $otherStep = Step::factory()->create(['lesson_id' => $otherLesson->id]);
    $otherStep->complete($user);

    StepUser::query()->create([
        'user_id' => $user->id,
        'step_id' => $evaluationStep->id,
        'completed_at' => now(),
    ]);

    $service = app(CourseEvaluationService::class);

    expect($service->hasPendingEvaluationForUser($primaryCourse, $user->id))->toBeTrue()
        ->and($service->hasPendingEvaluationForUser($otherPrimary, $user->id))->toBeTrue();

    Auth::login($user);
    fakeRequestForCourse($primaryCourse->id, $evaluationCourse->slug);

    $response = app(StepPage::class)->mount(
        $evaluationCourse->slug,
        $evaluationLesson->slug,
        $evaluationStep->slug,
    );

    expect($response)
        ->toBeInstanceOf(RedirectResponse::class)
        ->and($response->getTargetUrl())->toBe(CourseCompleted::getUrl([$primaryCourse->slug]))
        ->and(StepUser::query()->where('step_id', $evaluationStep->id)->where('user_id', $user->id)->value('evaluation_primary_course_id'))->toBe($primaryCourse->id)
        ->and($service->hasPendingEvaluationForUser($primaryCourse->fresh(), $user->id))->toBeFalse()
        ->and($primaryCourse->fresh()->completedByUserAt($user->id))->not->toBeNull()
        ->and($service->hasPendingEvaluationForUser($otherPrimary->fresh(), $user->id))->toBeTrue();
});

test('opening a shared evaluation without primaryCourse does not claim an unscoped submission', function () {
    $user = CourseEvaluationLmsUser::create([
        'name' => 'Unscoped Shared Learner',
        'email' => 'unscoped-shared-learner@example.com',
        'password' => bcrypt('password'),
    ]);

    $evaluationCourse = Course::factory()->create([
        'name' => 'Shared Unscoped Evaluation',
        'slug' => 'shared-unscoped-evaluation',
        'external_id' => 'shared_unscoped_evaluation',
        'is_private' => true,
    ]);
    $evaluationLesson = Lesson::factory()->create(['course_id' => $evaluationCourse->id]);
    $evaluationStep = Step::factory()->create([
        'lesson_id' => $evaluationLesson->id,
        'slug' => 'shared-unscoped-evaluation-step',
    ]);

    $firstPrimary = Course::factory()->create([
        'name' => 'First Shared Unscoped Training',
        'slug' => 'first-shared-unscoped-training',
        'external_id' => 'first_shared_unscoped_training',
        'evaluation_course_id' => $evaluationCourse->id,
        'is_private' => true,
    ]);
    $firstPrimary->users()->attach($user->id);
    $firstLesson = Lesson::factory()->create(['course_id' => $firstPrimary->id]);
    $firstStep = Step::factory()->create(['lesson_id' => $firstLesson->id]);
    $firstStep->complete($user);

    $secondPrimary = Course::factory()->create([
        'name' => 'Second Shared Unscoped Training',
        'slug' => 'second-shared-unscoped-training',
        'external_id' => 'second_shared_unscoped_training',
        'evaluation_course_id' => $evaluationCourse->id,
        'is_private' => true,
    ]);
    $secondPrimary->users()->attach($user->id);
    $secondLesson = Lesson::factory()->create(['course_id' => $secondPrimary->id]);
    $secondStep = Step::factory()->create(['lesson_id' => $secondLesson->id]);
    $secondStep->complete($user);

    StepUser::query()->create([
        'user_id' => $user->id,
        'step_id' => $evaluationStep->id,
        'completed_at' => now(),
    ]);

    $service = app(CourseEvaluationService::class);

    expect($service->hasPendingEvaluationForUser($firstPrimary, $user->id))->toBeTrue()
        ->and($service->hasPendingEvaluationForUser($secondPrimary, $user->id))->toBeTrue();

    Auth::login($user);
    fakeRequestForCourse(null, $evaluationCourse->slug);

    $page = app(StepPage::class);
    $response = $page->mount(
        $evaluationCourse->slug,
        $evaluationLesson->slug,
        $evaluationStep->slug,
    );

    expect($response)->toBeNull()
        ->and($page->evaluationPrimaryCourseId)->not->toBeNull()
        ->and(StepUser::query()->where('step_id', $evaluationStep->id)->where('user_id', $user->id)->value('evaluation_primary_course_id'))->toBeNull()
        ->and($service->hasPendingEvaluationForUser($firstPrimary->fresh(), $user->id))->toBeTrue()
        ->and($service->hasPendingEvaluationForUser($secondPrimary->fresh(), $user->id))->toBeTrue()
        ->and($firstPrimary->fresh()->completedByUserAt($user->id))->toBeNull()
        ->and($secondPrimary->fresh()->completedByUserAt($user->id))->toBeNull();
});

test('lms admin can preview an evaluation course without binding a primary course', function () {
    $user = CourseEvaluationAdminUser::create([
        'name' => 'Evaluation Preview Admin',
        'email' => 'evaluation-preview-admin@example.com',
        'password' => bcrypt('password'),
    ]);

    $evaluationCourse = Course::factory()->create([
        'name' => 'Admin Preview Evaluation',
        'slug' => 'admin-preview-evaluation',
        'external_id' => 'admin_preview_evaluation',
        'is_private' => true,
    ]);
    $evaluationLesson = Lesson::factory()->create(['course_id' => $evaluationCourse->id]);
    $evaluationStep = Step::factory()->create([
        'lesson_id' => $evaluationLesson->id,
        'slug' => 'admin-preview-evaluation-step',
    ]);

    $primaryCourse = Course::factory()->create([
        'name' => 'Admin Preview Training',
        'slug' => 'admin-preview-training',
        'external_id' => 'admin_preview_training',
        'evaluation_course_id' => $evaluationCourse->id,
        'is_private' => true,
    ]);
    $primaryCourse->users()->attach($user->id);
    $primaryLesson = Lesson::factory()->create(['course_id' => $primaryCourse->id]);
    $primaryStep = Step::factory()->create(['lesson_id' => $primaryLesson->id]);
    $primaryStep->complete($user);

    Auth::login($user);
    fakeRequestForCourse(null, $evaluationCourse->slug);

    $page = app(StepPage::class);
    $response = $page->mount($evaluationCourse->slug, $evaluationLesson->slug, $evaluationStep->slug);

    expect($response)->toBeNull()
        ->and($page->evaluationPrimaryCourseId)->toBeNull()
        ->and(app(CourseEvaluationService::class)->hasPendingEvaluationForUser($primaryCourse, $user->id))->toBeTrue();
});

test('lms admin complete evaluation stays scoped to a private course without an assignment', function () {
    $user = CourseEvaluationAdminUser::create([
        'name' => 'Unassigned Evaluation Admin',
        'email' => 'unassigned-evaluation-admin@example.com',
        'password' => bcrypt('password'),
    ]);

    $evaluationCourse = Course::factory()->create([
        'name' => 'Unassigned Admin Evaluation',
        'slug' => 'unassigned-admin-evaluation',
        'external_id' => 'unassigned_admin_evaluation',
        'is_private' => true,
    ]);
    $evaluationLesson = Lesson::factory()->create(['course_id' => $evaluationCourse->id]);
    $evaluationStep = Step::factory()->create([
        'lesson_id' => $evaluationLesson->id,
        'slug' => 'unassigned-admin-evaluation-step',
    ]);

    $primaryCourse = Course::factory()->create([
        'name' => 'Unassigned Admin Training',
        'slug' => 'unassigned-admin-training',
        'external_id' => 'unassigned_admin_training',
        'evaluation_course_id' => $evaluationCourse->id,
        'is_private' => true,
    ]);
    $primaryLesson = Lesson::factory()->create(['course_id' => $primaryCourse->id]);
    $primaryStep = Step::factory()->create(['lesson_id' => $primaryLesson->id]);
    $primaryStep->complete($user);

    $service = app(CourseEvaluationService::class);

    expect($primaryCourse->users()->where('user_id', $user->id)->exists())->toBeFalse()
        ->and($service->isPrimaryTrainingCompletedForUser($primaryCourse, $user))->toBeFalse()
        ->and($service->hasPendingEvaluationForUser($primaryCourse, $user->id))->toBeTrue()
        ->and($service->activePrimaryCourseForEvaluation($evaluationCourse, $user, $primaryCourse->id)?->id)->toBe($primaryCourse->id);

    Auth::login($user);
    fakeRequestForCourse($primaryCourse->id, $evaluationCourse->slug);

    $page = app(StepPage::class);
    $response = $page->mount($evaluationCourse->slug, $evaluationLesson->slug, $evaluationStep->slug);

    expect($response)->toBeNull()
        ->and($page->evaluationPrimaryCourseId)->toBe($primaryCourse->id)
        ->and($service->evaluationPrimaryCourseIdFromRequest())->toBe($primaryCourse->id);

    $evaluationStep->complete($user, $page->evaluationPrimaryCourseId);

    $stepUser = StepUser::query()
        ->where('user_id', $user->id)
        ->where('step_id', $evaluationStep->id)
        ->first();

    expect($stepUser?->evaluation_primary_course_id)->toBe($primaryCourse->id)
        ->and($service->hasPendingEvaluationForUser($primaryCourse->fresh(), $user->id))->toBeFalse()
        ->and($primaryCourse->fresh()->completedByUserAt($user->id))->not->toBeNull();
});

test('learner cannot scope complete evaluation to a private course without an assignment', function () {
    $user = CourseEvaluationLmsUser::create([
        'name' => 'Unassigned Evaluation Learner',
        'email' => 'unassigned-evaluation-learner@example.com',
        'password' => bcrypt('password'),
    ]);

    $evaluationCourse = Course::factory()->create([
        'name' => 'Unassigned Learner Evaluation',
        'slug' => 'unassigned-learner-evaluation',
        'external_id' => 'unassigned_learner_evaluation',
        'is_private' => true,
    ]);
    $evaluationLesson = Lesson::factory()->create(['course_id' => $evaluationCourse->id]);
    $evaluationStep = Step::factory()->create([
        'lesson_id' => $evaluationLesson->id,
        'slug' => 'unassigned-learner-evaluation-step',
    ]);

    $primaryCourse = Course::factory()->create([
        'name' => 'Unassigned Learner Training',
        'slug' => 'unassigned-learner-training',
        'external_id' => 'unassigned_learner_training',
        'evaluation_course_id' => $evaluationCourse->id,
        'is_private' => true,
    ]);
    $primaryLesson = Lesson::factory()->create(['course_id' => $primaryCourse->id]);
    $primaryStep = Step::factory()->create(['lesson_id' => $primaryLesson->id]);
    $primaryStep->complete($user);

    Auth::login($user);
    fakeRequestForCourse($primaryCourse->id, $evaluationCourse->slug);

    $response = app(StepPage::class)->mount(
        $evaluationCourse->slug,
        $evaluationLesson->slug,
        $evaluationStep->slug,
    );

    expect(app(CourseEvaluationService::class)->activePrimaryCourseForEvaluation($evaluationCourse, $user, $primaryCourse->id))->toBeNull()
        ->and($response)->toBeInstanceOf(RedirectResponse::class)
        ->and($response->getTargetUrl())->toBe(Dashboard::getUrl());
});

test('rejected primary course query is dropped so admin progress stays unscoped', function () {
    $user = CourseEvaluationAdminUser::create([
        'name' => 'Rejected Primary Admin',
        'email' => 'rejected-primary-admin@example.com',
        'password' => bcrypt('password'),
    ]);

    $evaluationCourse = Course::factory()->create([
        'name' => 'Rejected Primary Evaluation',
        'slug' => 'rejected-primary-evaluation',
        'external_id' => 'rejected_primary_evaluation',
        'is_private' => true,
    ]);
    $evaluationLesson = Lesson::factory()->create(['course_id' => $evaluationCourse->id]);
    $evaluationStep = Step::factory()->create([
        'lesson_id' => $evaluationLesson->id,
        'slug' => 'rejected-primary-evaluation-step',
    ]);

    StepUser::query()->create([
        'user_id' => $user->id,
        'step_id' => $evaluationStep->id,
        'completed_at' => now(),
    ]);

    $primaryCourse = Course::factory()->create([
        'name' => 'Rejected Primary Training',
        'slug' => 'rejected-primary-training',
        'external_id' => 'rejected_primary_training',
        'evaluation_course_id' => $evaluationCourse->id,
        'is_private' => true,
    ]);
    Lesson::factory()->create(['course_id' => $primaryCourse->id]);

    $service = app(CourseEvaluationService::class);

    Auth::login($user);
    fakeRequestForCourse($primaryCourse->id, $evaluationCourse->slug);

    $page = app(StepPage::class);
    $response = $page->mount($evaluationCourse->slug, $evaluationLesson->slug, $evaluationStep->slug);

    expect($service->activePrimaryCourseForEvaluation($evaluationCourse, $user, $primaryCourse->id))->toBeNull()
        ->and($response)->toBeNull()
        ->and($page->evaluationPrimaryCourseId)->toBeNull()
        ->and($service->evaluationPrimaryCourseIdFromRequest())->toBeNull()
        ->and($page->step->completed_at)->not->toBeNull();
});
