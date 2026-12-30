<?php

declare(strict_types=1);

namespace Tapp\FilamentLms\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Tapp\FilamentLms\Models\Course;
use Tapp\FilamentLms\Models\Step;
use Tapp\FilamentLms\Models\Test;
use Tapp\FilamentLms\Models\TestAttempt;

/**
 * @extends Factory<TestAttempt>
 */
class TestAttemptFactory extends Factory
{
    protected $model = TestAttempt::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'course_id' => Course::factory(),
            'step_id' => Step::factory(),
            'test_id' => Test::query()->create([
                'name' => $this->faker->words(3, true),
            ])->id,
            'user_id' => 1,
            'attempt_number' => 1,
            'submitted_at' => now(),
            'answers' => [],
            'score' => 80.0,
            'required_test_percentage' => 80,
            'passed' => true,
        ];
    }
}
