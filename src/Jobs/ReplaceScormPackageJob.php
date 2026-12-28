<?php

declare(strict_types=1);

namespace Tapp\FilamentLms\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Tapp\FilamentLms\Models\Course;
use Tapp\FilamentLms\Notifications\ScormPackageReplacedNotification;
use Tapp\FilamentLms\Services\ReplaceScormPackageService;
use Throwable;

final class ReplaceScormPackageJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use SerializesModels;

    public int $timeout = 1800;

    public function __construct(
        public readonly int $courseId,
        public readonly string $storedPath,
        public readonly ?int $userId = null,
    ) {}

    public function handle(ReplaceScormPackageService $replaceService): void
    {
        $course = Course::query()->find($this->courseId);

        try {
            if (! is_file($this->storedPath)) {
                throw new \RuntimeException('Stored package file not found: '.$this->storedPath);
            }

            if (! $course instanceof Course) {
                throw new \RuntimeException('Course not found.');
            }

            $replaceService->replace($course, $this->storedPath);

            $this->user()?->notify(new ScormPackageReplacedNotification(
                success: true,
                message: "The package for \"{$course->name}\" was replaced. Learners who had not completed it will start from the beginning. Completed learners stay completed.",
                courseName: $course->name,
            ));

            $this->deleteStoredFileIfConfigured();
        } catch (Throwable $exception) {
            Log::error('SCORM package replacement failed', [
                'course_id' => $this->courseId,
                'path' => $this->storedPath,
                'user_id' => $this->userId,
                'error' => $exception->getMessage(),
            ]);

            $this->user()?->notify(new ScormPackageReplacedNotification(
                success: false,
                message: 'Package replacement failed: '.$exception->getMessage(),
                courseName: $course?->name,
            ));

            throw $exception;
        }
    }

    private function deleteStoredFileIfConfigured(): void
    {
        if (config('filament-lms.common_cartridge_import.delete_after_success', true) && is_file($this->storedPath)) {
            @unlink($this->storedPath);
        }
    }

    private function user(): ?object
    {
        if ($this->userId === null) {
            return null;
        }

        $userModel = config('filament-lms.user_model');

        return $userModel ? $userModel::query()->find($this->userId) : null;
    }
}
