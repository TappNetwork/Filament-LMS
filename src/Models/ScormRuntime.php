<?php

declare(strict_types=1);

namespace Tapp\FilamentLms\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Tapp\FilamentLms\Models\Traits\BelongsToTenant;

/**
 * @property int $id
 * @property int $course_id
 * @property int $user_id
 * @property string|null $lesson_status
 * @property string|null $lesson_location
 * @property string|null $suspend_data
 * @property string|null $score
 * @property string|null $exit_mode
 */
final class ScormRuntime extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    protected $table = 'lms_scorm_runtimes';

    /**
     * @return BelongsTo<Course, $this>
     */
    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(config('auth.providers.users.model', Authenticatable::class));
    }

    public function hasBookmark(): bool
    {
        return filled($this->suspend_data) || filled($this->lesson_location);
    }

    /**
     * Values LMSGetValue returns for a new session. cmi.core.exit is left empty so the
     * package can set it again before the learner leaves.
     *
     * @return array<string, string>
     */
    public function cmiStore(): array
    {
        $status = filled($this->lesson_status)
            ? (string) $this->lesson_status
            : ($this->hasBookmark() ? 'incomplete' : 'not attempted');

        return [
            'cmi.core.lesson_status' => $status,
            'cmi.core.lesson_location' => (string) ($this->lesson_location ?? ''),
            'cmi.suspend_data' => (string) ($this->suspend_data ?? ''),
            'cmi.core.score.raw' => (string) ($this->score ?? ''),
            'cmi.core.exit' => '',
            'cmi.core.entry' => $this->hasBookmark() ? 'resume' : 'ab-initio',
        ];
    }
}
