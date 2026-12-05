<?php

declare(strict_types=1);

namespace Tapp\FilamentLms\Http\Controllers;

use DateTimeImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Tapp\FilamentLms\Enums\CompletionMode;
use Tapp\FilamentLms\Models\Course;
use Tapp\FilamentLms\Models\Document;
use Tapp\FilamentLms\Models\Step;
use Tapp\FilamentLms\Services\ScormProgressService;

final class ScormPackageController extends Controller
{
    public function show(Request $request, Document $document, ?string $entry = null): Response
    {
        abort_unless(Auth::check(), 403);
        abort_unless($document->hasScormPackage(), 404);

        $course = $this->resolveCourseForDocument($document);
        abort_unless($course !== null, 404);

        $user = Auth::user();
        abort_unless($user instanceof Authenticatable && Course::accessibleTo($user)->whereKey($course->id)->exists(), 403);

        $packageRoot = $this->resolvePackageRoot($document);
        abort_if($packageRoot === null, 404);

        // Path-based URLs (e.g. /lms/scorm-package/1/index.html) let relative asset paths resolve correctly.
        $relativePath = $entry ?? (string) $request->query('entry', $document->getScormLaunchPath());
        $relativePath = ltrim(str_replace('\\', '/', $relativePath), '/');
        abort_if(str_contains($relativePath, '..'), 404);

        $fullPath = $packageRoot.'/'.$relativePath;
        $realPackageRoot = realpath($packageRoot);
        abort_if($realPackageRoot === false, 404);

        $realFile = realpath($fullPath);
        if ($realFile === false || ! is_file($realFile)) {
            if ($this->isRiseAiScenarioStubPath($relativePath)) {
                return response($this->riseAiScenarioStubScript(), 200, [
                    'Content-Type' => 'application/javascript; charset=UTF-8',
                    'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
                    'X-Content-Type-Options' => 'nosniff',
                ]);
            }

            abort(404);
        }

        abort_unless(str_starts_with($realFile, $realPackageRoot), 404);

        $mimeType = $this->mimeType($realFile);
        $headers = $this->headersForMimeType($mimeType);

        if (in_array($mimeType, ['text/html'], true)) {
            $content = file_get_contents($realFile);
            if (is_string($content)) {
                $original = $content;
                $content = $this->ensureRiseAiScenarioManifest($content);
                $content = $this->inlineRiseRuntimeData($content, $realFile);

                if ($course->isEmbeddedPlayer()) {
                    if ($course->completionMode() === CompletionMode::Html5) {
                        $content = $this->injectHtml5BridgeIntoHtml($content);
                    }

                    if ($course->completionMode() === CompletionMode::Scorm12) {
                        $content = $this->injectScorm12EmbeddedBridgesIntoHtml($content, $course, $relativePath, $user);
                    }
                }

                if ($content !== $original || $course->isEmbeddedPlayer()) {
                    // Injected bridges and the scenario manifest change per request; do not cache the player HTML.
                    $headers['Cache-Control'] = 'no-store, no-cache, must-revalidate, max-age=0';
                    $headers['Pragma'] = 'no-cache';

                    return response($content, 200, $headers);
                }
            }
        }

        if ($mimeType === 'application/javascript' && str_contains($relativePath, 'lib/rise/')) {
            $patched = $this->riseCourseProgressScript($realFile);

            if ($patched !== null) {
                return $this->cachedRiseProgressResponse($request, $patched);
            }
        }

        return response()->file($realFile, $headers);
    }

