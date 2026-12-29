<script data-lms-scorm-api-bridge="1">
(function () {
    const commitUrl = @json($commitUrl);
    const csrfToken = @json(csrf_token());
    const initialCmi = @json($cmi ?? []);
    const store = {
        'cmi.core.student_id': initialCmi['cmi.core.student_id'] || '',
        'cmi.core.student_name': initialCmi['cmi.core.student_name'] || '',
        'cmi.core.lesson_status': initialCmi['cmi.core.lesson_status'] || 'not attempted',
        'cmi.core.lesson_location': initialCmi['cmi.core.lesson_location'] || '',
        'cmi.suspend_data': initialCmi['cmi.suspend_data'] || '',
        'cmi.core.score.raw': initialCmi['cmi.core.score.raw'] || '',
        'cmi.core.exit': '',
        'cmi.core.entry': initialCmi['cmi.core.entry'] || 'ab-initio',
    };
    let initialized = false;
    let lessonsReadySent = false;

    function postCommit(extra = {}) {
        const body = {
            lesson_status: store['cmi.core.lesson_status'] || null,
            lesson_location: store['cmi.core.lesson_location'] || null,
            suspend_data: store['cmi.suspend_data'] || null,
            score: store['cmi.core.score.raw'] || null,
            exit: store['cmi.core.exit'] || null,
            ...extra,
        };

        return fetch(commitUrl, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': csrfToken,
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
            body: JSON.stringify(body),
        }).then(async (response) => {
            if (! response?.ok) {
                return response;
            }

            let payload = null;

            try {
                payload = await response.clone().json();
            } catch (e) {
                payload = null;
            }

            if (payload?.course_complete) {
                notifyLessonsReady();
            }

            return response;
        }).catch(() => null);
    }

    function notifyLessonsReady() {
        if (lessonsReadySent) {
            return;
        }

        lessonsReadySent = true;
        const origin = window.location.origin;

        if (window.parent !== window) {
            window.parent.postMessage({ type: 'lms-scorm-lessons-ready' }, origin);
        } else {
            window.dispatchEvent(new CustomEvent('scorm-lessons-ready'));
        }
    }

    function maybeDispatchCourseComplete(status) {
        const normalized = String(status ?? '').toLowerCase();

        if (normalized !== 'completed' && normalized !== 'passed') {
            return;
        }

        const origin = window.location.origin;

        if (window.parent !== window) {
            window.parent.postMessage({ type: 'lms-scorm-course-complete' }, origin);
        } else {
            window.dispatchEvent(new CustomEvent('scorm-course-complete'));
        }
    }

    function commitAndMaybeComplete(status) {
        return postCommit().then((response) => {
            if (response?.ok) {
                maybeDispatchCourseComplete(status);
            }
        });
    }

    function apiMethod(name, impl) {
        return function () {
            try {
                return impl.apply(this, arguments);
            } catch (e) {
                return 'false';
            }
        };
    }

    window.IsLmsPresent = function () {
        return true;
    };

    window.API = {
        LMSInitialize: apiMethod('LMSInitialize', function () {
            initialized = true;
            const status = store['cmi.core.lesson_status'];

            if (! status || status === 'not attempted') {
                store['cmi.core.lesson_status'] = 'incomplete';
            }

            postCommit({ initialized: true });
            return 'true';
        }),
        LMSFinish: apiMethod('LMSFinish', function () {
            postCommit({ finished: true });
            return 'true';
        }),
        LMSGetValue: apiMethod('LMSGetValue', function (element) {
            return store[element] ?? '';
        }),
        LMSSetValue: apiMethod('LMSSetValue', function (element, value) {
            store[element] = String(value ?? '');
            if (element === 'cmi.core.lesson_status') {
                commitAndMaybeComplete(value);
            } else if (
                element === 'cmi.core.lesson_location'
                || element === 'cmi.suspend_data'
                || element === 'cmi.core.score.raw'
                || element === 'cmi.core.exit'
            ) {
                postCommit();
            }
            return 'true';
        }),
        LMSCommit: apiMethod('LMSCommit', function () {
            const status = store['cmi.core.lesson_status'];
            const hasProgress = Boolean(store['cmi.core.lesson_location'] || store['cmi.suspend_data']);
            const normalizedStatus = String(status ?? '').toLowerCase();

            if (hasProgress || normalizedStatus === 'completed' || normalizedStatus === 'passed') {
                commitAndMaybeComplete(status);
            }

            return 'true';
        }),
        LMSGetLastError: function () { return '0'; },
        LMSGetErrorString: function () { return 'No error'; },
        LMSGetDiagnostic: function () { return 'No error'; },
    };
})();
</script>
