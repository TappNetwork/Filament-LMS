<?php

declare(strict_types=1);

namespace Tapp\FilamentLms\Tests\Feature;

use Filament\Facades\Filament;
use Tapp\FilamentFormBuilder\Models\FilamentForm;
use Tapp\FilamentFormBuilder\Models\FilamentFormUser;
use Tapp\FilamentLms\Exports\CourseEvaluationEntriesExport;
use Tapp\FilamentLms\Exports\CourseEvaluationEntriesSheet;
use Tapp\FilamentLms\Models\Course;
use Tapp\FilamentLms\Models\CourseProgressReportRow;
use Tapp\FilamentLms\Models\Document;
use Tapp\FilamentLms\Models\Lesson;
use Tapp\FilamentLms\Models\Step;
use Tapp\FilamentLms\Models\StepUser;
use Tapp\FilamentLms\Models\Test;
use Tapp\FilamentLms\Services\CourseProgressQueryService;
use Tapp\FilamentLms\Tests\TestUser;

beforeEach(function (): void {
    config(['filament-lms.user_model' => TestUser::class]);
    config(['filament-lms.tenancy.enabled' => false]);
    Filament::setTenant(null);
});

test('splits filtered form entries onto one sheet per training course', function (): void {
    $user = evaluationReportUser('Taylor', 'Quinn', 'taylor@example.com');

    $safeArms = evaluationCourse('Safe Arms for Babies', 'safe-arms');
    $document = Document::query()->create(['name' => 'Doc', 'file_path' => '/tmp/doc.pdf']);
    $safeArmsLesson = Lesson::factory()->create(['course_id' => $safeArms->id, 'order' => 1]);
    $safeArmsStep = Step::factory()->create([
        'lesson_id' => $safeArmsLesson->id,
        'order' => 1,
        'material_type' => 'document',
        'material_id' => $document->id,
    ]);
    $safeArmsStep->complete($user);

    $form = FilamentForm::query()->create(['name' => 'Course Evaluation Feedback']);
    $evaluationCourse = evaluationCourse('Course Evaluation', 'course-evaluation');
    $evaluationLesson = Lesson::factory()->create(['course_id' => $evaluationCourse->id, 'order' => 1]);
    $evaluationStep = Step::factory()->create([
        'lesson_id' => $evaluationLesson->id,
        'order' => 1,
        'material_type' => 'form',
        'material_id' => $form->id,
    ]);
    $evaluationEntry = FilamentFormUser::query()->create([
        'filament_form_id' => $form->id,
        'user_id' => $user->id,
        'entry' => [
            ['field' => 'Course was clear', 'type' => 'Radio', 'answer' => 'Agree'],
            ['field' => 'Suggestions', 'type' => 'Checkbox', 'answer' => ['Add examples']],
        ],
    ]);
    $evaluationStep->complete($user, $safeArms->id);
    StepUser::query()
        ->where('user_id', $user->id)
        ->where('step_id', $evaluationStep->id)
        ->update(['filament_form_user_id' => $evaluationEntry->id]);

    $decan = evaluationCourse('DECAN Training', 'decan');
    $decanLesson = Lesson::factory()->create(['course_id' => $decan->id, 'order' => 1]);
    $decanFormStep = Step::factory()->create([
        'lesson_id' => $decanLesson->id,
        'order' => 1,
        'material_type' => 'form',
        'material_id' => $form->id,
    ]);
    Step::factory()->create([
        'lesson_id' => $decanLesson->id,
        'order' => 2,
        'material_type' => 'document',
        'material_id' => $document->id,
    ]);
    $decanEntry = FilamentFormUser::query()->create([
        'filament_form_id' => $form->id,
        'user_id' => $user->id,
        'entry' => [
            ['field' => 'Course was clear', 'type' => 'Radio', 'answer' => 'Neutral'],
        ],
    ]);
    $decanFormStep->complete($user);
    StepUser::query()
        ->where('user_id', $user->id)
        ->where('step_id', $decanFormStep->id)
        ->update(['filament_form_user_id' => $decanEntry->id]);

    $completed = CourseProgressReportRow::query()
        ->fromSub(CourseProgressQueryService::buildQuery(), 'report')
        ->where('status', 'Completed');

    $sheets = (new CourseEvaluationEntriesExport($completed))->sheets();

    expect($sheets)->toHaveCount(1);

    $sheet = $sheets[0];
    expect($sheet)->toBeInstanceOf(CourseEvaluationEntriesSheet::class);
    expect($sheet->title())->toBe('Safe Arms for Babies');
    expect($sheet->headings())->toBe([
        'First Name',
        'Last Name',
        'Email',
        'Course',
        'Submitted At',
        'Course was clear',
        'Suggestions',
    ]);
    expect($sheet->array())->toBe([
        [
            'Taylor',
            'Quinn',
            'taylor@example.com',
            'Safe Arms for Babies',
            $evaluationEntry->created_at?->format('Y-m-d H:i:s'),
            'Agree',
            json_encode(['Add examples']),
        ],
    ]);
});

