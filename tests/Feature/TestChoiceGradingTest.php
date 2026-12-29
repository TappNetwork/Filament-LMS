<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tapp\FilamentFormBuilder\Models\FilamentForm;
use Tapp\FilamentFormBuilder\Models\FilamentFormField;
use Tapp\FilamentFormBuilder\Models\FilamentFormUser;
use Tapp\FilamentLms\Models\Test;

/**
 * @param  list<array{
 *     label: string,
 *     type: string,
 *     field_type: string,
 *     options?: list<string>,
 *     rubric: string,
 *     answer: string
 * }>  $questions
 * @param  list<int>|null  $learnerOrder
 */
function gradedChoiceTest(array $questions, ?array $learnerOrder = null): array
{
    $form = FilamentForm::create([
        'name' => 'Choice grading form',
        'slug' => 'choice-grading-'.uniqid(),
    ]);

    $rubricEntry = [];
    $learnerEntry = [];

    foreach ($questions as $index => $question) {
        $field = FilamentFormField::create([
            'filament_form_id' => $form->id,
            'field' => 'q'.$index,
            'label' => $question['label'],
            'type' => $question['field_type'],
            'required' => true,
            'order' => $index + 1,
            'options' => $question['options'] ?? null,
        ]);

        $item = [
            'field' => $question['label'],
            'type' => $question['type'],
            'field_id' => $field->id,
        ];

        $rubricEntry[] = [...$item, 'answer' => $question['rubric']];
        $learnerEntry[] = [...$item, 'answer' => $question['answer']];
    }

    if ($learnerOrder !== null) {
        $learnerEntry = array_map(
            fn (int $index): array => $learnerEntry[$index],
            $learnerOrder,
        );
    }

    $rubric = FilamentFormUser::create([
        'filament_form_id' => $form->id,
        'entry' => $rubricEntry,
    ]);

    $test = Test::create([
        'name' => 'Choice grading',
        'filament_form_id' => $form->id,
        'filament_form_user_id' => $rubric->id,
    ]);

    $entry = FilamentFormUser::create([
        'filament_form_id' => $form->id,
        'entry' => $learnerEntry,
    ]);

    return [$test, $entry];
}

/**
 * @param  list<array<string, mixed>>  $entry
 * @return list<array<string, mixed>>
 */
function entryWithoutFieldIds(array $entry): array
{
    return array_map(static function (array $item): array {
        unset($item['field_id']);

        return $item;
    }, $entry);
}

test('a checkbox list answer that contains commas matches the rubric label', function () {
    $correct = 'Start planning early, involve the family, use a transition plan, and coordinate across systems.';

    [$test, $entry] = gradedChoiceTest([
        [
            'label' => 'Which actions support transition?',
            'type' => 'Checkbox List',
            'field_type' => 'CHECKBOX_LIST',
            'options' => [
                'Wait until the child is almost 3.',
                $correct,
            ],
            'rubric' => $correct,
            'answer' => $correct,
        ],
    ]);

    expect($test->gradeEntry($entry))->toBe(100.0);
});

test('checkbox list answers match when the same choices are saved in a different order', function () {
    $first = 'Family Service Coordinator';
    $second = 'Parent(s)';

    [$test, $entry] = gradedChoiceTest([
        [
            'label' => 'Who attends?',
            'type' => 'Checkbox List',
            'field_type' => 'CHECKBOX_LIST',
            'options' => [$first, $second, 'Neighbor'],
            'rubric' => $first.', '.$second,
            'answer' => $second.', '.$first,
        ],
    ]);

    expect($test->gradeEntry($entry))->toBe(100.0);
});

test('a different checkbox list choice is marked wrong and the rubric answer is returned', function () {
    [$test, $entry] = gradedChoiceTest([
        [
            'label' => 'Program name',
            'type' => 'Checkbox List',
            'field_type' => 'CHECKBOX_LIST',
            'options' => [
                'Student Success Program (SSP)',
                'Individualized Education Program (IEP)',
            ],
            'rubric' => 'Individualized Education Program (IEP)',
            'answer' => 'Student Success Program (SSP)',
        ],
    ]);

    expect($test->gradeEntry($entry))->toBe(0.0);

    $graded = $test->gradedKeyValueEntry($entry);

    expect($graded)->toBeArray()
        ->and($graded['Program name']['correct'])->toBeFalse()
        ->and($graded['Program name']['correct_answer'])->toBe('Individualized Education Program (IEP)');
});

test('select multiple answers match when a choice contains a comma and the order differs', function () {
    $withComma = 'Team determines eligibility for special education, and related services';
    $history = "Child's background/history";

    [$test, $entry] = gradedChoiceTest([
        [
            'label' => 'Key points',
            'type' => 'Select Multiple',
            'field_type' => 'SELECT_MULTIPLE',
            'options' => [$history, $withComma, 'Unrelated point'],
            'rubric' => $withComma.', '.$history,
            'answer' => $history.', '.$withComma,
        ],
    ]);

    expect($test->gradeEntry($entry))->toBe(100.0);
});

test('an extra select multiple choice does not match the rubric', function () {
    [$test, $entry] = gradedChoiceTest([
        [
            'label' => 'Who is required to attend?',
            'type' => 'Select Multiple',
            'field_type' => 'SELECT_MULTIPLE',
            'options' => ['FSC', 'Parent(s)', 'LEA'],
            'rubric' => 'FSC, Parent(s)',
            'answer' => 'FSC, Parent(s), LEA',
        ],
    ]);

    expect($test->gradeEntry($entry))->toBe(0.0);
});

