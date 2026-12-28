<?php

declare(strict_types=1);

namespace Tapp\FilamentLms\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Tapp\FilamentFormBuilder\Models\FilamentFormUser;
use Tapp\FilamentLms\Enums\CompletionMode;
use Tapp\FilamentLms\Models\Course;
use Tapp\FilamentLms\Models\Document;
use Tapp\FilamentLms\Models\ScormRuntime;
use Tapp\FilamentLms\Models\StepUser;
use Tapp\FilamentLms\Services\CommonCartridge\ManifestParser;
use Tapp\FilamentLms\Services\CommonCartridge\ScormPackageStorage;
use ZipArchive;

final class ReplaceScormPackageService
{
    public function __construct(
        private readonly ManifestParser $parser,
        private readonly ScormPackageStorage $packageStorage,
    ) {}

    public function replace(Course $course, string $zipPath): Course
    {
        if (! is_file($zipPath)) {
            throw new RuntimeException('Stored package file not found.');
        }

        if (! $course->hasScormPackage()) {
            throw new RuntimeException('This course does not have a SCORM package to replace.');
        }

        $tempRootPath = '';

        try {
            $extractedPath = $this->extractZip($zipPath, $tempRootPath);
            $manifest = $this->parser->parse($extractedPath);
            $stored = $this->packageStorage->retainPackage($extractedPath);

            if ($stored === null) {
                throw new RuntimeException('Could not store the replacement package.');
            }

            $launchPath = $manifest->preferredLaunchHref ?: 'index_lms.html';
            $completionMode = is_file(mb_rtrim($extractedPath, '/').'/imsmanifest.xml')
                ? CompletionMode::Scorm12
                : CompletionMode::Html5;

            $oldPackages = DB::transaction(function () use ($course, $stored, $launchPath, $completionMode): array {
                $documents = $course->scormPackageDocuments();
                $nextVersion = ((int) $documents->max(fn (Document $document): int => $document->package_version ?? 1)) + 1;
                $oldPackages = [];

                foreach ($documents as $document) {
                    $oldPath = (string) $document->package_path;

                    if ($oldPath !== '' && $oldPath !== $stored['path']) {
                        $oldPackages[$document->package_disk.'|'.$oldPath] = [
                            $document->package_disk,
                            $oldPath,
                        ];
                    }

                    $document->update([
                        'package_disk' => $stored['disk'],
                        'package_path' => $stored['path'],
                        'package_launch_path' => $launchPath,
                        'package_version' => $nextVersion,
                    ]);
                }

                $course->update([
                    'embedded_player' => true,
                    'completion_mode' => $completionMode,
                ]);

                $this->resetIncompleteLearners($course);

                return $oldPackages;
            });

            $this->deleteOldPackages($oldPackages);
        } finally {
            if ($tempRootPath !== '' && is_dir($tempRootPath)) {
                $this->deleteDirectory($tempRootPath);
            }
        }

        return $course->refresh();
    }

    private function resetIncompleteLearners(Course $course): void
    {
        $completedUserIds = DB::table('lms_course_user')
            ->where('course_id', $course->getKey())
            ->whereNotNull('completed_at')
            ->pluck('user_id');

        $this->deleteLearnerStepProgress(
            $course->steps()->pluck('lms_steps.id'),
            $completedUserIds,
            null,
        );

        $evaluationCourse = $course->evaluationCourse;

        if ($evaluationCourse !== null) {
            $this->deleteLearnerStepProgress(
                $evaluationCourse->steps()->pluck('lms_steps.id'),
                $completedUserIds,
                (int) $course->getKey(),
            );
        }

        ScormRuntime::query()
            ->where('course_id', $course->getKey())
            ->delete();
    }

    /**
     * @param  Collection<int, int|string>  $stepIds
     * @param  Collection<int, int|string>  $completedUserIds
     */
    private function deleteLearnerStepProgress(Collection $stepIds, Collection $completedUserIds, ?int $evaluationPrimaryCourseId): void
    {
        if ($stepIds->isEmpty()) {
            return;
        }

        $stepUsers = StepUser::query()
            ->whereIn('step_id', $stepIds)
            ->when(
                $evaluationPrimaryCourseId === null,
                fn ($query) => $query->whereNull('evaluation_primary_course_id'),
                fn ($query) => $query->where('evaluation_primary_course_id', $evaluationPrimaryCourseId),
            )
            ->when(
                $completedUserIds->isNotEmpty(),
                fn ($query) => $query->whereNotIn('user_id', $completedUserIds->all()),
            )
            ->get(['id', 'filament_form_user_id']);

        if ($stepUsers->isEmpty()) {
            return;
        }

        $formEntryIds = $stepUsers
            ->pluck('filament_form_user_id')
            ->filter()
            ->unique()
            ->values();

        StepUser::query()->whereIn('id', $stepUsers->modelKeys())->delete();

        if ($formEntryIds->isNotEmpty()) {
            FilamentFormUser::query()->whereKey($formEntryIds->all())->delete();
        }
    }

    /**
     * @param  array<string, array{0: string|null, 1: string}>  $packages
     */
    private function deleteOldPackages(array $packages): void
    {
        $packagesDirectory = trim((string) config('filament-lms.common_cartridge_import.packages_directory', 'lms-scorm-packages'), '/');

        foreach ($packages as [$disk, $relativePath]) {
            $diskName = $disk ?: (string) config('filament-lms.common_cartridge_import.storage_disk', 'local');
            $normalized = ltrim(str_replace('\\', '/', $relativePath), '/');

            if (! str_starts_with($normalized, $packagesDirectory.'/') || str_contains($normalized, '..')) {
                continue;
            }

            $absolutePath = Storage::disk($diskName)->path($normalized);

            if (is_dir($absolutePath)) {
                File::deleteDirectory($absolutePath);
            }
        }
    }

    private function extractZip(string $zipPath, string &$tempRootPath): string
    {
        $extractPath = storage_path('app/temp/scorm-replace-'.Str::uuid()->toString());
        $tempRootPath = $extractPath;

        if (! is_dir(dirname($extractPath))) {
            mkdir(dirname($extractPath), 0755, true);
        }

        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('Could not open ZIP file.');
        }

        $zip->extractTo($extractPath);
        $zip->close();

        return $this->normalizePackageRoot($extractPath);
    }

    private function normalizePackageRoot(string $extractPath): string
    {
        $root = mb_rtrim($extractPath, '/');

        if ($this->hasPackageRootMarkers($root)) {
            return $root;
        }

        $entries = @scandir($extractPath);

        if ($entries === false) {
            return $root;
        }

        $directories = array_filter($entries, function (string $name) use ($extractPath): bool {
            return $name !== '.' && $name !== '..' && is_dir(mb_rtrim($extractPath, '/').'/'.$name);
        });

        if (count($directories) === 1) {
            $subdirectory = $root.'/'.reset($directories);

            if ($this->hasPackageRootMarkers($subdirectory)) {
                return $subdirectory;
            }
        }

        return $root;
    }

    private function hasPackageRootMarkers(string $path): bool
    {
        $root = mb_rtrim($path, '/');

        return is_file($root.'/imsmanifest.xml') || is_file($root.'/story_content/frame.xml');
    }

    private function deleteDirectory(string $path): void
    {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($files as $fileinfo) {
            if ($fileinfo->isDir()) {
                rmdir($fileinfo->getRealPath());
            } else {
                unlink($fileinfo->getRealPath());
            }
        }

        rmdir($path);
    }
}