    /**
     * Older Rise exports start an ai_scenario remote that the zip never shipped.
     * The player stays on "Your content is loading" when that lookup throws.
     * Point the manifest at the stub entry served below when the real one is absent.
     */
    private function ensureRiseAiScenarioManifest(string $content): string
    {
        if (! str_contains($content, '__CONFIG__')) {
            return $content;
        }

        $updated = preg_replace_callback(
            '/(<script\b[^>]*\bid=["\']__CONFIG__["\'][^>]*>)(.*?)(<\/script>)/s',
            function (array $matches): string {
                $config = json_decode($matches[2], true);

                if (! is_array($config)) {
                    return $matches[0];
                }

                $manifest = $config['remoteManifest'] ?? null;

                if (! is_array($manifest) || array_key_exists('ai_scenario', $manifest)) {
                    return $matches[0];
                }

                $manifest['ai_scenario'] = ['.js' => ['ai-scenario/entry.js']];
                $config['remoteManifest'] = $manifest;
                $encoded = json_encode($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

                if (! is_string($encoded)) {
                    return $matches[0];
                }

                return $matches[1].$encoded.$matches[3];
            },
            $content,
            1,
        );

        return is_string($updated) ? $updated : $content;
    }

    /**
     * Rise waits up to 10 seconds for runtime-data.js to call __jsonp.
     * That script is inserted while the parser is still in the head, so it often
     * runs only after the player bundle — after the listener has already timed out —
     * and the course stays on "Your content is loading".
     * Deliver the same call inline, immediately after the loader that registers __jsonp.
     */
    private function inlineRiseRuntimeData(string $content, string $htmlFile): string
    {
        if (str_contains($content, 'data-lms-rise-runtime-data')) {
            return $content;
        }

        $runtimeFile = dirname($htmlFile).'/runtime-data.js';

        if (! is_file($runtimeFile)) {
            return $content;
        }

        $payload = file_get_contents($runtimeFile);

        if (! is_string($payload) || ! $this->isRiseRuntimeDataScript($payload)) {
            return $content;
        }

        $script = '<script data-lms-rise-runtime-data="1">'.trim($payload).'</script>';
        $updated = preg_replace(
            '/(<script\b[^>]*\bsrc=["\'][^"\']*\/dist\/[^"\']+\.js["\'][^>]*>\s*<\/script>)/i',
            '$1'.$script,
            $content,
            1,
        );

        return is_string($updated) ? $updated : $content;
    }

    private function isRiseRuntimeDataScript(string $payload): bool
    {
        $payload = trim($payload);
        $prefix = '__jsonp("runtime-data.js","';
        $suffix = '");';

        if (! str_starts_with($payload, $prefix) || ! str_ends_with($payload, $suffix)) {
            return false;
        }

        $encoded = substr($payload, strlen($prefix), -strlen($suffix));

        return $encoded !== '' && base64_decode($encoded, true) !== false;
    }

    /**
     * Current Rise builds keep the sidebar at 0% until a lesson is fully complete,
     * and only then write the course percent. Count in-progress lesson percents
     * the same way, including on the next launch.
     *
     * The patch is the same for every learner until the package file changes.
     * Cache it in the worker, and let the browser revalidate with an ETag so a
     * later launch does not download the bundle again.
     *
     * @return array{body: string, etag: string, lastModified: int}|null
     */
    private function riseCourseProgressScript(string $realFile): ?array
    {
        /** @var array<string, array{body: string, etag: string, lastModified: int}|null> $cache */
        static $cache = [];

        $mtime = filemtime($realFile);
        $key = $realFile.'|'.(is_int($mtime) ? $mtime : 0);

        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }

        $content = file_get_contents($realFile);

        if (! is_string($content)) {
            return $cache[$key] = null;
        }

        $replacements = [
            'function Zx(e){const{lessons:t={}}=e,n=Object.keys(t).length;if(n===0)return 0;const s=Object.values(t).filter(r=>r.isComplete).length;return Math.round(s/n*100)}' => 'function Zx(e){const{lessons:t={}}=e,n=Object.keys(t).length;if(n===0)return 0;const s=Object.values(t).reduce((a,r)=>a+(Number(r.percentComplete)||(r.isComplete?100:0)),0);return Math.round(s/n)}',
            'function Et({lessonId:e,nextCourseProgress:t,prevCourseProgress:n}){const s=t.lessons[e],r=n.lessons[e];if(s&&!OA()(s,r)&&(v7(s),BA({lessonId:e,courseProgress:t,prevCourseProgress:n})),DA({lessonId:e,prevCourseProgress:n,nextCourseProgress:t})){const i=Zx(n),a=Zx(t),c=a!==i,l={...t,percentComplete:a};return c&&(_A({courseProgress:l,lessonProgress:s}),l.percentComplete!=null&&x7(l.percentComplete)),l}return t}' => 'function Et({lessonId:e,nextCourseProgress:t,prevCourseProgress:n}){const s=t.lessons[e],r=n.lessons[e],i=s&&!OA()(s,r);if(i){v7(s);BA({lessonId:e,courseProgress:t,prevCourseProgress:n})}const o=DA({lessonId:e,prevCourseProgress:n,nextCourseProgress:t});if(!(i||o))return t;const a=Zx(n),c=Zx(t),l={...t,percentComplete:c};return c!==a&&(_A({courseProgress:l,lessonProgress:s}),o&&l.percentComplete!=null&&x7(l.percentComplete)),l}',
            'const r=Mj({lessons:i=>df(s,i)},e);return Dn()("percentComplete",qn()(0,"p",t),r)' => 'const r=Mj({lessons:i=>df(s,i)},e);const o=Dn()("percentComplete",qn()(0,"p",t),r);const a=Zx(o);return a>0?{...o,percentComplete:a}:o',
        ];

        $patched = str_replace(array_keys($replacements), array_values($replacements), $content);

        if ($patched === $content) {
            return $cache[$key] = null;
        }

        return $cache[$key] = [
            'body' => $patched,
            'etag' => hash('xxh128', $patched),
            'lastModified' => is_int($mtime) ? $mtime : 0,
        ];
    }

