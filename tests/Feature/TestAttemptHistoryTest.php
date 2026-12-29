<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tapp\FilamentFormBuilder\Models\FilamentForm;
use Tapp\FilamentFormBuilder\Models\FilamentFormField;
use Tapp\FilamentFormBuilder\Models\FilamentFormUser;
use Tapp\FilamentLms\Exports\CourseEvaluationEntriesExport;
use Tapp\FilamentLms\Livewire\TestStep;
use Tapp\FilamentLms\Models\Course;
use Tapp\FilamentLms\Models\CourseProgressReportRow;
use Tapp\FilamentLms\Models\Lesson;
use Tapp\FilamentLms\Models\Step;
use Tapp\FilamentLms\Models\Test;
use Tapp\FilamentLms\Models\TestAttempt;
use Tapp\FilamentLms\Pages\Reporting;
use Tapp\FilamentLms\Services\CourseProgressQueryService;
use Tapp\FilamentLms\Services\TestAttemptHistory;
use Tapp\FilamentLms\Tests\TestTeam;
use Tapp\FilamentLms\Tests\TestUser;

/**
 * @return array{learner: TestUser, author: TestUser, course: Course, step: Step, test: Test, form: FilamentForm, rubric: FilamentFormUser}
 */
function makeHistoryCourse(
    ?int $requiredPercentage = 80,
    bool $requirePerfectScore = false,
    ?int $teamId = null,
): array {
    $suffix = uniqid();

    $learner = TestUser::create([
        'name' => 'Learner '.$suffix,
        'email' => 'learner-'.$suffix.'@example.com',
        'password' => bcrypt('password'),
    ]);
    $learner->forceFill([
        'first_name' => 'Learner',
        'last_name' => $suffix,
    ])->save();

    $author = TestUser::create([
        'name' => 'Author '.$suffix,
        'email' => 'author-'.$suffix.'@example.com',
        'password' => bcrypt('password'),
    ]);
    $author->forceFill([
        'first_name' => 'Author',
        'last_name' => $suffix,
    ])->save();

    $courseAttributes = [
        'name' => 'History Course '.$suffix,
        'slug' => 'history-course-'.$suffix,
        'external_id' => 'history-course-'.$suffix,
        'required_test_percentage' => $requiredPercentage,
    ];

    if ($teamId !== null) {
        $courseAttributes['team_id'] = $teamId;
    }

    $course = Course::factory()->create($courseAttributes);
    $lesson = Lesson::factory()->create(['course_id' => $course->id, 'order' => 1]);

    $reviewStep = Step::factory()->create([
        'lesson_id' => $lesson->id,
        'order' => 1,
        'name' => 'Review Material',
        'material_type' => 'document',
        'material_id' => null,
    ]);

    $form = FilamentForm::create([
        'name' => 'History Form '.$suffix,
        'slug' => 'history-form-'.$suffix,
    ]);

    FilamentFormField::create([
        'filament_form_id' => $form->id,
        'field' => 'question1',
        'label' => 'Question 1',
        'type' => 'TEXT',
        'required' => true,
        'order' => 1,
    ]);

    FilamentFormField::create([
        'filament_form_id' => $form->id,
        'field' => 'question2',
        'label' => 'Question 2',
        'type' => 'TEXT',
        'required' => true,
        'order' => 2,
    ]);

    $test = Test::create([
        'name' => 'History Quiz '.$suffix,
        'filament_form_id' => $form->id,
    ]);

    $rubric = FilamentFormUser::create([
        'filament_form_id' => $form->id,
        'user_id' => $author->id,
        'entry' => [
            ['field' => 'question1', 'type' => 'Text', 'answer' => 'Correct 1'],
            ['field' => 'question2', 'type' => 'Text', 'answer' => 'Correct 2'],
        ],
    ]);

    $test->update(['filament_form_user_id' => $rubric->id]);

    $step = Step::factory()->create([
        'lesson_id' => $lesson->id,
        'order' => 2,
        'name' => 'Test Step',
        'material_type' => 'test',
        'material_id' => $test->id,
        'retry_step_id' => $reviewStep->id,
        'require_perfect_score' => $requirePerfectScore,
    ]);

    $reviewStep->complete($learner);

    return [
        'learner' => $learner,
        'author' => $author,
        'course' => $course,
        'step' => $step,
        'test' => $test->fresh(),
        'form' => $form,
        'rubric' => $rubric,
        'reviewStep' => $reviewStep,
    ];
}

