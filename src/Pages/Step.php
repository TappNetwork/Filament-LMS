<?php

namespace Tapp\FilamentLms\Pages;

use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Notifications\Notification;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use LogicException;
use Tapp\FilamentLms\Concerns\CourseLayout;
use Tapp\FilamentLms\Contracts\FilamentLmsUserInterface;
use Tapp\FilamentLms\Enums\CompletionMode;
use Tapp\FilamentLms\Enums\CourseContext;
use Tapp\FilamentLms\Models\Course;
use Tapp\FilamentLms\Models\Lesson;
use Tapp\FilamentLms\Models\Step as StepModel;
use Tapp\FilamentLms\Services\CourseEvaluationService;
use Tapp\FilamentLms\Services\ScormProgressService;
use Tapp\FilamentLms\Support\CourseStepNavigation;
use Tapp\FilamentLms\Traits\FilamentLmsUser;

class Step extends Page
{
    use CourseLayout;

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament-lms::pages.step';

    protected static ?string $slug = 'courses/{courseSlug}/{lessonSlug}/{stepSlug}';

    public Course $course;

    public Lesson $lesson;

    public StepModel $step;

    public ?int $evaluationPrimaryCourseId = null;

    #[Locked]
    public bool $riseLessonsReady = false;

    /**
     * @return array<NavigationGroup | NavigationItem>
     */
    public function getSubNavigation(): array
    {
        if (! CourseContext::fromConfig()->usesSubNavigation()) {
            return [];
        }

        return CourseStepNavigation::groupsForCourse($this->course);
    }

    public static function getSubNavigationPosition(): SubNavigationPosition
    {
        if (CourseContext::fromConfig()->usesSubNavigation()) {
            return SubNavigationPosition::Start;
        }

        return Filament::getSubNavigationPosition();
    }