    /**
     * @param  array{body: string, etag: string, lastModified: int}  $patched
     */
    private function cachedRiseProgressResponse(Request $request, array $patched): Response
    {
        $response = response($patched['body'], 200, $this->headersForMimeType('application/javascript'));
        $response->setEtag($patched['etag']);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('max-age', '0');
        $response->headers->addCacheControlDirective('must-revalidate');

        if ($patched['lastModified'] > 0) {
            $lastModified = DateTimeImmutable::createFromFormat('U', (string) $patched['lastModified']);

            if ($lastModified instanceof DateTimeImmutable) {
                $response->setLastModified($lastModified);
            }
        }

        $response->isNotModified($request);

        return $response;
    }

    private function isRiseAiScenarioStubPath(string $relativePath): bool
    {
        return (bool) preg_match('#(?:^|/)lib/ai-scenario/entry\.js$#i', $relativePath);
    }

    private function riseAiScenarioStubScript(): string
    {
        return <<<'JS'
window.ai_scenario = window.ai_scenario || {
    init: function () {
        return Promise.resolve();
    },
    get: function () {
        return Promise.resolve(function () {
            return {};
        });
    },
};
JS;
    }

    private function injectHtml5BridgeIntoHtml(string $content): string
    {
        $script = view('filament-lms::components.html5-package-bridge-script')->render();

        return $this->injectScriptIntoHtml($content, $script);
    }

    private function injectScorm12EmbeddedBridgesIntoHtml(string $content, Course $course, string $relativePath, Authenticatable $user): string
    {
        $commitUrl = route('filament-lms.scorm-commit.store', ['course' => $course]);
        $cmi = app(ScormProgressService::class)->cmiDataFor($course, $user);

        if (! str_contains($content, 'data-lms-scorm-api-bridge')) {
            $apiBridge = view('filament-lms::components.scorm-api-bridge-script', [
                'commitUrl' => $commitUrl,
                'cmi' => $cmi,
            ])->render();
            $content = $this->injectScriptIntoHead($content, $apiBridge);
        }

        if ($this->isRiseScormContentPage($relativePath) && ! str_contains($content, 'data-lms-rise-scorm-content-bridge')) {
            $riseBridge = view('filament-lms::components.rise-scorm-content-bridge-script', [
                'commitUrl' => $commitUrl,
            ])->render();
            $content = $this->injectScriptIntoHtml($content, $riseBridge);
        }

        if ($this->usesStorylineRusticiDriver($content) && ! str_contains($content, 'data-lms-storyline-rustici-driver-hook')) {
            $rusticiHook = view('filament-lms::components.storyline-rustici-driver-hook-script', [
                'commitUrl' => $commitUrl,
            ])->render();
            $content = $this->injectScriptAfterScormDriver($content, $rusticiHook);
        }

        return $this->injectStorylineScormBridgeIntoHtml($content, $course, $relativePath);
    }

    private function injectStorylineScormBridgeIntoHtml(string $content, Course $course, string $relativePath): string
    {
        if (str_contains($content, 'data-lms-storyline-scorm-bridge')) {
            return $content;
        }

        // Storyline-only: wraps SetBookmark/etc. and polls for those globals every 50ms.
        // Rise (and other non-Storyline) HTML must not get this — those intervals never clear.
        if (! $this->shouldInjectStorylineScormBridge($content, $relativePath)) {
            return $content;
        }

        $script = view('filament-lms::components.storyline-scorm-bridge-script', [
            'commitUrl' => route('filament-lms.scorm-commit.store', ['course' => $course]),
        ])->render();

        if ($this->isStorylineLaunchPage($relativePath) && str_contains($content, 'bootstrapper.min.js')) {
            return $this->injectScriptAfterBootstrapper($content, $script);
        }

        return $this->injectScriptIntoHtml($content, $script);
    }