/**
 * @param  list<string>  $answers
 */
function submitHistoryAttempt(array $course, array $answers, ?string $submittedAt = null): FilamentFormUser
{
    $entry = FilamentFormUser::create([
        'filament_form_id' => $course['form']->id,
        'user_id' => $course['learner']->id,
        'entry' => [
            ['field' => 'question1', 'type' => 'Text', 'answer' => $answers[0]],
            ['field' => 'question2', 'type' => 'Text', 'answer' => $answers[1]],
        ],
    ]);

    if ($submittedAt !== null) {
        $entry->forceFill([
            'created_at' => $submittedAt,
            'updated_at' => $submittedAt,
        ])->save();
    }

    return $entry->fresh();
}

function reportingAdmin(): TestUser
{
    Gate::define('viewLmsReporting', fn (): bool => true);

    $admin = TestUser::create([
        'name' => 'Reports Admin',
        'email' => 'reports-admin-'.uniqid().'@example.com',
        'password' => bcrypt('password'),
    ]);
    $admin->forceFill([
        'first_name' => 'Reports',
        'last_name' => 'Admin',
    ])->save();

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    test()->actingAs($admin);

    return $admin;
}

function reportRecordKey(int $userId, int $courseId): string
{
    $row = CourseProgressReportRow::query()
        ->fromSub(CourseProgressQueryService::buildQuery(), 'report')
        ->where('user_id', $userId)
        ->where('course_id', $courseId)
        ->first();

    expect($row)->not->toBeNull();

    return (new Reporting)->getTableRecordKey($row);
}

test('retaking keeps the previous attempt with its answers and score and gives the learner a fresh test', function () {
    $course = makeHistoryCourse();
    $entry = submitHistoryAttempt($course, ['Correct 1', 'Wrong 2'], '2026-03-01 09:00:00');

    $this->actingAs($course['learner']);

    Livewire::test(TestStep::class, ['step' => $course['step']])
        ->call('entrySaved', $entry)
        ->call('retakeTest')
        ->assertSet('entry', null)
        ->assertSeeLivewire('create-test-entry');

    $attempt = TestAttempt::query()->first();

    expect($attempt)->not->toBeNull()
        ->and($attempt->user_id)->toBe($course['learner']->id)
        ->and($attempt->attempt_number)->toBe(1)
        ->and($attempt->score)->toBe(50.0)
        ->and($attempt->passed)->toBeFalse()
        ->and($attempt->answers[0]['answer'])->toBe('Correct 1')
        ->and($attempt->answers[1]['answer'])->toBe('Wrong 2')
        ->and(FilamentFormUser::query()->whereKey($entry->id)->exists())->toBeFalse()
        ->and($course['step']->fresh()->completed_at)->toBeNull();
});

test('an existing current submission with no archived history appears once for the admin', function () {
    $course = makeHistoryCourse();
    $entry = submitHistoryAttempt($course, ['Correct 1', 'Correct 2'], '2026-03-02 10:00:00');
    $course['step']->complete($course['learner']);

    $attempts = app(TestAttemptHistory::class)->forLearnerCourse($course['learner']->id, $course['course']->id);

    expect($attempts)->toHaveCount(1)
        ->and($attempts[0]['attempt_number'])->toBe(1)
        ->and($attempts[0]['score'])->toBe(100.0)
        ->and($attempts[0]['passed'])->toBeTrue()
        ->and($attempts[0]['answers'][0]['answer'])->toBe('Correct 1')
        ->and(TestAttempt::query()->count())->toBe(0)
        ->and(FilamentFormUser::query()->whereKey($entry->id)->exists())->toBeTrue();
});

test('the rubric entry never appears as a learner attempt', function () {
    $course = makeHistoryCourse();
    $course['rubric']->update(['user_id' => $course['learner']->id]);
    $entry = submitHistoryAttempt($course, ['Correct 1', 'Wrong 2']);
    $course['step']->complete($course['learner']);

    $attempts = app(TestAttemptHistory::class)->forLearnerCourse($course['learner']->id, $course['course']->id);

    expect($attempts)->toHaveCount(1)
        ->and($attempts[0]['answers'][1]['answer'])->toBe('Wrong 2')
        ->and(collect($attempts)->pluck('answers')->flatten(1)->pluck('answer')->all())
        ->not->toContain('Correct 2');

    $authorAttempts = app(TestAttemptHistory::class)->forLearnerCourse($course['author']->id, $course['course']->id);

    expect($authorAttempts)->toBe([]);
    expect($entry->id)->not->toBe($course['rubric']->id);
});

