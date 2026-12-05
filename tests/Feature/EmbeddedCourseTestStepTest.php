<?php

declare(strict_types=1);

namespace Tapp\FilamentLms\Tests\Feature;

use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use ReflectionMethod;
use ReflectionProperty;
use Tapp\FilamentFormBuilder\Models\FilamentForm;
use Tapp\FilamentFormBuilder\Models\FilamentFormField;
use Tapp\FilamentFormBuilder\Models\FilamentFormUser;
use Tapp\FilamentLms\Contracts\FilamentLmsUserInterface;
use Tapp\FilamentLms\Enums\CompletionMode;
use Tapp\FilamentLms\Livewire\TestStep;
use Tapp\FilamentLms\Models\Course;
use Tapp\FilamentLms\Models\Document;
use Tapp\FilamentLms\Models\Lesson;
use Tapp\FilamentLms\Models\ScormRuntime;
use Tapp\FilamentLms\Models\Step;
use Tapp\FilamentLms\Models\Test;
use Tapp\FilamentLms\Pages\CourseCompleted;
use Tapp\FilamentLms\Pages\Dashboard;
use Tapp\FilamentLms\Pages\Step as StepPage;
use Tapp\FilamentLms\Services\CourseEvaluationService;
use Tapp\FilamentLms\Services\ScormProgressService;
use Tapp\FilamentLms\Tests\TestUser;

class EmbeddedCourseLmsUser extends TestUser implements FilamentLmsUserInterface, FilamentUser
{
    public function canAccessPanel(Panel $panel): bool
    {
        return true;
    }
}

class CapturingStepPage extends StepPage
{
    public ?string $redirectedTo = null;

    /** @var list<string> */
    public array $mountedActionNames = [];

    public function redirect($url, $navigate = false)
    {
        $this->redirectedTo = $url;

        return $this;
    }

    public function mountAction(string $name, array $arguments = [], array $context = []): mixed
    {
        $this->mountedActionNames[] = $name;

        return null;
    }
}

/**
 * @return array{
 *     user: EmbeddedCourseLmsUser,
 *     course: Course,
 *     lesson: Lesson,
 *     launchStep: Step,
 *     otherStep: Step,
 *     testStep: Step|null,
 *     form: FilamentForm|null
 * }
 */
function createEmbeddedScormCourseWithTest(string $email, bool $withTest = true): array
{
    $user = EmbeddedCourseLmsUser::query()->create([
        'name' => 'Learner',
        'email' => $email,
        'password' => bcrypt('password'),
    ]);

    $course = Course::factory()->create([
        'name' => 'SCORM With Test',
        'slug' => 'scorm-with-test-'.Str::slug($email),
        'embedded_player' => true,
        'completion_mode' => CompletionMode::Scorm12,
        'is_private' => false,
        'required_test_percentage' => $withTest ? 80 : null,
    ]);

    $lesson = Lesson::factory()->create([
        'course_id' => $course->id,
        'slug' => 'lesson-one',
        'order' => 1,
    ]);

    $document = Document::query()->create([
        'name' => 'Player',
        'package_disk' => 'local',
        'package_path' => 'lms-scorm-packages/'.Str::uuid(),
        'package_launch_path' => 'index.html',
    ]);

    $launchStep = Step::factory()->create([
        'lesson_id' => $lesson->id,
        'order' => 0,
        'name' => 'Course Player',
        'slug' => 'course-player',
        'material_type' => 'document',
        'material_id' => $document->id,
    ]);

    $otherStep = Step::factory()->create([
        'lesson_id' => $lesson->id,
        'order' => 1,
        'name' => 'Extra Notes',
        'slug' => 'extra-notes',
        'material_type' => null,
        'material_id' => null,
    ]);

    $form = null;
    $testStep = null;

    if ($withTest) {
        $form = FilamentForm::query()->create([
            'name' => 'Knowledge Check Form',
            'slug' => 'knowledge-check-'.Str::slug($email),
        ]);

        FilamentFormField::query()->create([
            'filament_form_id' => $form->id,
            'field' => 'capital',
            'label' => 'Capital of Delaware',
            'type' => 'TEXT',
            'required' => true,
            'order' => 1,
        ]);

        $author = EmbeddedCourseLmsUser::query()->create([
            'name' => 'Author',
            'email' => 'author-'.$email,
            'password' => bcrypt('password'),
        ]);

        $test = Test::query()->create([
            'name' => 'Knowledge Check',
            'filament_form_id' => $form->id,
        ]);

        $rubric = FilamentFormUser::query()->create([
            'filament_form_id' => $form->id,
            'user_id' => $author->id,
            'entry' => [
                ['field' => 'capital', 'type' => 'Text', 'answer' => 'Dover'],
            ],
        ]);

        $test->update(['filament_form_user_id' => $rubric->id]);

        $testStep = Step::factory()->create([
            'lesson_id' => $lesson->id,
            'order' => 2,
            'name' => 'Final Knowledge Check',
            'slug' => 'final-knowledge-check',
            'material_type' => 'test',
            'material_id' => $test->id,
            'retry_step_id' => $launchStep->id,
            'require_perfect_score' => true,
        ]);
    }

    return [
        'user' => $user,
        'course' => $course->fresh(),
        'lesson' => $lesson->fresh(),
        'launchStep' => $launchStep->fresh(),
        'otherStep' => $otherStep->fresh(),
        'testStep' => $testStep?->fresh(),
        'form' => $form,
    ];
}

