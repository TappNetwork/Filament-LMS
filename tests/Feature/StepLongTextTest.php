<?php

use Tapp\FilamentLms\Models\Course;
use Tapp\FilamentLms\Models\Lesson;
use Tapp\FilamentLms\Models\Step;

test('a step can store text longer than the MySQL TEXT limit', function () {
    $course = Course::factory()->create();
    $lesson = Lesson::factory()->create(['course_id' => $course->id]);

    $text = str_repeat('Transcript paragraph. ', 4000);

    expect(strlen($text))->toBeGreaterThan(65535);

    $step = Step::query()->create([
        'lesson_id' => $lesson->id,
        'order' => 1,
        'name' => 'Long transcript step',
        'slug' => 'long-transcript-step',
        'text' => $text,
    ]);

    $stored = $step->fresh();

    expect($stored)->not->toBeNull()
        ->and($stored->text)->toBe($text)
        ->and(strlen((string) $stored->text))->toBe(strlen($text));
});
