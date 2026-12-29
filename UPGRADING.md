# Upgrading

## Step text placement and collapse (`lms_steps.text_placement`, `lms_steps.text_collapsed`)

Each step can place `lms_steps.text` above or below the material, and can start that text collapsed behind an expand control. Existing rows default to `above` and expanded, which matches the previous learner page.

Publish the new migration and run it:

```bash
php artisan vendor:publish --tag=filament-lms-migrations
php artisan migrate
```

Apps whose Composer scripts already publish `filament-lms-migrations` still need `php artisan migrate`. Publishing the file does not add the columns by itself.

Until the migration runs, saving a step from the admin forms fails because those columns are missing. Learner pages also need the columns.

## Longer step text (`lms_steps.text`)

Step transcripts and other step text are stored in `lms_steps.text`. On MySQL and MariaDB that column was `TEXT` (65,535 bytes). Saving a longer value failed with `SQLSTATE[22001]` / `1406 Data too long for column 'text'`.

This upgrade changes the column to `LONGTEXT` and keeps it nullable. Publish the new migration and run it:

```bash
php artisan vendor:publish --tag=filament-lms-migrations
php artisan migrate
```

Apps whose Composer scripts already publish `filament-lms-migrations` still need `php artisan migrate`. Publishing the file does not change the column by itself.

Rolling this migration back changes `lms_steps.text` to `TEXT` again. Shorten any row longer than 65,535 bytes before rolling back. Otherwise rollback fails, or truncates those rows on a non-strict database.

## SCORM 1.2 bookmarks (`lms_scorm_runtimes`)

Embedded SCORM 1.2 courses now store a bookmark so a learner resumes where they left off. The bookmark lives in a new `lms_scorm_runtimes` table. Publish the migration and run it with this upgrade:

```bash
php artisan vendor:publish --tag=filament-lms-migrations
php artisan migrate
```

If the table is not there yet, launch and commit still succeed. The course runs, and no bookmark is saved or restored until `migrate` has created the table. After that, the next launch can resume.

Apps whose Composer scripts already publish `filament-lms-migrations` still need `php artisan migrate`. Publishing the file does not create the table by itself.

## Integrated course editor

No migrations and no column changes. Existing course, lesson, step, and material rows render in the new editor as they are, including steps with no material and gaps in `order`.

The package default is the current layout:

```php
'course_editor' => [
    'mode' => 'legacy', // 'builder' for the tabbed editor
    'show_content_resources' => true,
],
```

`config/filament-lms.php` is merged one level deep. A published config does not pick up this key from the package. Add `course_editor` to the published file, or leave it out to stay on `legacy`.

- `legacy` is the 4.8 / current Edit Course page: the same form and the Lessons, Users, and User Groups relation managers.
- `builder` replaces course page with Details, Curriculum, and Access tabs. Lessons and steps are edited from the course. Lesson, Step, and material resources stay in the LMS navigation group. Set `show_content_resources` to `false` to hide Lesson, Step, and material resources from that group. Courses stay listed, and the resources stay registered.

Editor copy is in `resources/lang/en/course-editor.php` (`__('filament-lms::course-editor...')`). Override it by publishing `filament-lms-translations` to `lang/vendor/filament-lms/en/course-editor.php`.

Apps that extend `CourseResource`, `EditCourse`, or `CreateCourse` keep their own page. Switch modes in config; do not remove the relation managers or resources.

### Reporting page filters

The Reporting page's table filters moved to `FiltersLayout::AboveContentCollapsible` (previously the default dropdown layout). This applies to every install regardless of `course_editor.mode` — it is not part of the `legacy`/`builder` switch above. If you extend `Tapp\FilamentLms\Pages\Reporting`, override `table()` to pass your own `layout:` to `filters()` if you need the previous behavior.

## 6.0: the LMS panel no longer has a login page

This is a breaking change. The LMS panel no longer calls `->login()`, so `/lms/login` and the `filament.lms.auth.login` route are gone. An app should have one login page, and the LMS sends guests to it.

### Before you upgrade

1. Pick the app's single login page (frontend panel, admin panel, or a custom `login` route).
2. Set `redirectGuestsTo()` in `bootstrap/app.php` to that login (see "Provide the app's login" in the README). If you don't set it, Laravel uses the route named `login`.
3. Search the app for `filament.lms.auth.login`, `/lms/login` and `routeIs('filament.lms.auth.*')` in routes, middleware, Blade views, notifications, SSO redirects and tests. Point them at the single login.
4. If the app overrides `LmsPanelProvider` and calls `->login()` itself, remove that call.

### What still works

