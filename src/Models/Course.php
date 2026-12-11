<?php

declare(strict_types=1);

namespace Tapp\FilamentLms\Models;

use Carbon\Carbon;
use DateTimeInterface;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Tapp\FilamentFormBuilder\Models\FilamentFormUser;
use Tapp\FilamentLms\Contracts\FilamentLmsUserInterface;
use Tapp\FilamentLms\Database\Factories\CourseFactory;
use Tapp\FilamentLms\Enums\CompletionMode;
use Tapp\FilamentLms\Events\CourseCompleted as CourseCompletedEvent;
use Tapp\FilamentLms\Models\Traits\BelongsToTenant;
use Tapp\FilamentLms\Pages\CourseCompleted;
use Tapp\FilamentLms\Pages\Dashboard;
use Tapp\FilamentLms\Pages\Step as StepPage;
use Tapp\FilamentLms\Services\CourseAssignmentNotifier;
use Tapp\FilamentLms\Services\CourseEvaluationService;
use Tapp\FilamentLms\Services\ScormProgressService;
use Tapp\FilamentLms\Support\CertificateBuilder;
use Tapp\FilamentLms\Support\RiseSuspendData;
use Tapp\FilamentLms\Traits\HasMediaUrl;
use Tapp\FilamentLms\UserGroups\CourseAccessResolver;

/**
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string $external_id
 * @property string|null $image
 * @property int|null $certificate_template_id
 * @property string|null $description
 * @property int|null $required_test_percentage
 * @property bool $is_private
 * @property bool $embedded_player
 * @property CompletionMode|string $completion_mode
 * @property int|null $evaluation_course_id
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Course|null $evaluationCourse
 * @property-read \Illuminate\Database\Eloquent\Collection|Lesson[] $lessons
 * @property-read \Illuminate\Database\Eloquent\Collection|Step[] $steps
 */
final class Course extends Model implements HasMedia
{
    use BelongsToTenant;
    use HasFactory;
    use HasMediaUrl;
    use InteractsWithMedia;

    protected $guarded = [];

    protected $table = 'lms_courses';

