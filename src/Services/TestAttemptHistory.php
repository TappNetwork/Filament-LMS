<?php

declare(strict_types=1);

namespace Tapp\FilamentLms\Services;

use DateTimeInterface;
use Exception;
use Illuminate\Support\Collection;
use Tapp\FilamentFormBuilder\Models\FilamentFormUser;
use Tapp\FilamentLms\Models\Course;
use Tapp\FilamentLms\Models\Step;
use Tapp\FilamentLms\Models\Test;
use Tapp\FilamentLms\Models\TestAttempt;

class TestAttemptHistory
{
    /**
     * @return list<array{
     *     user_id: int,
     *     course_id: int,
     *     test: string,
     *     attempt_number: int,
     *     submitted_at: string,
     *     score: float|null,
     *     required_test_percentage: int|null,
     *     passed: bool,
     *     answers: list<array{question: string, answer: string, correct: bool|null}>
     * }>
     */
    public function forLearnerCourse(int $userId, int $courseId): array
    {
        $course = Course::query()->find($courseId);

        if (! $course instanceof Course) {
            return [];
        }

        return $this->attemptsForPairs([
            $userId.'-'.$courseId => true,
        ]);
    }

    public function learnerHasAttempts(int $userId, int $courseId): bool
    {
        return $this->forLearnerCourse($userId, $courseId) !== [];
    }

    /**
     * @param  array<string, true>  $allowedPairs
     * @return list<array{
     *     user_id: int,
     *     course_id: int,
     *     test: string,
     *     attempt_number: int,
     *     submitted_at: string,
     *     score: float|null,
     *     required_test_percentage: int|null,
     *     passed: bool,
     *     answers: list<array{question: string, answer: string, correct: bool|null}>
     * }>
     */
    public function attemptsForPairs(array $allowedPairs): array
    {
        if ($allowedPairs === []) {
            return [];
        }

        $userIds = [];
        $courseIds = [];

        foreach (array_keys($allowedPairs) as $pair) {
            [$userId, $courseId] = array_map(intval(...), explode('-', $pair, 2));
            $userIds[$userId] = $userId;
            $courseIds[$courseId] = $courseId;
        }

        $courses = Course::query()
            ->whereIn('id', array_values($courseIds))
            ->with(['lessons.steps' => function ($query): void {
                $query->where('material_type', 'test')->orderBy('order');
            }, 'lessons.steps.material'])
            ->get()
            ->keyBy('id');

        $archived = TestAttempt::query()
            ->whereIn('user_id', array_values($userIds))
            ->whereIn('course_id', array_values($courseIds))
            ->with(['test', 'step'])
            ->orderBy('attempt_number')
            ->get()
            ->groupBy(fn (TestAttempt $attempt): string => $attempt->user_id.'-'.$attempt->course_id.'-'.$attempt->step_id);

        $attempts = [];

        foreach (array_keys($allowedPairs) as $pair) {
            [$userId, $courseId] = array_map(intval(...), explode('-', $pair, 2));
            $course = $courses->get($courseId);

            if (! $course instanceof Course) {
                continue;
            }

            foreach ($this->testSteps($course) as $step) {
                $test = $step->material;

                if (! $test instanceof Test) {
                    continue;
                }

                $stepAttempts = $archived->get($userId.'-'.$courseId.'-'.$step->id, collect());

                foreach ($stepAttempts as $attempt) {
                    if (! $attempt instanceof TestAttempt) {
                        continue;
                    }

                    $attempts[] = $this->fromArchivedAttempt($attempt, $test, $step);
                }

                $current = $this->currentSubmission($test, $userId);

                if (! $current instanceof FilamentFormUser) {
                    continue;
                }

                if ($this->currentMatchesArchivedAttempt($current, $stepAttempts)) {
                    continue;
                }

                $attempts[] = $this->fromCurrentSubmission(
                    $current,
                    $test,
                    $step,
                    $course,
                    $userId,
                    $stepAttempts->count() + 1,
                );
            }
        }

        return $attempts;
    }

    public function archiveCurrentSubmission(FilamentFormUser $entry, Step $step, Test $test): TestAttempt
    {
        $step->loadMissing('lesson.course');
        $course = $step->lesson->course;
        $assessment = $test->progressAssessment($entry, $step);

        $attemptNumber = (int) TestAttempt::query()
            ->where('user_id', $entry->getAttribute('user_id'))
            ->where('step_id', $step->id)
            ->max('attempt_number') + 1;

        return TestAttempt::query()->create([
            'course_id' => $course->id,
            'step_id' => $step->id,
            'test_id' => $test->id,
            'user_id' => $entry->getAttribute('user_id'),
            'attempt_number' => $attemptNumber,
            'submitted_at' => $entry->getAttribute('created_at') ?? now(),
            'answers' => $entry->entry ?? [],
            'score' => $assessment['grade'],
            'required_test_percentage' => $course->required_test_percentage,
            'passed' => $assessment['passed'],
        ]);
    }