test('keeps an evaluation on the primary course sheet when the report is filtered to the evaluation course', function (): void {
    $user = evaluationReportUser('Sarah', 'Cole', 'sarah@example.com');
    $primary = evaluationCourse('DECAN Training', 'decan-training');
    $form = FilamentForm::query()->create(['name' => 'Course Evaluation Feedback']);
    $evaluationCourse = evaluationCourse('Course Evaluation', 'shared-evaluation');
    $lesson = Lesson::factory()->create(['course_id' => $evaluationCourse->id, 'order' => 1]);
    $step = Step::factory()->create([
        'lesson_id' => $lesson->id,
        'order' => 1,
        'material_type' => 'form',
        'material_id' => $form->id,
    ]);
    $entry = FilamentFormUser::query()->create([
        'filament_form_id' => $form->id,
        'user_id' => $user->id,
        'entry' => [
            ['field' => 'Course was clear', 'type' => 'Radio', 'answer' => 'Agree'],
        ],
    ]);
    $step->complete($user, $primary->id);
    StepUser::query()
        ->where('user_id', $user->id)
        ->where('step_id', $step->id)
        ->update(['filament_form_user_id' => $entry->id]);

    $filteredToEvaluationCourse = CourseProgressReportRow::query()
        ->fromSub(CourseProgressQueryService::buildQuery(), 'report')
        ->where('course_id', $evaluationCourse->id);

    $sheets = (new CourseEvaluationEntriesExport($filteredToEvaluationCourse))->sheets();

    expect($sheets)->toHaveCount(1);
    expect($sheets[0]->title())->toBe('DECAN Training');
    expect($sheets[0]->array()[0][3])->toBe('DECAN Training');
});

