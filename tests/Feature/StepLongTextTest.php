<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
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

test('the step text migration changes lms_steps.text to longtext on mysql and mariadb', function () {
    $driver = Schema::getConnection()->getDriverName();

    if (! in_array($driver, ['mysql', 'mariadb'], true)) {
        $this->markTestSkipped('MySQL or MariaDB is required to assert the LONGTEXT column type.');
    }

    Schema::table('lms_steps', function (Blueprint $table): void {
        $table->text('text')->nullable()->change();
    });

    expect(Schema::getColumnType('lms_steps', 'text'))->toBe('text');

    $migration = require __DIR__.'/../../database/migrations/change_text_to_longtext_on_lms_steps_table.php.stub';
    $migration->up();

    expect(Schema::getColumnType('lms_steps', 'text'))->toBe('longtext');
});