    private function shouldInjectStorylineScormBridge(string $content, string $relativePath): bool
    {
        return $this->isStorylineLaunchPage($relativePath)
            || str_contains($content, 'bootstrapper.min.js');
    }

    private function isRiseScormContentPage(string $relativePath): bool
    {
        $normalized = mb_strtolower($relativePath);

        return str_contains($normalized, 'scormcontent/')
            && (str_ends_with($normalized, '.html') || str_ends_with($normalized, '.htm'));
    }

    private function isStorylineLaunchPage(string $relativePath): bool
    {
        $normalized = mb_strtolower($relativePath);

        return str_ends_with($normalized, 'index_lms.html');
    }

    private function usesStorylineRusticiDriver(string $content): bool
    {
        return str_contains($content, 'lms/scormdriver.js');
    }

    private function injectScriptAfterScormDriver(string $content, string $script): string
    {
        $updated = preg_replace(
            '/(<script[^>]*lms\/scormdriver\.js[^>]*><\/script>)/i',
            '$1'.$script,
            $content,
            1,
        );

        if (is_string($updated) && $updated !== $content) {
            return $updated;
        }

        return $this->injectScriptIntoHead($content, $script);
    }

    private function injectScriptIntoHead(string $content, string $script): string
    {
        if (str_contains($content, '</head>')) {
            return str_replace('</head>', $script.'</head>', $content);
        }

        if (str_contains($content, '<body')) {
            return preg_replace('/<body\b/i', $script.'<body', $content, 1) ?? ($script.$content);
        }

        return $script.$content;
    }

    private function injectScriptIntoHtml(string $content, string $script): string
    {
        if (str_contains($content, '</body>')) {
            return str_replace('</body>', $script.'</body>', $content);
        }

        return $content.$script;
    }

    private function injectScriptAfterBootstrapper(string $content, string $script): string
    {
        $updated = preg_replace(
            '/(<script[^>]*bootstrapper\.min\.js[^>]*><\/script>)/i',
            '$1'.$script,
            $content,
            1,
        );

        if (is_string($updated) && $updated !== $content) {
            return $updated;
        }

        return $this->injectScriptIntoHtml($content, $script);
    }

    private function resolvePackageRoot(Document $document): ?string
    {
        if ($document->package_path === null || $document->package_path === '') {
            return null;
        }

        $disk = $document->package_disk ?: (string) config('filament-lms.common_cartridge_import.storage_disk', 'local');
        $configuredRoot = Storage::disk($disk)->path($document->package_path);

        if (is_dir($configuredRoot)) {
            return $configuredRoot;
        }

        // Imports before Laravel 12 disk layout stored packages under storage/app/ directly.
        $legacyRoot = storage_path('app/'.$document->package_path);

        return is_dir($legacyRoot) ? $legacyRoot : null;
    }

    private function resolveCourseForDocument(Document $document): ?Course
    {
        $step = Step::query()
            ->where('material_type', 'document')
            ->where('material_id', $document->id)
            ->with('lesson.course')
            ->first();

        return $step?->lesson?->course;
    }

    private function mimeType(string $path): string
    {
        $extension = mb_strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return match ($extension) {
            'html', 'htm' => 'text/html',
            'js' => 'application/javascript',
            'css' => 'text/css',
            'json' => 'application/json',
            'xml' => 'application/xml',
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'svg' => 'image/svg+xml',
            'woff' => 'font/woff',
            'woff2' => 'font/woff2',
            'ttf' => 'font/ttf',
            'mp3' => 'audio/mpeg',
            'mp4' => 'video/mp4',
            default => 'application/octet-stream',
        };
    }

    /**
     * @return array<string, string>
     */
    private function headersForMimeType(string $mimeType): array
    {
        $headers = [
            'Content-Type' => $mimeType,
        ];

        if ($mimeType === 'image/svg+xml') {
            $headers['Content-Security-Policy'] = "script-src 'none'; sandbox";
            $headers['X-Content-Type-Options'] = 'nosniff';
        }

        return $headers;
    }
}