/**
 * @param  array<string, mixed>  $payload
 */
function riseCharacterBookmark(array $payload): string
{
    $json = json_encode($payload, JSON_THROW_ON_ERROR);
    $codes = array_values(unpack('C*', $json) ?: []);

    return json_encode(['v' => 3, 'd' => $codes], JSON_THROW_ON_ERROR);
}

function writeRiseOutline(Document $document, int $blockLessons): void
{
    $packageRoot = storage_path('app/'.$document->package_path.'/scormcontent');

    if (! is_dir($packageRoot)) {
        mkdir($packageRoot, 0755, true);
    }

    $outline = [];

    for ($index = 0; $index < $blockLessons; $index++) {
        $outline[] = ['id' => 'lesson-'.$index, 'type' => 'blocks'];
    }

    $outline[] = ['id' => 'module', 'type' => 'section'];

    file_put_contents(
        $packageRoot.'/runtime-data.js',
        '__jsonp("runtime-data.js","'.base64_encode((string) json_encode(['course' => ['lessons' => $outline]])).'");',
    );
}

function embeddedTestEntry(FilamentForm $form, EmbeddedCourseLmsUser $user, string $answer): FilamentFormUser
{
    return FilamentFormUser::query()->create([
        'filament_form_id' => $form->id,
        'user_id' => $user->id,
        'entry' => [
            ['field' => 'capital', 'type' => 'Text', 'answer' => $answer],
        ],
    ]);
}

function reportScormLessonCompleted(Course $course): void
{
    test()->postJson(route('filament-lms.scorm-commit.store', ['course' => $course]), [
        'lesson_status' => 'completed',
    ])->assertSuccessful();
}

function mountCapturingStep(Course $course, Lesson $lesson, Step $step, EmbeddedCourseLmsUser $user): CapturingStepPage
{
    test()->actingAs($user);

    $page = new CapturingStepPage;
    $page->mount($course->slug, $lesson->slug, $step->slug);

    return $page;
}

/**
 * @return list<string>
 */
function headerActionLabels(StepPage $page): array
{
    $actions = (new ReflectionMethod($page, 'getHeaderActions'))->invoke($page);

    return array_map(
        fn ($action): string => (string) $action->getLabel(),
        $actions,
    );
}

test('embedded scorm test step opens without redirect and other steps still return to the player', function () {
    $courseData = createEmbeddedScormCourseWithTest('open-test@example.com');
    $user = $courseData['user'];
    $launchStep = $courseData['launchStep'];
    $otherStep = $courseData['otherStep'];
    $testStep = $courseData['testStep'];

    expect($testStep)->not->toBeNull()
        ->and($user->canAccessStep($launchStep))->toBeTrue()
        ->and($user->canAccessStep($testStep))->toBeTrue()
        ->and($user->canAccessStep($otherStep))->toBeFalse()
        ->and($courseData['course']->pendingTestStepFor($user)?->is($testStep))->toBeTrue();

    $page = mountCapturingStep($courseData['course'], $courseData['lesson'], $testStep, $user);

    expect($page->step->is($testStep))->toBeTrue()
        ->and($page->step->material_type)->toBe('test')
        ->and($page->usesEmbeddedPlayerChrome())->toBeFalse()
        ->and($page->shouldRegisterScormBridge())->toBeFalse()
        ->and($page->shouldRegisterHtml5Bridge())->toBeFalse()
        ->and(headerActionLabels($page))->toContain('View All Courses')
        ->and(headerActionLabels($page))->not->toContain('Exit Course')
        ->and(FilamentView::renderHook(PanelsRenderHook::BODY_START)->toHtml())
        ->not->toContain("document.body.classList.add('lms-embedded-player')");

    $testComponent = app(TestStep::class);
    $testComponent->mount($testStep);

    expect($testComponent->test->name)->toBe('Knowledge Check')
        ->and($testComponent->test->form->filamentFormFields->first()?->label)->toBe('Capital of Delaware');

    $otherPage = app(StepPage::class);
    $response = $otherPage->mount($courseData['course']->slug, $courseData['lesson']->slug, $otherStep->slug);

    expect($response)->toBeInstanceOf(RedirectResponse::class)
        ->and($response->getTargetUrl())->toBe(StepPage::getUrlForStep($launchStep));
});