test('exports course form entries without evaluation submissions', function (): void {
    $user = evaluationReportUser('Taylor', 'Quinn', 'taylor@example.com');
    $form = FilamentForm::query()->create(['name' => 'Course Forms']);

    $safeArms = evaluationCourse('Safe Arms for Babies', 'safe-arms-forms');
    $safeArmsLesson = Lesson::factory()->create(['course_id' => $safeArms->id, 'order' => 1]);
    $courseFormStep = Step::factory()->create([
        'lesson_id' => $safeArmsLesson->id,
        'order' => 1,
        'material_type' => 'form',
        'material_id' => $form->id,
    ]);
    $courseFormEntry = FilamentFormUser::query()->create([
        'filament_form_id' => $form->id,
        'user_id' => $user->id,
        'entry' => [
            ['field' => 'Course was clear', 'type' => 'Radio', 'answer' => 'Yes'],
        ],
    ]);
    $courseFormEntry->forceFill([
        'created_at' => '2026-01-01 10:00:00',
        'updated_at' => '2026-01-01 10:00:00',
    ])->save();
    $courseFormStep->complete($user);
    StepUser::query()
        ->where('user_id', $user->id)
        ->where('step_id', $courseFormStep->id)
        ->update(['filament_form_user_id' => $courseFormEntry->id]);

    $evaluationCourse = evaluationCourse('Course Evaluation', 'safe-arms-evaluation');
    $evaluationLesson = Lesson::factory()->create(['course_id' => $evaluationCourse->id, 'order' => 1]);
    $evaluationStep = Step::factory()->create([
        'lesson_id' => $evaluationLesson->id,
        'order' => 1,
        'material_type' => 'form',
        'material_id' => $form->id,
    ]);
    $evaluationEntry = FilamentFormUser::query()->create([
        'filament_form_id' => $form->id,
        'user_id' => $user->id,
        'entry' => [
            ['field' => 'Course was clear', 'type' => 'Radio', 'answer' => 'Agree'],
        ],
    ]);
    $evaluationEntry->forceFill([
        'created_at' => '2026-01-02 10:00:00',
        'updated_at' => '2026-01-02 10:00:00',
    ])->save();
    $evaluationStep->complete($user, $safeArms->id);
    StepUser::query()
        ->where('user_id', $user->id)
        ->where('step_id', $evaluationStep->id)
        ->update(['filament_form_user_id' => $evaluationEntry->id]);

    $nutrition = evaluationCourse('Nutrition', 'nutrition');
    $nutritionLesson = Lesson::factory()->create(['course_id' => $nutrition->id, 'order' => 1]);
    $nutritionStep = Step::factory()->create([
        'lesson_id' => $nutritionLesson->id,
        'order' => 1,
        'material_type' => 'form',
        'material_id' => $form->id,
    ]);
    $nutritionEntry = FilamentFormUser::query()->create([
        'filament_form_id' => $form->id,
        'user_id' => $user->id,
        'entry' => [
            ['field' => 'Ready to start', 'type' => 'Radio', 'answer' => 'No'],
        ],
    ]);
    $nutritionStep->complete($user);
    StepUser::query()
        ->where('user_id', $user->id)
        ->where('step_id', $nutritionStep->id)
        ->update(['filament_form_user_id' => $nutritionEntry->id]);

    $report = CourseProgressReportRow::query()
        ->fromSub(CourseProgressQueryService::buildQuery(), 'report');

    $evaluationSheets = (new CourseEvaluationEntriesExport($report))->sheets();
    $formSheets = (new CourseEvaluationEntriesExport(clone $report, evaluationsOnly: false))->sheets();

    expect($evaluationSheets)->toHaveCount(1);
    expect($evaluationSheets[0]->title())->toBe('Safe Arms for Babies');
    expect($evaluationSheets[0]->array())->toHaveCount(1);
    expect($evaluationSheets[0]->array()[0][5])->toBe('Agree');

    expect(array_map(fn (CourseEvaluationEntriesSheet $sheet): string => $sheet->title(), $formSheets))
        ->toBe(['Nutrition', 'Safe Arms for Babies']);
    expect($formSheets[0]->array())->toHaveCount(1);
    expect($formSheets[0]->array()[0][5])->toBe('No');
    expect($formSheets[1]->array())->toHaveCount(1);
    expect($formSheets[1]->array()[0][5])->toBe('Yes');
});

test('exports test step answers on the course answers sheet', function (): void {
    $learner = evaluationReportUser('Taylor', 'Quinn', 'taylor@example.com');
    $course = evaluationCourse('Safety Quiz', 'safety-quiz');
    $lesson = Lesson::factory()->create(['course_id' => $course->id, 'order' => 1]);
    $form = FilamentForm::query()->create(['name' => 'Safety Quiz Form']);
    $rubric = FilamentFormUser::query()->create([
        'filament_form_id' => $form->id,
        'user_id' => $learner->id,
        'entry' => [
            ['field' => 'Wear gloves', 'type' => 'Radio', 'answer' => 'Yes'],
        ],
    ]);
    $test = Test::query()->create([
        'name' => 'Safety Quiz',
        'filament_form_id' => $form->id,
        'filament_form_user_id' => $rubric->id,
    ]);
    $testStep = Step::factory()->create([
        'lesson_id' => $lesson->id,
        'order' => 1,
        'material_type' => 'test',
        'material_id' => $test->id,
    ]);
    $learnerEntry = FilamentFormUser::query()->create([
        'filament_form_id' => $form->id,
        'user_id' => $learner->id,
        'entry' => [
            ['field' => 'Wear gloves', 'type' => 'Radio', 'answer' => 'No'],
        ],
    ]);
    $learnerEntry->forceFill([
        'created_at' => '2026-03-01 09:00:00',
        'updated_at' => '2026-03-01 09:00:00',
    ])->save();
    $testStep->complete($learner);

    $report = CourseProgressReportRow::query()
        ->fromSub(CourseProgressQueryService::buildQuery(), 'report');

    $sheets = (new CourseEvaluationEntriesExport($report, evaluationsOnly: false))->sheets();

    expect($sheets)->toHaveCount(2);
    expect($sheets[0]->title())->toBe('Safety Quiz');
    expect($sheets[1]->title())->toBe('Test attempts');
    expect($sheets[0]->headings())->toBe([
        'First Name',
        'Last Name',
        'Email',
        'Course',
        'Submitted At',
        'Wear gloves',
    ]);
    expect($sheets[0]->array())->toBe([
        [
            'Taylor',
            'Quinn',
            'taylor@example.com',
            'Safety Quiz',
            '2026-03-01 09:00:00',
            'No',
        ],
    ]);
});