    protected $casts = [
        'is_private' => 'boolean',
        'embedded_player' => 'boolean',
        'completion_mode' => CompletionMode::class,
    ];

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('courses')
            ->singleFile();
    }

    /**
     * Scope a query to only include visible courses.
     */
    public function scopeVisible(Builder $query): void
    {
        $query->whereHas('steps')->where('is_private', false);
    }

    /**
     * Scope a query to only include courses accessible to a specific user.
     */
    public function scopeAccessibleTo(Builder $query, $user): void
    {
        app(CourseAccessResolver::class)->scopeAccessibleTo($query, $user);
    }

    /**
     * Courses assigned to the user via lms_course_user and/or active user-group membership.
     */
    public function scopeAssignedToUser(Builder $query, $user): void
    {
        app(CourseAccessResolver::class)->scopeAssignedToUser($query, $user);
    }

    /**
     * @return BelongsTo<Course, $this>
     */
    public function evaluationCourse(): BelongsTo
    {
        return $this->belongsTo(self::class, 'evaluation_course_id');
    }

    public function certificateTemplate(): BelongsTo
    {
        return $this->belongsTo(CertificateBuilder::TEMPLATE_MODEL, 'certificate_template_id');
    }

    public function hasEvaluation(): bool
    {
        return app(CourseEvaluationService::class)->hasEvaluation($this);
    }

    public function isEvaluationCourse(): bool
    {
        return app(CourseEvaluationService::class)->isEvaluationCourse($this);
    }

    public function evaluationCompletedByUser(int|string $userId): bool
    {
        return app(CourseEvaluationService::class)->evaluationCompletedByUser($this, $userId);
    }

    public function ensureEvaluationAssigned(int|string $userId): void
    {
        app(CourseEvaluationService::class)->ensureEvaluationAssigned($this, $userId);
    }

    public function evaluationSubmissionUrl(): ?string
    {
        return app(CourseEvaluationService::class)->evaluationUrlForPrimaryCourse($this);
    }

    /**
     * @return HasMany<Lesson, $this>
     */
    public function lessons(): HasMany
    {
        $lessons = $this->hasMany(Lesson::class);

        $lessons->ordered();

        return $lessons;
    }

    public function isEmbeddedPlayer(): bool
    {
        return (bool) $this->embedded_player;
    }

    public function completionMode(): CompletionMode
    {
        $mode = $this->completion_mode;

        return $mode instanceof CompletionMode
            ? $mode
            : CompletionMode::tryFrom((string) $mode) ?? CompletionMode::Native;
    }

    public function launchStep(): ?Step
    {
        $this->loadMissing(['lessons.steps']);

        foreach ($this->lessons->sortBy('order') as $lesson) {
            foreach ($lesson->steps->sortBy('order') as $step) {
                if ($step->material_type !== 'document') {
                    continue;
                }

                $material = $step->material;
                if ($material instanceof Document && $material->hasScormPackage()) {
                    return $step;
                }
            }
        }

        foreach ($this->lessons->sortBy('order') as $lesson) {
            $step = $lesson->steps->sortBy('order')->first();

            if ($step instanceof Step) {
                return $step;
            }
        }

        return null;
    }

    public function linkToCurrentStep(?int $evaluationPrimaryCourseId = null): string
    {
        $evaluationPrimaryCourseId = $this->resolveEvaluationPrimaryCourseIdForCurrentUser($evaluationPrimaryCourseId);

        if ($this->isEmbeddedPlayer()) {
            $launchStep = $this->launchStep();

            return $launchStep !== null
                ? StepPage::getUrlForStep($launchStep)
                : Dashboard::getUrl();
        }

        // Get all steps in order
        $allSteps = $this->steps()->ordered()->get();

        // If course has no steps, return dashboard URL
        if ($allSteps->isEmpty()) {
            return Dashboard::getUrl();
        }

        // Get all completed steps for this user
        $user = Auth::user();

        if (! $user instanceof Authenticatable) {
            return Dashboard::getUrl();
        }

        $completedStepIds = $this->completedStepIdsForUser($allSteps, $user->id, $evaluationPrimaryCourseId);

        // Find the first step that hasn't been completed
        $firstIncompleteStep = $allSteps->first(function ($step) use ($completedStepIds) {
            // @phpstan-ignore-next-line
            $user = Auth::user();
            if (! $user instanceof FilamentLmsUserInterface) {
                return false;
            }

            return ! $completedStepIds->contains($step->id) && $user->canAccessStep($step);
        });

        // If no incomplete step is available, check if course is complete
        if (! $firstIncompleteStep) {
            // @phpstan-ignore-next-line
            if ($completedStepIds->count() === $allSteps->count()) {
                return $this->certificateUrl();
            }
            // If course is not complete but no step is available, find the first incomplete step
            $firstIncompleteStep = $allSteps->first(function ($step) use ($completedStepIds) {
                return ! $completedStepIds->contains($step->id);
            });
        }

        return $firstIncompleteStep
            ? StepPage::getUrlForStep($firstIncompleteStep, $evaluationPrimaryCourseId !== null
                ? ['primaryCourse' => $evaluationPrimaryCourseId]
                : [])
            : Dashboard::getUrl();
    }

    public function currentStep(?Authenticatable $user = null, ?int $evaluationPrimaryCourseId = null): ?Step
    {
        $user = $user ?: Auth::user();
        if (! $user) {
            return null;
        }
        $allSteps = $this->steps;

        // Get all completed steps for this user
        $completedStepIds = $this->completedStepIdsForUser($allSteps, $user->id, $evaluationPrimaryCourseId);

        // Find the first step that hasn't been completed
        $firstIncompleteStep = $allSteps->first(function ($step) use ($completedStepIds) {
            return ! $completedStepIds->contains($step->id);
        });

        return $firstIncompleteStep ?: $allSteps->first();
    }

    public function firstStep(): ?Step
    {
        $firstLesson = $this->lessons()->first();

        return $firstLesson?->steps()->with('lesson')->first();
    }

    public function steps(): HasManyThrough
    {
        return $this->hasManyThrough(Step::class, Lesson::class)
            ->select('lms_steps.*')
            ->orderBy('lms_steps.order');
    }

    public function startedByUserAt($userId): ?string
    {
        return StepUser::whereIn('step_id', $this->steps()->pluck('lms_steps.id'))
            ->where('user_id', $userId)
            ->min('created_at');
    }

    /**
     * When the user completed this course (all steps + passing grade if required).
     * Stored on lms_course_user.completed_at; set when they first qualify (including after retakes).
     */
    public function completedByUserAt($userId): ?string
    {
        if (
            Auth::check()
            && $this->relationLoaded('authEnrollment')
            && (string) $userId === (string) Auth::id()
        ) {
            $first = $this->authEnrollment->first();
            $pivot = $first ? $first->getRelationValue('pivot') : null;

            return $this->formatPivotCompletedAt($pivot instanceof Pivot ? $pivot : null);
        }

        $attached = $this->users()->where('user_id', $userId)->first();
        $pivot = $attached ? $attached->getRelationValue('pivot') : null;

        return $this->formatPivotCompletedAt($pivot instanceof Pivot ? $pivot : null);
    }

    public function hasScormPackage(): bool
    {
        return $this->scormPackageDocumentsQuery()->exists();
    }

    public function currentPackageVersion(): ?int
    {
        $version = $this->scormPackageDocumentsQuery()->max('package_version');

        return $version === null ? null : (int) $version;
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, Document>
     */
    public function scormPackageDocuments(): \Illuminate\Database\Eloquent\Collection
    {
        return $this->scormPackageDocumentsQuery()->get();
    }

    /**
     * @param  Builder<Course>  $query
     * @return Builder<Course>
     */
    public function scopeWithCurrentPackageVersion(Builder $query): Builder
    {
        return self::selectCurrentPackageVersion($query);
    }

    /**
     * @template TQueryModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TQueryModel>  $query
     * @return Builder<TQueryModel>
     */
    public static function selectCurrentPackageVersion(Builder $query): Builder
    {
        $columns = $query->getQuery()->columns;

        if ($columns === null || $columns === ['*']) {
            $query->select($query->getModel()->getTable().'.*');
        }

        return $query->addSelect([
            'current_package_version' => Document::query()
                ->selectRaw('max(lms_documents.package_version)')
                ->join('lms_steps', function ($join): void {
                    $join->on('lms_steps.material_id', '=', 'lms_documents.id')
                        ->where('lms_steps.material_type', 'document')
                        ->whereNull('lms_steps.deleted_at');
                })
                ->join('lms_lessons', function ($join): void {
                    $join->on('lms_lessons.id', '=', 'lms_steps.lesson_id')
                        ->whereNull('lms_lessons.deleted_at');
                })
                ->whereColumn('lms_lessons.course_id', 'lms_courses.id')
                ->whereNotNull('lms_documents.package_path')
                ->where('lms_documents.package_path', '!=', ''),
        ]);
    }

    /**
     * @return Builder<Document>
     */
    private function scormPackageDocumentsQuery(): Builder
    {
        return Document::query()
            ->whereNotNull('package_path')
            ->where('package_path', '!=', '')
            ->whereIn('lms_documents.id', function ($query): void {
                $query->select('lms_steps.material_id')
                    ->from('lms_steps')
                    ->join('lms_lessons', 'lms_lessons.id', '=', 'lms_steps.lesson_id')
                    ->where('lms_lessons.course_id', $this->getKey())
                    ->where('lms_steps.material_type', 'document')
                    ->whereNull('lms_steps.deleted_at')
                    ->whereNull('lms_lessons.deleted_at');
            });
    }

    /**
     * Set course completed_at for the user on the pivot when they have completed all steps
     * and (if required) met the test percentage. Called after any step completion so that
     * retaking a test and passing will set completed_at.
     */
    public function maybeSetCompletedAtForUser(int|string $userId): void
    {
        $enrolledUser = $this->users()->where('user_id', $userId)->first();
        $pivot = $enrolledUser?->getRelationValue('pivot');
        $existing = $pivot instanceof Pivot ? $pivot->getAttribute('completed_at') : null;
        $evaluationService = app(CourseEvaluationService::class);

        if ($existing !== null) {
            if ($evaluationService->isEvaluationCourse($this)) {
                $evaluationService->finalizePrimaryCoursesAfterEvaluation($this, $userId);
            }

            return;
        }

        if ($evaluationService->isEvaluationCourse($this)) {
            $evaluationService->finalizePrimaryCoursesAfterEvaluation($this, $userId);

            if ($evaluationService->completedPrimaryCourseForEvaluation($this, $userId) === null) {
                return;
            }
        } elseif (! $evaluationService->courseMeetsCompletionRequirements($this, $userId)) {
            return;
        }

        if ($evaluationService->hasEvaluation($this)) {
            $this->ensureEvaluationAssigned($userId);

            if (! $this->evaluationCompletedByUser($userId)) {
                return;
            }
        }

        $completedAt = now();
        $completionAttributes = ['completed_at' => $completedAt];
        $packageVersion = $this->currentPackageVersion();

        if ($packageVersion !== null) {
            $completionAttributes['completed_package_version'] = $packageVersion;
        }

        if ($this->users()->where('user_id', $userId)->exists()) {
            $this->users()->updateExistingPivot($userId, $completionAttributes);
        } else {
            try {
                $this->users()->attach($userId, [
                    ...$completionAttributes,
                    'is_explicitly_assigned' => false,
                ]);
            } catch (UniqueConstraintViolationException) {
                $this->users()->updateExistingPivot($userId, $completionAttributes);
            }
        }

        $completedUser = $this->users()->where('user_id', $userId)->first();

        if ($completedUser !== null) {
            CourseCompletedEvent::dispatch($completedUser, $this);
        }

        if ($evaluationService->isEvaluationCourse($this)) {
            $evaluationService->finalizePrimaryCoursesAfterEvaluation($this, $userId);
        }
    }

    public function getCompletedAtAttribute(): ?string
    {
        if (! Auth::check()) {
            return null;
        }

        return $this->completedByUserAt(Auth::id());
    }

    /**
     * TODO check if progress is already loaded
     * load progress for course and steps
     * make sure steps are in order
     **/
    public function loadProgress()
    {
        $this->load([
            'lessons' => function ($query) {
                $query->orderBy('order');
            },
            'lessons.steps' => function ($query) {
                $query->orderBy('order');
            },
            'lessons.steps.progress',
            // TODO is loading material here necessary?
            // 'lessons.steps.material',
        ]);
    }

    public function getCompletionPercentageAttribute()
    {
        if (! Auth::check()) {
            return 0;
        }

        $evaluationPrimaryCourseId = app(CourseEvaluationService::class)->evaluationPrimaryCourseIdFromRequest();

        return $this->getCompletionPercentageForUser(
            Auth::id(),
            $this->resolveEvaluationPrimaryCourseIdForCurrentUser($evaluationPrimaryCourseId),
        );
    }

    public function getCompletionPercentageForUser($userId, ?int $evaluationPrimaryCourseId = null): float
    {
        if (
            $this->isEmbeddedPlayer()
            && $this->completionMode() === CompletionMode::Scorm12
            && $evaluationPrimaryCourseId === null
        ) {
            return $this->getEmbeddedPlayerCompletionPercentageForUser($userId);
        }

        // Use eager-loaded steps when available to avoid N+1 queries on dashboard
        $steps = $this->relationLoaded('steps') ? $this->steps : $this->steps()->get();

        if ($steps->isEmpty()) {
            return 0;
        }

        // When steps have eager-loaded progress (e.g. from dashboard), use it directly
        // Only safe when $userId matches the authenticated user, since progress is scoped to Auth::id()
        if (
            Auth::check()
            && (string) $userId === (string) Auth::id()
            && $evaluationPrimaryCourseId === null
            && $steps->first()->relationLoaded('progress')
        ) {
            $completedCount = $steps->filter(fn (Step $step) => $step->progress?->completed_at !== null)->count();

            return $completedCount / $steps->count() * 100;
        }

        // Fallback: query for completed steps
        $completedStepUsers = $this->completedStepIdsForUser($steps, $userId, $evaluationPrimaryCourseId);

        return $completedStepUsers->count() / $steps->count() * 100;
    }

    private function getEmbeddedPlayerCompletionPercentageForUser(int|string $userId): float
    {
        $lessons = $this->relationLoaded('lessons')
            ? $this->lessons
            : $this->lessons()->with('steps')->get();

        // Each lesson contributes its last non-test step (the SCORM module), and every
        // test step is its own unit so progress stays below 100% until the test is passed.
        /** @var list<array{id: int|string, test: bool}> $units */
        $units = [];

        foreach ($lessons as $lesson) {
            $steps = $lesson->relationLoaded('steps')
                ? $lesson->steps
                : $lesson->steps()->get();

            $lastContentStep = $steps
                ->filter(fn (Step $step): bool => $step->material_type !== 'test')
                ->sortBy('order')
                ->last();

            if ($lastContentStep instanceof Step) {
                $units[] = ['id' => $lastContentStep->id, 'test' => false];
            }

            foreach ($steps as $step) {
                if ($step->material_type === 'test') {
                    $units[] = ['id' => $step->id, 'test' => true];
                }
            }
        }

        if ($units === []) {
            return 0;
        }

        $completedIds = StepUser::query()
            ->where('user_id', $userId)
            ->whereIn('step_id', array_column($units, 'id'))
            ->whereNotNull('completed_at')
            ->pluck('step_id');

        $packageFraction = $this->embeddedScormPackageFraction($userId);
        $earned = 0.0;

        foreach ($units as $unit) {
            if ($completedIds->contains($unit['id'])) {
                $earned += 1;

                continue;
            }

            if (! $unit['test']) {
                $earned += $packageFraction;
            }
        }

        return ($earned / count($units)) * 100;
    }

    /**
     * Fraction (0–1) of the embedded SCORM package the learner has finished.
     * Rise reports this inside suspend_data as progress.p, progress.percentComplete,
     * or the per-lesson percent at progress.lessons[index].p.
     * A passed or completed status counts as the whole package.
     */
    private function embeddedScormPackageFraction(int|string $userId): float
    {
        if (! app(ScormProgressService::class)->scormRuntimeTableExists()) {
            return 0;
        }

        $runtime = ScormRuntime::query()
            ->where('course_id', $this->id)
            ->where('user_id', $userId)
            ->first();

        if (! $runtime instanceof ScormRuntime) {
            return 0;
        }

        $status = mb_strtolower((string) $runtime->lesson_status);

        if (in_array($status, ['completed', 'passed'], true)) {
            return 1;
        }

        $percent = RiseSuspendData::progressPercent(
            $runtime->suspend_data,
            $this->riseTrackedLessonCount(),
        );

        if ($percent === null) {
            return 0;
        }

        return $percent / 100;
    }

    /**
     * True when the bookmark has finished every block, slide, and quiz in the package.
     * Rise can leave the SCORM status incomplete on the last screen, because its
     * finish call only runs when the displayed percent changes.
     */
    public function embeddedRiseContentIsComplete(?string $suspendData): bool
    {
        $lessonCount = $this->riseTrackedLessonCount();

        if ($lessonCount === null || $lessonCount < 1) {
            return false;
        }

        $completed = RiseSuspendData::completedLessonCount($suspendData);

        return $completed !== null && $completed >= $lessonCount;
    }

    /**
     * Block, slide, and quiz lessons in the embedded Rise package.
     * Cached for the request so course cards do not re-read the package.
     */
    private function riseTrackedLessonCount(): ?int
    {
        $step = $this->launchStep();
        $document = $step?->material;

        if (! $document instanceof Document) {
            return null;
        }

        $root = $document->scormPackageRoot();

        if ($root === null) {
            return null;
        }

        $runtimeData = $root.'/scormcontent/runtime-data.js';

        if (! is_file($runtimeData)) {
            return null;
        }

        static $counts = [];
        $key = $runtimeData.'|'.filemtime($runtimeData);

        if (! array_key_exists($key, $counts)) {
            $contents = file_get_contents($runtimeData);
            $counts[$key] = is_string($contents)
                ? RiseSuspendData::trackedLessonCountFromRuntimeData($contents)
                : null;
        }

        return $counts[$key];
    }

    /**
     * First test step, in course order, that the user has not passed.
     */
    public function pendingTestStepFor(Authenticatable $user): ?Step
    {
        $testSteps = $this->getOrderedTestSteps();

        if ($testSteps->isEmpty()) {
            return null;
        }

        $completedStepIds = StepUser::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->whereIn('step_id', $testSteps->pluck('id'))
            ->whereNotNull('completed_at')
            ->pluck('step_id');

        return $testSteps->first(
            fn (Step $step): bool => ! $completedStepIds->contains($step->id),
        );
    }

    public function certificateUrl(): string
    {
        return CourseCompleted::getUrl([$this->slug]);
    }

    public function getImageUrlAttribute(): ?string
    {
        return $this->getMediaUrl('courses');
    }

    // Add the users() relationship for the pivot table
    public function users(): BelongsToMany
    {
        $userModel = config('filament-lms.user_model');

        return $this->belongsToMany($userModel, 'lms_course_user', 'course_id', 'user_id')
            ->withPivot('completed_at', 'completed_package_version', 'is_explicitly_assigned')
            ->withTimestamps();
    }

    /**
     * Dynamic criteria groups assigned to this course.
     *
     * @return BelongsToMany<UserGroup, $this, CourseUserGroup>
     */
    public function userGroups(): BelongsToMany
    {
        return $this->belongsToMany(UserGroup::class, 'lms_course_user_group', 'course_id', 'user_group_id')
            ->using(CourseUserGroup::class)
            ->withPivot('is_default')
            ->withTimestamps();
    }

    public function defaultUserGroup(): ?UserGroup
    {
        $default = $this->userGroups()
            ->wherePivot('is_default', true)
            ->orderBy('lms_user_groups.name')
            ->first();

        if ($default !== null) {
            return $default;
        }

        return $this->userGroups()
            ->orderBy('lms_user_groups.name')
            ->first();
    }

    public function setDefaultUserGroup(?int $userGroupId): void
    {
        $this->userGroups()->newPivotQuery()->update(['is_default' => false]);

        if ($userGroupId === null) {
            return;
        }

        $this->userGroups()->updateExistingPivot($userGroupId, ['is_default' => true]);
    }

    /**
     * The authenticated user's row on lms_course_user (0 or 1). Eager-load on course lists (e.g. dashboard)
     * so {@see getCompletedAtAttribute} does not run a pivot query per course.
     */
    public function authEnrollment(): BelongsToMany
    {
        $userModel = config('filament-lms.user_model');

        return $this->belongsToMany($userModel, 'lms_course_user', 'course_id', 'user_id')
            ->withPivot('completed_at', 'completed_package_version', 'is_explicitly_assigned')
            ->withTimestamps()
            ->where('lms_course_user.user_id', Auth::id());
    }

    private function formatPivotCompletedAt(?Pivot $pivot): ?string
    {
        if ($pivot === null) {
            return null;
        }

        $at = $pivot->getAttribute('completed_at');

        if ($at === null) {
            return null;
        }

        return $at instanceof DateTimeInterface ? $at->format('Y-m-d H:i:s') : (string) $at;
    }

    public function courseCreditCategories(): HasMany
    {
        return $this->hasMany(CourseCreditCategory::class);
    }

    /**
     * Whether the user may see this course's completion page: they finished every current step,
     * or they already earned completion. Completion is sticky, so steps added after a learner
     * completed the course do not take their completion page or certificate away.
     */
    public function completionPageAvailableForUser(int|string $userId, ?int $evaluationPrimaryCourseId = null): bool
    {
        return $this->completedByUserAt($userId) !== null
            || $this->allStepsCompletedByUser($userId, $evaluationPrimaryCourseId);
    }

    /**
     * Explicitly assign users to this course. Existing rows, including completed rows kept by
     * unassignUsers(), are marked explicit again and keep their completed_at.
     * Dispatches CourseAssigned for users who were not already assigned to this course.
     *
     * @param  array<int, int|string>|int|string  $userIds
     */
    public function assignUsers(array|int|string $userIds): void
    {
        $userIds = array_values((array) $userIds);

        if ($userIds === []) {
            return;
        }

        $notifier = app(CourseAssignmentNotifier::class);
        $newlyAssignedIds = $notifier->newlyAssignedIds($this, $userIds);

        $this->users()->syncWithoutDetaching(
            collect($userIds)->mapWithKeys(fn (int|string $userId): array => [$userId => ['is_explicitly_assigned' => true]])->all()
        );

        $notifier->dispatch($this, $newlyAssignedIds);
    }

    /**
     * Remove users' assignment to this course without destroying completion history.
     * Rows without completed_at are deleted; completed rows are kept with
     * is_explicitly_assigned = false so they no longer grant access to a private course.
     *
     * @param  array<int, int|string>|int|string  $userIds
     */
    public function unassignUsers(array|int|string $userIds): void
    {
        $userIds = array_values((array) $userIds);

        if ($userIds === []) {
            return;
        }

        $relation = $this->users();
        $rows = fn () => DB::table($relation->getTable())
            ->where($relation->getForeignPivotKeyName(), $this->getKey())
            ->whereIn($relation->getRelatedPivotKeyName(), $userIds);

        $rows()->whereNull('completed_at')->delete();

        $rows()
            ->whereNotNull('completed_at')
            ->update(['is_explicitly_assigned' => false, 'updated_at' => now()]);
    }

    /**
     * Check if all steps are completed by the user (regardless of test percentage requirement).
     * This is useful for determining if a user has finished all steps but may not have met the test percentage requirement.
     */
    public function allStepsCompletedByUser(int|string $userId, ?int $evaluationPrimaryCourseId = null): bool
    {
        $steps = $this->steps()->get();

        if ($steps->isEmpty()) {
            return false;
        }

        $completedStepIds = $this->completedStepIdsForUser($steps, $userId, $evaluationPrimaryCourseId);

        return $completedStepIds->count() === $steps->count();
    }

    /**
     * Check if a user can access this course based on private status and user assignments.
     */
    public function canBeAccessedBy($user): bool
    {
        return app(CourseAccessResolver::class)->canAccess($this, $user);
    }

    /**
     * Overall test percentage for the user across all test steps in this course (0–100).
     * Steps with no entry or grading errors count as 0. Returns 0 if there are no test steps.
     */
    public function getOverallTestPercentageForUser(int|string $userId): float
    {
        $testSteps = $this->getOrderedTestSteps();

        if ($testSteps->isEmpty()) {
            return 0.0;
        }

        $sum = 0.0;
        foreach ($testSteps as $step) {
            $sum += $this->getTestStepPercentageForUser($step, $userId);
        }

        return round($sum / $testSteps->count(), 2);
    }

    /**
     * First test step (in course order) where the user scored below 100%, or null if all are 100%.
     */
    public function getFirstTestStepBelowPerfectForUser(int|string $userId): ?Step
    {
        $testSteps = $this->getOrderedTestSteps();

        foreach ($testSteps as $step) {
            $pct = $this->getTestStepPercentageForUser($step, $userId);
            if ($pct < 100) {
                return $step;
            }
        }

        return null;
    }

    /**
     * URL to the first test step below 100% for the user, or the dashboard URL if none.
     */
    public function getUrlToFirstTestStepBelowPerfectForUser(int|string $userId): string
    {
        $step = $this->getFirstTestStepBelowPerfectForUser($userId);

        return $step ? StepPage::getUrlForStep($step) : Dashboard::getUrl();
    }

    /**
     * Get all test steps for this course in lesson/step order.
     *
     * @return Collection<int, Step>
     */
    public function getOrderedTestSteps(): Collection
    {
        return $this->lessons()
            ->with(['steps' => fn ($q) => $q->where('material_type', 'test')->orderBy('order')])
            ->orderBy('order')
            ->get()
            ->pluck('steps')
            ->flatten();
    }

    protected static function newFactory()
    {
        return CourseFactory::new();
    }

    /**
     * Get the percentage score for a single test step for a user (0–100), or 0 if no entry or on error.
     */
    protected function getTestStepPercentageForUser(Step $step, int|string $userId): float
    {
        $step->load('material');
        $test = $step->material;

        if (! $test instanceof Test) {
            return 0.0;
        }

        $entry = FilamentFormUser::where('filament_form_id', $test->filament_form_id)
            ->where('user_id', $userId)
            ->when($test->filament_form_user_id, fn ($q) => $q->where('id', '!=', $test->filament_form_user_id))
            ->first();

        if (! $entry) {
            return 0.0;
        }

        $grade = $test->gradeEntry($entry);

        if ($grade instanceof Exception) {
            return 0.0;
        }

        return (float) $grade;
    }

    /**
     * @param  Collection<int, Step>  $steps
     * @return Collection<int, int>
     */
    private function completedStepIdsForUser(Collection $steps, int|string $userId, ?int $evaluationPrimaryCourseId = null): Collection
    {
        return StepUser::whereIn('step_id', $steps->pluck('id'))
            ->where('user_id', $userId)
            ->when(
                $evaluationPrimaryCourseId !== null,
                fn ($query) => $query->where('evaluation_primary_course_id', $evaluationPrimaryCourseId),
                fn ($query) => $query->whereNull('evaluation_primary_course_id'),
            )
            ->whereNotNull('completed_at')
            ->pluck('step_id')
            ->unique()
            ->values();
    }

    private function resolveEvaluationPrimaryCourseIdForCurrentUser(?int $evaluationPrimaryCourseId): ?int
    {
        if (! $this->isEvaluationCourse() || ! Auth::check()) {
            return null;
        }

        if ($evaluationPrimaryCourseId !== null) {
            return $evaluationPrimaryCourseId;
        }

        $user = Auth::user();

        if (! $user instanceof Authenticatable || (method_exists($user, 'isLmsAdmin') && $user->isLmsAdmin())) {
            return null;
        }

        $evaluationService = app(CourseEvaluationService::class);
        $primaryCourse = $evaluationService->activePrimaryCourseForEvaluation($this, $user);

        if ($primaryCourse === null || $evaluationService->evaluationCompletedByUser($primaryCourse, $user->id)) {
            return null;
        }

        return $primaryCourse->id;
    }
}
