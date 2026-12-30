<?php

declare(strict_types=1);

namespace Tapp\FilamentLms\Exports;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Tapp\FilamentFormBuilder\Models\FilamentFormUser;
use Tapp\FilamentLms\Models\Course;
use Tapp\FilamentLms\Models\Step;
use Tapp\FilamentLms\Models\StepUser;
use Tapp\FilamentLms\Models\Test;
use Tapp\FilamentLms\Services\CourseProgressQueryService;
use Tapp\FilamentLms\Services\TestAttemptHistory;

final class CourseEvaluationEntriesExport implements Export, WithMultipleSheets
{
    public function __construct(
        protected EloquentBuilder|QueryBuilder $query,
        protected bool $evaluationsOnly = true,
    ) {}

    public function sheets(): array
    {
        /** @var Collection<int, mixed> $reportRows */
        $reportRows = $this->query->get();
        $singleName = CourseProgressQueryService::reportUsesSingleNameColumn();

        /** @var array<string, true> $allowedPairs */
        $allowedPairs = [];
        /** @var array<int, array{first_name: string, last_name: string, email: string}> $people */
        $people = [];
        /** @var array<int, string> $courseNames */
        $courseNames = [];

        foreach ($reportRows as $row) {
            $userId = (int) $row->user_id;
            $courseId = (int) $row->course_id;
            $allowedPairs[$userId.'-'.$courseId] = true;
            $people[$userId] = [
                'first_name' => (string) $row->user_first_name,
                'last_name' => (string) $row->user_last_name,
                'email' => (string) $row->user_email,
            ];
            $courseNames[$courseId] = (string) $row->course_name;
        }

        if ($allowedPairs === []) {
            return [$this->emptySheet($singleName)];
        }

        $testAttemptRows = $this->evaluationsOnly
            ? []
            : $this->testAttemptRows($allowedPairs, $people, $courseNames);

        $evaluationCourseIds = Course::query()
            ->whereNotNull('evaluation_course_id')
            ->pluck('evaluation_course_id')
            ->map(fn (mixed $courseId): int => (int) $courseId)
            ->all();

        $stepUsers = StepUser::query()
            ->whereNotNull('filament_form_user_id')
            ->whereIn('user_id', array_keys($people))
            ->with(['step.lesson'])
            ->get();

        $entries = FilamentFormUser::query()
            ->whereIn('id', $stepUsers->pluck('filament_form_user_id')->filter()->unique()->all())
            ->get()
            ->keyBy('id');

        /** @var array<int, list<array{first_name: string, last_name: string, email: string, course: string, submitted_at: string, answers: array<string, string>}>> $rowsByCourse */
        $rowsByCourse = [];

        foreach ($stepUsers as $stepUser) {
            $step = $stepUser->step;
            $lessonCourseId = $step instanceof Step ? $step->lesson->course_id : null;
            $primaryCourseId = $stepUser->evaluation_primary_course_id;
            $userId = $stepUser->user_id;

            $matchesLesson = $lessonCourseId !== null && isset($allowedPairs[$userId.'-'.(int) $lessonCourseId]);
            $matchesPrimary = $primaryCourseId !== null && isset($allowedPairs[$userId.'-'.(int) $primaryCourseId]);

            if (! $matchesLesson && ! $matchesPrimary) {
                continue;
            }

            $isEvaluation = $primaryCourseId !== null
                || ($lessonCourseId !== null && in_array((int) $lessonCourseId, $evaluationCourseIds, true));

            if ($isEvaluation !== $this->evaluationsOnly) {
                continue;
            }

            $entry = $entries->get($stepUser->filament_form_user_id);

            if (! $entry instanceof FilamentFormUser) {
                continue;
            }

            $sheetCourseId = $primaryCourseId ?? $lessonCourseId;

            if ($sheetCourseId === null) {
                continue;
            }
            $person = $people[$userId];
            $rowsByCourse[$sheetCourseId][] = [
                'first_name' => $person['first_name'],
                'last_name' => $person['last_name'],
                'email' => $person['email'],
                'course' => '',
                'submitted_at' => $this->submittedAt($entry),
                'answers' => $this->answers($entry),
            ];
        }

        if (! $this->evaluationsOnly) {
            $this->appendTestStepRows($allowedPairs, $people, $courseNames, $rowsByCourse);
        }

        if ($rowsByCourse === []) {
            if ($testAttemptRows === []) {
                return [$this->emptySheet($singleName)];
            }

            return [new TestAttemptsSheet($testAttemptRows, $singleName)];
        }

        $missingCourseIds = array_diff(array_keys($rowsByCourse), array_keys($courseNames));

        if ($missingCourseIds !== []) {
            $loadedNames = Course::query()
                ->whereIn('id', $missingCourseIds)
                ->pluck('name', 'id');

            foreach ($loadedNames as $courseId => $name) {
                $courseNames[(int) $courseId] = (string) $name;
            }
        }

        uksort(
            $rowsByCourse,
            fn (int $left, int $right): int => strcasecmp(
                $courseNames[$left] ?? '',
                $courseNames[$right] ?? '',
            ),
        );

        $sheets = [];
        /** @var array<string, true> $usedTitles */
        $usedTitles = [];

        foreach ($rowsByCourse as $courseId => $rows) {
            $courseName = $courseNames[$courseId] ?? 'Course';

            foreach ($rows as $index => $row) {
                $rows[$index]['course'] = $courseName;
            }

            usort(
                $rows,
                fn (array $left, array $right): int => [$left['submitted_at'], $left['email']]
                    <=> [$right['submitted_at'], $right['email']],
            );

            $sheets[] = new CourseEvaluationEntriesSheet(
                $this->sheetTitle($courseName, $usedTitles),
                $rows,
                $singleName,
                $this->fieldHeadings($rows),
            );
        }

        if (! $this->evaluationsOnly && $testAttemptRows !== []) {
            $sheets[] = new TestAttemptsSheet($testAttemptRows, $singleName);
        }

        return $sheets;
    }