    public function mount($courseSlug, $lessonSlug, $stepSlug)
    {
        $this->course = $this->courseForSlug((string) $courseSlug);
        $this->course->loadProgress();
        $this->assignLessonAndStep((string) $lessonSlug, (string) $stepSlug);

        if ($this->course->isEmbeddedPlayer() && $this->step->material_type !== 'test') {
            $launchStep = $this->course->launchStep();
            if ($launchStep !== null && ! $launchStep->is($this->step)) {
                return redirect()->to(static::getUrlForStep($launchStep));
            }
        }
        // @phpstan-ignore-next-line
        $this->heading = $this->step->name;

        // @phpstan-ignore-next-line
        $user = Auth::user();
        if ($user === null) {
            abort(403);
        }

        if (! $user instanceof FilamentLmsUserInterface) {
            // Fail loudly: redirecting here would send the user back to this same
            // step (linkToCurrentStep()) and cause an infinite redirect loop.
            throw new LogicException(sprintf(
                'The authenticated user model [%s] must implement [%s] (and use the [%s] trait) to access Filament LMS steps.',
                $user::class,
                FilamentLmsUserInterface::class,
                FilamentLmsUser::class,
            ));
        }

        $evaluationService = app(CourseEvaluationService::class);
        $isLmsAdmin = method_exists($user, 'isLmsAdmin') && $user->isLmsAdmin();
        $requestedPrimaryCourseId = request()->query('primaryCourse');
        $hasRequestedPrimaryCourse = is_numeric($requestedPrimaryCourseId);

        // Admins may open an evaluation course with no primary course to preview it.
        // A primaryCourse query is the learner flow (Complete Evaluation), including
        // for admins, and completion has to stay scoped to that training course.
        if ($evaluationService->isEvaluationCourse($this->course) && (! $isLmsAdmin || $hasRequestedPrimaryCourse)) {
            $primaryCourse = $evaluationService->activePrimaryCourseForEvaluation(
                $this->course,
                $user,
                $hasRequestedPrimaryCourse ? (int) $requestedPrimaryCourseId : null,
            );

            if ($primaryCourse === null) {
                if (! $isLmsAdmin) {
                    return redirect()->to(Dashboard::getUrl());
                }

                // An admin only reaches here with a primaryCourse query, and that
                // course was not kept. Drop the param and reload progress so
                // lookups do not stay scoped while the form is saved unscoped.
                request()->query->remove('primaryCourse');
                $this->course->loadProgress();
                $this->assignLessonAndStep((string) $lessonSlug, (string) $stepSlug);
            } else {
                $this->evaluationPrimaryCourseId = $primaryCourse->id;

                // Keep progress lookups, completion percentages, and navigation links in sync
                // with the primary course resolved above, even when it wasn't in the query string.
                request()->query->set('primaryCourse', (string) $primaryCourse->id);

                // Complete Evaluation passes primaryCourse. An inferred course must not
                // adopt an unscoped submission: one evaluation can be shared by several
                // training courses, and a finished submission would redirect to that
                // course's certificate.
                if ($hasRequestedPrimaryCourse) {
                    $claimedUnscopedEvaluation = $evaluationService->claimUnscopedEvaluationForPrimary(
                        $this->course,
                        $primaryCourse->id,
                        $user->id,
                    );

                    if (
                        $claimedUnscopedEvaluation
                        && $evaluationService->evaluationCompletedByUser($primaryCourse, $user->id)
                    ) {
                        return redirect()->to(CourseCompleted::getUrl([$primaryCourse->slug]));
                    }
                }

                if (! $evaluationService->evaluationStepAvailableForPrimary($this->step, $user->id, $primaryCourse->id)) {
                    $currentStepUrl = $evaluationService->evaluationUrlForPrimaryCourse($primaryCourse);

                    return redirect()->to($currentStepUrl ?? Dashboard::getUrl());
                }
            }
        }

        $isPrimaryScopedEvaluation = $this->evaluationPrimaryCourseId !== null;
        $stepUrlParameters = $isPrimaryScopedEvaluation
            ? ['primaryCourse' => $this->evaluationPrimaryCourseId]
            : [];
        $canAccess = $isPrimaryScopedEvaluation || $user->canAccessStep($this->step);
        $currentStepUrl = $this->evaluationPrimaryCourseId !== null
            ? app(CourseEvaluationService::class)->evaluationUrlForPrimaryCourse(
                Course::query()->findOrFail($this->evaluationPrimaryCourseId),
            )
            : $this->course->linkToCurrentStep();
        $requestedStepUrl = static::getUrlForStep($this->step, $stepUrlParameters);

        Log::info('Step page access check', [
            'user_id' => $user->id,
            'step_id' => $this->step->id,
            'step_slug' => $stepSlug,
            'can_access' => $canAccess,
            'requested_step_url' => $requestedStepUrl,
            'current_step_url' => $currentStepUrl,
            'step_available' => $canAccess,
        ]);

        if (! $canAccess) {
            // Prevent redirect loop: if we're already being redirected to the same URL, break the loop
            if ($currentStepUrl === $requestedStepUrl) {
                Log::error('Redirect loop detected in Step page', [
                    'user_id' => $user->id,
                    'step_id' => $this->step->id,
                    'url' => $currentStepUrl,
                ]);

                // Redirect to dashboard instead to break the loop
                return redirect()->to(Dashboard::getUrl());
            }

            return redirect()->to($currentStepUrl);
        }

        if ($this->shouldRegisterScormBridge()) {
            $this->riseLessonsReady = app(ScormProgressService::class)
                ->embeddedLessonsReady($this->course, $user);
        }

        $this->registerCourseLayout();
    }

    private function courseForSlug(string $courseSlug): Course
    {
        return Course::query()->where('slug', $courseSlug)->firstOr(fn () => abort(404));
    }

    /**
     * Resolve the lesson and step from progress already loaded on the course.
     * Collection::firstOrFail() throws ItemNotFoundException, which is a 500.
     */
    private function assignLessonAndStep(string $lessonSlug, string $stepSlug): void
    {
        $lesson = $this->course->lessons->firstWhere('slug', $lessonSlug);

        if (! $lesson instanceof Lesson) {
            abort(404);
        }

        $step = $lesson->steps->firstWhere('slug', $stepSlug);

        if (! $step instanceof StepModel) {
            abort(404);
        }

        $this->lesson = $lesson;
        $this->step = $step;
    }

