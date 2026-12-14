<?php

namespace Tapp\FilamentLms\Tests\Feature;

use Livewire\Livewire;
use Tapp\FilamentFormBuilder\Models\FilamentForm;
use Tapp\FilamentFormBuilder\Models\FilamentFormField;
use Tapp\FilamentFormBuilder\Models\FilamentFormUser;
use Tapp\FilamentLms\Livewire\ViewGradedEntry;
use Tapp\FilamentLms\Models\Test;
use Tapp\FilamentLms\Tests\TestUser;

test('a graded entry shows the learner answer and hides the rubric', function () {
    $user = TestUser::create([
        'name' => 'Test User',
        'email' => 'graded-entry@example.com',
        'password' => bcrypt('password'),
    ]);

    $this->actingAs($user);

    $form = FilamentForm::create([
        'name' => 'Graded entry form',
        'slug' => 'graded-entry-form',
    ]);

    FilamentFormField::create([
        'filament_form_id' => $form->id,
        'field' => 'question1',
        'label' => 'Program name',
        'type' => 'TEXT',
        'required' => true,
        'order' => 1,
    ]);

    $rubric = FilamentFormUser::create([
        'filament_form_id' => $form->id,
        'entry' => [
            ['field' => 'Program name', 'type' => 'Text', 'answer' => 'Individualized Education Program (IEP)'],
        ],
    ]);

    $test = Test::create([
        'name' => 'Graded entry quiz',
        'filament_form_id' => $form->id,
        'filament_form_user_id' => $rubric->id,
    ]);

    $entry = FilamentFormUser::create([
        'filament_form_id' => $form->id,
        'user_id' => $user->id,
        'entry' => [
            ['field' => 'Program name', 'type' => 'Text', 'answer' => 'Student Success Program (SSP)'],
        ],
    ]);

    $html = Livewire::test(ViewGradedEntry::class, [
        'test' => $test,
        'entry' => $entry,
    ])->html();

    expect($html)
        ->toContain('Your answer: Student Success Program (SSP)')
        ->not->toContain('Correct answer')
        ->not->toContain('Individualized Education Program (IEP)');
});
