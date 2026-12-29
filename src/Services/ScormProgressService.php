<?php

declare(strict_types=1);

namespace Tapp\FilamentLms\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Tapp\FilamentLms\Enums\CompletionMode;
use Tapp\FilamentLms\Events\CourseStarted;
use Tapp\FilamentLms\Models\Course;
use Tapp\FilamentLms\Models\ScormRuntime;
use Tapp\FilamentLms\Models\Step;
use Tapp\FilamentLms\Models\StepUser;

final class ScormProgressService
{
    /**
     * Cached result of Schema::hasTable('lms_scorm_runtimes').
     * True is kept until the cache is flushed. False expires quickly so a
     * migrate starts saving bookmarks without a manual cache clear.
     */
    private const SCORM_RUNTIME_TABLE_CACHE_KEY = 'filament-lms.lms_scorm_runtimes_table_exists';

    /**
     * @param  array{lesson_status?: string|null, lesson_location?: string|null, suspend_data?: string|null, score?: string|null, exit?: string|null, html5_complete?: bool|null, html5_progress?: bool|null}  $payload
     * @return bool True when this commit is the one that finishes the Rise lessons. The learner stays on the page; the assessment opens when they continue.
     */
    public function processCommit(Course $course, Authenticatable $user, array $payload): bool
    {
        $this->recordStarted($course, $user);
        $this->rememberRuntime($course, $user, $payload);

        $location = $payload['lesson_location'] ?? null;
        if (is_string($location) && $location !== '') {
            $this->markPlayerProgress($course, $user);
            $this->completeStepByLocation($course, $user, $location);
        }

        $suspendData = $payload['suspend_data'] ?? null;
        if (is_string($suspendData) && $suspendData !== '') {
            $this->markPlayerProgress($course, $user);
            $this->completeStepBySuspendData($course, $user, $suspendData);
        }

        if (! empty($payload['html5_progress'])) {
            $this->markPlayerProgress($course, $user);
        }

        $status = mb_strtolower((string) ($payload['lesson_status'] ?? ''));
        if (in_array($status, ['completed', 'passed'], true)) {
            if (
                $course->completedByUserAt($user->getAuthIdentifier()) !== null
                || $this->courseCompletedByUser($course, $user)
            ) {
                return false;
            }

            $this->completeAllEligibleSteps($course, $user);

            return false;
        }

        return $this->finishReadyRiseLessons($course, $user);
    }

    /**
     * True once the learner can leave the player for the test: the bookmark has
     * finished every Rise lesson, or the non-test steps are already complete.
     */
    public function embeddedLessonsReady(Course $course, Authenticatable $user): bool
    {
        if ($this->nonTestContentCompletedByUser($course, $user)) {
            return true;
        }

        if (! $this->scormRuntimeTableExists()) {
            return false;
        }

        $runtime = ScormRuntime::query()
            ->where('course_id', $course->id)
            ->where('user_id', $user->getAuthIdentifier())
            ->first();

        return $runtime instanceof ScormRuntime
            && $course->embeddedRiseContentIsComplete($runtime->suspend_data);
    }

    /**
     * Mark the Rise lessons complete when the bookmark says they are finished.
     * The player stays on the last page; the learner opens the test from Continue.
     */
    public function finishReadyRiseLessons(Course $course, Authenticatable $user): bool
    {
        return $this->promoteFinishedRiseContent($course, $user);
    }

