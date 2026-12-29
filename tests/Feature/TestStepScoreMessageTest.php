<?php

use Livewire\Livewire;
use Tapp\FilamentFormBuilder\Models\FilamentForm;
use Tapp\FilamentFormBuilder\Models\FilamentFormField;
use Tapp\FilamentFormBuilder\Models\FilamentFormUser;
use Tapp\FilamentLms\Livewire\TestStep;
use Tapp\FilamentLms\Models\Course;
use Tapp\FilamentLms\Models\Lesson;
use Tapp\FilamentLms\Models\Step;
use Tapp\FilamentLms\Models\StepUser;
use Tapp\FilamentLms\Models\Test;
use Tapp\FilamentLms\Pages\Step as CourseStepPage;
use Tapp\FilamentLms\Tests\TestUser;

/**
 * @return array{user: TestUser, course: Course, step: Step, entry: FilamentFormUser}
 */
function makeScoredTestAttempt(
    int $correctAnswers,
    int $questionCount = 5,
    ?int $requiredPercentage = 80,
    bool $requirePerfectScore = false,
    bool $withRubric = true,
    bool $withQuestions = true,
): array {
    $suffix = uniqid();

    $user = TestUser::create([
        'name' => 'Learner '.$suffix,
        'email' => 'learner-'.$suffix.'@example.com',
        'password' => bcrypt('password'),
    ]);

    $author = TestUser::create([
        'name' => 'Author '.$suffix,
        'email' => 'author-'.$suffix.'@example.com',
        'password' => bcrypt('password'),
    ]);

    $course = Course::factory()->create([
        'name' => 'Score Course '.$suffix,
        'required_test_percentage' => $requiredPercentage,
    ]);
    $lesson = Lesson::factory()->create(['course_id' => $course->id]);

    $reviewStep = Step::factory()->create([
        'lesson_id' => $lesson->id,
        'order' => 1,
        'name' => 'Review Material',
        'material_type' => 'document',
        'material_id' => null,
    ]);

    $form = FilamentForm::create([
        'name' => 'Score Form '.$suffix,
        'slug' => 'score-form-'.$suffix,
    ]);

    $rubricEntry = [];
    $learnerEntry = [];
    $questionCount = $withQuestions ? $questionCount : 0;

    for ($index = 1; $index <= $questionCount; $index++) {
        FilamentFormField::create([
            'filament_form_id' => $form->id,
            'field' => 'question'.$index,
            'label' => 'Question '.$index,
            'type' => 'TEXT',
            'required' => true,
            'order' => $index,
        ]);

        $rubricEntry[] = ['field' => 'question'.$index, 'type' => 'Text', 'answer' => 'Correct '.$index];
        $learnerEntry[] = [
            'field' => 'question'.$index,
            'type' => 'Text',
            'answer' => $index <= $correctAnswers ? 'Correct '.$index : 'Wrong '.$index,
        ];
    }

    $test = Test::create([
        'name' => 'Score Quiz '.$suffix,
        'filament_form_id' => $form->id,
    ]);

    if ($withRubric) {
        $rubric = FilamentFormUser::create([
            'filament_form_id' => $form->id,
            'user_id' => $author->id,
            'entry' => $rubricEntry,
        ]);

        $test->update(['filament_form_user_id' => $rubric->id]);
    }

    $step = Step::factory()->create([
        'lesson_id' => $lesson->id,
        'order' => 2,
        'name' => 'Test Step',
        'material_type' => 'test',
        'material_id' => $test->id,
        'retry_step_id' => $reviewStep->id,
        'require_perfect_score' => $requirePerfectScore,
    ]);

    $entry = FilamentFormUser::create([
        'filament_form_id' => $form->id,
        'user_id' => $user->id,
        'entry' => $learnerEntry,
    ]);

    return [
        'user' => $user,
        'course' => $course,
        'step' => $step,
        'entry' => $entry,
    ];
}