test('text answers still require an exact match', function () {
    [$test, $entry] = gradedChoiceTest([
        [
            'label' => 'Short answer',
            'type' => 'Text Input',
            'field_type' => 'TEXT',
            'rubric' => 'Part B',
            'answer' => 'Part C',
        ],
    ]);

    expect($test->gradeEntry($entry))->toBe(0.0);
});

test('answers stay paired with the right question after the form order changes', function () {
    $planning = 'Start planning early, involve the family, and coordinate across systems.';
    $iep = 'Individualized Education Program (IEP)';

    [$test, $entry] = gradedChoiceTest([
        [
            'label' => 'Which actions support transition?',
            'type' => 'Checkbox List',
            'field_type' => 'CHECKBOX_LIST',
            'options' => ['Wait until the child is almost 3.', $planning],
            'rubric' => $planning,
            'answer' => $planning,
        ],
        [
            'label' => 'Program name',
            'type' => 'Checkbox List',
            'field_type' => 'CHECKBOX_LIST',
            'options' => ['Student Success Program (SSP)', $iep],
            'rubric' => $iep,
            'answer' => $iep,
        ],
    ], learnerOrder: [1, 0]);

    expect($test->gradeEntry($entry))->toBe(100.0);
});

test('a saved option key matches the rubric label for that choice', function () {
    $correct = 'Child is at least 27 months old and no less than 90 days from a child\'s 3rd birthday.';

    [$test, $entry] = gradedChoiceTest([
        [
            'label' => 'When can a Transition Conference be held?',
            'type' => 'Checkbox List',
            'field_type' => 'CHECKBOX_LIST',
            'options' => [
                $correct,
                'Child is at least 27 months old and no less than 30 days from a child\'s 3rd birthday.',
            ],
            'rubric' => $correct,
            'answer' => '0',
        ],
    ]);

    expect($test->gradeEntry($entry))->toBe(100.0);
});

test('older entries without a field_id are graded by saved position', function () {
    $planning = 'Start planning early, involve the family, and coordinate across systems.';
    $iep = 'Individualized Education Program (IEP)';

    [$test, $entry] = gradedChoiceTest([
        [
            'label' => 'Which actions support transition?',
            'type' => 'Checkbox List',
            'field_type' => 'CHECKBOX_LIST',
            'options' => ['Wait until the child is almost 3.', $planning],
            'rubric' => $planning,
            'answer' => $planning,
        ],
        [
            'label' => 'Program name',
            'type' => 'Checkbox List',
            'field_type' => 'CHECKBOX_LIST',
            'options' => ['Student Success Program (SSP)', $iep],
            'rubric' => $iep,
            'answer' => $iep,
        ],
    ]);

    $entry->update([
        'entry' => entryWithoutFieldIds($entry->entry),
    ]);
    $test->rubric->update([
        'entry' => entryWithoutFieldIds($test->rubric->entry),
    ]);
    $test->unsetRelation('rubric');

    expect($test->gradeEntry($entry))->toBe(100.0);
});

test('older entries without a field_id do not follow a reordered submission', function () {
    $planning = 'Start planning early, involve the family, and coordinate across systems.';
    $iep = 'Individualized Education Program (IEP)';

    [$test, $entry] = gradedChoiceTest([
        [
            'label' => 'Which actions support transition?',
            'type' => 'Checkbox List',
            'field_type' => 'CHECKBOX_LIST',
            'options' => ['Wait until the child is almost 3.', $planning],
            'rubric' => $planning,
            'answer' => $planning,
        ],
        [
            'label' => 'Program name',
            'type' => 'Checkbox List',
            'field_type' => 'CHECKBOX_LIST',
            'options' => ['Student Success Program (SSP)', $iep],
            'rubric' => $iep,
            'answer' => $iep,
        ],
    ], learnerOrder: [1, 0]);

    $entry->update([
        'entry' => entryWithoutFieldIds($entry->entry),
    ]);

    expect($test->gradeEntry($entry))->toBe(0.0);
});

test('grading a choice question reuses the loaded form and its fields', function () {
    [$test, $entry] = gradedChoiceTest([
        [
            'label' => 'Who attends?',
            'type' => 'Checkbox List',
            'field_type' => 'CHECKBOX_LIST',
            'options' => ['Family Service Coordinator', 'Parent(s)'],
            'rubric' => 'Parent(s)',
            'answer' => 'Parent(s)',
        ],
    ]);

    $test->load('form.filamentFormFields');

    DB::flushQueryLog();
    DB::enableQueryLog();

    expect($test->gradeEntry($entry))->toBe(100.0);

    expect(collect(DB::getQueryLog())->pluck('query')->implode("\n"))
        ->not->toContain('filament_forms')
        ->not->toContain('filament_form_fields');

    DB::flushQueryLog();

    expect($test->gradedKeyValueEntry($entry))->toBeArray();

    expect(collect(DB::getQueryLog())->pluck('query')->implode("\n"))
        ->not->toContain('filament_forms')
        ->not->toContain('filament_form_fields');
});

test('grading a text answer does not load the form', function () {
    [$test, $entry] = gradedChoiceTest([
        [
            'label' => 'Short answer',
            'type' => 'Text Input',
            'field_type' => 'TEXT',
            'rubric' => 'Part B',
            'answer' => 'Part B',
        ],
    ]);

    DB::flushQueryLog();
    DB::enableQueryLog();

    expect($test->gradeEntry($entry))->toBe(100.0);

    expect(collect(DB::getQueryLog())->pluck('query')->implode("\n"))
        ->not->toContain('filament_forms')
        ->not->toContain('filament_form_fields');
});