    /**
     * Rise stores each finished lesson in the bookmark and only sets the SCORM
     * status when its percent changes. On the last screen that percent is already
     * 100, so the status stays incomplete. The lessons are recorded as finished
     * here, and the player status is left unchanged so the learner can still read that page.
     */
    private function promoteFinishedRiseContent(Course $course, Authenticatable $user): bool
    {
        if (! $this->scormRuntimeTableExists() || $this->courseCompletedByUser($course, $user)) {
            return false;
        }

        $runtime = ScormRuntime::query()
            ->where('course_id', $course->id)
            ->where('user_id', $user->getAuthIdentifier())
            ->first();

        if (! $runtime instanceof ScormRuntime) {
            return false;
        }

        if (! $course->embeddedRiseContentIsComplete($runtime->suspend_data)) {
            return false;
        }

        $this->completeAllEligibleSteps($course, $user);

        return true;
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public function attemptManualCourseCompletion(Course $course, Authenticatable $user): array
    {
        if ($this->courseCompletedByUser($course, $user)) {
            return ['ok' => true, 'message' => 'Course already completed.'];
        }

        if (! $this->userMayConfirmCourseCompletion($course, $user)) {
            return [
                'ok' => false,
                'message' => 'Continue the course in the player before marking it complete. Progress in the LMS is recorded when you move through content in the player, or after sufficient time spent in the course.',
            ];
        }

        $this->completeAllEligibleSteps($course, $user);

        return ['ok' => true, 'message' => 'Course marked complete.'];
    }

    public function userMayConfirmCourseCompletion(Course $course, Authenticatable $user): bool
    {
        if (! $course->isEmbeddedPlayer()) {
            return true;
        }

        if ($this->courseCompletedByUser($course, $user)) {
            return true;
        }

        if (! $this->courseStartedByUser($course, $user)) {
            return false;
        }

        if ($this->countCompletedNonLaunchSteps($course, $user) >= 1) {
            return true;
        }

        if ($this->countCompletedEligibleSteps($course, $user) >= 2) {
            return true;
        }

        if ($this->hasRecordedPlayerProgress($course, $user) && $this->meetsMinimumSessionDuration($course, $user)) {
            return true;
        }

        return false;
    }

    public function recordStarted(Course $course, Authenticatable $user): void
    {
        $launchStep = $course->launchStep();
        if ($launchStep === null) {
            return;
        }

        $userStep = StepUser::query()->firstOrCreate([
            'user_id' => $user->getAuthIdentifier(),
            'step_id' => $launchStep->id,
        ]);

        if ($userStep->wasRecentlyCreated) {
            CourseStarted::dispatch($user, $course);
        }
    }

    public function markPlayerProgress(Course $course, Authenticatable $user): void
    {
        Cache::put(
            $this->playerProgressCacheKey($course, $user),
            true,
            now()->addDays(7),
        );
    }

    public function hasRecordedPlayerProgress(Course $course, Authenticatable $user): bool
    {
        return Cache::get($this->playerProgressCacheKey($course, $user), false) === true;
    }

    public function completeAllEligibleSteps(Course $course, Authenticatable $user): void
    {
        $course->loadMissing(['lessons.steps']);

        foreach ($this->eligibleStepsForBulkComplete($course) as $step) {
            $step->complete($user);
        }
    }

    public function completeStepByLocation(Course $course, Authenticatable $user, string $location): void
    {
        $step = $this->findStepByPlayerReference($course, $location);

        if ($step !== null) {
            $this->completeStepsUpTo($course, $user, $step);
        }
    }

    public function completeStepBySuspendData(Course $course, Authenticatable $user, string $suspendData): void
    {
        $furthestStep = null;

        foreach ($this->orderedEligibleSteps($course) as $step) {
            if ($step->player_slide_id === null || $step->player_slide_id === '') {
                continue;
            }

            if (str_contains($suspendData, (string) $step->player_slide_id)) {
                $furthestStep = $step;
            }
        }

        if ($furthestStep instanceof Step) {
            $this->completeStepsUpTo($course, $user, $furthestStep);
        }
    }

    public function courseStartedByUser(Course $course, Authenticatable $user): bool
    {
        $launchStep = $course->launchStep();
        if ($launchStep === null) {
            return false;
        }

        return StepUser::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->where('step_id', $launchStep->id)
            ->exists();
    }

    public function courseCompletedByUser(Course $course, Authenticatable $user): bool
    {
        $eligible = $this->eligibleStepsForBulkComplete($course);
        if ($eligible->isEmpty()) {
            return false;
        }

        $completedCount = StepUser::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->whereIn('step_id', $eligible->pluck('id'))
            ->whereNotNull('completed_at')
            ->count();

        return $completedCount >= $eligible->count();
    }

    /**
     * True when every non-test step is complete, so the learner can be sent to a test or evaluation.
     * A course with only a test step is treated as ready.
     */
    public function nonTestContentCompletedByUser(Course $course, Authenticatable $user): bool
    {
        $course->loadMissing('steps');

        if ($this->eligibleStepsForBulkComplete($course)->isEmpty()) {
            return true;
        }

        return $this->courseCompletedByUser($course, $user);
    }

    /**
     * @param  array{lesson_status?: string|null, lesson_location?: string|null, suspend_data?: string|null, score?: string|null, exit?: string|null}  $payload
     */
    public function rememberRuntime(Course $course, Authenticatable $user, array $payload): void
    {
        if (! $this->scormRuntimeTableExists()) {
            return;
        }

        try {
            $this->persistRuntime($course, $user, $payload);
        } catch (UniqueConstraintViolationException) {
            // Two first commits can both miss the row and insert the same (course_id, user_id).
            $this->persistRuntime($course, $user, $payload);
        }
    }

    /**
     * CMI values the SCORM 1.2 API returns on the next launch.
     *
     * @return array<string, string>
     */
    public function cmiDataFor(Course $course, Authenticatable $user): array
    {
        $runtime = null;

        if ($this->scormRuntimeTableExists()) {
            $runtime = ScormRuntime::query()
                ->where('course_id', $course->id)
                ->where('user_id', $user->getAuthIdentifier())
                ->first();
        }

        $store = $runtime instanceof ScormRuntime
            ? $runtime->cmiStore()
            : $this->freshCmiStore();

        $store['cmi.core.student_id'] = (string) $user->getAuthIdentifier();
        $store['cmi.core.student_name'] = $this->scormStudentName($user);

        return $store;
    }

    public function meetsMinimumSessionDuration(Course $course, Authenticatable $user): bool
    {
        $launchStep = $course->launchStep();
        if ($launchStep === null) {
            return false;
        }

        $userStep = StepUser::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->where('step_id', $launchStep->id)
            ->first();

        if ($userStep === null) {
            return false;
        }

        $minimumSeconds = $course->completionMode() === CompletionMode::Html5
            ? (int) config('filament-lms.embedded_player_min_session_seconds_html5', 300)
            : (int) config('filament-lms.embedded_player_min_session_seconds', 90);

        return $userStep->created_at !== null
            && $userStep->created_at->diffInSeconds(now()) >= $minimumSeconds;
    }

    /**
     * @return Collection<int, Step>
     */
    private function eligibleStepsForBulkComplete(Course $course): Collection
    {
        return $course->steps->filter(fn (Step $step): bool => $step->material_type !== 'test');
    }

    private function countCompletedEligibleSteps(Course $course, Authenticatable $user): int
    {
        $stepIds = $this->eligibleStepsForBulkComplete($course)->pluck('id');

        return StepUser::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->whereIn('step_id', $stepIds)
            ->whereNotNull('completed_at')
            ->count();
    }

    private function countCompletedNonLaunchSteps(Course $course, Authenticatable $user): int
    {
        $launchStep = $course->launchStep();
        if ($launchStep === null) {
            return 0;
        }

        $stepIds = $this->eligibleStepsForBulkComplete($course)
            ->reject(fn (Step $step): bool => $step->is($launchStep))
            ->pluck('id');

        if ($stepIds->isEmpty()) {
            return 0;
        }

        return StepUser::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->whereIn('step_id', $stepIds)
            ->whereNotNull('completed_at')
            ->count();
    }

    private function shouldStoreLessonStatus(?string $current, string $incoming): bool
    {
        $currentStatus = mb_strtolower((string) $current);
        $incomingStatus = mb_strtolower($incoming);

        if (
            in_array($currentStatus, ['completed', 'passed'], true)
            && ! in_array($incomingStatus, ['completed', 'passed'], true)
        ) {
            return false;
        }

        return true;
    }

    /**
     * @param  array{lesson_status?: string|null, lesson_location?: string|null, suspend_data?: string|null, score?: string|null, exit?: string|null}  $payload
     */
    private function persistRuntime(Course $course, Authenticatable $user, array $payload): void
    {
        $runtime = ScormRuntime::query()->firstOrNew([
            'course_id' => $course->id,
            'user_id' => $user->getAuthIdentifier(),
        ]);

        $dirty = false;

        $status = $payload['lesson_status'] ?? null;
        if (is_string($status) && $status !== '' && $this->shouldStoreLessonStatus($runtime->lesson_status, $status)) {
            $runtime->lesson_status = $status;
            $dirty = true;
        }

        foreach ([
            'lesson_location' => 'lesson_location',
            'suspend_data' => 'suspend_data',
            'score' => 'score',
            'exit' => 'exit_mode',
        ] as $payloadKey => $column) {
            $value = $payload[$payloadKey] ?? null;

            if (! is_string($value) || $value === '') {
                continue;
            }

            $runtime->setAttribute($column, $value);
            $dirty = true;
        }

        if ($dirty) {
            $runtime->save();
        }
    }

    /**
     * False until the lms_scorm_runtimes migration has run.
     * Launch, commit, and course progress all skip the table in that window.
     */
    public function scormRuntimeTableExists(): bool
    {
        $cached = Cache::get(self::SCORM_RUNTIME_TABLE_CACHE_KEY);

        if (is_bool($cached)) {
            return $cached;
        }

        $exists = Schema::hasTable('lms_scorm_runtimes');

        if ($exists) {
            Cache::forever(self::SCORM_RUNTIME_TABLE_CACHE_KEY, true);
        } else {
            Cache::put(self::SCORM_RUNTIME_TABLE_CACHE_KEY, false, now()->addMinute());
        }

        return $exists;
    }

    /**
     * @return array<string, string>
     */
    private function freshCmiStore(): array
    {
        return [
            'cmi.core.lesson_status' => 'not attempted',
            'cmi.core.lesson_location' => '',
            'cmi.suspend_data' => '',
            'cmi.core.score.raw' => '',
            'cmi.core.exit' => '',
            'cmi.core.entry' => 'ab-initio',
        ];
    }

    private function scormStudentName(Authenticatable $user): string
    {
        if (! method_exists($user, 'getAttribute')) {
            return '';
        }

        $lastName = $user->getAttribute('last_name');
        $firstName = $user->getAttribute('first_name');

        if (is_string($lastName) && $lastName !== '' && is_string($firstName) && $firstName !== '') {
            return $lastName.', '.$firstName;
        }

        $name = $user->getAttribute('name');

        return is_string($name) ? $name : '';
    }

    private function playerProgressCacheKey(Course $course, Authenticatable $user): string
    {
        return 'lms_player_progress_'.$course->id.'_'.$user->getAuthIdentifier();
    }

    /**
     * @return Collection<int, Step>
     */
    private function orderedSteps(Course $course): Collection
    {
        $course->loadMissing(['lessons.steps']);

        return $course->lessons
            ->sortBy('order')
            ->flatMap(fn ($lesson) => $lesson->steps->sortBy('order'))
            ->values();
    }

    /**
     * @return Collection<int, Step>
     */
    private function orderedEligibleSteps(Course $course): Collection
    {
        return $this->orderedSteps($course)
            ->filter(fn (Step $step): bool => $step->material_type !== 'test')
            ->values();
    }

    private function completeStepsUpTo(Course $course, Authenticatable $user, Step $targetStep): void
    {
        // Include tests in iteration so a test target still stops the cascade.
        foreach ($this->orderedSteps($course) as $step) {
            if ($step->material_type !== 'test') {
                $step->complete($user);
            }

            if ($step->is($targetStep)) {
                break;
            }
        }
    }

    private function findStepByPlayerReference(Course $course, string $location): ?Step
    {
        $location = trim($location);
        if ($location === '') {
            return null;
        }

        $steps = $this->orderedSteps($course);
        $locationSegment = $this->extractPlayerSlideSegment($location);

        $exact = $steps->first(fn (Step $step): bool => $step->player_slide_id === $location);
        if ($exact instanceof Step) {
            return $exact;
        }

        if ($locationSegment !== null) {
            $segmentMatch = $steps->first(
                fn (Step $step): bool => $step->player_slide_id === $locationSegment,
            );
            if ($segmentMatch instanceof Step) {
                return $segmentMatch;
            }
        }

        // Prefer the furthest course-ordered match when multiple player_slide_id values
        // fuzzy-match the same location (e.g. prefix overlaps like "mod" vs "mod-two").
        $furthestMatch = null;

        foreach ($steps as $step) {
            if ($step->player_slide_id === null || $step->player_slide_id === '') {
                continue;
            }

            if (
                str_contains($location, $step->player_slide_id)
                || str_contains($step->player_slide_id, $location)
            ) {
                $furthestMatch = $step;
            }
        }

        return $furthestMatch instanceof Step ? $furthestMatch : null;
    }

    private function extractPlayerSlideSegment(string $location): ?string
    {
        if (! str_contains($location, '_player.') && ! str_contains($location, '.')) {
            return null;
        }

        $parts = explode('.', $location);
        $last = end($parts);

        return $last !== '' ? $last : null;
    }
}
