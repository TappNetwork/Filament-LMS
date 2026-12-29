# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## v6.0.0 - 2026-11-13

### Breaking change

The LMS panel no longer serves its own login page (#154). `/lms/login` and the `filament.lms.auth.login` route are gone, and guests on any LMS page are sent to the host app's login.

#### Upgrade

Sites that relied on the LMS login must use their own login page:

1. Make sure the app has one login page (frontend panel, admin panel, or a custom `login` route).
2. Point `redirectGuestsTo()` in `bootstrap/app.php` at it. Without it, Laravel uses the route named `login`.
3. Replace any references to `filament.lms.auth.login` or `/lms/login`.

Full steps are in [UPGRADING.md](https://github.com/TappNetwork/Filament-LMS/blob/6.x/UPGRADING.md). Everything else matches v5.3.0. Sites that need the LMS login can stay on `^5` (v5.3.1 restores it).

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v5.3.0...v6.0.0

## v5.3.9 - 2026-12-18

### What's Changed

* Updates when Require perfect score if off by @andreia in https://github.com/TappNetwork/Filament-LMS/pull/168

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v5.3.8...v5.3.9

## v5.3.7 - 2026-12-14

### What's Changed

* Grade choice questions against the matching rubric answer so correct selections are not marked wrong by @andreia in https://github.com/TappNetwork/Filament-LMS/pull/164

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v5.3.6...v5.3.7

## v5.3.6 - 2026-12-10

### What's Changed

* Scope admin evaluation completions to the requested primary course by @andreia in https://github.com/TappNetwork/Filament-LMS/pull/162

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v5.3.5...v5.3.6

## v5.3.5 - 2026-12-05

### What's Changed

* Keep Rise lesson progress and open the test from "Continue to assessment" by @andreia in https://github.com/TappNetwork/Filament-LMS/pull/160

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v5.3.4...v5.3.5

## v5.3.4 - 2026-12-03

### What's Changed

* Keep SCORM course steps selected and fix exit course link by @andreia in https://github.com/TappNetwork/Filament-LMS/pull/159

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v5.3.3...v5.3.4

## v5.3.2 - 2026-11-17

### What's Changed

* Allow test on embedded SCORM courses by @andreia in https://github.com/TappNetwork/Filament-LMS/pull/157

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v5.3.1...v5.3.2

## v5.3.1 - 2026-11-13

### What's Changed

* Reverts #154 (breaking) on 5.x; login removal moves to v6.0.0. The LMS panel serves `/lms/login` again, so sites on `^5` keep working. (#156)

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v5.3.0...v5.3.1

## v5.3.0 - 2026-11-12

### What's Changed

* Add integrated admin UI for courses by @andreia in https://github.com/TappNetwork/Filament-LMS/pull/140

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v5.2.9...v5.3.0

## v5.2.9 - 2026-11-11

### What's Changed

* feat!: stop the LMS panel serving its own login page by @scottgrayson in https://github.com/TappNetwork/Filament-LMS/pull/154
* Add course assigned event by @andreia in https://github.com/TappNetwork/Filament-LMS/pull/155

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v5.2.8...v5.2.9

## v5.2.7 - 2026-11-07

### What's Changed

* Replace deprecated isActiveWhen() with activeWhen() by @swilla in https://github.com/TappNetwork/Filament-LMS/pull/152
* fix: send lowercase letter to Cloudflare certificate PDF by @swilla in https://github.com/TappNetwork/Filament-LMS/pull/151

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v5.2.6...v5.2.7

## v5.2.5 - 2026-11-02

### What's Changed

* Adding steps to a course no longer takes completion away. A learner with `completed_at` set keeps the completion page and certificate, and can still open and complete the new steps. In https://github.com/TappNetwork/Filament-LMS/pull/150
* New `Course::unassignUsers()` and `Course::assignUsers()`. Unassigning deletes rows that have no `completed_at` and keeps completed rows as non-explicit, so private-course access goes away but the completion stays. Assigning again marks the row explicit and keeps `completed_at`. The course Users and user Assigned Courses relation managers use them for Attach, Detach and Bulk Detach, and a kept completed row can be attached again. Host apps should call these instead of `users()->attach()` / `detach()`.
* `filament-lms:backfill-course-completed-at` gains `--course=*` and `--steps-existing-at-completion`. The second restores `completed_at` for learners who completed every step that existed when they finished, at that finish time, without overwriting an existing `completed_at`. Run it with `--dry-run --log-each` first.

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v5.2.4...v5.2.5

## v5.2.3 - 2026-10-30

### What's Changed

* Remove evaluation responses from Course export in reporting by @andreia in https://github.com/TappNetwork/Filament-LMS/pull/148

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v5.2.2...v5.2.3

## v5.2.2 - 2026-10-30

### What's Changed

* Add configurable course sorting by @andreia in https://github.com/TappNetwork/Filament-LMS/pull/146

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v5.2.1...v5.2.2

## v5.2.1 - 2026-10-30

### What's Changed

* Update README version table and install constraint for 5.x / 4.x branches by @scottgrayson in https://github.com/TappNetwork/Filament-LMS/pull/144
* Add evaluation and all courses responses export by @andreia in https://github.com/TappNetwork/Filament-LMS/pull/143

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v5.2.0...v5.2.1

## v5.2.0 - 2026-10-23

### What's Changed

* feat(mcp): let host apps serve LMS tools from their own server by @scottgrayson in https://github.com/TappNetwork/Filament-LMS/pull/139

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v5.1.6...v5.2.0

## v5.1.6 - 2026-10-20

### Changes

- Certificate PDF drivers use Letter with zero margins so certificates no longer spill onto a blank second page. (#138)

Tagged from `4.x` at `e90bf4e`.

## v5.1.5 - 2026-10-06

### Changes

- Restrict certificate HTML `show` to authenticated owners or users who can update the course (#137). Guests and signed-URL-only access are no longer allowed.
- PDF download is unchanged: still behind `auth`, and both Cloudflare and Browsershot drivers render from an HTML string (they do not fetch the show URL).

#### Auth rules (`GET lms/certificates/{course}/{user}`)

- Allowed: logged-in certificate user (`Auth::id() == $userId`)
- Allowed: logged-in user with `can('update', $course)` (admin preview)
- Denied: guests, other users, completion-only / signed-URL guest access

Tagged from `4.x` at `COMMIT_PLACEHOLDER`.

## v5.1.4 - 2026-10-06

### Changes

- Require `tapp/filament-certificate-builder` (`^5.0`) as a hard dependency so course certificates install with the package (#134)

Tagged from `4.x` at `e6c16e9`.

## Unreleased

### Fixed

* Certificate PDF downloads no longer wait for `networkidle0`. Template images in `<img src>` and CSS are inlined as data URIs. Private, loopback, and link-local hosts are not fetched. Browsershot waits for `load` with an explicit timeout. An image that cannot be inlined, or a render that still throws, is reported and the learner is sent back with an error instead of a 500.

### Changed

* Certificate PDF downloads can use Cloudflare Browser Rendering (same HTML as the in-browser certificate view) without requiring Puppeteer on Laravel Cloud. **Default remains browsershot** so existing Forge/sites need zero env changes.
* When `FILAMENT_LMS_CERTIFICATE_PDF_DRIVER` is unset, the package auto-selects `cloudflare` only if `CLOUDFLARE_ACCOUNT_ID` and (`CLOUDFLARE_BROWSER_RENDERING_API_TOKEN` or `CLOUDFLARE_API_TOKEN`) are present; otherwise browsershot. Explicit `cloudflare` / `browsershot` always wins.
* Laravel Cloud / Portal: set `CLOUDFLARE_BROWSER_RENDERING_API_TOKEN` (preferred; Browser Rendering Edit) + `CLOUDFLARE_ACCOUNT_ID` (optional `FILAMENT_LMS_CERTIFICATE_PDF_DRIVER=cloudflare`). Prefer the dedicated Browser Rendering token when the host already uses `CLOUDFLARE_API_TOKEN` for other Cloudflare APIs.

## v5.1.2 - 2026-10-01

Restrict the Sanctum token UI and avatar menu link to LMS admins so minting matches who can call HTTP MCP.

### Changed

* When `filament-lms.sanctum_ui.authorize_lms_admin` is true (default), the Sanctum page gate requires `isLmsAdmin()` and the package owns the avatar Sanctum Action with `visible()` so non–LMS admins do not see the link.
* Set `filament-lms.sanctum_ui.authorize_lms_admin` to false to keep the previous open access for hosts that opt out.

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v5.1.1...v5.1.2

## v5.1.1 - 2026-09-30

Attach Devtical Sanctum token UI on the admin panel and enforce per-tool Sanctum abilities on HTTP MCP calls.

### Added

* `devtical/filament-sanctum` is required. When `filament-lms.sanctum_ui.enabled` is true, `Lms::make()` attaches `SanctumPlugin` on the `admin` panel.
* MCP tool names are merged into `filament-sanctum.abilities.list` when `filament-lms.mcp.contribute_abilities` is true.
* HTTP MCP tools require the bearer token to `tokenCan` the tool name (in addition to `isLmsAdmin()`).

### Changed

* Hosts still add `HasApiTokens` and override `isLmsAdmin()`. UI-minted tokens store checked abilities; `lms:mcp-token` still stores `*`.

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v5.1.0...v5.1.1

## v5.1.0 - 2026-09-29

Register HTTP MCP at `POST /mcp/lms` and add write tools for Course → Lesson → video Step.

### Added

* Laravel MCP server for writing Course → Lesson → video Step data (`create_video_course` plus granular tools). New courses default to private.
* HTTP MCP at `POST /mcp/lms` is registered by the package (Sanctum, `throttle:mcp`, `isLmsAdmin()`). `php artisan lms:mcp-token` mints a bearer token. Hosts still add `HasApiTokens` and run the Sanctum `personal_access_tokens` migration.

### Changed

* `laravel/mcp` and `laravel/sanctum` are required. Set `filament-lms.mcp.web` to `false` to unpublish `/mcp/lms`.

### Fixed

* MCP course/step payloads now generate admin and learner Filament URLs by setting the panel that owns the resource or page (HTTP MCP requests have no current panel).
* Lesson and step Spatie sort order is scoped to the parent course/lesson so a new course starts at order 1 instead of the global max.
* MCP course tools use `certificate_template_id` instead of the dropped `award` column.
* Auto-generated step slugs include the course slug so two courses can share lesson and step names.
* `create_lesson` with an explicit order shifts later lessons instead of leaving duplicate positions.
* `update_step` validates the video URL before writing and will not convert a non-video step.

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v5.0.1...v5.1.0

## v5.0.1 - 2026-09-23

Fix landscape image steps overflowing on mobile, and add tap-to-zoom lightbox for readable full-size previews.

### What's Changed

* Fix mobile image step overflow and tap-to-zoom lightbox by @johnwesely in https://github.com/TappNetwork/Filament-LMS/pull/129

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v5.0.0...v5.0.1

## v5.0.0 - 2026-09-18

Breaking change: course certificates require certificate-builder templates. `lms_courses.award` is dropped. See UPGRADING.md.

### What's Changed

* Require course certificate templates by @johnwesely in https://github.com/TappNetwork/Filament-LMS/pull/126

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v4.8.0...v5.0.0

## v4.8.0 - 2026-09-10

### What's Changed

* Course reporting scoped to tenant by @andreia in https://github.com/TappNetwork/Filament-LMS/pull/127

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v4.7.9...v4.8.0

## v4.7.9 - 2026-09-10

### What's Changed

* Bump browserslist from 4.24.2 to 4.28.9 by @dependabot\[bot\] in https://github.com/TappNetwork/Filament-LMS/pull/124
* Bump brace-expansion from 1.1.11 to 1.1.18 by @dependabot\[bot\] in https://github.com/TappNetwork/Filament-LMS/pull/125
* Change unique course fields per tenant by @andreia in https://github.com/TappNetwork/Filament-LMS/pull/128

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v4.7.8...v4.7.9

## v4.7.8 - 2026-09-03

### What's Changed

* Add assign user groups to course by @andreia in https://github.com/TappNetwork/Filament-LMS/pull/123

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v4.7.7...v4.7.8

## v4.7.7 - 2026-08-24

### What's Changed

* CU-868kv4cgu: list learner dashboard courses newest first by @scottgrayson in https://github.com/TappNetwork/Filament-LMS/pull/121

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v4.7.6...v4.7.7

## v4.7.6 - 2026-08-07

### What's Changed

* Bump shell-quote from 1.8.4 to 1.10.0 by @dependabot\[bot\] in https://github.com/TappNetwork/Filament-LMS/pull/118
* Bump postcss from 8.5.12 to 8.5.25 by @dependabot\[bot\] in https://github.com/TappNetwork/Filament-LMS/pull/119
* Add support to use navigation from another panel by @andreia in https://github.com/TappNetwork/Filament-LMS/pull/120

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v4.7.5...v4.7.6

## v4.7.5 - 2026-07-21

### What's Changed

* Add SCORM multi-part upload support by @andreia in https://github.com/TappNetwork/Filament-LMS/pull/117

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v4.7.4...v4.7.5

## v4.7.4 - 2026-07-20

### What's Changed

* Fix certificate PDF generation on Chromium sandbox-restricted hosts by @stevewilliamson in https://github.com/TappNetwork/Filament-LMS/pull/116

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v4.7.3...v4.7.4

## v4.7.3 - 2026-07-15

### What's Changed

* CU-868kcn1vz: Fix YouTube mobile play for learners by @scottgrayson in https://github.com/TappNetwork/Filament-LMS/pull/115

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v4.7.2...v4.7.3

## v4.7.2 - 2026-07-14

### What's Changed

* Tweak course completion for SCORM Articulate Storyline type by @andreia in https://github.com/TappNetwork/Filament-LMS/pull/114

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v4.7.1...v4.7.2

## v4.7.1 - 2026-07-10

### What's Changed

* Show evaluation button on courses by @andreia in https://github.com/TappNetwork/Filament-LMS/pull/113

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v4.7.0...v4.7.1

## v4.7.0 - 2026-07-09

### What's Changed

* Add unique validation to slug, name, and external id by @andreia in https://github.com/TappNetwork/Filament-LMS/pull/112

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v4.6.0...v4.7.0

## v4.6.0 - 2026-07-07

### What's Changed

* Support Pest 5 by @swilla in https://github.com/TappNetwork/Filament-LMS/pull/111
* Course evaluation by @andreia in https://github.com/TappNetwork/Filament-LMS/pull/110

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v4.5.0...v4.6.0

## v4.5.0 - 2026-06-20

### What's Changed

* Bump shell-quote from 1.8.1 to 1.8.4 by @dependabot\[bot\] in https://github.com/TappNetwork/Filament-LMS/pull/107
* Use Node 24-compatible GitHub Actions by @swilla in https://github.com/TappNetwork/Filament-LMS/pull/108
* Bump esbuild from 0.25.0 to 0.28.1 by @dependabot\[bot\] in https://github.com/TappNetwork/Filament-LMS/pull/109
* Import Common Cartridge and SCORM packages by @swilla in https://github.com/TappNetwork/Filament-LMS/pull/105

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v4.4.2...v4.5.0

## v4.4.2 - 2026-05-12

### What's Changed

* Add configurable resources by @andreia in https://github.com/TappNetwork/Filament-LMS/pull/104

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v4.4.1...v4.4.2

## v4.4.1 - 2026-05-12

### What's Changed

* Add filament library integration by @andreia in https://github.com/TappNetwork/Filament-LMS/pull/103

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v4.4.0...v4.4.1

## v4.4.0 - 2026-04-28

### What's Changed

* Fix CI compatibility for Excel 4 and Laravel CSRF middleware by @swilla in https://github.com/TappNetwork/Filament-LMS/pull/101
* Bump postcss from 8.4.49 to 8.5.12 by @dependabot\[bot\] in https://github.com/TappNetwork/Filament-LMS/pull/102
* Add import course by @andreia in https://github.com/TappNetwork/Filament-LMS/pull/96

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v4.3.1...v4.4.0

## v4.3.1 - 2026-04-27

### What's Changed

* Add PHP 8.5 to CI testing matrix by @swilla in https://github.com/TappNetwork/Filament-LMS/pull/100

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v4.3.0...v4.3.1

## v4.3.0 - 2026-04-14

### What's Changed

* Add Laravel 13 support by @swilla in https://github.com/TappNetwork/Filament-LMS/pull/99

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v4.2.0...v4.3.0

## v4.2.0 - 2026-03-26

### What's Changed

* Bump minimatch from 3.1.2 to 3.1.5 by @dependabot\[bot\] in https://github.com/TappNetwork/Filament-LMS/pull/97
* Credits by @scottgrayson in https://github.com/TappNetwork/Filament-LMS/pull/98

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v4.1.11...v4.2.0

## v4.1.11 - 2026-02-19

### What's Changed

* Fix external_id auto-generation: keep acronyms together (e.g. dns_cloudflare not d_n_s_cloudflare) by @scottgrayson in https://github.com/TappNetwork/Filament-LMS/pull/95

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v4.1.10...v4.1.11

## v4.1.10 - 2026-02-13

### What's Changed

* Table actions in ActionGroup at row start by @scottgrayson in https://github.com/TappNetwork/Filament-LMS/pull/94

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v4.1.9...v4.1.10

## v4.1.9 - 2026-02-06

### What's Changed

* Fix reporting page: Eloquent wrapper, configurable user name, filters by @scottgrayson in https://github.com/TappNetwork/Filament-LMS/pull/93

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v4.1.8...v4.1.9

## v4.1.8 - 2026-02-06

### What's Changed

* Step page: Filament section + fi-prose for text-only steps and markdown by @scottgrayson in https://github.com/TappNetwork/Filament-LMS/pull/92

**Full Changelog**: https://github.com/TappNetwork/Filament-LMS/compare/v4.1.7...v4.1.8