    /**
     * @return Collection<int, Step>
     */
    private function testSteps(Course $course): Collection
    {
        return $course->lessons
            ->flatMap(fn ($lesson) => $lesson->steps)
            ->filter(fn (mixed $step): bool => $step instanceof Step && $step->material_type === 'test')
            ->values();
    }

    private function currentSubmission(Test $test, int $userId): ?FilamentFormUser
    {
        if ($test->filament_form_id === null) {
            return null;
        }

        return FilamentFormUser::query()
            ->where('filament_form_id', $test->filament_form_id)
            ->where('user_id', $userId)
            ->when(
                $test->filament_form_user_id !== null,
                fn ($query) => $query->whereKeyNot($test->filament_form_user_id),
            )
            ->orderBy('id')
            ->first();
    }

    /**
     * @param  Collection<int, mixed>  $archived
     */
    private function currentMatchesArchivedAttempt(FilamentFormUser $current, Collection $archived): bool
    {
        $submittedAt = $this->submittedAt($current);
        $answers = $current->entry ?? [];

        foreach ($archived as $attempt) {
            if (! $attempt instanceof TestAttempt) {
                continue;
            }

            if ($attempt->submitted_at?->format('Y-m-d H:i:s') === $submittedAt && $attempt->answers === $answers) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{
     *     user_id: int,
     *     course_id: int,
     *     test: string,
     *     attempt_number: int,
     *     submitted_at: string,
     *     score: float|null,
     *     required_test_percentage: int|null,
     *     passed: bool,
     *     answers: list<array{question: string, answer: string, correct: bool|null}>
     * }
     */
    private function fromArchivedAttempt(TestAttempt $attempt, Test $test, Step $step): array
    {
        $entry = $this->entryFromAnswers($test, $attempt->user_id, $attempt->answers);

        return [
            'user_id' => $attempt->user_id,
            'course_id' => $attempt->course_id,
            'test' => (string) ($attempt->test?->name ?? $test->name ?? $step->name),
            'attempt_number' => $attempt->attempt_number,
            'submitted_at' => $attempt->submitted_at?->format('Y-m-d H:i:s') ?? '',
            'score' => $attempt->score,
            'required_test_percentage' => $attempt->required_test_percentage,
            'passed' => $attempt->passed,
            'answers' => $this->gradedAnswers($test, $entry),
        ];
    }

    /**
     * @return array{
     *     user_id: int,
     *     course_id: int,
     *     test: string,
     *     attempt_number: int,
     *     submitted_at: string,
     *     score: float|null,
     *     required_test_percentage: int|null,
     *     passed: bool,
     *     answers: list<array{question: string, answer: string, correct: bool|null}>
     * }
     */
    private function fromCurrentSubmission(
        FilamentFormUser $entry,
        Test $test,
        Step $step,
        Course $course,
        int $userId,
        int $attemptNumber,
    ): array {
        $step->setRelation('lesson', $step->lesson ?? $course->lessons->firstWhere('id', $step->lesson_id));

        if ($step->lesson) {
            $step->lesson->setRelation('course', $course);
        }

        $assessment = $test->progressAssessment($entry, $step);

        return [
            'user_id' => $userId,
            'course_id' => $course->id,
            'test' => (string) ($test->name ?? $step->name),
            'attempt_number' => $attemptNumber,
            'submitted_at' => $this->submittedAt($entry),
            'score' => $assessment['grade'],
            'required_test_percentage' => $course->required_test_percentage,
            'passed' => $assessment['passed'],
            'answers' => $this->gradedAnswers($test, $entry),
        ];
    }

    /**
     * @param  array<int, mixed>  $answers
     */
    private function entryFromAnswers(Test $test, int $userId, array $answers): FilamentFormUser
    {
        $entry = new FilamentFormUser;
        $entry->forceFill([
            'filament_form_id' => $test->filament_form_id,
            'user_id' => $userId,
            'entry' => $answers,
        ]);

        return $entry;
    }

    /**
     * @return list<array{question: string, answer: string, correct: bool|null}>
     */
    private function gradedAnswers(Test $test, FilamentFormUser $entry): array
    {
        $graded = $test->gradedKeyValueEntry($entry);
        $answers = [];

        if ($graded instanceof Exception) {
            foreach ($entry->entry ?? [] as $fieldEntry) {
                if (! is_array($fieldEntry)) {
                    continue;
                }

                $answers[] = [
                    'question' => (string) ($fieldEntry['field'] ?? ''),
                    'answer' => $this->answerString($fieldEntry['answer'] ?? ''),
                    'correct' => null,
                ];
            }

            return $answers;
        }

        foreach ($graded as $question => $data) {
            $answers[] = [
                'question' => (string) $question,
                'answer' => $this->answerString($data['answer'] ?? ''),
                'correct' => (bool) ($data['correct'] ?? false),
            ];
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

    private function answerString(mixed $answer): string
    {
        if (is_array($answer)) {
            return implode(', ', array_map(strval(...), $answer));
        }

        return (string) $answer;
    }
}