test('embedded scorm launch step keeps the player chrome', function () {
    $courseData = createEmbeddedScormCourseWithTest('launch-chrome@example.com');

    $page = mountCapturingStep(
        $courseData['course'],
        $courseData['lesson'],
        $courseData['launchStep'],
        $courseData['user'],
    );

    expect($page->usesEmbeddedPlayerChrome())->toBeTrue()
        ->and($page->shouldRegisterScormBridge())->toBeTrue()
        ->and(headerActionLabels($page))->toContain('Exit Course')
        ->and(FilamentView::renderHook(PanelsRenderHook::BODY_START)->toHtml())
        ->toContain("document.body.classList.add('lms-embedded-player')");
});

test('scorm completion redirects to the pending test and a passing score completes the course', function () {
    $courseData = createEmbeddedScormCourseWithTest('pass-test@example.com');
    $user = $courseData['user'];
    $course = $courseData['course'];
    $testStep = $courseData['testStep'];
    $form = $courseData['form'];

    expect($testStep)->not->toBeNull()
        ->and($form)->not->toBeNull();

    $page = mountCapturingStep($course, $courseData['lesson'], $courseData['launchStep'], $user);
    reportScormLessonCompleted($course);
    $page->scormCourseComplete();

    expect($page->redirectedTo)->toBeNull()
        ->and(headerActionLabels($page))->toContain('Continue to assessment')
        ->and($page->mountedActionNames)->toBe([])
        ->and($course->fresh()->completedByUserAt($user->id))->toBeNull()
        ->and((float) $course->fresh()->getCompletionPercentageForUser($user->id))->toBe(50.0)
        ->and(app(ScormProgressService::class)->courseCompletedByUser($course->fresh(), $user))->toBeTrue()
        ->and(app(CourseEvaluationService::class)->courseMeetsCompletionRequirements($course->fresh(), $user->id))->toBeFalse();

    $page->exitCourse();

    expect($page->redirectedTo)->toBe(StepPage::getUrlForStep($testStep));

    $testComponent = app(TestStep::class);
    $testComponent->mount($testStep);
    $testComponent->entrySaved(embeddedTestEntry($form, $user, 'Dover'));

    $course->refresh();

    expect($testComponent->testPassed)->toBeTrue()
        ->and($testStep->fresh()->completed_at)->not->toBeNull()
        ->and($course->completedByUserAt($user->id))->not->toBeNull()
        ->and($course->pendingTestStepFor($user))->toBeNull()
        ->and((float) $course->getCompletionPercentageForUser($user->id))->toBe(100.0)
        ->and(app(CourseEvaluationService::class)->courseMeetsCompletionRequirements($course, $user->id))->toBeTrue();

    $testPage = mountCapturingStep($course, $courseData['lesson'], $testStep->fresh(), $user);
    $response = $testPage->complete();

    expect($response)->toBeInstanceOf(RedirectResponse::class)
        ->and($response->getTargetUrl())->toBe(CourseCompleted::getUrl([$course->slug]));

    $completed = app(CourseCompleted::class);
    $completedResponse = $completed->mount($course->slug);

    expect($completedResponse)->toBeNull()
        ->and($completed->qualifiedForCertificate)->toBeTrue();

    $html = view('filament-lms::pages.course-completed', [
        'course' => $completed->course,
        'qualifiedForCertificate' => $completed->qualifiedForCertificate,
        'pendingEvaluation' => $completed->pendingEvaluation,
        'evaluationCourse' => $completed->evaluationCourse,
        'evaluationUrl' => $completed->evaluationUrl,
        'overallPercent' => $completed->overallPercent,
        'requiredPercent' => $completed->requiredPercent,
        'testStepDetails' => $completed->testStepDetails,
    ])->render();

    expect($html)->toContain('Congratulations! You have completed "'.$course->name.'"');
});

