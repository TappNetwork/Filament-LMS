# Filament LMS

An opinionated LMS plugin for Filament containing a user facing LMS panel and Resources for an existing admin panel

## Version Compatibility
 
Filament  | Filament LMS       | Documentation
:---------|:-------------------|:--------------
5.x       | 6.x                | Current, `6.x` branch (`tapp/filament-certificate-builder` required; the LMS panel has no login page, see [UPGRADING](UPGRADING.md))
5.x       | 5.x                | [Check the docs](https://github.com/TappNetwork/Filament-LMS/tree/5.x)
4.x / 5.x | 4.x                | [Check the docs](https://github.com/TappNetwork/Filament-LMS/tree/4.x)
3.x       | 1.x                | [Check the docs](https://github.com/TappNetwork/Filament-LMS/tree/1.x)

## Installation

### Add the following to composer.json

``` json
"minimum-stability": "dev"
```

```json
"repositories": {
    "tapp/filament-lms": {
        "type": "vcs",
        "url": "https://github.com/tappnetwork/filament-lms"
    },
    "tapp/filament-form-builder": {
        "type": "vcs",
        "url": "https://github.com/tappnetwork/filament-form-builder"
    }
},
```

or

```json
{
"repositories": [
        {
            "type": "vcs",
            "url": "https://github.com/tappnetwork/filament-lms"
        },
        {
            "type": "vcs",
            "url": "https://github.com/TappNetwork/Filament-Form-Builder"
        }
    ],
}
```

```bash
composer require tapp/filament-lms:"^6.0"
```

### Publish

Make sure that the [Filament Form Builder](https://github.com/TappNetwork/Filament-Form-Builder) migrations are published before.

Then publish the migrations:

``` sh
php artisan vendor:publish --tag=filament-lms-migrations
```

> [!WARNING]  
> If you are using multi-tenancy, please see the "Multi-Tenancy Support" section below **before** running migrations.

run migrations after publishing

### Optionally publish the translations

```bash
php artisan vendor:publish --tag=filament-lms-translations
```

That copies the file to `lang/vendor/filament-lms/en/course-editor.php`.

### Add plugin to admin panel

This will create resources that allow admin to manage course material.

``` php
class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->plugins([
                \Tapp\FilamentLms\Lms::make()
                    ->courseSort('name'),
                    // ->courseSort('created_at', 'desc') // newest first
                    // ->courseSort(fn ($query, string $direction) => $query->orderBy('name', $direction)),
            ])
    }
}
```

`courseSort()` sets the learner course catalog and the admin course list. The default is alphabetical by course name. The learner panel does not register this plugin; call `courseSort()` on the admin `Lms::make()` instance and the catalog uses that choice.

### Provide the app's login

The LMS panel (`/lms`) has no login page. Your app keeps its one login page, and guests on any LMS page are sent there.

1. Make sure the app has exactly one login page. That can be a frontend panel login, an admin panel login, or a custom `login` route.
2. Point Laravel's guest redirect at it in `bootstrap/app.php`:

```php
->withMiddleware(function (Middleware $middleware): void {
    $middleware->redirectGuestsTo(fn (): string => route('filament.app.auth.login'));
})
```

Without `redirectGuestsTo()`, Laravel redirects guests to the route named `login`, so that route must exist.

The redirect stores the LMS page in `url.intended`. Filament's login and any SSO callback that ends with `redirect()->intended(...)` send the learner back to that page.

### Prepare your User model

Your User model **must** use the `FilamentLmsUser` trait **and** implement the `FilamentLmsUserInterface` contract. The LMS step pages refuse to render for a user model that does not implement the interface (a `LogicException` is thrown explaining what is missing).

```php
use Illuminate\Foundation\Auth\User as Authenticatable;
use Tapp\FilamentLms\Contracts\FilamentLmsUserInterface;
use Tapp\FilamentLms\Traits\FilamentLmsUser;

class User extends Authenticatable implements FilamentLmsUserInterface
{
    use FilamentLmsUser;

    // ...
}
```

## MCP Server

The package can expose **write tools** for AI clients (Cursor, Claude Code, Claude Desktop) so a skill can create Course → Lesson → Step data. Draft titles, descriptions, and structure, then call these tools. Videos are hosted YouTube or Vimeo URLs — the package does not upload video files. Optional transcripts go on the step `text` field. New courses default to `is_private = true` (there is no draft flag).

The package requires `laravel/mcp` and `laravel/sanctum`. It registers a **local stdio** server when `filament-lms.mcp.enabled` is `true` (the default):

```php
Mcp::local('filament-lms', \Tapp\FilamentLms\Mcp\LmsServer::class);
```

Start it from the host app:

```bash
php artisan mcp:start filament-lms
```

Example Cursor MCP config:

```json
{
  "mcpServers": {
    "filament-lms": {
      "command": "php",
      "args": ["artisan", "mcp:start", "filament-lms"],
      "cwd": "/path/to/your-app"
    }
  }
}
```

### Web (remote Claude) + Sanctum

The package registers `POST /mcp/lms` with `auth:sanctum`, `throttle:mcp`, and `isLmsAdmin()`. Host leftover: `HasApiTokens` on the user model and the Sanctum `personal_access_tokens` table.

```bash
php artisan vendor:publish --tag=sanctum-migrations
php artisan migrate
php artisan lms:mcp-token admin@example.com --server-key=your-app
```

Issue that token only for an LMS admin (`isLmsAdmin()`). The command prints Claude Desktop JSON once. Send the token as `Authorization: Bearer …`.

Claude Desktop: Settings → Developer → Edit Config, merge the printed `mcpServers` entry, restart, then ask to list courses (`list_courses`).

Claude Code:

```bash
claude mcp add --transport http --scope user filament-lms \
  "{APP_URL}/mcp/lms" \
  --header "Authorization: Bearer {TOKEN}"
```

Cursor and Claude Desktop work with that header. Claude.ai custom connectors often prefer OAuth — if a token URL is rejected, that is a follow-up (Passport on the host, or Switchboard).

Turn off auto-registration with:

```php
// config/filament-lms.php
'mcp' => [
    'enabled' => false, // skip stdio
    'web' => false, // skip POST /mcp/lms
],
```

### Register the tools on your own server

An app that already runs its own MCP server can serve the LMS tools from it. Spread `LmsServer::TOOLS` into your server and add your own tools. Use `HasSanctumAbilities` to get the Sanctum ability list for every tool on your server:

```php
use Laravel\Mcp\Server;
use Tapp\FilamentLms\Mcp\Concerns\HasSanctumAbilities;
use Tapp\FilamentLms\Mcp\LmsServer;

class AppMcpServer extends Server
{
    use HasSanctumAbilities;

    protected array $tools = [
        ...LmsServer::TOOLS,
        \App\Mcp\Tools\CreateWidget::class,
    ];
}
```

Register it in `routes/ai.php`. Keep the `filament-lms` handle and the `/mcp/lms` path if existing clients and tokens must keep working:

```php
use Laravel\Mcp\Facades\Mcp;
use Tapp\FilamentLms\Http\Middleware\EnsureLmsMcpAdmin;

Mcp::local('filament-lms', AppMcpServer::class);
Mcp::web('/mcp/lms', AppMcpServer::class)
    ->middleware(['auth:sanctum', 'throttle:mcp', EnsureLmsMcpAdmin::class]);
```

The package registers its own servers after every provider boots. It skips the `filament-lms` handle and the `/mcp/lms` path when your app already registered them, so your server wins without a config change. The package always defines the `mcp` rate limiter unless your app defines it first. To add your own tools to the Filament Sanctum ability checkboxes, merge `AppMcpServer::sanctumAbilities()` into `filament-sanctum.abilities.list`.

Web requests that have `$request->user()` must be able to access the LMS Filament panel. Local stdio has no HTTP user — same trust model as tinker.

### v1 tools

Convenience:

- `create_video_course` — `name`, `description`, optional `slug` / `external_id` / `award` / flags, and nested `lessons[]` each with `steps[]` (`name`, `video_url`, optional `text` / `is_optional`)

Granular:

- `list_courses` / `get_course`
- `update_course` / `delete_course`
- `create_lesson` / `update_lesson` / `delete_lesson`
- `create_video_step` / `update_step` / `delete_step`

Course uniqueness matches the Filament form (`name`, `slug`, `external_id` unique; `external_id` regex `^[a-z][a-z0-9_]*$`). Award defaults to `default`. Completion mode defaults to `native`. Tools return created IDs and admin/learner URLs when those routes can be resolved.

### Deferred

Credits, evaluations, tests/forms, documents, SCORM, course images, user assignment, Switchboard, and a package REST API are out of scope for v1.

### Tailwind CSS Setup

This package uses Tailwind CSS classes in its Blade views. The configuration differs between Tailwind v3 and v4:

#### For Tailwind CSS v3

1. **Install Tailwind CSS** in your project (if not already installed):
```bash
npm install -D tailwindcss
npx tailwindcss init
```

2. **Configure Tailwind** to include the package's views in your `tailwind.config.js`:
```js
module.exports = {
  content: [
    // ... your existing content paths
    './vendor/tapp/filament-lms/resources/views/**/*.blade.php',
    './vendor/tapp/filament-form-builder/resources/views/**/*.blade.php',
  ],
  // ... rest of your config
}
```

3. **Include the package CSS** in your main CSS file (e.g., `resources/css/app.css`):
```css
@import 'tailwindcss/base';
@import 'tailwindcss/components';
@import 'tailwindcss/utilities';

/* Import the LMS package styles */
@import '../../vendor/tapp/filament-lms/dist/filament-lms.css';
```

4. **Build your CSS** to include both Tailwind and the package styles:
```bash
npm run build
```

#### For Tailwind CSS v4

1. **Install Tailwind CSS v4** in your project:
```bash
npm install -D @tailwindcss/vite@next
```

2. **Include the package CSS** in your main CSS file (e.g., `resources/css/app.css` or `resources/css/theme.css`):
```css
@import "tailwindcss";

/* Import the LMS package styles */
@import '../../vendor/tapp/filament-lms/dist/filament-lms.css';
```

3. **Build your CSS** to include both Tailwind and the package styles:
```bash
npm run build
```

**Note:** The package provides its own CSS for component-specific styling, while using Tailwind classes in views for layout and utilities. This approach ensures no dependency conflicts while maintaining the benefits of Tailwind CSS.

For more detailed Tailwind CSS configuration options, refer to the [official Tailwind CSS documentation](https://tailwindcss.com/docs).

# Development Reccomendations

- create the directory {project}/packages
- from within the packages directory, clone this repo
- (if necessary) add a type:path repository to project composer.json

## Multi-Tenancy Support

Filament LMS includes built-in support for multi-tenancy, allowing you to scope courses, lessons, steps, and all learning materials to specific tenants (e.g., teams, organizations, workspaces).

### ⚠️ Important: Enable Tenancy Before Migrations

**You MUST configure and enable tenancy in the config file BEFORE running the migrations.** The migrations check the tenancy configuration to determine whether to add tenant columns to the database tables. If you enable tenancy after running migrations, you'll need to manually add the tenant columns to your database.

### Quick Setup

1. **Configure tenancy in `config/filament-lms.php` BEFORE running migrations:**

```php
'tenancy' => [
    'enabled' => true,
    'model' => \App\Models\Team::class,
    'relationship_name' => 'team', // optional
    'column' => 'team_id', // optional
],
```

2. **Run migrations** (which will now include tenant columns):

```bash
php artisan migrate
```

3. **Implement required contracts on your User model:**

```php
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Support\Collection;
use Tapp\FilamentLms\Contracts\FilamentLmsUserInterface;
use Tapp\FilamentLms\Traits\FilamentLmsUser;

class User extends Authenticatable implements FilamentLmsUserInterface, FilamentUser, HasTenants
{
    use FilamentLmsUser;

    // Allow users to access the LMS panel
    public function canAccessPanel(Panel $panel): bool
    {
        return true; // Or add custom logic
    }

    // Define the teams relationship
    public function teams(): BelongsToMany
    {
        return $this->belongsToMany(Team::class);
    }

    // Return all teams the user can access
    public function getTenants(Panel $panel): Collection
    {
        return $this->teams;
    }

    // Check if user can access a specific team
    public function canAccessTenant(Model $tenant): bool
    {
        return $this->teams()->whereKey($tenant)->exists();
    }
}
```

4. **Implement HasName contract on your Tenant model:**

```php
use Filament\Models\Contracts\HasName;

class Team extends Model implements HasName
{
    public function getFilamentName(): string
    {
        return $this->name;
    }
}
```

### How It Works

Once tenancy is enabled:

**URL Structure Changes:**
- LMS URLs are now scoped to tenants: `/lms/{tenant}/...`
- Example: `/lms/acme-corp/courses`, `/lms/acme-corp/certificates/...`
- The `{tenant}` slug is automatically determined from your tenant model's route key

**Data Scoping:**
- All LMS queries are automatically scoped to the current tenant
- New courses, lessons, and materials are automatically associated with the current tenant
- Users can only access LMS content belonging to their current tenant

**Permission Checking:**
- Filament automatically verifies users have access to the tenant via `canAccessTenant()`
- Users can only see tenants returned by `getTenants()`
- Panel access is controlled by `canAccessPanel()`

# LMS Features

## Frontend LMS Panel
contains the LMS experience for the end user
### Course Library
- user can view courses available to them
- completion status
### Course UI
- shown when progressing through a single course
- left sidebar showing lessons with steps expanding from them
- icons in sidebar indicating the type of material for each step
- middleware to resume current step
- middleware to prevent skipping steps
### Other Frontend
- profile
- anything else?

## Admin Plugin
(should these be resource groups in existing panel or its own panel?)
### LMS resource group contains the following resources:
#### Course
- Top level of learning material data structure
- courses do not have an order. they are independant
- courses can be public or invite only
#### Lesson
- Intermediary level data structure
- Has Order (e.g. lesson 1 must be completed before starting lesson 2)
- *in the future* we may want to add support for lessons containing lessons to allow clients more customizability (lesson 1 contains lesson 1.1)
- name optional
#### Step
- Represents a single view in the LMS
- has order
- has material
- name optional
### Material Resource Group
- Video (do we use vimeo or something else?)
- Survey (form for student to fill out)
- Quiz (unlike a survey, a quiz has correct answers and a score)
- Text (Wysiwyg?)
- Image

## Course editor

Edit Course can stay on the relation-manager layout or use the integrated editor. The package default is `legacy`, so existing admin screens do not change until an app opts in. For already published config file, this config should be added manually:

```php
'course_editor' => [
    'mode' => 'builder', // 'builder' | 'legacy'
    'show_content_resources' => true,
],
```

`builder` is admin-only. Learner pages are unchanged, and there are no new columns. Lesson, Step, and material resources stay in the LMS navigation group. Set `show_content_resources` to `false` to hide those items from navigation when a project only wants the course editor. Courses stay visible, and the hidden resources stay registered.

- **Details** keeps the current course fields: name, description, image, slug, external id, completion, privacy, credits, evaluation course, and certificate template.
- **Curriculum** lists lessons and steps in `order`. Dragging writes `order` with the same sortable scopes as before. Steps still store Markdown. A step can have no material.
- **Access** keeps the course users and user groups relation managers.

Set `mode` back to `legacy` to restore the previous Edit Course page. See [UPGRADING.md](UPGRADING.md).

## Configurations

This is the contents of the published config file:

```php
<?php

use Filament\Navigation\NavigationItem;

return [
    'theme' => 'default',
    'font' => 'Poppins',
    'home_url' => '/lms',
    'brand_name' => 'LMS',
    'brand_logo' => '',
    'brand_logo_height' => null,
    
    // Certificate customization
    'certificate_logo' => '', // Falls back to brand_logo if not set
    'certificate_show_signatures' => true, // Show signature lines on certificates
    'certificate_show_id' => true, // Show unique certificate ID
    
    'vite_theme' => '',
    'colors' => [],
    // awards was removed. Course certificates use certificate_template_id.
    'top_navigation' => false,
    'show_exit_lms_link' => true,
];

```

### top_navigation

Set it to `true` to enable top navigation on the LMS dashboard (courses list page). 

**Note:** This configuration only affects the dashboard. Course pages (when viewing individual steps) always use sidebar navigation, regardless of this setting.

### show_exit_lms_link

Use to display or not the `Exit LMS` link on top bar.

### sidebar_collapsible_on_desktop

When `true`, enables Filament’s `sidebarCollapsibleOnDesktop()` on the LMS panel. Default is `false` (historic layout).

### navigation

Controls the LMS panel primary sidebar and how course lesson/step links appear. Defaults preserve the historic “Courses” item and sidebar swap inside a course.

```php
'navigation' => [
    // native | mirror_panel
    'mode' => 'native',

    // Filament panel id to copy primary nav from when mode is mirror_panel (e.g. 'app')
    'mirror_panel_id' => null,

    // replace_sidebar | sub_navigation
    'course_context' => 'replace_sidebar',

    // Label used for the LMS entry when mirroring another panel
    'lms_item_label' => 'LMS',
],
```

| Setting | Behavior |
|---|---|
| `mode=native` (default) | Primary nav is hooked items + **Courses**. |
| `mode=mirror_panel` | Primary nav is built from `Filament::getPanel(mirror_panel_id)->getNavigation()`. The LMS entry is normalized to `lms_item_label` and the LMS dashboard URL. |
| `course_context=replace_sidebar` (default) | Inside a course, the **main** sidebar becomes lessons/steps (current behavior). |
| `course_context=sub_navigation` | Primary nav stays; lessons/steps use Filament page `getSubNavigation()` (`SubNavigationPosition::Start`). |

Example for an app panel that already has an **LMS** nav item:

```php
'navigation' => [
    'mode' => 'mirror_panel',
    'mirror_panel_id' => 'app',
    'course_context' => 'sub_navigation',
    'lms_item_label' => 'LMS',
],
'sidebar_collapsible_on_desktop' => true,
'show_exit_lms_link' => false,
```

## SCORM / Common Cartridge Import

Admin users can import SCORM 1.2 or Articulate Storyline / Rise ZIP packages from the Courses list via **Import SCORM Package**. Packages are processed in the background and create the corresponding course, lessons, and steps.

### Upload size limits

Configure max ZIP size and Livewire temporary upload timeout under `common_cartridge_import` in `config/filament-lms.php`:

```php
'common_cartridge_import' => [
    'storage_disk' => 'local', // Must be a local filesystem disk (ZipArchive needs a path)
    'storage_directory' => 'filament-lms/cartridge-imports',
    'max_upload_size_kb' => 512000, // ~500 MB
    'max_upload_time_minutes' => 10,
],
```

Also ensure `php.ini` `upload_max_filesize` and `post_max_size` meet or exceed your max upload size when using the default Filament file upload.

### Chunked (multipart) uploads with Uppy

Large SCORM packages often exceed server's request limit when uploaded in a single request. To use chunked uploads instead:

1. Install the optional [spykapps/filament-uppy-upload](https://github.com/SpykApp/uppy-upload-plugin) package:

```bash
composer require spykapps/filament-uppy-upload
php artisan filament:assets
```

2. Enable multipart upload in `config/filament-lms.php`:

```php
'common_cartridge_import' => [
    // ...
    'multipart_upload' => [
        'enabled' => true,
        // Chunk size in bytes (5MB works well with Cloudflare)
        'chunk_size' => 5 * 1024 * 1024,
    ],
],
```

When `multipart_upload.enabled` is `true` **and** `spykapps/filament-uppy-upload` is installed, the Import SCORM Package action uses Uppy’s chunked uploader. Otherwise it falls back to Filament’s standard `FileUpload`.

## Certificate Customization

The LMS package generates PDF certificates when users complete courses. You can customize the appearance and content of certificates using the following configuration options.

### Certificate-builder templates

Course certificates require [tapp/filament-certificate-builder](https://github.com/TappNetwork/filament-certificate-builder), which is a hard dependency of this package (`^5.0`). See [UPGRADING.md](UPGRADING.md) to convert legacy `award` Blades.

```bash
php artisan vendor:publish --tag=filament-lms-migrations
php artisan migrate
```

```php
// config/filament-lms.php
'integrations' => [
    'certificate_builder' => [
        'enabled' => true,
        'token_set' => 'course',
        'template_resource' => \Tapp\FilamentCertificateBuilder\Filament\Resources\CertificateTemplates\CertificateTemplateResource::class,
    ],
],
```

Add a matching `course` token set in `config/certificate-builder.php`. LMS resolves tokens with context `['course' => $course, 'user' => $user]` on `filament-lms::certificates.show` / `filament-lms::certificates.download`. A course without a template returns 404.

On **Edit Course**, **Create Certificate Template** creates a template for that token set, sets `certificate_template_id`, and opens the designer. **Edit Certificate Template** opens the assigned template.

### Certificate PDF downloads

Downloads use the same certificate Blade HTML as the in-browser `filament-lms::certificates.show` page, then convert HTML → PDF.

**Backwards compatible (Forge / existing hosts):** no env changes required. When `FILAMENT_LMS_CERTIFICATE_PDF_DRIVER` is unset, the package keeps **browsershot** unless Cloudflare credentials are present.

**Driver resolution**

| Situation | Driver used |
|---|---|
| `FILAMENT_LMS_CERTIFICATE_PDF_DRIVER=browsershot` or `cloudflare` | That explicit value |
| Driver env unset + Cloudflare credentials present | `cloudflare` (auto) |
| Driver env unset + no Cloudflare credentials | `browsershot` (default) |

Cloudflare credentials mean `CLOUDFLARE_ACCOUNT_ID` **and** (`CLOUDFLARE_BROWSER_RENDERING_API_TOKEN` **or** `CLOUDFLARE_API_TOKEN`).

**Laravel Cloud / new setups** (e.g. Tapp Portal) — set credentials (driver is optional):

```env
CLOUDFLARE_BROWSER_RENDERING_API_TOKEN=your-browser-rendering-token
CLOUDFLARE_ACCOUNT_ID=your-account-id
# optional explicit override:
# FILAMENT_LMS_CERTIFICATE_PDF_DRIVER=cloudflare
```

- **Preferred:** `CLOUDFLARE_BROWSER_RENDERING_API_TOKEN` — scoped for Cloudflare **Browser Rendering Edit** (use this when the host already uses `CLOUDFLARE_API_TOKEN` for other Cloudflare APIs, e.g. Portal zone-monitor allowlist sync).
- **Fallback token:** `CLOUDFLARE_API_TOKEN` — for apps that only need one Cloudflare token (same name as [Spatie laravel-pdf’s Cloudflare driver](https://cloud.laravel.com/docs/knowledge-base/generating-pdfs)).
- **Required for Cloudflare:** `CLOUDFLARE_ACCOUNT_ID`
- **Optional:** `FILAMENT_LMS_CERTIFICATE_PDF_DRIVER=cloudflare` or `browsershot` (explicit always wins)

Credentials may also be published under `config/services.php` as `services.cloudflare.api_token` / `account_id`.

Published package config (`config/filament-lms.php`):

```php
'certificates' => [
    'pdf' => [
        'driver' => env('FILAMENT_LMS_CERTIFICATE_PDF_DRIVER'), // null → auto (browsershot unless Cloudflare creds exist)
        'landscape' => true,
        'print_background' => true,
        'cloudflare' => [
            'api_token' => env('CLOUDFLARE_BROWSER_RENDERING_API_TOKEN', env('CLOUDFLARE_API_TOKEN')),
            'account_id' => env('CLOUDFLARE_ACCOUNT_ID'),
            'timeout' => 60,
        ],
        'browsershot' => [
            // load, domcontentloaded, networkidle2, or networkidle0.
            // Default load. networkidle0 times out when an image never finishes.
            'wait_until' => env('FILAMENT_LMS_CERTIFICATE_PDF_WAIT_UNTIL', 'load'),
            'timeout' => (int) env('FILAMENT_LMS_CERTIFICATE_PDF_TIMEOUT', 30),
        ],
        'inline' => [
            'max_bytes' => 5_000_000,
            'max_total_bytes' => 20_000_000,
            'remote_timeout' => 5,
        ],
    ],
],
```

**Forge / local Chromium:** leave the driver unset (or set `browsershot`) and keep Node + Puppeteer for Spatie Browsershot. Do not rely on `browsershot` as the production driver on Laravel Cloud.

Template images in `<img src>`, `style` attributes, and `<style>` blocks are inlined as data URIs before either driver renders. Text such as a learner or course name is not fetched. Private, loopback, and link-local hosts are refused, and redirects are not followed. If an image is missing, unreadable, too large, blocked, or the inlined HTML would pass 20 MB, the download fails: the exception is reported and the learner is sent back to the completion page with an error. Browsershot waits for `load` (not `networkidle0`) and gives up after `FILAMENT_LMS_CERTIFICATE_PDF_TIMEOUT` seconds (default 30). Optional: `FILAMENT_LMS_CERTIFICATE_PDF_WAIT_UNTIL=load`. A published config that still sets `browsershot.wait_until_network_idle` is ignored; set `wait_until` if you need another lifecycle event.

**Manual visual check:** complete a course, open the certificate HTML in the browser, download the PDF, and confirm landscape layout, backgrounds, and branding match.

### certificate_logo

Specify a custom logo to display on certificates. If not set, it falls back to the `brand_logo` setting.

**Recommended logo dimensions:** Maximum height of 90px for optimal certificate layout.

```php
'certificate_logo' => 'images/certificate-logo.png',
```

**Note:** The path should be relative to your public directory or use a full URL.

### certificate_show_signatures

Control whether signature lines are displayed on certificates. Default is `true`.

```php
'certificate_show_signatures' => true, // Show signature lines
'certificate_show_signatures' => false, // Hide signature lines
```

When enabled, the certificate will display signature lines for:
- An authorized signature (e.g., course instructor or administrator)
- The learner's signature

### certificate_show_id

Control whether a unique certificate ID is displayed on certificates. Default is `true`.

```php
'certificate_show_id' => true, // Show unique certificate ID
'certificate_show_id' => false, // Hide certificate ID
```

The certificate ID helps with verification and tracking of issued certificates.

### Example Certificate Configuration

Here's a complete example of certificate customization in your `config/filament-lms.php`:

```php
return [
    // General branding
    'brand_name' => 'Acme Learning Academy',
    'brand_logo' => 'images/brand-logo.png',
    
    // Certificate-specific settings
    'certificate_logo' => 'images/certificate-seal.png', // Use a different logo for certificates
    'certificate_show_signatures' => true, // Include signature lines
    'certificate_show_id' => true, // Include unique certificate ID
    
    // Other settings...
];
```

## Adding extra navigation items

To register new navigation items in the LMS panel, use the `boot()` method of your `AppPanelProvider.php` file:

```php
use Tapp\FilamentLms\LmsNavigation;
use Filament\Navigation\NavigationItem;

public function boot(): void
{
    LmsNavigation::addNavigation('lms',
        NavigationItem::make('Home')
            ->icon('heroicon-o-home')
            ->url(fn (): string => '/'),
    );
}
```

## Authorization

### Gates
The LMS package uses Laravel Gates for authorization. You'll need to define the following Gates in your application's `AuthServiceProvider`:

```php
use Illuminate\Support\Facades\Gate;

class AuthServiceProvider extends ServiceProvider
{
    public function boot()
    {
        Gate::define('viewLmsReporting', function ($user) {
            // Customize this based on your application's needs
            return $user->hasRole('admin') || $user->hasPermission('view-lms-reporting');
        });
    }
}
```

#### Available Gates
- `viewLmsReporting`: Controls access to the LMS reporting page. Users must pass this Gate check to view the reporting interface.

## How to Assign Multiple Users to Courses

Choose the approach that fits the workflow:

| Approach | Best for | Where |
|---|---|---|
| **Bulk action on users** | Pick specific users, then assign the same course(s) to all of them | User resource table → [Assign Courses bulk action](#user-course-management-in-filament) |
| **Dynamic user groups** | Assign a private course by shared criteria (role, department, fields, etc.) so membership updates as user data changes | Course edit → [Assigned User Groups](#dynamic-user-groups) |

You can also attach users one-by-one from a user’s **Assigned Courses** tab or a course’s **Assigned Users** tab. Bulk and group assignment both set (or imply) manual vs criteria-based access as described in those sections.

## Course Authorization

### Restricting Course Visibility

To restrict users to only see courses they are assigned to, set the following in your `config/filament-lms.php`:

```php
'restrict_course_visibility' => true,
```

When enabled, users will only see courses assigned to them via the `lms_course_user` pivot table.

### User-Course Management in Filament

This package provides a reusable `CoursesRelationManager` and `AssignCoursesBulkAction` for managing user-course assignments. To enable course assignment in your User resource:

1. **Import the Relation Manager and Bulk Action:**

```php
use Tapp\FilamentLms\RelationManagers\CoursesRelationManager;
use Tapp\FilamentLms\Actions\AssignCoursesBulkAction;
```

2. **Register the CoursesRelationManager:**

```php
// In your UserResource.php
public static function getRelations(): array
{
    return [
        CoursesRelationManager::class,
        // ... other relation managers ...
    ];
}
```

3. **Add the AssignCoursesBulkAction to your bulk actions:**

```php
// In your UserResource.php
public static function table(Table $table): Table
{
    return $table
        // ...
        ->bulkActions([
            AssignCoursesBulkAction::make(),
            // ... other bulk actions ...
        ]);
}
```

When [dynamic user groups](#dynamic-user-groups) are enabled, the Assigned Courses relation manager also lists courses the user receives through group membership (with an Assignment badge: Manual, Group, or Manual + Group). Detach only applies to manually attached courses.

## Dynamic User Groups

Assign private courses to users by **criteria** (Filament Query Builder rules) instead of attaching individuals one by one. Membership is rebuilt when group rules change and optionally when user records are saved.

The **Assigned User Groups** tab on the course edit page is **hidden until** you configure a criteria provider.

### 1. Publish and run migrations

If you have not already published LMS migrations (or need the newer user-group tables):

```bash
php artisan vendor:publish --tag=filament-lms-migrations
php artisan migrate
```

This creates `lms_user_groups`, `lms_course_user_group` (with `is_default`), `lms_user_group_memberships`, and adds `is_explicitly_assigned` on `lms_course_user` when those migrations are present.

### 2. Create a criteria provider

Implement `Tapp\FilamentLms\UserGroups\Contracts\UserGroupCriteriaProvider` and return allow-listed `CriteriaSource` entries. Only expose fields you intend admins to filter on.

```php
<?php

namespace App\Lms;

use Filament\QueryBuilder\Constraints\SelectConstraint;
use Filament\QueryBuilder\Constraints\TextConstraint;
use Tapp\FilamentLms\UserGroups\Contracts\UserGroupCriteriaProvider;
use Tapp\FilamentLms\UserGroups\CriteriaSource;

final class AppUserGroupCriteriaProvider implements UserGroupCriteriaProvider
{
    public function sources(): array
    {
        return [
            // Constraints apply to the configured user model (no userRelationship).
            'user' => new CriteriaSource(
                key: 'user',
                label: 'User',
                constraints: fn (): array => [
                    TextConstraint::make('email')->label('Email'),
                    TextConstraint::make('first_name')->label('First name'),
                    TextConstraint::make('last_name')->label('Last name'),
                    SelectConstraint::make('user_type')
                        ->label('User type')
                        ->options([
                            'staff' => 'Staff',
                            'admin' => 'Admin',
                        ])
                        ->nullable(),
                ],
            ),

            // Optional: filter on a relationship of the user model (AND with other sources).
            // 'roles' => new CriteriaSource(
            //     key: 'roles',
            //     label: 'Role',
            //     userRelationship: 'roles',
            //     constraints: fn (): array => [
            //         TextConstraint::make('name')->label('Role name'),
            //     ],
            // ),
        ];
    }
}
```

### 3. Enable in config

Publish the config if needed, then set `user_groups` in `config/filament-lms.php`:

```bash
php artisan vendor:publish --tag=filament-lms-config
```

```php
'user_groups' => [
    // Required to enable the feature (Assigned User Groups tab).
    'criteria_provider' => \App\Lms\AppUserGroupCriteriaProvider::class,

    // Safety limits for Query Builder trees.
    'max_rules' => 100,
    'max_nesting_depth' => 10,

    // Queue membership rebuilds (recommended in production).
    'sync_queue' => true,

    // Refresh the user's group memberships when the user model is saved.
    'refresh_on_user_save' => true,

    // Columns shown in the matching-users preview table on the course tab.
    // Use first_name/last_name when your users table has those columns.
    'display_columns' => [
        'name',
        'email',
    ],

    // Optional override for searchable columns on that preview table.
    'search_columns' => null,
],
```

Leaving `criteria_provider` as `null` keeps user groups disabled.

### 4. Admin workflow

1. Edit a course → **Assigned User Groups**.
2. Add Query Builder rules, click **Apply filters** to preview matching users.
3. **Save as group** (name/description). The first group on a course becomes the **default**.
4. Use **Default group** to switch between saved groups, update rules, or choose “New unsaved criteria” to create another.
5. Memberships sync in the background when `sync_queue` is `true`.

Private courses become accessible to users who match an active group’s published membership (in addition to manually attached users with `is_explicitly_assigned`).

### 5. Reconciliation command

Rebuild all active group memberships (useful after imports or if the queue fell behind):

```bash
php artisan filament-lms:reconcile-user-group-memberships
```

## Course Assignment Notifications

The package does not send assignment emails. It dispatches `Tapp\FilamentLms\Events\CourseAssigned` (public `$user`, public `$course`) when a user is newly assigned to a course. Listen for it in your app and send your own notification.

The event fires once per user per course, when the user first gains the assignment, from any of these paths:

- `Course::assignUsers()` (including **Admin → Users → Assign Courses** bulk action and the course **Assigned Users** tab)
- A user group attached to a course that already has published members
- A group membership rebuild that adds users (including a user who starts matching a group later)

It does not fire when a user is already assigned explicitly or through another group on the same course, when a group is saved without new members, or when a completion row is stored without an assignment. Public courses fire it too.

```php
use Illuminate\Support\Facades\Event;
use Tapp\FilamentLms\Events\CourseAssigned;

Event::listen(CourseAssigned::class, SendCourseAssignedNotification::class);
```

If your listener sends a queued notification, a queue worker must be running for it to be delivered.

## Overriding Course Visibility

If you need custom logic to determine whether a course is visible to a user, you can override the `isCourseVisibleForUser` method provided by the `FilamentLmsUser` trait in your User model. This method is used to filter which courses are shown to the user when course visibility restrictions are enabled.

If you want to call the trait's original method within your override, you can alias it when importing the trait:

```php
use Tapp\FilamentLms\Contracts\FilamentLmsUserInterface;
use Tapp\FilamentLms\Traits\FilamentLmsUser;

class User extends Authenticatable implements FilamentLmsUserInterface
{
    use FilamentLmsUser {
        FilamentLmsUser::isCourseVisibleForUser as filamentLmsIsCourseVisibleForUser;
    }

    // ...

    public function isCourseVisibleForUser($course): bool
    {
        if ($this->hasAnyRole('admin', 'super_admin')) {
            return true;
        }
        // Call the trait's original method
        return $this->filamentLmsIsCourseVisibleForUser($course);
    }
}
```

This allows you to implement any business rules you need for course visibility, while still leveraging the default logic from the trait if desired.

## Course Evaluations

Course evaluations let you require learners to complete a feedback form after finishing a training course and before the primary course is marked complete or a certificate is issued.

This uses a **linked evaluation course** model: the training course points to a separate private evaluation course via `evaluation_course_id`. Learners are auto-assigned to the evaluation course when they finish the training content.

### Prerequisites

- [Filament Form Builder](https://github.com/TappNetwork/Filament-Form-Builder) installed with its migrations published
- Package migrations published and run (including `add_evaluation_course_id_to_lms_courses_table`)
- A feedback form created in Form Builder (via the admin UI or an application-specific migration)

### Enable evaluations

In `config/filament-lms.php`:

```php
'evaluations' => [
    'enabled' => true,
],
```

Create a feedback form in Form Builder, then attach it to the evaluation course's form step.

### Admin setup

Create **two courses**:

| Course | Settings |
|--------|----------|
| **Training course** (e.g. "Workplace Safety") | Public or private as needed. Set **Evaluation course** to the evaluation course below. |
| **Evaluation course** (e.g. "Workplace Safety Evaluation") | Must be **private**. Leave **Evaluation course** empty. Add one lesson with a **Form** step using your feedback form. |

Important:

- Set the evaluation link on the **training** course, not on the evaluation course. Linking the evaluation course back to the training course will hide the training course from the dashboard.
- Only **private** courses can be selected as evaluation targets.
- An evaluation course cannot itself have an evaluation course linked to it.
- The same evaluation course can be linked from multiple training courses. Each training course still requires its own evaluation submission before that course is marked complete or its certificate is issued.

### Learner experience

1. Learner completes all steps on the training course.
2. If an evaluation is required, they see a **Complete Evaluation** prompt instead of the certificate.
3. They are auto-enrolled on the private evaluation course (no manual assignment needed for public training courses).
4. After submitting the evaluation form, they are redirected to the training course certificate page.
5. After completion, learners can review their submission via **View Evaluation** on the certificate page.

Evaluation form steps do not show a **Next** button — **Submit** completes the step and advances automatically.

### Public vs private training courses

- **Public training courses:** learners do not need to be assigned to the training course. They are auto-assigned to the evaluation course when training is complete.
- **Private training courses:** learners must be assigned to the training course as usual. The evaluation course is still auto-assigned when they finish.

## Step Access Control

### Customizing Step Access

The LMS package provides a flexible way to control which steps users can access through the `canAccessStep` method. This method is available on any model that uses the `FilamentLmsUser` trait and can be overridden to implement custom access control logic.

#### Default Behavior

By default, the `canAccessStep` method checks if the step is available based on the completion of previous steps in the course. This ensures users must complete steps in the proper sequence.

#### Overriding Step Access Control

To implement custom step access logic, override the `canAccessStep` method in your User model:

```php
use Tapp\FilamentLms\Contracts\FilamentLmsUserInterface;
use Tapp\FilamentLms\Traits\FilamentLmsUser;

class User extends Authenticatable implements FilamentLmsUserInterface
{
    use FilamentLmsUser;

    // ...

    public function canAccessStep(Step $step): bool
    {
        // Allow admins to access all steps
        if ($this->hasRole('admin')) {
            return true;
        }

        // Fall back to default behavior (sequential step completion)
        return parent::canAccessStep($step);
    }
}
```

#### Where Step Access is Enforced

The `canAccessStep` method is automatically used in the following places:

1. **Step Page Access**: When users try to access a step directly via URL
2. **Navigation Links**: Determines which step links are clickable in the course navigation
3. **Current Step Detection**: Used when determining which step to redirect users to

#### Integration with Existing Logic

The `canAccessStep` method works alongside the existing `getAvailableAttribute()` method in the Step model. While `getAvailableAttribute()` handles the basic sequential completion logic, `canAccessStep` provides an additional layer of access control that can be customized per user.

### Customizing Step Edit Permissions

The LMS package also provides a way to control which users can edit steps through the `canEditStep` method. This method is separate from `canAccessStep` and specifically controls edit permissions.

#### Default Behavior

By default, the `canEditStep` method returns `false`, meaning no users have edit permissions. This ensures that step editing is disabled by default and must be explicitly enabled.

#### Overriding Step Edit Permissions

To implement custom step edit logic, override the `canEditStep` method in your User model:

```php
use Tapp\FilamentLms\Contracts\FilamentLmsUserInterface;
use Tapp\FilamentLms\Traits\FilamentLmsUser;

class User extends Authenticatable implements FilamentLmsUserInterface
{
    use FilamentLmsUser;

    // ...

    public function canEditStep(Step $step): bool
    {
        // Allow admins to edit all steps
        if ($this->hasRole('admin') || $this->hasRole('super_admin')) {
            return true;
        }

        // Allow course creators to edit their own courses
        if ($this->hasRole('instructor') && $step->lesson->course->created_by === $this->id) {
            return true;
        }

        // No edit permissions for other users
        return false;
    }
}
```

#### Where Step Edit Permissions are Used

The `canEditStep` method is used in the following places:

1. **Edit Button Visibility**: Controls whether the "Edit" button appears on step pages
2. **Admin Interface**: Can be used to control access to step editing in the Filament admin panel
3. **API Endpoints**: Can be used to secure step editing API endpoints

#### Separation of Concerns

Note that `canEditStep` is separate from `canAccessStep`:
- **`canAccessStep`**: Controls whether a user can view/access a step
- **`canEditStep`**: Controls whether a user can edit/modify a step

This separation allows for fine-grained control over user permissions, where users might be able to view steps but not edit them.