test('does not export the test rubric as a learner row', function (): void {
    $learner = evaluationReportUser('Taylor', 'Quinn', 'taylor@example.com');
    $rubricOwner = evaluationReportUser('Alex', 'Admin', 'alex@example.com');
    $course = evaluationCourse('Safety Quiz', 'safety-quiz-rubric');
    $lesson = Lesson::factory()->create(['course_id' => $course->id, 'order' => 1]);
    $document = Document::query()->create(['name' => 'Doc', 'file_path' => '/tmp/doc.pdf']);
    $documentStep = Step::factory()->create([
        'lesson_id' => $lesson->id,
        'order' => 1,
        'material_type' => 'document',
        'material_id' => $document->id,
    ]);
    $form = FilamentForm::query()->create(['name' => 'Safety Quiz Form']);
    $rubric = FilamentFormUser::query()->create([
        'filament_form_id' => $form->id,
        'user_id' => $rubricOwner->id,
        'entry' => [
            ['field' => 'Wear gloves', 'type' => 'Radio', 'answer' => 'Yes'],
        ],
    ]);
    $test = Test::query()->create([
        'name' => 'Safety Quiz',
        'filament_form_id' => $form->id,
        'filament_form_user_id' => $rubric->id,
    ]);
    $testStep = Step::factory()->create([
        'lesson_id' => $lesson->id,
        'order' => 2,
        'material_type' => 'test',
        'material_id' => $test->id,
    ]);
    $learnerEntry = FilamentFormUser::query()->create([
        'filament_form_id' => $form->id,
        'user_id' => $learner->id,
        'entry' => [
            ['field' => 'Wear gloves', 'type' => 'Radio', 'answer' => 'No'],
        ],
    ]);
    $documentStep->complete($rubricOwner);
    $testStep->complete($learner);

    $report = CourseProgressReportRow::query()
        ->fromSub(CourseProgressQueryService::buildQuery(), 'report');

    $sheets = (new CourseEvaluationEntriesExport($report, evaluationsOnly: false))->sheets();

    expect($sheets)->toHaveCount(2);
    expect($sheets[0]->array())->toHaveCount(1);
    expect($sheets[0]->array()[0][2])->toBe('taylor@example.com');
    expect($sheets[0]->array()[0][5])->toBe('No');
    expect(collect($sheets[0]->array())->pluck(2)->all())->not->toContain('alex@example.com');
    expect(collect($sheets[0]->array())->pluck(5)->all())->not->toContain('Yes');
    expect($sheets[1]->title())->toBe('Test attempts');
    expect(collect($sheets[1]->array())->flatten()->all())->not->toContain('alex@example.com');
});

