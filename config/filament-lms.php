<?php

use App\Models\User;
use Tapp\FilamentCertificateBuilder\Filament\Resources\CertificateTemplates\CertificateTemplateResource;

return [
    'theme' => 'default',
    'font' => 'Poppins',
    'home_url' => '/lms',
    'brand_name' => 'LMS',
    'brand_logo' => '',
    'brand_logo_height' => null,

    // Falls back to brand_logo if not set. Recommended max height: 90px for optimal certificate layout
    'certificate_logo' => '',

    // Show signature lines on certificates
    'certificate_show_signatures' => true,

    // Show unique certificate ID
    'certificate_show_id' => true,

    /*
    |--------------------------------------------------------------------------
    | Certificate PDF downloads
    |--------------------------------------------------------------------------
    |
    | Default (no FILAMENT_LMS_CERTIFICATE_PDF_DRIVER): browsershot — existing
    | Forge/sites keep working with zero env changes.
    |
    | When the driver env is unset and Cloudflare credentials are present
    | (CLOUDFLARE_ACCOUNT_ID + CLOUDFLARE_BROWSER_RENDERING_API_TOKEN or
    | CLOUDFLARE_API_TOKEN), the package auto-selects cloudflare Browser
    | Rendering. Explicit FILAMENT_LMS_CERTIFICATE_PDF_DRIVER=cloudflare or
    | browsershot always wins.
    |
    | Laravel Cloud / new setups (Portal):
    |   CLOUDFLARE_BROWSER_RENDERING_API_TOKEN=...  (preferred; Browser Rendering Edit)
    |   CLOUDFLARE_API_TOKEN=...                    (fallback if a single Cloudflare token is enough)
    |   CLOUDFLARE_ACCOUNT_ID=...
    |   FILAMENT_LMS_CERTIFICATE_PDF_DRIVER=cloudflare  (optional; auto when creds exist)
    |
    | Credentials may also live under config/services.php as
    | services.cloudflare.api_token / account_id.
    */
    'certificates' => [
        'pdf' => [
            'driver' => env('FILAMENT_LMS_CERTIFICATE_PDF_DRIVER'),
            'landscape' => true,
            'print_background' => true,
            'cloudflare' => [
                'api_token' => env('CLOUDFLARE_BROWSER_RENDERING_API_TOKEN', env('CLOUDFLARE_API_TOKEN')),
                'account_id' => env('CLOUDFLARE_ACCOUNT_ID'),
                'timeout' => 60,
            ],
            'browsershot' => [
                // load returns when the document finishes. networkidle0 waits
                // until every connection is idle and times out when a template
                // image (or a Cloudflare challenge in front of it) never does.
                // wait_until_network_idle is no longer read.
                'wait_until' => env('FILAMENT_LMS_CERTIFICATE_PDF_WAIT_UNTIL', 'load'),
                // Seconds. Chromium navigation timeout and the Node process timeout.
                'timeout' => (int) env('FILAMENT_LMS_CERTIFICATE_PDF_TIMEOUT', 30),
            ],
            // Shared by Browsershot and Cloudflare. max_total_bytes caps the
            // data-URI text embedded in the HTML, well under Cloudflare's 50 MB
            // Browser Rendering request limit.
            'inline' => [
                'max_bytes' => 5_000_000,
                'max_total_bytes' => 20_000_000,
                'remote_timeout' => 5,
            ],
        ],
    ],

    'vite_theme' => '',
    'colors' => [],
    // Enable top navigation on the LMS dashboard (courses list page).
    // Note: This only affects the dashboard. Course pages always use sidebar navigation.
    'top_navigation' => false,
    'show_exit_lms_link' => true,
    'exit_lms_label' => 'Exit LMS',

    // Match Filament panel sidebarCollapsibleOnDesktop(). Default false preserves historic layout.
    'sidebar_collapsible_on_desktop' => false,

    /*
    | Primary LMS panel navigation.
    |
    | mode:
    |   - native: "Courses" item (+ LmsNavigation hooks); on course pages the main sidebar
    |     becomes the lesson/step tree when course_context is replace_sidebar (default).
    |   - mirror_panel: primary nav from another Filament panel (mirror_panel_id), e.g. "app".
    |     The LMS entry is normalized to lms_item_label and the LMS dashboard URL.
    |
    | course_context:
    |   - replace_sidebar: current behavior — main sidebar swaps to lessons/steps inside a course.
    |   - sub_navigation: keep primary nav; show lessons/steps via page getSubNavigation().
    */
    'navigation' => [
        'mode' => 'native',
        'mirror_panel_id' => null,
        'course_context' => 'replace_sidebar',
        'lms_item_label' => 'LMS',
    ],

    // If true, users only see courses they are assigned to via lms_course_user. If false, all courses are visible.
    'restrict_course_visibility' => false,

    // User model class for course assignments
    // @phpstan-ignore-next-line - User model is defined in consuming application
    'user_model' => User::class,

    // User search columns for relation managers
    'user_search_columns' => [
        'first_name',
        'last_name',
        'email',
    ],

    /*
    |--------------------------------------------------------------------------
    | Dynamic user groups
    |--------------------------------------------------------------------------
    |
    | Assign courses to users by criteria instead of attaching individuals.
    | Set criteria_provider to a class implementing
    | Tapp\FilamentLms\UserGroups\Contracts\UserGroupCriteriaProvider.
    | When null, the "Assigned User Groups" tab is hidden.
    |
    */
    'user_groups' => [
        'criteria_provider' => null,
        'max_rules' => 100,
        'max_nesting_depth' => 10,
        'sync_queue' => true,
        'refresh_on_user_save' => true,
        'display_columns' => [
            'name',
            'email',
        ],
        'search_columns' => null,
    ],

    // Course search columns for relation managers
    'course_search_columns' => [
        'name',
        'external_id',
    ],

    // User name columns for the course progress report. Use ['first_name', 'last_name'] when the
    // users table has first_name and last_name, or ['name'] when it has a single name column.
    'report_user_name_columns' => ['first_name', 'last_name'],

    // Media URL configuration
    'media' => [
        // If true, generates signed URLs for private storage (S3, etc.)
        'use_signed_urls' => false,
        // Default expiration time for signed URLs in minutes (default: 60 minutes)
        'signed_url_expiration' => 60,
    ],

    // Credits configuration
    'credits_enabled' => false,
    'credits_label' => 'Credits',
    'credits_repeater_label' => 'Credits',
    'credits_add_action_label' => 'Add credits',

    // Multi-Tenancy configuration
    'tenancy' => [
        // Enable tenancy support
        // When enabled, LMS URLs will be scoped to tenants: /lms/{tenant}/...
        // Example: /lms/acme-corp/courses, /lms/acme-corp/certificates/...
        //
        // When enabled, a global scope automatically filters all LMS queries
        // (Course, Lesson, Step, Document, Video, Image, Link, Test, StepUser) to the
        // current tenant. This prevents cross-tenant data access.
        //
        // This uses a model-level scope (not Filament's Resource-level scope) for:
        // - Consistent filtering across both admin Resources and LMS Pages
        // - Better performance (single scope, no runtime checks)
        // - Simpler architecture
        //
        // To bypass tenant filtering (e.g., for admin operations), use:
        // - Course::withoutTenantScope()->get() - Access all tenants
        // - Course::forTenant($tenantId)->get() - Access specific tenant
        'enabled' => false,

        // The Tenant model class (e.g., App\Models\Team::class, App\Models\Organization::class)
        'model' => null,

        // The tenant relationship name (defaults to snake_case of tenant model class name)
        // For example: Team::class -> 'team', Organization::class -> 'organization'
        // This should match what you configure in your Filament Panel:
        // ->tenantOwnershipRelationshipName('team')
        'relationship_name' => null,

        // The tenant column name (defaults to snake_case of tenant model class name + '_id')
        // You can override this if needed
        'column' => null,

        // The attribute to use for URL routing (slugAttribute)
        // Common values: 'slug', 'id', 'uuid'
        // Defaults to 'slug' if not specified
        // This should match your tenant model's route key name (getRouteKeyName())
        'slug_attribute' => 'slug',

        // Permission checking: Your User model must implement:
        // 1. FilamentUser contract with canAccessPanel(Panel $panel): bool
        //    - This controls whether the user can access the LMS panel at all
        // 2. HasTenants contract with these methods:
        //    - getTenants(Panel $panel): Collection - Returns all tenants the user can access
        //    - canAccessTenant(Model $tenant): bool - Checks if user can access a specific tenant
        //
        // Example implementation:
        // public function getTenants(Panel $panel): Collection {
        //     return $this->teams; // Returns user's teams
        // }
        // public function canAccessTenant(Model $tenant): bool {
        //     return $this->teams()->whereKey($tenant)->exists();
        // }
    ],

    /*
    |--------------------------------------------------------------------------
    | Plugin integrations
    |--------------------------------------------------------------------------
    |
    | Integrations with other Filament packages. Certificate builder is required
    | (Composer dependency). Filament Library remains optional.
    |
    */
    'integrations' => [
        'filament_library' => [
            // When true (and tapp/filament-library is installed), Step materials may reference Library items.
            'enabled' => false,

            // Max rows returned when searching library files or links on the Step form.
            'material_select_limit' => 200,
        ],

        'certificate_builder' => [
            // Required for course certificates (tapp/filament-certificate-builder is a Composer require).
            'enabled' => true,

            // Token set key from config/certificate-builder.php used for new course templates.
            'token_set' => 'course',

            // Filament resource used after creating a template from Edit Course.
            'template_resource' => CertificateTemplateResource::class,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Filament resource class overrides
    |--------------------------------------------------------------------------
    |
    | Optional map of short keys to custom Filament Resource classes
    | Only keys listed below are recognized; each value must
    | be a class extending Filament\Resources\Resource.
    |
    | Example (in your app's config/filament-lms.php):
    |
    | 'resources' => [
    |     'CourseResource' => \App\Filament\Resources\Lms\CourseResource::class,
    | ],
    |
    | Keys: CourseResource, LessonResource, StepResource, VideoResource, DocumentResource,
    | LinkResource, TestResource, ImageResource, CreditCategoryResource (when credits_enabled).
    |
    */
    'resources' => [],

    /*
    |--------------------------------------------------------------------------
    | Common Cartridge / SCORM import
    |--------------------------------------------------------------------------
    */
    /*
    |--------------------------------------------------------------------------
    | Embedded player completion guards
    |--------------------------------------------------------------------------
    */
    'embedded_player_min_session_seconds' => 90,
    'embedded_player_min_session_seconds_html5' => 300,

    // When true, incoming SCORM commit payloads are logged at debug level for troubleshooting.
    // Override in the consuming app's config/filament-lms.php (e.g. env('FILAMENT_LMS_DEBUG_SCORM_COMMITS', false)).
    'debug_scorm_commits' => false,

    'common_cartridge_import' => [
        'delete_after_success' => true,
        // Staging disk for UI uploads and extracted packages. Must be a local filesystem disk
        // because ZipArchive requires a filesystem path. Retained SCORM assets use this disk too.
        'storage_disk' => 'local',
        'storage_directory' => 'filament-lms/cartridge-imports',
        'default_import_path' => null,
        'retain_extracted_packages' => true,
        'packages_directory' => 'lms-scorm-packages',
        // Max ZIP upload size in kilobytes (512000 = ~500 MB). Also applied to Livewire temporary
        // upload rules. Ensure php.ini upload_max_filesize and post_max_size meet or exceed this.
        'max_upload_size_kb' => 512000,
        // Livewire temporary upload timeout in minutes for large SCORM packages.
        'max_upload_time_minutes' => 10,
        /*
        | Chunked (multipart) SCORM ZIP uploads via spykapps/filament-uppy-upload.
        | When enabled and that package is installed, the Import SCORM Package action uses
        | Uppy instead of Filament FileUpload so large packages stay under Cloudflare's
        | ~100MB request limit. Requires: composer require spykapps/filament-uppy-upload
        */
        'multipart_upload' => [
            'enabled' => false,
            // Chunk size in bytes (5MB works well with Cloudflare).
            'chunk_size' => 5 * 1024 * 1024,
        ],
    ],

    // Optional path to Node binary for Articulate slide JSON extraction
    'node_binary' => null,

    /*
    |--------------------------------------------------------------------------
    | Course evaluations
    |--------------------------------------------------------------------------
    |
    | When enabled, primary courses may link to a required evaluation course
    | via evaluation_course_id. Learners are auto-assigned after completing
    | the primary course and must finish the evaluation before the primary
    | course is marked complete or a certificate is issued.
    |
    */
    'evaluations' => [
        'enabled' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Integrated course editor
    |--------------------------------------------------------------------------
    |
    | mode:
    |   - legacy: Edit Course keeps the 4.8 relation-manager layout.
    |   - builder: Details, Curriculum, and Access tabs, with lessons and
    |     steps edited from the course page.
    |
    | The default is legacy so existing admin screens stay unchanged until
    | an app opts in. No migrations are required to switch modes.
    | Lesson, Step, and material resources stay in the LMS navigation group.
    | show_content_resources hides those navigation items when false.
    | Courses stay in the group either way. The resources remain registered.
    |
    | Editor labels and descriptions live in the package language file
    | resources/lang/en/course-editor.php. Publish them with
    | `php artisan vendor:publish --tag=filament-lms-translations`
    | and edit lang/vendor/filament-lms/en/course-editor.php.
    |
    */
    'course_editor' => [
        'mode' => 'legacy',
        'show_content_resources' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Sanctum token UI
    |--------------------------------------------------------------------------
    |
    | When enabled, Lms::make() attaches Devtical SanctumPlugin to the admin
    | panel so admins can mint personal access tokens. Set to false and call
    | SanctumPlugin::make() from the host panel to own registration yourself.
    |
    | authorize_lms_admin gates the Sanctum page and user-menu link with
    | isLmsAdmin() so only users who can call HTTP MCP can mint tokens.
    |
    */
    'sanctum_ui' => [
        'enabled' => true,
        'authorize_lms_admin' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | MCP server
    |--------------------------------------------------------------------------
    |
    | The package registers a local stdio server named `filament-lms` and an
    | HTTP server at POST /mcp/lms. HTTP is on by default, behind Sanctum,
    | throttle:mcp, and isLmsAdmin(). Set web to false to unpublish the route.
    | Set enabled to false to skip stdio registration.
    | Both stay out of the way when the host app registers its own server on the
    | same handle or path, for example in routes/ai.php.
    | contribute_abilities merges MCP tool names into filament-sanctum.abilities.list.
    |
    */
    'mcp' => [
        'enabled' => true,
        'web' => true,
        'contribute_abilities' => true,
    ],
];