test('the reports action shows all attempts failed and passed in order', function () {
    $course = makeHistoryCourse();

    $this->actingAs($course['learner']);
    $failed = submitHistoryAttempt($course, ['Wrong 1', 'Wrong 2'], '2026-03-01 09:00:00');

    Livewire::test(TestStep::class, ['step' => $course['step']])
        ->call('entrySaved', $failed)
        ->call('retakeTest');

    $passed = submitHistoryAttempt($course, ['Correct 1', 'Correct 2'], '2026-03-02 11:00:00');

    Livewire::test(TestStep::class, ['step' => $course['step']->fresh()])
        ->call('entrySaved', $passed);

    reportingAdmin();

    $recordKey = reportRecordKey($course['learner']->id, $course['course']->id);

    $component = Livewire::test(Reporting::class)
        ->assertCanSeeTableRecords(
            CourseProgressReportRow::query()
                ->fromSub(CourseProgressQueryService::buildQuery(), 'report')
                ->where('user_id', $course['learner']->id)
                ->get()
        )
        ->assertTableActionVisible('testAttempts', $recordKey)
        ->mountTableAction('testAttempts', $recordKey)
        ->assertMountedActionModalSee('History Quiz')
        ->assertMountedActionModalSee('Failed')
        ->assertMountedActionModalSee('Passed')
        ->assertMountedActionModalSee('Wrong 1')
        ->assertMountedActionModalSee('Correct 1');

    $html = $component->getMountedActionModalHtml();

    expect($html)->toContain('Failed')
        ->and(strpos($html, 'Failed'))->toBeLessThan(strpos($html, 'Passed'));
});

test('a learner cannot access test attempts on the reports page', function () {
    $course = makeHistoryCourse();
    submitHistoryAttempt($course, ['Correct 1', 'Correct 2']);
    $course['step']->complete($course['learner']);

    Gate::define('viewLmsReporting', fn (): bool => false);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs($course['learner']);

    expect(Reporting::canAccess())->toBeFalse();

    $this->get(Reporting::getUrl(panel: 'admin'))->assertForbidden();
});