test('does not export test answers for a learner outside the filtered report', function (): void {
    $included = evaluationReportUser('Taylor', 'Quinn', 'taylor@example.com');
    $excluded = evaluationReportUser('Jordan', 'Lee', 'jordan@example.com');
    $course = evaluationCourse('Safety Quiz', 'safety-quiz-filter');
    $lesson = Lesson::factory()->create(['course_id' => $course->id, 'order' => 1]);
    $form = FilamentForm::query()->create(['name' => 'Safety Quiz Form']);
    $test = Test::query()->create([
        'name' => 'Safety Quiz',
        'filament_form_id' => $form->id,
    ]);
    $testStep = Step::factory()->create([
        'lesson_id' => $lesson->id,
        'order' => 1,
        'material_type' => 'test',
        'material_id' => $test->id,
    ]);
    FilamentFormUser::query()->create([
        'filament_form_id' => $form->id,
        'user_id' => $included->id,
        'entry' => [
            ['field' => 'Wear gloves', 'type' => 'Radio', 'answer' => 'Yes'],
        ],
    ]);
    FilamentFormUser::query()->create([
        'filament_form_id' => $form->id,
        'user_id' => $excluded->id,
        'entry' => [
            ['field' => 'Wear gloves', 'type' => 'Radio', 'answer' => 'No'],
        ],
    ]);
    $testStep->complete($included);
    $testStep->complete($excluded);

    $filteredToIncluded = CourseProgressReportRow::query()
        ->fromSub(CourseProgressQueryService::buildQuery(), 'report')
        ->where('user_id', $included->id);

    $sheets = (new CourseEvaluationEntriesExport($filteredToIncluded, evaluationsOnly: false))->sheets();

    expect($sheets)->toHaveCount(2);
    expect($sheets[0]->array())->toHaveCount(1);
    expect($sheets[0]->array()[0][2])->toBe('taylor@example.com');
    expect($sheets[0]->array()[0][5])->toBe('Yes');
    expect($sheets[1]->title())->toBe('Test attempts');
    expect($sheets[1]->array())->toHaveCount(1);
    expect($sheets[1]->array()[0][2])->toBe('taylor@example.com');
});

test('keeps form step answers and still excludes evaluation answers from the course export', function (): void {
    $user = evaluationReportUser('Taylor', 'Quinn', 'taylor@example.com');
    $form = FilamentForm::query()->create(['name' => 'Course Forms']);
    $course = evaluationCourse('Safe Arms for Babies', 'safe-arms-form-and-test');
    $lesson = Lesson::factory()->create(['course_id' => $course->id, 'order' => 1]);
    $courseFormStep = Step::factory()->create([
        'lesson_id' => $lesson->id,
        'order' => 1,
        'material_type' => 'form',
        'material_id' => $form->id,
    ]);
    $courseFormEntry = FilamentFormUser::query()->create([
        'filament_form_id' => $form->id,
        'user_id' => $user->id,
        'entry' => [
            ['field' => 'Course was clear', 'type' => 'Radio', 'answer' => 'Yes'],
        ],
    ]);
    $courseFormEntry->forceFill([
        'created_at' => '2026-01-01 10:00:00',
        'updated_at' => '2026-01-01 10:00:00',
    ])->save();
    $courseFormStep->complete($user);
    StepUser::query()
        ->where('user_id', $user->id)
        ->where('step_id', $courseFormStep->id)
        ->update(['filament_form_user_id' => $courseFormEntry->id]);

    $testForm = FilamentForm::query()->create(['name' => 'Course Test']);
    $test = Test::query()->create([
        'name' => 'Course Test',
        'filament_form_id' => $testForm->id,
    ]);
    $testStep = Step::factory()->create([
        'lesson_id' => $lesson->id,
        'order' => 2,
        'material_type' => 'test',
        'material_id' => $test->id,
    ]);
    $testEntry = FilamentFormUser::query()->create([
        'filament_form_id' => $testForm->id,
        'user_id' => $user->id,
        'entry' => [
            ['field' => 'Wear gloves', 'type' => 'Radio', 'answer' => 'Yes'],
        ],
    ]);
    $testEntry->forceFill([
        'created_at' => '2026-01-01 11:00:00',
        'updated_at' => '2026-01-01 11:00:00',
    ])->save();
    $testStep->complete($user);

    $evaluationForm = FilamentForm::query()->create(['name' => 'Course Evaluation Feedback']);
    $evaluationCourse = evaluationCourse('Course Evaluation', 'safe-arms-form-and-test-evaluation');
    $evaluationLesson = Lesson::factory()->create(['course_id' => $evaluationCourse->id, 'order' => 1]);
    $evaluationStep = Step::factory()->create([
        'lesson_id' => $evaluationLesson->id,
        'order' => 1,
        'material_type' => 'form',
        'material_id' => $evaluationForm->id,
    ]);
    $evaluationEntry = FilamentFormUser::query()->create([
        'filament_form_id' => $evaluationForm->id,
        'user_id' => $user->id,
        'entry' => [
            ['field' => 'Course was clear', 'type' => 'Radio', 'answer' => 'Agree'],
        ],
    ]);
    $evaluationStep->complete($user, $course->id);
    StepUser::query()
        ->where('user_id', $user->id)
        ->where('step_id', $evaluationStep->id)
        ->update(['filament_form_user_id' => $evaluationEntry->id]);

    $report = CourseProgressReportRow::query()
        ->fromSub(CourseProgressQueryService::buildQuery(), 'report');

    $evaluationSheets = (new CourseEvaluationEntriesExport($report))->sheets();
    $courseSheets = (new CourseEvaluationEntriesExport(clone $report, evaluationsOnly: false))->sheets();

    expect($evaluationSheets)->toHaveCount(1);
    expect($evaluationSheets[0]->title())->toBe('Safe Arms for Babies');
    expect($evaluationSheets[0]->array())->toHaveCount(1);
    expect($evaluationSheets[0]->array()[0][5])->toBe('Agree');

    expect($courseSheets)->toHaveCount(2);
    expect($courseSheets[0]->title())->toBe('Safe Arms for Babies');
    expect($courseSheets[0]->array())->toHaveCount(2);
    expect($courseSheets[0]->array()[0][5])->toBe('Yes');
    expect($courseSheets[0]->array()[1][6])->toBe('Yes');
    expect(collect($courseSheets[0]->array())->flatten()->all())->not->toContain('Agree');
    expect($courseSheets[1]->title())->toBe('Test attempts');
    expect(collect($courseSheets[1]->array())->flatten()->all())->not->toContain('Agree');
});