    /**
     * @param  array<string, true>  $allowedPairs
     * @param  array<int, array{first_name: string, last_name: string, email: string}>  $people
     * @param  array<int, string>  $courseNames
     * @return list<array{first_name: string, last_name: string, email: string, course: string, test: string, attempt_number: int, submitted_at: string, score: string, required_score: string, result: string}>
     */
    private function testAttemptRows(array $allowedPairs, array $people, array $courseNames): array
    {
        $attempts = app(TestAttemptHistory::class)->attemptsForPairs($allowedPairs);
        $rows = [];

        foreach ($attempts as $attempt) {
            $person = $people[$attempt['user_id']] ?? null;

            if ($person === null) {
                continue;
            }

            $rows[] = [
                'first_name' => $person['first_name'],
                'last_name' => $person['last_name'],
                'email' => $person['email'],
                'course' => $courseNames[$attempt['course_id']] ?? '',
                'test' => $attempt['test'],
                'attempt_number' => $attempt['attempt_number'],
                'submitted_at' => $attempt['submitted_at'],
                'score' => $attempt['score'] === null ? '' : rtrim(rtrim(number_format($attempt['score'], 2, '.', ''), '0'), '.'),
                'required_score' => $attempt['required_test_percentage'] === null ? '' : (string) $attempt['required_test_percentage'],
                'result' => $attempt['passed'] ? 'Passed' : 'Failed',
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, true>  $allowedPairs
     * @param  array<int, array{first_name: string, last_name: string, email: string}>  $people
     * @param  array<int, string>  $courseNames
     * @param  array<int, list<array{first_name: string, last_name: string, email: string, course: string, submitted_at: string, answers: array<string, string>}>>  $rowsByCourse
     */
    private function appendTestStepRows(
        array $allowedPairs,
        array $people,
        array $courseNames,
        array &$rowsByCourse,
    ): void {
        $testSteps = Step::query()
            ->where('material_type', 'test')
            ->whereHas('lesson', function (EloquentBuilder $query) use ($courseNames): void {
                $query->whereIn('course_id', array_keys($courseNames));
            })
            ->with(['lesson', 'material'])
            ->get();

        if ($testSteps->isEmpty()) {
            return;
        }

        /** @var array<int, list<int>> $learnerIdsByCourse */
        $learnerIdsByCourse = [];

        foreach (array_keys($allowedPairs) as $pair) {
            [$userId, $courseId] = array_map(intval(...), explode('-', $pair, 2));
            $learnerIdsByCourse[$courseId][] = $userId;
        }

        /** @var list<int> $formIds */
        $formIds = [];
        /** @var list<int> $rubricIds */
        $rubricIds = [];

        foreach ($testSteps as $step) {
            $test = $step->material;

            if (! $test instanceof Test || $test->filament_form_id === null) {
                continue;
            }

            $formIds[] = (int) $test->filament_form_id;

            if ($test->filament_form_user_id !== null) {
                $rubricIds[] = (int) $test->filament_form_user_id;
            }
        }

        $formIds = array_values(array_unique($formIds));
        $rubricIds = array_values(array_unique($rubricIds));

        if ($formIds === []) {
            return;
        }

        $entries = FilamentFormUser::query()
            ->whereIn('filament_form_id', $formIds)
            ->whereIn('user_id', array_keys($people))
            ->when(
                $rubricIds !== [],
                fn (EloquentBuilder $query): EloquentBuilder => $query->whereNotIn('id', $rubricIds),
            )
            ->orderBy('id')
            ->get();

        /** @var array<int, array<int, FilamentFormUser>> $entriesByFormAndUser */
        $entriesByFormAndUser = [];

        foreach ($entries as $entry) {
            $formId = (int) $entry->getAttribute('filament_form_id');
            $userId = (int) $entry->getAttribute('user_id');

            if (! isset($entriesByFormAndUser[$formId][$userId])) {
                $entriesByFormAndUser[$formId][$userId] = $entry;
            }
        }

        foreach ($testSteps as $step) {
            $lesson = $step->lesson;
            $test = $step->material;

            if (! $test instanceof Test || $test->filament_form_id === null) {
                continue;
            }

            $courseId = (int) $lesson->course_id;
            $formId = (int) $test->filament_form_id;

            foreach ($learnerIdsByCourse[$courseId] ?? [] as $userId) {
                $entry = $entriesByFormAndUser[$formId][$userId] ?? null;

                if (! $entry instanceof FilamentFormUser || ! isset($people[$userId])) {
                    continue;
                }

                $person = $people[$userId];
                $rowsByCourse[$courseId][] = [
                    'first_name' => $person['first_name'],
                    'last_name' => $person['last_name'],
                    'email' => $person['email'],
                    'course' => '',
                    'submitted_at' => $this->submittedAt($entry),
                    'answers' => $this->answers($entry),
                ];
            }
        }
    }

    private function emptySheet(bool $singleName): CourseEvaluationEntriesSheet
    {
        $title = $this->evaluationsOnly ? 'Evaluation answers' : 'Course answers';

        return new CourseEvaluationEntriesSheet($title, [], $singleName, []);
    }

    /**
     * @return array<string, string>
     */
    private function answers(FilamentFormUser $entry): array
    {
        $answers = [];

        foreach ($entry->entry ?? [] as $fieldEntry) {
            if (! is_array($fieldEntry)) {
                continue;
            }

            $field = $fieldEntry['field'] ?? null;

            if (! is_string($field) || $field === '') {
                continue;
            }

            $answer = $fieldEntry['answer'] ?? '';
            $answers[$field] = is_array($answer) ? (json_encode($answer) ?: '') : (string) $answer;
        }

        return $answers;
    }

    private function submittedAt(FilamentFormUser $entry): string
    {
        $submittedAt = $entry->getAttribute('created_at');

        if ($submittedAt instanceof DateTimeInterface) {
            return $submittedAt->format('Y-m-d H:i:s');
        }

        return (string) $submittedAt;
    }

    /**
     * @param  list<array{answers: array<string, string>}>  $rows
     * @return list<string>
     */
    private function fieldHeadings(array $rows): array
    {
        $headings = [];

        foreach ($rows as $row) {
            foreach (array_keys($row['answers']) as $field) {
                if (! in_array($field, $headings, true)) {
                    $headings[] = $field;
                }
            }
        }

        return $headings;
    }

    /**
     * @param  array<string, true>  $usedTitles
     */
    private function sheetTitle(string $courseName, array &$usedTitles): string
    {
        $title = trim(str_replace(['\\', '/', '*', '?', ':', '[', ']'], ' ', $courseName));
        $title = $title === '' ? 'Course' : mb_substr($title, 0, 31);
        $base = $title;
        $index = 2;

        while (isset($usedTitles[mb_strtolower($title)])) {
            $suffix = ' ('.$index.')';
            $title = mb_substr($base, 0, 31 - mb_strlen($suffix)).$suffix;
            $index++;
        }

        $usedTitles[mb_strtolower($title)] = true;

        return $title;
    }
}
