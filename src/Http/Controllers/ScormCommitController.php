<?php

declare(strict_types=1);

namespace Tapp\FilamentLms\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Tapp\FilamentLms\Enums\CompletionMode;
use Tapp\FilamentLms\Models\Course;
use Tapp\FilamentLms\Services\ScormProgressService;

final class ScormCommitController extends Controller
{
    public function store(Request $request, Course $course): JsonResponse
    {
        abort_unless(Auth::check(), 403);
        abort_unless($course->isEmbeddedPlayer(), 404);

        $user = Auth::user();
        abort_unless($user !== null && Course::accessibleTo($user)->whereKey($course->id)->exists(), 403);

        $validated = $request->validate([
            'lesson_status' => ['nullable', 'string', 'max:64'],
            'lesson_location' => ['nullable', 'string', 'max:255'],
            'suspend_data' => ['nullable', 'string'],
            'score' => ['nullable', 'string', 'max:64'],
            'exit' => ['nullable', 'string', 'max:32'],
            'html5_complete' => ['nullable', 'boolean'],
            'html5_progress' => ['nullable', 'boolean'],
            'initialized' => ['nullable', 'boolean'],
            'finished' => ['nullable', 'boolean'],
        ]);

        if (config('filament-lms.debug_scorm_commits', false)) {
            Log::debug('SCORM commit received', [
                'course_id' => $course->id,
                'user_id' => $user->getAuthIdentifier(),
                'lesson_status' => $validated['lesson_status'] ?? null,
                'lesson_location' => $validated['lesson_location'] ?? null,
                'suspend_data_length' => isset($validated['suspend_data']) ? mb_strlen((string) $validated['suspend_data']) : 0,
                'initialized' => $validated['initialized'] ?? null,
                'finished' => $validated['finished'] ?? null,
            ]);
        }

        $service = app(ScormProgressService::class);
        $isHtml5Mode = $course->completionMode() === CompletionMode::Html5;

        if (! empty($validated['html5_complete']) || ! empty($validated['html5_progress'])) {
            abort_unless($isHtml5Mode, 422);
        }

        if (! empty($validated['html5_complete'])) {
            $result = $service->attemptManualCourseCompletion($course, $user);

            return response()->json($result, $result['ok'] ? 200 : 422);
        }

        $courseComplete = $service->processCommit($course, $user, [
            'lesson_status' => $validated['lesson_status'] ?? null,
            'lesson_location' => $validated['lesson_location'] ?? null,
            'suspend_data' => $validated['suspend_data'] ?? null,
            'score' => $validated['score'] ?? null,
            'exit' => $validated['exit'] ?? null,
            'html5_progress' => $validated['html5_progress'] ?? false,
        ]);

        return response()->json([
            'ok' => true,
            'course_complete' => $courseComplete,
        ]);
    }
}