test('failing an embedded scorm test sends the learner back to the launch step and finishing the player returns them to the test', function () {
    $courseData = createEmbeddedScormCourseWithTest('fail-test@example.com');
    $user = $courseData['user'];
    $course = $courseData['course'];
    $launchStep = $courseData['launchStep'];
    $testStep = $courseData['testStep'];
    $form = $courseData['form'];

    expect($testStep)->not->toBeNull()
        ->and($form)->not->toBeNull();

    app(ScormProgressService::class)->completeAllEligibleSteps($course, $user);

    $testComponent = app(TestStep::class);
    test()->actingAs($user);
    $testComponent->mount($testStep);
    $testComponent->entrySaved(embeddedTestEntry($form, $user, 'Wilmington'));

    expect($testComponent->testPassed)->toBeFalse()
        ->and($testComponent->testCompleted)->toBeFalse()
        ->and($testStep->fresh()->completed_at)->toBeNull()
        ->and($course->fresh()->completedByUserAt($user->id))->toBeNull()
        ->and($course->fresh()->pendingTestStepFor($user)?->is($testStep))->toBeTrue()
        ->and($testStep->retryStep?->is($launchStep))->toBeTrue()
        ->and($testStep->retryStep?->url)->toBe(StepPage::getUrlForStep($launchStep));

    $launchPage = app(StepPage::class);
    $launchResponse = $launchPage->mount($course->slug, $courseData['lesson']->slug, $launchStep->slug);

    expect($launchResponse)->toBeNull()
        ->and($launchPage->usesEmbeddedPlayerChrome())->toBeTrue();

    $page = mountCapturingStep($course, $courseData['lesson'], $launchStep, $user);

    expect($page->redirectedTo)->toBeNull()
        ->and(headerActionLabels($page))->toContain('Continue to assessment');

    $page->exitCourse();

    expect($page->redirectedTo)->toBe(StepPage::getUrlForStep($testStep));
});

test('exiting an unfinished embedded scorm course returns to the dashboard instead of the test', function () {
    $courseData = createEmbeddedScormCourseWithTest('exit-early@example.com');
    $user = $courseData['user'];
    $course = $courseData['course'];
    $testStep = $courseData['testStep'];

    expect($testStep)->not->toBeNull()
        ->and($course->pendingTestStepFor($user)?->is($testStep))->toBeTrue()
        ->and(app(ScormProgressService::class)->nonTestContentCompletedByUser($course, $user))->toBeFalse();

    $page = mountCapturingStep($course, $courseData['lesson'], $courseData['launchStep'], $user);

    expect(headerActionLabels($page))->toContain('Exit Course');

    $page->exitCourse();

    expect($page->redirectedTo)->toBe(Dashboard::getUrl());
});

test('exiting an embedded course keeps the completion page after non-test steps are added', function () {
    $courseData = createEmbeddedScormCourseWithTest('sticky-exit@example.com', withTest: false);
    $user = $courseData['user'];
    $course = $courseData['course'];

    $courseData['launchStep']->complete($user);
    $courseData['otherStep']->complete($user);

    expect($course->fresh()->completedByUserAt($user->id))->not->toBeNull();

    Step::factory()->create([
        'lesson_id' => $courseData['lesson']->id,
        'order' => 3,
        'name' => 'Added Later',
        'slug' => 'added-later',
        'material_type' => null,
        'material_id' => null,
    ]);

    $course = $course->fresh();

    expect(app(ScormProgressService::class)->nonTestContentCompletedByUser($course, $user))->toBeFalse()
        ->and($course->completionPageAvailableForUser($user->id))->toBeTrue();

    $page = mountCapturingStep($course, $courseData['lesson'], $courseData['launchStep'], $user);
    $page->exitCourse();

    expect($page->redirectedTo)->toBe(CourseCompleted::getUrl([$course->slug]));
});

