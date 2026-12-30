<?php

namespace Tapp\FilamentLms\Livewire;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Component;
use Tapp\FilamentFormBuilder\Models\FilamentFormUser;
use Tapp\FilamentLms\Models\Step;
use Tapp\FilamentLms\Models\Test;
use Tapp\FilamentLms\Services\TestAttemptHistory;

class TestStep extends Component
{
    public Test $test;

    public Step $step;

    public bool $testCompleted;

    public bool $testPassed = false;

    public ?float $testGrade = null;

    public ?string $gradingNotice = null;

    public ?FilamentFormUser $entry = null;

    protected $listeners = ['entrySaved'];

    public ?int $evaluationPrimaryCourseId = null;

    public function mount($step, ?int $evaluationPrimaryCourseId = null)
    {
        $this->evaluationPrimaryCourseId = $evaluationPrimaryCourseId;
        $this->step = $step;
        $this->step->load(['retryStep.lesson.course', 'lesson.course']);
        $this->test = $step->material;
        $this->testCompleted = (bool) $step->completed_at;

        // Check if user has already taken this test
        $user = Auth::user();
        $this->entry = FilamentFormUser::where('filament_form_id', $this->test->form->id)
            ->where('user_id', $user->id)
            ->first();

        if ($this->entry) {
            $this->checkTestResults();
        }
    }

    public function render()
    {
        $scoreMessage = $this->scoreMessage();
        $requiredTestPercentage = $this->requiredTestPercentage();

        return view('filament-lms::livewire.test-step', [
            'scoreMessage' => $scoreMessage,
            'showScoreActions' => $this->showScoreActions(),
            'showCertificateRequirementNote' => $scoreMessage !== null && ! $this->testPassed,
            'requiredTestPercentage' => $requiredTestPercentage,
            'showOverallRequirementNote' => $requiredTestPercentage !== null && $requiredTestPercentage > 0,
            'showNextButton' => $this->showNextButton(),
            'nextButtonDisabled' => $this->nextButtonDisabled(),
        ]);
    }

    public function entrySaved(FilamentFormUser $entry)
    {
        // Verify the entry belongs to the current user
        if ($entry->getAttribute('user_id') !== Auth::id()) {
            return;
        }

        $this->entry = $entry;
        $this->checkTestResults();

        if ($this->testPassed) {
            $this->testCompleted = true;
            $this->step->complete(evaluationPrimaryCourseId: $this->evaluationPrimaryCourseId);
        } else {
            $this->testCompleted = false;
            $this->revertUnpassedStep();
        }
    }

    public function retakeTest(): void
    {
        if (! $this->entry) {
            return;
        }

        $entry = $this->entry;
        $step = $this->step;
        $test = $this->test;

        DB::transaction(function () use ($entry, $step, $test): void {
            $step->loadMissing(['lesson.course']);

            app(TestAttemptHistory::class)->archiveCurrentSubmission($entry, $step, $test);

            $entry->delete();

            if ($step->completed_at) {
                $step->progress()->delete();
            }

            $course = $step->lesson->course;
            $course->users()->updateExistingPivot(Auth::id(), ['completed_at' => null]);
        });

        $this->entry = null;
        $this->testPassed = false;
        $this->testGrade = null;
        $this->gradingNotice = null;
        $this->testCompleted = false;
        $this->step->unsetRelation('progress');
    }

    private function checkTestResults(): void
    {
        if (! $this->entry) {
            $this->testPassed = false;
            $this->testGrade = null;
            $this->gradingNotice = null;

            return;
        }

        $assessment = $this->test->progressAssessment($this->entry, $this->step);
        $this->testPassed = $assessment['passed'];
        $this->testGrade = $assessment['grade'];
        $this->gradingNotice = $assessment['notice'];
    }

    private function formattedTestGrade(): string
    {
        if ($this->testGrade === null) {
            return '';
        }

        return rtrim(rtrim(number_format($this->testGrade, 2, '.', ''), '0'), '.');
    }

    private function requiredTestPercentage(): ?int
    {
        $percentage = $this->step->lesson->course->required_test_percentage;

        if ($percentage === null) {
            return null;
        }

        return (int) $percentage;
    }

    private function scoreMessage(): ?string
    {
        if ($this->testGrade === null || $this->testGrade >= 100.0 || $this->step->require_perfect_score) {
            return null;
        }

        if ($this->step->completed_at && ! $this->testPassed) {
            return null;
        }

        $requiredPercentage = $this->requiredTestPercentage();

        if ($requiredPercentage === null || $requiredPercentage === 0) {
            return null;
        }

        $grade = $this->formattedTestGrade();

        if ($this->testPassed) {
            return "You scored {$grade}%. You met the {$requiredPercentage}% requirement.";
        }

        $nextAction = $this->step->retryStep
            ? 'Review the material or retake the test.'
            : 'Retake the test.';

        return "You scored {$grade}%. You need at least {$requiredPercentage}% before you can continue. {$nextAction}";
    }

    private function showScoreActions(): bool
    {
        if ($this->entry === null || $this->step->require_perfect_score) {
            return false;
        }

        if ($this->testGrade === null) {
            return ! $this->testPassed;
        }

        if ($this->testGrade < 100.0) {
            return true;
        }

        $requiredPercentage = $this->requiredTestPercentage();

        return $requiredPercentage !== null && $requiredPercentage > 0;
    }

    private function showNextButton(): bool
    {
        if ($this->step->is_optional || $this->entry === null || $this->step->completed_at) {
            return true;
        }

        return $this->testPassed;
    }

    private function nextButtonDisabled(): bool
    {
        if ($this->step->is_optional || $this->step->completed_at) {
            return false;
        }

        return $this->entry === null || ! $this->testPassed;
    }

    private function revertUnpassedStep(): void
    {
        if (! $this->step->completed_at) {
            return;
        }

        $this->step->progress()->delete();
        $this->step->unsetRelation('progress');
    }
}