test('a score below the course percentage blocks the step and tells the learner the required score', function () {
    $attempt = makeScoredTestAttempt(correctAnswers: 3);

    $this->actingAs($attempt['user']);

    Livewire::test(TestStep::class, ['step' => $attempt['step']])
        ->call('entrySaved', $attempt['entry'])
        ->assertSee('You scored 60%. You need at least 80% before you can continue. Review the material or retake the test.')
        ->assertSee('This course requires an overall test average of at least 80% to receive your certificate.')
        ->assertSee('Review Material')
        ->assertSee('Retake Test')
        ->assertDontSee("You didn't get a perfect score")
        ->assertDontSee('next-button');

    expect($attempt['step']->fresh()->completed_at)->toBeNull();
});

test('a score that meets the course percentage can continue without mentioning a perfect score', function () {
    $attempt = makeScoredTestAttempt(correctAnswers: 4);

    $this->actingAs($attempt['user']);

    Livewire::test(TestStep::class, ['step' => $attempt['step']])
        ->call('entrySaved', $attempt['entry'])
        ->assertSee('You scored 80%. You met the 80% requirement.')
        ->assertSee('Review Material')
        ->assertSee('Retake Test')
        ->assertSee('next-button')
        ->assertDontSee("You didn't get a perfect score")
        ->assertDontSee('before you can continue')
        ->assertDontSee('Retaking this test now may help you meet that requirement.');

    expect($attempt['step']->fresh()->completed_at)->not->toBeNull();
});

test('a perfect score shows no extra score message', function () {
    $attempt = makeScoredTestAttempt(correctAnswers: 5);

    $this->actingAs($attempt['user']);

    Livewire::test(TestStep::class, ['step' => $attempt['step']])
        ->call('entrySaved', $attempt['entry'])
        ->assertDontSee('You scored')
        ->assertDontSee("You didn't get a perfect score")
        ->assertSee('Review Material')
        ->assertSee('Retake Test')
        ->assertSee('next-button');

    expect($attempt['step']->fresh()->completed_at)->not->toBeNull();
});

test('an imperfect score can continue when the course has no required percentage', function () {
    $attempt = makeScoredTestAttempt(correctAnswers: 3, requiredPercentage: null);

    $this->actingAs($attempt['user']);

    Livewire::test(TestStep::class, ['step' => $attempt['step']])
        ->call('entrySaved', $attempt['entry'])
        ->assertDontSee("You didn't get a perfect score")
        ->assertDontSee('You met the')
        ->assertSee('Review Material')
        ->assertSee('Retake Test')
        ->assertSee('next-button');

    expect($attempt['step']->fresh()->completed_at)->not->toBeNull();
});

test('require perfect score still blocks anything under 100 percent', function () {
    $attempt = makeScoredTestAttempt(correctAnswers: 4, requirePerfectScore: true);

    $this->actingAs($attempt['user']);

    Livewire::test(TestStep::class, ['step' => $attempt['step']])
        ->call('entrySaved', $attempt['entry'])
        ->assertSee('You must answer all questions correctly to proceed.')
        ->assertDontSee('You scored')
        ->assertDontSee('next-button');

    expect($attempt['step']->fresh()->completed_at)->toBeNull();
});

test('opening a finished test below the course percentage keeps the existing completion', function () {
    $attempt = makeScoredTestAttempt(correctAnswers: 2, questionCount: 3);

    $attempt['course']->users()->attach($attempt['user']->id, ['completed_at' => now()]);

    StepUser::create([
        'user_id' => $attempt['user']->id,
        'step_id' => $attempt['step']->id,
        'completed_at' => now(),
    ]);

    $this->actingAs($attempt['user']);

    Livewire::test(TestStep::class, ['step' => $attempt['step']])
        ->assertDontSee('before you can continue')
        ->assertSee('next-button');

    expect($attempt['step']->fresh()->completed_at)->not->toBeNull()
        ->and($attempt['course']->fresh()->completedByUserAt($attempt['user']->id))->not->toBeNull();
});

