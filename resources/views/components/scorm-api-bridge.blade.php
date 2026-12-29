@php
    use Illuminate\Contracts\Auth\Authenticatable;
    use Illuminate\Support\Facades\Auth;
    use Tapp\FilamentLms\Models\Course;
    use Tapp\FilamentLms\Services\ScormProgressService;

    /** @var \Tapp\FilamentLms\Models\Course|null $course */
    $learner = Auth::user();
    $cmi = isset($course) && $course instanceof Course && $learner instanceof Authenticatable
        ? app(ScormProgressService::class)->cmiDataFor($course, $learner)
        : [];
@endphp
@include('filament-lms::components.scorm-api-bridge-script', [
    'commitUrl' => $commitUrl,
    'cmi' => $cmi,
])
<script>
(function () {
    window.addEventListener('message', function (event) {
        if (event.origin !== window.location.origin) {
            return;
        }

        const data = event.data;

        if (! data || (data.type !== 'lms-scorm-lessons-ready' && data.type !== 'lms-scorm-course-complete')) {
            return;
        }

        if (data.type === 'lms-scorm-lessons-ready') {
            window.dispatchEvent(new CustomEvent('scorm-lessons-ready'));

            return;
        }

        window.dispatchEvent(new CustomEvent('scorm-course-complete'));
    });
})();
</script>