test('an embedded scorm course without a test still exits to the dashboard or completion page', function () {
    $courseData = createEmbeddedScormCourseWithTest('no-test@example.com', withTest: false);
    $user = $courseData['user'];
    $course = $courseData['course'];

    expect($course->pendingTestStepFor($user))->toBeNull();

    $page = mountCapturingStep($course, $courseData['lesson'], $courseData['launchStep'], $user);
    $page->exitCourse();

    expect($page->redirectedTo)->toBe(Dashboard::getUrl())
        ->and($page->mountedActionNames)->toBe([]);

    $page->redirectedTo = null;
    reportScormLessonCompleted($course);
    $page->scormCourseComplete();

    expect($page->redirectedTo)->toBeNull()
        ->and($page->mountedActionNames)->toBe([]);

    $page->exitCourse();

    expect($page->redirectedTo)->toBe(CourseCompleted::getUrl([$course->slug]))
        ->and($course->fresh()->completedByUserAt($user->id))->not->toBeNull();
});

test('exit and the player events do not finish an embedded course the server has not recorded', function () {
    $courseData = createEmbeddedScormCourseWithTest('spoof-ready@example.com', withTest: false);
    $user = $courseData['user'];
    $course = $courseData['course'];

    $locked = (new ReflectionProperty(StepPage::class, 'riseLessonsReady'))->getAttributes(Locked::class);

    expect($locked)->not->toBeEmpty();

    $page = mountCapturingStep($course, $courseData['lesson'], $courseData['launchStep'], $user);
    $page->riseLessonsReady = true;
    $page->exitCourse();

    expect($page->redirectedTo)->toBe(Dashboard::getUrl())
        ->and($course->fresh()->completedByUserAt($user->id))->toBeNull();

    $page = mountCapturingStep($course, $courseData['lesson'], $courseData['launchStep'], $user);
    $page->scormLessonsReady();
    $page->scormCourseComplete();
    $page->exitCourse();

    expect($page->riseLessonsReady)->toBeFalse()
        ->and($page->mountedActionNames)->toBe([])
        ->and($page->redirectedTo)->toBe(Dashboard::getUrl())
        ->and(app(ScormProgressService::class)->nonTestContentCompletedByUser($course->fresh(), $user))->toBeFalse();
});

test('a completed scorm course with an evaluation and no test opens the evaluation', function () {
    config(['filament-lms.evaluations.enabled' => true]);

    $courseData = createEmbeddedScormCourseWithTest('evaluation-only@example.com', withTest: false);
    $user = $courseData['user'];
    $course = $courseData['course'];

    $evaluationCourse = Course::factory()->create([
        'is_private' => true,
        'slug' => 'evaluation-only-course',
    ]);
    $evaluationLesson = Lesson::factory()->create([
        'course_id' => $evaluationCourse->id,
        'slug' => 'evaluation-only-lesson',
    ]);
    Step::factory()->create([
        'lesson_id' => $evaluationLesson->id,
        'slug' => 'evaluation-only-form',
        'material_type' => null,
        'material_id' => null,
    ]);

    $course->update(['evaluation_course_id' => $evaluationCourse->id]);
    $course = $course->fresh();

    $page = mountCapturingStep($course, $courseData['lesson'], $courseData['launchStep'], $user);
    $page->scormCourseComplete();

    expect($page->mountedActionNames)->toBe([]);

    reportScormLessonCompleted($course);
    $page->scormCourseComplete();

    expect($page->redirectedTo)->toBeNull()
        ->and($page->mountedActionNames)->toBe(['evaluationPrompt'])
        ->and(headerActionLabels($page))->toContain('Complete Evaluation');
});