- `filament.lms.auth.logout` still exists, so the user menu can sign out.
- After logout, Filament sends the user to `/lms`, and the guest redirect takes them to the app login.
- The LMS page a guest asked for is stored in `url.intended`, so logging in returns them to it.

## Certificate PDF driver (Cloudflare)

**Backwards compatible for Forge / existing hosts:** no env changes required. When `FILAMENT_LMS_CERTIFICATE_PDF_DRIVER` is unset, the package keeps using **browsershot** unless Cloudflare credentials are present.

1. Republish or merge `config/filament-lms.php` so the new `certificates.pdf` section is present (or rely on package defaults).
2. **Existing Forge/sites:** do nothing. Browsershot continues to work as before.
3. **Laravel Cloud / new setups** (e.g. Portal): set credentials (driver is optional — auto-selects cloudflare when creds exist):

```env
CLOUDFLARE_BROWSER_RENDERING_API_TOKEN=...  # preferred (Browser Rendering Edit)
CLOUDFLARE_ACCOUNT_ID=...
# optional explicit override:
# FILAMENT_LMS_CERTIFICATE_PDF_DRIVER=cloudflare
```

`CLOUDFLARE_API_TOKEN` remains a supported token fallback when a single Cloudflare token is enough (e.g. hosts that do not already use that var for other APIs). Prefer `CLOUDFLARE_BROWSER_RENDERING_API_TOKEN` when the host already uses `CLOUDFLARE_API_TOKEN` for other Cloudflare APIs (Portal zone-monitor allowlist sync).

4. Explicit override always wins: `FILAMENT_LMS_CERTIFICATE_PDF_DRIVER=browsershot` or `cloudflare`.

5. Browsershot no longer waits for `networkidle0`. The default is `wait_until` = `load`, with a 30 second timeout (`FILAMENT_LMS_CERTIFICATE_PDF_TIMEOUT`). Template images are inlined, so a published `browsershot.wait_until_network_idle = true` is ignored and does not need to be deleted. No env change is required. Set `FILAMENT_LMS_CERTIFICATE_PDF_WAIT_UNTIL` only to opt into `domcontentloaded`, `networkidle2`, or `networkidle0`. An image that cannot be inlined fails that download instead of rendering a blank image.

The in-browser certificate HTML route is unchanged.

## Award certificates → certificate templates

This is a breaking change. Course certificates are builder-only. The `lms_courses.award` column is removed.

### Before you deploy

1. Upgrade Filament LMS so Composer installs the required `tapp/filament-certificate-builder` (`^5.0`) dependency:

```bash
composer update tapp/filament-lms
```

2. Keep `filament-lms.awards` in the host config until `php artisan migrate` has run. The upgrade reads those labels (and any `award` values already on courses) to name templates. After migrate succeeds you can delete the `awards` array.

3. Keep published award Blades on disk until migrate has run (`resources/views/vendor/filament-lms/certificates/*.blade.php`). They are the source for logos, copy, borders, and headers.

4. Enable the course token set in `config/certificate-builder.php` and point `filament-lms.integrations.certificate_builder.template_resource` at your Filament resource.

### Upgrade

```bash
php artisan filament-lms:upgrade-awards --dry-run
php artisan migrate
```

`php artisan migrate` runs `drop_award_from_lms_courses_table`, which:

1. Creates or reuses one certificate template per award key
2. Assigns a template to every course that does not already have a living `certificate_template_id` (`award = null` uses **Default Certificate**)
3. Does **not** overwrite hand-edited templates or retarget courses that already point at a different template
4. Fails if any course still lacks a template
5. Makes `certificate_template_id` required (`restrictOnDelete`) and drops `award`

Preview or force-refresh migrated layouts (not custom templates) with:

```bash
php artisan filament-lms:upgrade-awards --dump=storage/logs/lms-award-upgrade.json
php artisan filament-lms:upgrade-awards --force
php artisan filament-lms:upgrade-awards --award=decan
```

`filament-lms:migrate-awards-to-templates` is a hidden alias and will be removed in a later release.

### After migrate

- Delete published LMS award Blades and any Tailwind `@source` aimed only at those views
- Remove `awards` from `config/filament-lms.php`
- Point SCORM imports and new courses at a certificate template (the course form and `CourseFactory` default to **Default Certificate**)
- Training / certification certificates (CHECK `awardCertification()`) are unchanged

### Notes

- Layouts are not pixel-perfect copies of the old Blades
- `--force` only refreshes templates named `{Award label} Certificate`
- Courses with `award` values that had no Blade (for example CHECK `chwad`) get the default Blade source
- Rollback cannot restore per-course `award` values unless you keep the `--dump` JSON