test('returns an empty course answers sheet when the course has no form or test submissions', function (): void {
    $user = evaluationReportUser('Taylor', 'Quinn', 'taylor@example.com');
    $course = evaluationCourse('Documents Only', 'documents-only');
    $lesson = Lesson::factory()->create(['course_id' => $course->id, 'order' => 1]);
    $document = Document::query()->create(['name' => 'Doc', 'file_path' => '/tmp/doc.pdf']);
    $step = Step::factory()->create([
        'lesson_id' => $lesson->id,
        'order' => 1,
        'material_type' => 'document',
        'material_id' => $document->id,
    ]);
    $step->complete($user);

    $report = CourseProgressReportRow::query()
        ->fromSub(CourseProgressQueryService::buildQuery(), 'report');

    $sheets = (new CourseEvaluationEntriesExport($report, evaluationsOnly: false))->sheets();

    expect($sheets)->toHaveCount(1);
    expect($sheets[0]->title())->toBe('Course answers');
    expect($sheets[0]->headings())->toBe([
        'First Name',
        'Last Name',
        'Email',
        'Course',
        'Submitted At',
    ]);
    expect($sheets[0]->array())->toBe([]);
});

test('returns an empty evaluations sheet when the filtered report has no rows', function (): void {
    $sheets = (new CourseEvaluationEntriesExport(
        CourseProgressReportRow::query()
            ->fromSub(CourseProgressQueryService::buildQuery(), 'report')
            ->where('user_id', 0),
    ))->sheets();

    expect($sheets)->toHaveCount(1);
    expect($sheets[0]->title())->toBe('Evaluation answers');
    expect($sheets[0]->headings())->toBe([
        'First Name',
        'Last Name',
        'Email',
        'Course',
        'Submitted At',
    ]);
    expect($sheets[0]->array())->toBe([]);
});

function evaluationReportUser(string $firstName, string $lastName, string $email): TestUser
{
    $user = new TestUser;
    $user->forceFill([
        'name' => $firstName.' '.$lastName,
        'first_name' => $firstName,
        'last_name' => $lastName,
        'email' => $email,
        'password' => bcrypt('password'),
    ])->save();

    return $user;
}

function evaluationCourse(string $name, string $slug): Course
{
    return Course::factory()->create([
        'name' => $name,
        'slug' => $slug,
        'external_id' => $slug,
    ]);
}