    protected function getHeaderActions(): array
    {
        $actions = [];

        if ($this->usesEmbeddedPlayerChrome()) {
            $user = Auth::user();
            $progressService = app(ScormProgressService::class);
            $evaluationService = app(CourseEvaluationService::class);
            $pendingEvaluation = $user instanceof FilamentLmsUserInterface
                && $evaluationService->hasPendingEvaluationForUser($this->course, $user->id);

            $lessonsFinished = $user instanceof FilamentLmsUserInterface
                && (
                    $this->riseLessonsReady
                    || $progressService->embeddedLessonsReady($this->course, $user)
                );
            $pendingTest = $lessonsFinished
                ? $this->course->pendingTestStepFor($user)
                : null;

            $exitCourse = Action::make('exitCourse')
                ->label(match (true) {
                    $pendingTest !== null => 'Continue to assessment',
                    $pendingEvaluation => 'Complete Evaluation',
                    default => 'Exit Course',
                })
                ->color('gray')
                ->action(fn () => $this->exitCourse());

            $needsCompletionConfirm = $this->shouldRegisterHtml5Bridge()
                && $user !== null
                && ! $progressService->courseCompletedByUser($this->course, $user);

            if ($needsCompletionConfirm) {
                $exitCourse
                    ->requiresConfirmation()
                    ->modalHeading('Exit course')
                    ->modalDescription('Mark this course as complete before returning to your courses?');
            } elseif ($pendingEvaluation) {
                $this->configureEvaluationPromptModal($exitCourse);
            }

            $actions[] = $exitCourse;
        } else {
            $actions[] = Action::make('viewAllCourses')
                ->label('View All Courses')
                ->color('gray')
                ->url(Dashboard::getUrl());
        }

        // Add Edit button for users who can edit the step
        if (Auth::check()) {
            $user = Auth::user();
            // @phpstan-ignore-next-line
            if ($user && method_exists($user, 'canEditStep') && $user->canEditStep($this->step)) {
                $actions[] = Action::make('edit')
                    ->label('Edit')
                    ->color('primary')
                    ->url(route('filament.admin.resources.lms.steps.edit', $this->step))
                    ->icon('heroicon-o-pencil');
            }
        }

        return $actions;
    }

    public function evaluationPromptAction(): Action
    {
        $action = Action::make('evaluationPrompt')
            ->action(fn () => $this->redirectToEvaluation());

        return $this->configureEvaluationPromptModal($action);
    }

    protected function configureEvaluationPromptModal(Action $action): Action
    {
        return $action
            ->requiresConfirmation()
            ->modalIcon('heroicon-o-check-circle')
            ->modalIconColor('success')
            ->modalHeading('Congratulations!')
            ->modalDescription(fn (): string => 'You have completed "'.$this->course->name.'". Please complete the course evaluation before receiving your certificate.')
            ->modalSubmitActionLabel('Complete Evaluation');
    }

    #[On('complete-step')]
    public function complete(bool $completeStep = true)
    {
        if ($completeStep && ! $this->step->completed_at && ! $this->step->testProgressAllowsCompletion()) {
            Notification::make()
                ->warning()
                ->title('You need a higher score before you can continue.')
                ->send();

            return null;
        }

        // Form steps may already complete the model before dispatching this event.
        $nextStep = $completeStep
            ? $this->step->complete(evaluationPrimaryCourseId: $this->evaluationPrimaryCourseId)
            : $this->step->next_step;

        $user = Auth::user();
        if (
            $this->step->last_step
            && $user instanceof FilamentLmsUserInterface
            && app(CourseEvaluationService::class)->hasPendingEvaluationForUser($this->course, $user->id)
        ) {
            $this->course->ensureEvaluationAssigned($user->id);

            return redirect()->to(
                app(CourseEvaluationService::class)->evaluationUrlForPrimaryCourse($this->course) ?? Dashboard::getUrl(),
            );
        }

        if (! $this->step->last_step && $nextStep) {
            return redirect()->to(Step::getUrlForStep($nextStep, $this->evaluationPrimaryCourseId !== null
                ? ['primaryCourse' => $this->evaluationPrimaryCourseId]
                : []));
        }

        if (
            $this->step->last_step
            && $this->course->isEvaluationCourse()
            && $user instanceof FilamentLmsUserInterface
        ) {
            $primaryCourse = app(CourseEvaluationService::class)
                ->completedPrimaryCourseForEvaluation($this->course, $user->id, $this->evaluationPrimaryCourseId);

            if ($primaryCourse !== null) {
                return redirect()->to(CourseCompleted::getUrl([$primaryCourse->slug]));
            }

            return redirect()->to(Dashboard::getUrl());
        }

        return redirect()->to(CourseCompleted::getUrl([$this->course->slug]));
    }

    public static function getUrlForStep(StepModel $step, array $parameters = [])
    {
        $evaluationService = app(CourseEvaluationService::class);
        $evaluationPrimaryCourseId = $evaluationService->evaluationPrimaryCourseIdFromRequest();

        if (
            $evaluationPrimaryCourseId !== null
            && ! array_key_exists('primaryCourse', $parameters)
            && $evaluationService->isEvaluationCourse($step->lesson->course)
        ) {
            $parameters['primaryCourse'] = $evaluationPrimaryCourseId;
        }

        return static::getUrl([
            $step->lesson->course->slug,
            $step->lesson->slug,
            $step->slug,
            ...$parameters,
        ]);
    }

    public function getMaxContentWidth(): Width
    {
        return Width::Full;
    }