test('an embedded scorm course shows the test before the evaluation', function () {
    config(['filament-lms.evaluations.enabled' => true]);

    $courseData = createEmbeddedScormCourseWithTest('evaluation-test@example.com');
    $user = $courseData['user'];
    $course = $courseData['course'];
    $testStep = $courseData['testStep'];
    $form = $courseData['form'];

    expect($testStep)->not->toBeNull()
        ->and($form)->not->toBeNull();

    $evaluationCourse = Course::factory()->create([
        'is_private' => true,
        'slug' => 'scorm-evaluation',
    ]);
    $evaluationLesson = Lesson::factory()->create([
        'course_id' => $evaluationCourse->id,
        'slug' => 'evaluation-lesson',
    ]);
    Step::factory()->create([
        'lesson_id' => $evaluationLesson->id,
        'slug' => 'evaluation-form',
        'material_type' => null,
        'material_id' => null,
    ]);

    $course->update(['evaluation_course_id' => $evaluationCourse->id]);
    $course = $course->fresh();

    $page = mountCapturingStep($course, $courseData['lesson'], $courseData['launchStep'], $user);
    reportScormLessonCompleted($course);
    $page->scormCourseComplete();

    expect($page->redirectedTo)->toBeNull()
        ->and(headerActionLabels($page))->toContain('Continue to assessment')
        ->and($page->mountedActionNames)->toBe([]);

    $page->exitCourse();

    expect($page->redirectedTo)->toBe(StepPage::getUrlForStep($testStep));

    $testComponent = app(TestStep::class);
    $testComponent->mount($testStep);
    $testComponent->entrySaved(embeddedTestEntry($form, $user, 'Dover'));

    $course->refresh();
    $evaluationUrl = app(CourseEvaluationService::class)->evaluationUrlForPrimaryCourse($course);

    expect($course->completedByUserAt($user->id))->toBeNull()
        ->and($course->pendingTestStepFor($user))->toBeNull()
        ->and(app(CourseEvaluationService::class)->hasPendingEvaluationForUser($course, $user->id))->toBeTrue()
        ->and($evaluationUrl)->not->toBeNull();

    $page = mountCapturingStep($course, $courseData['lesson'], $courseData['launchStep'], $user);
    $page->exitCourse();

    expect($page->redirectedTo)->toBe($evaluationUrl);

    $page->redirectedTo = null;
    $page->scormCourseComplete();

    expect($page->redirectedTo)->toBeNull()
        ->and($page->mountedActionNames)->toBe(['evaluationPrompt']);
});

test('a finished rise bookmark opens the test while the player status is still incomplete', function () {
    $courseData = createEmbeddedScormCourseWithTest('rise-finished@example.com');
    $user = $courseData['user'];
    $course = $courseData['course'];
    $testStep = $courseData['testStep'];
    $document = Document::query()->findOrFail($courseData['launchStep']->material_id);
    writeRiseOutline($document, 2);

    $finished = riseCharacterBookmark([
        'progress' => [
            'p' => 100,
            'lessons' => [
                '0' => ['c' => 1, 'p' => 100],
                '1' => ['c' => 1, 'p' => 100],
            ],
        ],
    ]);

    $this->actingAs($user);

    $this->postJson(route('filament-lms.scorm-commit.store', ['course' => $course]), [
        'lesson_status' => 'incomplete',
        'suspend_data' => $finished,
    ])->assertSuccessful()
        ->assertJson([
            'ok' => true,
            'course_complete' => true,
        ]);

    $runtime = ScormRuntime::query()
        ->where('course_id', $course->id)
        ->where('user_id', $user->id)
        ->first();

    expect($runtime?->lesson_status)->toBe('incomplete')
        ->and($course->fresh()->pendingTestStepFor($user)?->is($testStep))->toBeTrue()
        ->and(app(ScormProgressService::class)->courseCompletedByUser($course->fresh(), $user))->toBeTrue();

    $page = mountCapturingStep($course, $courseData['lesson'], $courseData['launchStep'], $user);

    expect(headerActionLabels($page))->toContain('Continue to assessment')
        ->and(headerActionLabels($page))->not->toContain('Exit Course');

    $page->exitCourse();

    expect($page->redirectedTo)->toBe(StepPage::getUrlForStep($testStep));

    $this->postJson(route('filament-lms.scorm-commit.store', ['course' => $course]), [
        'lesson_status' => 'incomplete',
        'suspend_data' => $finished,
    ])->assertSuccessful()
        ->assertJson(['course_complete' => false]);
});

test('an unfinished rise bookmark does not open the test', function () {
    $courseData = createEmbeddedScormCourseWithTest('rise-unfinished@example.com');
    $user = $courseData['user'];
    $course = $courseData['course'];
    $document = Document::query()->findOrFail($courseData['launchStep']->material_id);
    writeRiseOutline($document, 2);

    $partial = riseCharacterBookmark([
        'progress' => [
            'lessons' => [
                '0' => ['c' => 1, 'p' => 100],
                '1' => ['c' => 0, 'p' => 40],
            ],
        ],
    ]);

    $this->actingAs($user);

    $this->postJson(route('filament-lms.scorm-commit.store', ['course' => $course]), [
        'lesson_status' => 'incomplete',
        'suspend_data' => $partial,
    ])->assertSuccessful()
        ->assertJson([
            'ok' => true,
            'course_complete' => false,
        ]);

    $runtime = ScormRuntime::query()
        ->where('course_id', $course->id)
        ->where('user_id', $user->id)
        ->first();

    expect($runtime?->lesson_status)->toBe('incomplete')
        ->and(app(ScormProgressService::class)->courseCompletedByUser($course->fresh(), $user))->toBeFalse();
});