test('another tenant cannot access a learner test attempts', function () {
    $schema = Schema::connection((string) config('database.default'));

    if (! $schema->hasTable('teams')) {
        $schema->create('teams', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
    }

    foreach (['lms_courses', 'lms_lessons', 'lms_steps', 'lms_documents', 'lms_step_user', 'lms_tests', 'lms_test_attempts'] as $tableName) {
        if (! $schema->hasColumn($tableName, 'team_id')) {
            $schema->table($tableName, function (Blueprint $blueprint): void {
                $blueprint->unsignedBigInteger('team_id')->nullable();
            });
        }
    }

    config([
        'filament-lms.tenancy.enabled' => true,
        'filament-lms.tenancy.model' => TestTeam::class,
        'filament-lms.tenancy.relationship_name' => 'team',
        'filament-lms.tenancy.column' => 'team_id',
    ]);

    $teamA = TestTeam::query()->create(['name' => 'Team A']);
    $teamB = TestTeam::query()->create(['name' => 'Team B']);

    $course = makeHistoryCourse(teamId: $teamB->id);
    $course['course']->lessons()->update(['team_id' => $teamB->id]);
    Step::query()->where('lesson_id', $course['step']->lesson_id)->update(['team_id' => $teamB->id]);
    $course['test']->update(['team_id' => $teamB->id]);

    submitHistoryAttempt($course, ['Correct 1', 'Wrong 2']);
    $course['step']->complete($course['learner']);

    reportingAdmin();
    Filament::setTenant($teamA);

    expect(app(TestAttemptHistory::class)->forLearnerCourse($course['learner']->id, $course['course']->id))->toBe([]);

    Filament::setTenant($teamB);

    expect(app(TestAttemptHistory::class)->forLearnerCourse($course['learner']->id, $course['course']->id))->toHaveCount(1);
});

test('export course answers includes the test attempts sheet and respects report filters', function () {
    $included = makeHistoryCourse();
    $excluded = makeHistoryCourse();

    $this->actingAs($included['learner']);
    $failed = submitHistoryAttempt($included, ['Wrong 1', 'Wrong 2'], '2026-03-01 09:00:00');
    Livewire::test(TestStep::class, ['step' => $included['step']])
        ->call('entrySaved', $failed)
        ->call('retakeTest');
    $passed = submitHistoryAttempt($included, ['Correct 1', 'Correct 2'], '2026-03-02 11:00:00');
    Livewire::test(TestStep::class, ['step' => $included['step']->fresh()])
        ->call('entrySaved', $passed);

    submitHistoryAttempt($excluded, ['Correct 1', 'Correct 2']);
    $excluded['step']->complete($excluded['learner']);

    $filtered = CourseProgressReportRow::query()
        ->fromSub(CourseProgressQueryService::buildQuery(), 'report')
        ->where('user_id', $included['learner']->id);

    $courseSheets = (new CourseEvaluationEntriesExport($filtered, evaluationsOnly: false))->sheets();
    $evaluationSheets = (new CourseEvaluationEntriesExport(clone $filtered))->sheets();

    $attemptSheet = collect($courseSheets)->first(fn ($sheet): bool => $sheet->title() === 'Test attempts');

    expect($attemptSheet)->not->toBeNull()
        ->and($attemptSheet->array())->toHaveCount(2)
        ->and($attemptSheet->array()[0][2])->toBe($included['learner']->email)
        ->and($attemptSheet->array()[0][9])->toBe('Failed')
        ->and($attemptSheet->array()[1][9])->toBe('Passed')
        ->and(collect($attemptSheet->array())->flatten()->all())->not->toContain($excluded['learner']->email);

    expect(collect($evaluationSheets)->map(fn ($sheet): string => $sheet->title())->all())
        ->not->toContain('Test attempts');
});

test('export course answers adds the test attempts sheet when course answer sheets are empty', function () {
    $course = makeHistoryCourse();

    $this->actingAs($course['learner']);
    $failed = submitHistoryAttempt($course, ['Wrong 1', 'Wrong 2'], '2026-03-01 09:00:00');
    Livewire::test(TestStep::class, ['step' => $course['step']])
        ->call('entrySaved', $failed)
        ->call('retakeTest');

    $report = CourseProgressReportRow::query()
        ->fromSub(CourseProgressQueryService::buildQuery(), 'report')
        ->where('user_id', $course['learner']->id);

    $sheets = (new CourseEvaluationEntriesExport($report, evaluationsOnly: false))->sheets();

    expect($sheets)->toHaveCount(1)
        ->and($sheets[0]->title())->toBe('Test attempts')
        ->and($sheets[0]->array())->toHaveCount(1)
        ->and($sheets[0]->array()[0][9])->toBe('Failed');
});

test('existing pass fail behavior still works at the course required percentage and when no percentage is set', function () {
    $required = makeHistoryCourse(requiredPercentage: 80);
    $failing = submitHistoryAttempt($required, ['Correct 1', 'Wrong 2']);

    $this->actingAs($required['learner']);

    Livewire::test(TestStep::class, ['step' => $required['step']])
        ->call('entrySaved', $failing)
        ->assertSee('You need at least 80% before you can continue.')
        ->assertDontSee('next-button');

    $open = makeHistoryCourse(requiredPercentage: null);
    $imperfect = submitHistoryAttempt($open, ['Correct 1', 'Wrong 2']);

    $this->actingAs($open['learner']);

    Livewire::test(TestStep::class, ['step' => $open['step']])
        ->call('entrySaved', $imperfect)
        ->assertSee('next-button')
        ->assertDontSee('before you can continue');
});

test('a 100 percent result on a course with a required percentage shows review material retake test and next', function () {
    $course = makeHistoryCourse(requiredPercentage: 80, requirePerfectScore: false);
    $entry = submitHistoryAttempt($course, ['Correct 1', 'Correct 2']);

    $this->actingAs($course['learner']);

    Livewire::test(TestStep::class, ['step' => $course['step']])
        ->call('entrySaved', $entry)
        ->assertSee('Review Material')
        ->assertSee('Retake Test')
        ->assertSee('next-button');
});