    public function exitCourse(): void
    {
        $user = Auth::user();
        if (! $user instanceof FilamentLmsUserInterface) {
            $this->redirect(Dashboard::getUrl());

            return;
        }

        $progressService = app(ScormProgressService::class);

        if (
            $this->course->isEmbeddedPlayer()
            && $this->course->completionMode() === CompletionMode::Html5
            && ! $progressService->courseCompletedByUser($this->course, $user)
        ) {
            $result = $progressService->attemptManualCourseCompletion($this->course, $user);

            if (! $result['ok']) {
                Notification::make()
                    ->title('Cannot mark course complete yet')
                    ->body($result['message'])
                    ->danger()
                    ->send();

                return;
            }
        }

        if ($this->shouldRegisterScormBridge()) {
            $progressService->finishReadyRiseLessons($this->course, $user);
        }

        $this->redirect($this->embeddedCourseExitUrl($user));
    }

    #[On('scorm-lessons-ready')]
    public function scormLessonsReady(): void
    {
        $user = Auth::user();
        if (! $user instanceof FilamentLmsUserInterface) {
            return;
        }

        if (! app(ScormProgressService::class)->embeddedLessonsReady($this->course, $user)) {
            return;
        }

        $this->riseLessonsReady = true;
    }

    #[On('scorm-course-complete')]
    public function scormCourseComplete(): void
    {
        $user = Auth::user();
        if (! $user instanceof FilamentLmsUserInterface) {
            return;
        }

        $progressService = app(ScormProgressService::class);

        if (! $progressService->nonTestContentCompletedByUser($this->course, $user)) {
            return;
        }

        $pendingTestStep = $this->course->pendingTestStepFor($user);

        if ($pendingTestStep !== null) {
            $this->riseLessonsReady = true;

            return;
        }

        $evaluationService = app(CourseEvaluationService::class);

        if ($evaluationService->hasPendingEvaluationForUser($this->course, $user->id)) {
            $this->mountAction('evaluationPrompt');

            return;
        }
    }

    protected function redirectToEvaluation(): void
    {
        $user = Auth::user();
        if (! $user instanceof FilamentLmsUserInterface) {
            $this->redirect(Dashboard::getUrl());

            return;
        }

        $evaluationService = app(CourseEvaluationService::class);
        $this->course->ensureEvaluationAssigned($user->id);

        $evaluationUrl = $evaluationService->evaluationUrlForPrimaryCourse($this->course);

        if ($evaluationUrl !== null) {
            $this->redirect($evaluationUrl);

            return;
        }

        Notification::make()
            ->title('Evaluation is not available yet')
            ->body('The linked evaluation course does not have a form step configured. Please contact your administrator.')
            ->warning()
            ->send();
    }

    protected function embeddedCourseExitUrl(Authenticatable&FilamentLmsUserInterface $user): string
    {
        // A pending evaluation only applies once non-test content is finished.
        // The last lesson stays on screen so it can be read. Continue opens the
        // test after those lessons are finished. Earned completion stays available
        // when steps are added afterwards.
        if (app(ScormProgressService::class)->nonTestContentCompletedByUser($this->course, $user)) {
            $pendingTestStep = $this->course->pendingTestStepFor($user);

            if ($pendingTestStep !== null) {
                return static::getUrlForStep($pendingTestStep);
            }

            $evaluationService = app(CourseEvaluationService::class);

            if ($evaluationService->hasPendingEvaluationForUser($this->course, $user->id)) {
                $this->course->ensureEvaluationAssigned($user->id);

                $evaluationUrl = $evaluationService->evaluationUrlForPrimaryCourse($this->course);

                if ($evaluationUrl !== null) {
                    return $evaluationUrl;
                }

                Notification::make()
                    ->title('Evaluation is not available yet')
                    ->body('The linked evaluation course does not have a form step configured. Please contact your administrator.')
                    ->warning()
                    ->send();

                return Dashboard::getUrl();
            }
        }

        if ($this->course->completionPageAvailableForUser($user->id)) {
            return CourseCompleted::getUrl([$this->course->slug]);
        }

        return Dashboard::getUrl();
    }

    public function usesEmbeddedPlayerChrome(): bool
    {
        return $this->course->isEmbeddedPlayer()
            && $this->step->material_type !== 'test';
    }

    public function shouldRegisterScormBridge(): bool
    {
        return $this->usesEmbeddedPlayerChrome()
            && $this->course->completionMode() === CompletionMode::Scorm12;
    }

    public function shouldRegisterHtml5Bridge(): bool
    {
        return $this->usesEmbeddedPlayerChrome()
            && $this->course->completionMode() === CompletionMode::Html5;
    }
}
