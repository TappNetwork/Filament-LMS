<?php

namespace Tapp\FilamentLms\Livewire;

use Illuminate\Support\Facades\Auth;
use Livewire\Component;
use Tapp\FilamentFormBuilder\Models\FilamentFormUser;
use Tapp\FilamentLms\Models\Step;
use Tapp\FilamentLms\Models\Test;

class TestStep extends Component
{
    public Test $test;

    public Step $step;

    public bool $testCompleted;

    public bool $testPassed = false;

    public ?float $testGrade = null;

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

            if (! $this->testPassed) {
                $this->testCompleted = false;
                $this->revertUnpassedStep();
            }
        }
    }

    public function render()
    {
        return view('filament-lms::livewire.test-step');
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

        // Delete the old submission
        $this->entry->delete();

        // Reset entry and completion status
        $this->entry = null;
        $this->testPassed = false;
        $this->testGrade = null;
        $this->testCompleted = false;

        // Reset step completion if it was marked as completed
        if ($this->step->completed_at) {
            $this->step->progress()->delete();
        }

        // Clear course completion so it can be re-evaluated after the retake
        $course = $this->step->lesson->course;
        $course->users()->updateExistingPivot(Auth::id(), ['completed_at' => null]);
    }

    private function checkTestResults(): void
    {
        if (! $this->entry) {
            $this->testPassed = false;
            $this->testGrade = null;

            return;
        }

        $grade = $this->test->gradeEntry($this->entry);

        // Check if grade is an Exception (error)
        if ($grade instanceof \Exception) {
            $this->testPassed = false;
            $this->testGrade = null;

            return;
        }

        $this->testGrade = $grade;
        $this->testPassed = $this->scoreMeetsRequirement($grade);
    }

    public function formattedTestGrade(): string
    {
        if ($this->testGrade === null) {
            return '';
        }

        return rtrim(rtrim(number_format($this->testGrade, 2, '.', ''), '0'), '.');
    }

    public function requiredTestPercentage(): ?int
    {
        $percentage = $this->step->lesson->course->required_test_percentage;

        if ($percentage === null) {
            return null;
        }

        return (int) $percentage;
    }

    public function scoreMessage(): ?string
    {
        if ($this->testGrade === null || $this->testGrade >= 100.0 || $this->step->require_perfect_score) {
            return null;
        }

        $requiredPercentage = $this->requiredTestPercentage();

        if ($requiredPercentage === null) {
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

    public function showCertificateRequirementNote(): bool
    {
        return $this->scoreMessage() !== null && ! $this->testPassed;
    }

    public function showScoreActions(): bool
    {
        if ($this->entry === null || $this->step->require_perfect_score) {
            return false;
        }

        if ($this->testGrade === null) {
            return ! $this->testPassed;
        }

        return $this->testGrade < 100.0;
    }

    public function showNextButton(): bool
    {
        if ($this->step->is_optional || $this->entry === null) {
            return true;
        }

        return $this->testPassed;
    }

    public function nextButtonDisabled(): bool
    {
        return ! $this->step->is_optional && ($this->entry === null || ! $this->testPassed);
    }

    private function scoreMeetsRequirement(float $grade): bool
    {
        if ($this->step->require_perfect_score) {
            return $grade === 100.0;
        }

        $requiredPercentage = $this->requiredTestPercentage();

        if ($requiredPercentage === null) {
            return true;
        }

        return $grade >= (float) $requiredPercentage;
    }

    private function revertUnpassedStep(): void
    {
        if ($this->step->completed_at) {
            $this->step->progress()->delete();
            $this->step->unsetRelation('progress');
        }

        $userId = Auth::id();

        if ($userId === null) {
            return;
        }

        $this->step->lesson->course->users()->updateExistingPivot($userId, [
            'completed_at' => null,
        ]);
    }
}
