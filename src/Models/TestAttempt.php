<?php

declare(strict_types=1);

namespace Tapp\FilamentLms\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Tapp\FilamentLms\Database\Factories\TestAttemptFactory;
use Tapp\FilamentLms\Models\Traits\BelongsToTenant;

/**
 * @property int $id
 * @property int $course_id
 * @property int $step_id
 * @property int $test_id
 * @property int $user_id
 * @property int $attempt_number
 * @property Carbon $submitted_at
 * @property array<int, mixed> $answers
 * @property float|null $score
 * @property int|null $required_test_percentage
 * @property bool $passed
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Course $course
 * @property-read Step $step
 * @property-read Test $test
 */
class TestAttempt extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $guarded = [];

    protected $table = 'lms_test_attempts';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'attempt_number' => 'integer',
            'submitted_at' => 'datetime',
            'answers' => 'array',
            'score' => 'float',
            'required_test_percentage' => 'integer',
            'passed' => 'boolean',
        ];
    }

    protected static function newFactory(): TestAttemptFactory
    {
        return TestAttemptFactory::new();
    }

    /**
     * @return BelongsTo<Course, $this>
     */
    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    /**
     * @return BelongsTo<Step, $this>
     */
    public function step(): BelongsTo
    {
        return $this->belongsTo(Step::class);
    }

    /**
     * @return BelongsTo<Test, $this>
     */
    public function test(): BelongsTo
    {
        return $this->belongsTo(Test::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(config('auth.providers.users.model', Authenticatable::class));
    }
}
