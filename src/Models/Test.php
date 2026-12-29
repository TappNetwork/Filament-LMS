<?php

namespace Tapp\FilamentLms\Models;

use Exception;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Tapp\FilamentFormBuilder\Models\FilamentForm;
use Tapp\FilamentFormBuilder\Models\FilamentFormField;
use Tapp\FilamentFormBuilder\Models\FilamentFormUser;
use Tapp\FilamentLms\Models\Traits\BelongsToTenant;

/**
 * @property string $name
 * @property string|null $description
 * @property int|null $filament_form_id
 * @property int|null $filament_form_user_id
 */
class Test extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $guarded = [];

    /** @var array<string, FilamentFormField>|null */
    private ?array $formFieldsByIdCache = null;

    protected $table = 'lms_tests';

    public function form(): BelongsTo
    {
        return $this->belongsTo(FilamentForm::class, 'filament_form_id');
    }

    public function rubric(): BelongsTo
    {
        return $this->belongsTo(FilamentFormUser::class, 'filament_form_user_id');
    }

    /**
     * Whether this submission should let the learner move on, and the grade when it can be scored.
     *
     * @return array{passed: bool, grade: float|null, notice: string|null}
     */
    public function progressAssessment(FilamentFormUser $entry, Step $step): array
    {
        $this->load(['rubric']);

        if (! $this->rubric instanceof FilamentFormUser || $this->checkRubricMismatch($entry) instanceof Exception) {
            return [
                'passed' => true,
                'grade' => null,
                'notice' => "This test can't be graded yet.",
            ];
        }

        if ($this->answerPairs($entry) === []) {
            return [
                'passed' => true,
                'grade' => null,
                'notice' => 'This test has no questions to grade.',
            ];
        }

        $grade = $this->gradeEntry($entry);

        if ($grade instanceof Exception) {
            return [
                'passed' => true,
                'grade' => null,
                'notice' => "This test can't be graded yet.",
            ];
        }

        return [
            'passed' => $this->gradeMeetsStepRequirement($grade, $step),
            'grade' => $grade,
            'notice' => null,
        ];
    }

    public function gradeMeetsStepRequirement(float $grade, Step $step): bool
    {
        if ($step->require_perfect_score) {
            return $grade === 100.0;
        }

        $requiredPercentage = $step->lesson->course->required_test_percentage;

        if ($requiredPercentage === null || (int) $requiredPercentage === 0) {
            return true;
        }

        return $grade >= (float) $requiredPercentage;
    }

    public function gradeEntry(FilamentFormUser $entry): float|Exception
    {
        $this->load(['rubric']);

        if (! $this->rubric) {
            return new Exception('No rubric (answer key) has been set up for this test. Please create a rubric first.');
        }

        $exception = $this->checkRubricMismatch($entry);

        if ($exception) {
            return $exception;
        }

        $pairs = $this->answerPairs($entry);
        $missCount = 0;

        foreach ($pairs as [$learnerField, $rubricField]) {
            if (! $this->answersMatch($learnerField, $rubricField)) {
                $missCount++;
            }
        }

        $totalQuestions = count($pairs);

        if ($totalQuestions === 0) {
            return 0.0;
        }

        return round((($totalQuestions - $missCount) / $totalQuestions) * 100, 2);
    }

    public static function gradeMultiSelectField(string $answer, string $correctAnswers): bool
    {
        return self::gradeChoiceField($answer, $correctAnswers);
    }

    /**
     * @param  array<int|string, mixed>  $options
     */
    public static function gradeChoiceField(string $answer, string $correctAnswers, array $options = []): bool
    {
        $answer = trim($answer);
        $correctAnswers = trim($correctAnswers);

        if ($answer === $correctAnswers) {
            return true;
        }

        if ($options !== []) {
            $selected = self::selectedChoiceLabels($answer, $options);
            $expected = self::selectedChoiceLabels($correctAnswers, $options);

            if ($selected !== [] && $expected !== []) {
                return self::choiceSetsMatch($selected, $expected);
            }
        }

        $selected = array_map('trim', explode(',', $answer));
        $expected = array_map('trim', explode(',', $correctAnswers));

        return self::choiceSetsMatch($selected, $expected);
    }

    public function gradedKeyValueEntry(FilamentFormUser $entry): array|Exception
    {
        $this->load(['rubric']);

        if (! $this->rubric) {
            return new Exception('No rubric (answer key) has been set up for this test. Please create a rubric first.');
        }

        $exception = $this->checkRubricMismatch($entry);

        if ($exception) {
            return $exception;
        }

        $ret = [];

        foreach ($this->answerPairs($entry) as [$learnerField, $rubricField]) {
            $ret[$learnerField['field']] = [
                'answer' => $learnerField['answer'],
                'correct' => $this->answersMatch($learnerField, $rubricField),
                'correct_answer' => $rubricField['answer'],
            ];
        }

        return $ret;
    }

    /**
     * @param  array<string, mixed>  $learnerField
     * @param  array<string, mixed>  $rubricField
     */
    private function answersMatch(array $learnerField, array $rubricField): bool
    {
        $learnerAnswer = self::answerString($learnerField['answer'] ?? '');
        $rubricAnswer = self::answerString($rubricField['answer'] ?? '');
        $type = (string) ($learnerField['type'] ?? '');

        if (! in_array($type, ['Select Multiple', 'Checkbox List'], true)) {
            return $learnerAnswer == $rubricAnswer;
        }

        $fieldsById = $this->formFieldsById();
        $fieldId = $learnerField['field_id'] ?? $rubricField['field_id'] ?? null;
        $options = [];

        if ($fieldId !== null && isset($fieldsById[(string) $fieldId])) {
            $fieldOptions = $fieldsById[(string) $fieldId]->options;
            $options = is_array($fieldOptions) ? $fieldOptions : [];
        }

        return self::gradeChoiceField($learnerAnswer, $rubricAnswer, $options);
    }

    /**
     * Pair each saved answer with the rubric answer for the same question.
     * Entries written by the form builder include field_id, so a later reorder
     * of the form does not grade a right answer against a different question.
     *
     * @return list<array{0: array<string, mixed>, 1: array<string, mixed>}>
     */
    private function answerPairs(FilamentFormUser $entry): array
    {
        $learnerItems = array_values($entry->entry);
        $rubricItems = array_values($this->rubric->entry);

        $rubricByFieldId = [];

        foreach ($rubricItems as $item) {
            if (isset($item['field_id'])) {
                $rubricByFieldId[(string) $item['field_id']] = $item;
            }
        }

        $learnerHasFieldIds = $learnerItems !== [] && collect($learnerItems)->every(
            fn (array $item): bool => isset($item['field_id']) && isset($rubricByFieldId[(string) $item['field_id']])
        );

        if ($learnerHasFieldIds && count($rubricByFieldId) === count($learnerItems)) {
            return array_map(
                fn (array $item): array => [$item, $rubricByFieldId[(string) $item['field_id']]],
                $learnerItems,
            );
        }

        $pairs = [];

        foreach ($learnerItems as $index => $item) {
            if (! isset($rubricItems[$index])) {
                break;
            }

            $pairs[] = [$item, $rubricItems[$index]];
        }

        return $pairs;
    }

    /**
     * @return array<string, FilamentFormField>
     */
    private function formFieldsById(): array
    {
        if ($this->formFieldsByIdCache !== null) {
            return $this->formFieldsByIdCache;
        }

        $form = $this->form;

        if (! $form instanceof FilamentForm) {
            return $this->formFieldsByIdCache = [];
        }

        $form->loadMissing('filamentFormFields');

        $fields = [];

        foreach ($form->filamentFormFields as $field) {
            if (! $field instanceof FilamentFormField) {
                continue;
            }

            $fields[(string) $field->getKey()] = $field;
        }

        return $this->formFieldsByIdCache = $fields;
    }

    private static function answerString(mixed $answer): string
    {
        if (is_array($answer)) {
            return implode(', ', array_map(strval(...), $answer));
        }

        return (string) $answer;
    }

    /**
     * Read a comma-joined answer back into option labels. Longer labels are
     * matched first so a choice that itself contains a comma stays intact.
     *
     * @param  array<int|string, mixed>  $options
     * @return list<string>
     */
    private static function selectedChoiceLabels(string $stored, array $options): array
    {
        $labels = [];
        $labelsByKey = [];

        foreach ($options as $key => $option) {
            if (! is_string($option) || $option === '') {
                continue;
            }

            $labels[] = $option;
            $labelsByKey[(string) $key] = $option;
        }

        usort($labels, fn (string $left, string $right): int => strlen($right) <=> strlen($left));
        uksort($labelsByKey, fn (string $left, string $right): int => strlen($right) <=> strlen($left));

        $selected = [];
        $remaining = $stored;

        while ($remaining !== '') {
            $matchedLabel = self::matchingChoiceLabel($remaining, $labels, $labelsByKey);

            if ($matchedLabel === null) {
                return [];
            }

            $selected[] = $matchedLabel['label'];
            $remaining = $matchedLabel['remaining'];
        }

        return $selected;
    }

    /**
     * @param  list<string>  $labels
     * @param  array<string, string>  $labelsByKey
     * @return array{label: string, remaining: string}|null
     */
    private static function matchingChoiceLabel(string $remaining, array $labels, array $labelsByKey): ?array
    {
        foreach ($labels as $label) {
            $next = self::consumeChoiceToken($remaining, $label);

            if ($next !== null) {
                return ['label' => $label, 'remaining' => $next];
            }
        }

        foreach ($labelsByKey as $key => $label) {
            $next = self::consumeChoiceToken($remaining, $key);

            if ($next !== null) {
                return ['label' => $label, 'remaining' => $next];
            }
        }

        return null;
    }

    private static function consumeChoiceToken(string $remaining, string $token): ?string
    {
        if ($remaining === $token) {
            return '';
        }

        $prefix = $token.', ';

        if (str_starts_with($remaining, $prefix)) {
            return substr($remaining, strlen($prefix));
        }

        return null;
    }

    /**
     * @param  list<string>  $selected
     * @param  list<string>  $expected
     */
    private static function choiceSetsMatch(array $selected, array $expected): bool
    {
        if (count($selected) !== count($expected)) {
            return false;
        }

        $expectedCounts = array_count_values($expected);

        foreach ($selected as $label) {
            if (($expectedCounts[$label] ?? 0) < 1) {
                return false;
            }

            $expectedCounts[$label]--;
        }

        return true;
    }

    private function checkRubricMismatch(FilamentFormUser $entry): bool|Exception
    {
        $this->load(['rubric']);

        if (! $this->rubric) {
            return new Exception('No rubric (answer key) has been set up for this test. Please create a rubric first.');
        }

        $totalQuestions = count($this->rubric->entry);

        if ($entry->filament_form_id != $this->rubric->filament_form_id) {
            return new Exception('rubric and assessment entry are not referencing the same form');
        }

        if (count($entry->entry) != $totalQuestions) {
            return new Exception('rubric mismatch from assessment entry');
        }

        return false;
    }
}