test('a required percentage of zero accepts any score without a requirement message', function () {
    $attempt = makeScoredTestAttempt(correctAnswers: 3, requiredPercentage: 0);

    $this->actingAs($attempt['user']);

    Livewire::test(TestStep::class, ['step' => $attempt['step']])
        ->call('entrySaved', $attempt['entry'])
        ->assertDontSee('0% requirement')
        ->assertDontSee('before you can continue')
        ->assertSee('next-button');

    expect($attempt['step']->fresh()->completed_at)->not->toBeNull();
});

test('a test with no answer key can still be continued', function () {
    $attempt = makeScoredTestAttempt(correctAnswers: 1, questionCount: 1, requiredPercentage: null, withRubric: false);

    $this->actingAs($attempt['user']);

    Livewire::test(TestStep::class, ['step' => $attempt['step']])
        ->call('entrySaved', $attempt['entry'])
        ->assertSee("This test can't be graded yet.")
        ->assertSee('next-button')
        ->assertDontSee('before you can continue');

    expect($attempt['step']->fresh()->completed_at)->not->toBeNull();
});

test('a test with no gradeable questions can still be continued', function () {
    $attempt = makeScoredTestAttempt(correctAnswers: 0, questionCount: 0, withQuestions: false);

    $this->actingAs($attempt['user']);

    Livewire::test(TestStep::class, ['step' => $attempt['step']])
        ->call('entrySaved', $attempt['entry'])
        ->assertSee('This test has no questions to grade.')
        ->assertSee('next-button')
        ->assertDontSee('before you can continue');

    expect($attempt['step']->fresh()->completed_at)->not->toBeNull();
});

test('the step page refuses to complete a failed test', function () {
    $attempt = makeScoredTestAttempt(correctAnswers: 1, questionCount: 2);
    $user = $attempt['user'];
    $testStep = $attempt['step'];

    $testStep->retryStep->complete($user);

    $nextStep = Step::factory()->create([
        'lesson_id' => $testStep->lesson_id,
        'order' => 3,
        'name' => 'After Test',
        'material_type' => null,
        'material_id' => null,
    ]);

    $this->actingAs($user);

    $page = new CourseStepPage;
    $page->step = $testStep;
    $page->course = $attempt['course'];
    $page->lesson = $testStep->lesson;

    expect($user->canAccessStep($nextStep))->toBeFalse();

    $response = $page->complete();

    expect($response)->toBeNull()
        ->and($testStep->fresh()->completed_at)->toBeNull()
        ->and($user->canAccessStep($nextStep->fresh()))->toBeFalse();
});

test('a perfect score requirement with no minimum percentage does not mention zero percent', function () {
    $attempt = makeScoredTestAttempt(correctAnswers: 4, requiredPercentage: 0, requirePerfectScore: true);

    $this->actingAs($attempt['user']);

    Livewire::test(TestStep::class, ['step' => $attempt['step']])
        ->assertSee('You must answer all questions correctly to proceed.')
        ->assertDontSee('at least 0%')
        ->assertDontSee('next-button');
});

test('opening a completed test that can no longer be graded keeps the completion', function () {
    $attempt = makeScoredTestAttempt(correctAnswers: 5);
    $user = $attempt['user'];

    $attempt['step']->complete($user);
    $attempt['course']->users()->attach($user->id, ['completed_at' => now()]);
    $attempt['step']->material->update(['filament_form_user_id' => null]);

    $this->actingAs($user);

    Livewire::test(TestStep::class, ['step' => $attempt['step']->fresh()])
        ->assertSee("This test can't be graded yet.")
        ->assertSee('next-button');

    expect($attempt['step']->fresh()->completed_at)->not->toBeNull()
        ->and($attempt['course']->fresh()->completedByUserAt($user->id))->not->toBeNull();
});
