# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Security
- Resolved all 46 advisories that `composer audit` reported in 15 PHP packages, all published after the 1.3.1 release or not yet flagged by Dependabot. It now reports none
  - `symfony/http-foundation` 7.4.28 fixes crafted multipart requests that could make an uploaded file point to any file on the server (CVE-2026-149603), changes to signed URLs (CVE-2026-149628) and spoofed client IPs behind a trusted proxy
  - `laravel/framework` 12.75.0 → 12.78.0 fixes unvalidated `X-Forwarded-Prefix` values in generated and password reset links, an open redirect bypass and operator injection in some query methods
  - `egulias/email-validator` 4.0.7, `symfony/mailer` 7.4.28 and `symfony/mime` 7.4.28 fix SMTP command injection and several slow-parsing problems with crafted addresses and headers
  - `guzzlehttp/guzzle`, `league/commonmark`, `mtdowling/jmespath.php`, `nesbot/carbon`, `nette/utils`, `laravel/pint` and the other Symfony components are also updated to patched versions
- Resolved all 21 open npm Dependabot alerts in build and test tooling; `npm audit` now reports no vulnerabilities. None of these packages ship to users
  - `tar` (16 high, 1 medium; extraction escapes and parser issues) is removed: Tailwind 4.1.18's `@tailwindcss/oxide` no longer depends on it
  - `cross-spawn` 7.0.6 → 7.1.2 fixes a critical command injection that only affects Windows (used by Jest)
  - `minimatch` 11.0.3 → 11.0.31 and `glob` 14.0.3 → 14.0.7 fix a quadratic pattern compile, an `escape()` mismatch and a missing brace-expansion limit (used by Jest)

### Fixed
- PDFs, EPUBs, ZIP files and Office documents (DOCX, XLSX, PPTX and the older DOC, XLS, PPT) can be uploaded again. Since March 2026 the upload security check rejected them all because of their file signature. Programs and scripts are still blocked. These files are only scanned for malware when ClamAV is enabled (`CLAMAV_ENABLED`)
- When every file in an upload fails, the progress window now closes and the reason is shown, instead of staying on "Uploading 1 of 1 files…"
- `favicon.ico` has smooth edges again, so the icon no longer looks bold on pages that fall back to it (such as the 2FA and 404 pages)
- A file the server rejects is no longer sent again three times. Network errors, server errors and rate limits are still retried

### Added
- Uploads of Office files with macros are refused, including older DOC and XLS files and macro files renamed to `.docx` or `.xlsx`. The message asks for a copy without macros
- ZIP files that contain a program or script are refused, using the same list of file types that can't be uploaded on their own. EPUBs may contain JavaScript. ZIPs inside ZIPs are not opened
- Windows shortcuts and more script types (`.lnk`, `.hta`, `.wsf`, `.vbe`, `.jse`) can no longer be uploaded
- Uploads rejected by the security check are now logged with the reason
- The email that tells an admin or employee about new uploads now warns that the files were not scanned for viruses when ClamAV is turned off

### Changed
- `predis/predis` is now `^3.9` (was `^2.3`), because no 2.x release fixes its advisories. Only installs that use Redis with `REDIS_CLIENT=predis` are affected
- Tailwind CSS (`tailwindcss`, `@tailwindcss/vite`, `@tailwindcss/postcss`) is pinned to `~4.1.18`. Tailwind 4.2 and later need Node 20+, and the DDEV environment runs Node 18. The main CSS bundle grows by 472 bytes (0.3%)
- The `minimatch` and `glob` overrides in `package.json` now require the patched versions (`^11.0.31`, `^14.0.7`)
- The DDEV environment now uses Node 22 instead of Node 18, which reached end of life in April 2025. This clears the npm engine warnings from the patched `minimatch` and its dependencies

## [1.3.1] - 2026-12-03

### Changed
- Updated Laravel from 12.70.0 to 12.75.0, along with 33 related PHP packages (Guzzle 7.17, Carbon 3.15, Symfony 7.4 components, `league/uri`, `phpdotenv` and others). This replaces Dependabot PR #33, whose lock file was out of date and would have downgraded the Symfony packages updated in #34 and #35
- Email addresses longer than 254 characters are now rejected, because the updated email validator (`egulias/email-validator` 4.0.5) enforces the RFC 5321 limit. Such addresses were never deliverable. A unit test that used a 255-character address now uses a 254-character one

### Security
- Laravel 12.70.1 (included in this update) fixes a way for escaping to bypass a protection (laravel/framework#62027)
- `symfony/filesystem` 7.4.25 fixes CVE-2026-135803: a path with any prefix before `://` was treated as a root, so it could escape its base directory. The AWS SDK uses this package
- `symfony/yaml` 7.4.25 fixes CVE-2026-123792: a crafted YAML document could take exponential time to parse. Only the development tool Laravel Sail uses this package
- `composer audit` now reports no advisories

[1.3.1]: https://github.com/johnfmorton/upload-drive-in/releases/tag/v1.3.1

## [1.3.0] - 2026-11-01

### Added
- **Send files by link.** Admins and employees can upload one or more large files and get a link to send to anyone ("Sent files" in the navigation). See `docs/plans/outgoing-file-shares.md`.
  - Files upload in 5MB chunks, are copied to the configured cloud storage (Google Drive or S3), and the link works once every file is there
  - Optional password (5 wrong tries per visitor, or 20 per share, then a lockout), and an expiry of 7, 14 or 30 days
  - Optionally emails the link to recipients, and emails the sender the first time someone downloads (can be turned off in the profile or from the email)
  - S3 downloads come straight from S3 through a short-lived link; Google Drive downloads stream through the app and can resume
  - Revoking a link deletes its files immediately; an hourly job expires overdue links, deletes their files, and cleans up uploads that were never finished
  - Limits are set in `.env`: `SHARES_MAX_FILE_SIZE` (default 5 GB), `SHARES_MAX_SHARE_SIZE` (10 GB) and `SHARES_MIN_FREE_DISK` (5 GB, uploads are refused below this)
  - The recipient's page loads no JavaScript
  - "Download all" gets every file in one .zip, built while it downloads (nothing is written to the server's disk). It shows its size up front, so browsers show progress; files with the same name are renamed in the zip. Limited to 10 zips an hour per IP and 30 per share, since each one runs through this server. On a password-protected link, only visitors who have entered the password count toward the per-share limit, so someone with just the link can't use up the recipients' allowance
  - The share's page has a full activity log: every view, download, zip download and wrong password, with the IP and browser, 25 per page
  - Senders can extend a link by 7, 14 or 30 days while it's still active

### Removed
- Dead `app/Http/Kernel.php` and the six middleware classes only it referenced (`TrustProxies`, `VerifyCsrfToken`, `EncryptCookies`, `TrimStrings`, `PreventRequestsDuringMaintenance`, `QueueWorkerPerformanceHeaders`). Laravel 12 never loads that file; the framework's own middleware was already handling every request, so behavior is unchanged

### Fixed
- Downloading a file stored in Amazon S3 from the admin or employee file manager loaded the whole file into PHP memory before sending it, so large files failed. S3 downloads now stream from the bucket in 1MB pieces, like Google Drive downloads. They also always use the S3 provider, rather than the user's preferred provider, which might not be S3
- Security docs said to set `TRUSTED_PROXIES`; that variable was only read by the dead `TrustProxies` class. Laravel trusts no proxies by default, so client-supplied `X-Forwarded-For` was already ignored. The production security and server migration checklists now say so, and explain how to trust a proxy in `bootstrap/app.php` if one is added
- `SetupSecurityTest` checked for CSRF protection in the dead kernel, so it would have passed even without it; it now checks the live `web` middleware group. Tests that disabled the app's CSRF/cookie middleware now target the framework classes that actually run
- Uploaded files never recorded which cloud provider they went to: `cloud_storage_provider` was missing from `FileUpload::$fillable`, so the upload job's update silently dropped it. Filtering files by provider and the per-provider counts on the cloud storage pages were working from empty values. New uploads now save it, and a migration fills it in for existing files: keys containing `/` are S3, and everything else is Google Drive (downloads already used this rule)
- The unsubscribe link in upload emails turned the emails off and then showed a server error, because it redirected to a profile route that doesn't exist. It now shows a confirmation page that works without signing in
- Turning off upload emails in the employee or client profile was never saved: an unchecked box isn't submitted, so the setting stayed on. The admin profile had no notification settings at all; it now has both (upload emails and share-download emails)
- Large Google Drive downloads from the admin or employee file manager could run out of memory: the "streaming" download read the whole file into PHP memory twice before sending it. It now streams from Drive as it's sent, like S3 downloads and share links

### Security
- Updated build and test tooling to fix seven Dependabot alerts and one `npm audit` finding. None of these packages are served to visitors; they only run during development, builds and tests:
  - Vite 6.4.5 (was 6.4.3): dev-server file access outside `server.fs.allow`, cross-origin script execution, and `launch-editor` command-injection issues
  - npm `overrides` force patched versions pulled in by other packages: `minimatch` 11.0.3 (via Jest), `postcss-selector-parser` 6.1.5 (pinned to 6.0.10 by `@tailwindcss/typography`) and `glob` 14.0.3 (via Jest)
  - `deepmerge` (used only by Jest's config loader) still has a low-severity alert, because no fixed version exists

[1.3.0]: https://github.com/johnfmorton/upload-drive-in/releases/tag/v1.3.0

## [1.2.6] - 2026-10-14

### Changed
- Screenshots saved to the repository root (e.g. by Playwright) are now git-ignored; images elsewhere, such as `public/`, are unaffected

### Fixed
- The five scheduled cloud storage health tasks that were left off in 1.2.5 now run safely, and are scheduled again:
  - Health checks, monitoring and config validation only look at providers in use (the default provider plus any released, configured provider), so an S3-only install no longer reports critical because Google Drive, Dropbox, Azure or Microsoft Teams are unconfigured
  - S3 was reported as disabled (no `enabled` key in its config) and as "authentication required" (stale statuses were recalculated with a token check S3 doesn't use); its credentials are now also found when set in `.env`
  - `cloud-storage:monitor` and `cloud-storage:health-check` no longer crash on a private property
  - `cloud-storage:check-health --notify` no longer emails every Google Drive user a "token will refresh soon" notice (with a negative time) on each run; access tokens refresh automatically, so only real connection failures alert, at most every 12 hours
  - Monitoring alerts are de-duplicated again: each issue carried a fresh timestamp, so the same outage alert would have been sent every 5 minutes
  - `HealthStatusValidationJob` no longer calls an undefined method, and only validates users who have connected Google Drive

[1.2.6]: https://github.com/johnfmorton/upload-drive-in/releases/tag/v1.2.6

## [1.2.5] - 2026-10-14

### Added
- Server migration to-do list and post-move verification checklist (`docs/deployment/server-migration-checklist.md`)

### Fixed
- Scheduled tasks never ran: they were defined in `app/Console/Kernel.php`, which Laravel 12 doesn't load. They now live in `routes/console.php`, so pending-upload retries, Google Drive token refresh, cloud storage health status updates, cache warm-up and housekeeping run on schedule
- Five tasks from the old schedule stay off because they are broken or harmful: `cloud-storage:check-health --notify` (emailed every Google Drive user a "token will refresh soon" notice with a negative time), `cloud-storage:monitor` and `cloud-storage:health-check` (crash), `cloud-storage:validate-config` (fails when an unused provider is unconfigured), and `HealthStatusValidationJob` (calls an undefined method)

[1.2.5]: https://github.com/johnfmorton/upload-drive-in/releases/tag/v1.2.5

## [1.2.4] - 2026-10-14

### Changed
- Dropped the unused axios dependency from the frontend bundle; every request already used `fetch`. The main JavaScript bundle shrinks from 336 kB to 290 kB (101 kB to 84 kB gzipped)
- DDEV no longer regenerates `APP_KEY` on every `ddev start`, which silently invalidated locally encrypted data (Google Drive tokens, cloud storage settings) and sessions; a key is now only generated when `.env` has none

### Fixed
- Uploads over ~50MB on the public `/upload/{name}` page failed partway through with a 429 error: every 5MB chunk counted against the 10-requests-per-minute limit shared with the page's other endpoints. Chunk uploads now have their own limit of 600 requests per minute per uploader
- Files over 100MB were rejected with "File size exceeds maximum allowed limit" after uploading completely, on every upload page: the security check read an undefined config key and fell back to 100MB. It now uses `UPLOAD_MAX_FILE_SIZE` (default 5GB), and the `/upload/{name}` page rejects oversized files on the first chunk instead of the last
- The `/upload/{name}` page's success modal opened behind the page content, so a finished upload looked like nothing happened. It now uses the shared modal component, tells the uploader their files (and message) are being delivered, and returns them to a cleared upload form when dismissed. The page also now shows the upload-error and no-files modals it was silently missing

### Security
- The `/upload/{name}` chunk endpoint now requires a verified (logged-in) uploader, so anonymous requests can no longer write chunk files to disk
- Updated development dependencies to clear 10 npm audit advisories (Vite, Babel, Jest transitive packages); no runtime dependency majors changed
- Updated Composer dependencies within existing constraints to clear all 40 runtime advisories, including a critical code-injection issue in `mtdowling/jmespath.php` (via the AWS SDK), denial-of-service and XSS-filter bypasses in `league/commonmark`, CRLF injection in Laravel's `email` validation rule (Laravel 12.49 → 12.70), host and cookie scoping issues in Guzzle, and email header injection in Symfony Mime; `phpseclib` is no longer a dependency
- Upgraded Jest to v30 to clear the remaining high-severity npm advisories in dev tooling; two moderate dev-only advisories (`postcss-selector-parser` via `@tailwindcss/typography`, `sprintf-js`) remain with no upstream fix

[1.2.4]: https://github.com/johnfmorton/upload-drive-in/releases/tag/v1.2.4

## [1.2.3] - 2026-09-07

### Fixed
- Admins and employees uploading via their own `/upload/{name}` page saw a 403 error after a successful upload because the page redirected to the client-only My Uploads route
- Uploads with a message on the `/upload/{name}` page never sent notification emails because the batch-complete event was only dispatched for message-less uploads

### Removed
- Google Drive connection status banner from the `/upload/{name}` page so uploaders no longer see storage backend details

[1.2.3]: https://github.com/johnfmorton/upload-drive-in/releases/tag/v1.2.3

## [1.2.2] - 2026-04-11

### Fixed
- 2FA verification expired after 5 minutes regardless of session lifetime, forcing admins to re-verify constantly
- No way to sign out from the 2FA verification page, trapping users in a verification loop

### Changed
- 2FA verification timeout now follows the session lifetime instead of a hardcoded 5-minute window

### Removed
- Debug console.log statements from file manager modals and shared JavaScript that were visible in production
- Unused `code_timeout` config from the 2FA package

[1.2.2]: https://github.com/johnfmorton/upload-drive-in/releases/tag/v1.2.2

## [1.2.1] - 2026-04-11

### Fixed
- Tall images in file preview modal were cropped instead of scaling down to fit the available space

[1.2.1]: https://github.com/johnfmorton/upload-drive-in/releases/tag/v1.2.1

## [1.2.0] - 2026-04-11

### Fixed
- Preview modal header and footer were hidden behind page content due to CSS stacking context issues — portaled modal to body level via Blade `@stack('modals')` and cleared `pageReveal` animation transform after completion

### Security
- Rate-limited public upload endpoints (`throttle:30,1` GET, `throttle:10,1` POST) and public health check endpoints to prevent abuse
- Narrowed Google Drive OAuth scope from `drive` + `drive.file` to `drive.file` only — admin must re-authenticate after deploy
- Removed automatic client-employee relationship creation when clients visit employee upload pages — relationships now require admin/employee approval
- Added security headers middleware: `X-Content-Type-Options`, `X-Frame-Options`, `Strict-Transport-Security` (production), `Referrer-Policy`, `Permissions-Policy`
- Expanded blocked file extensions with server-executable types: `phtml`, `phar`, `phps`, `pht`, `shtml`, `htaccess`, `htpasswd`
- Elevated MIME type mismatch from warning to blocking violation for file downloads
- Made trusted proxy configuration environment-driven via `TRUSTED_PROXIES` (defaults to `*` for dev)
- Tightened branding color input validation to accept only 6-digit hex colors
- Added production security checklist at `docs/security/production-security-checklist.md`
- Implemented nonce-based Content Security Policy, replacing `'unsafe-inline'` with per-request nonces for all inline scripts and styles
- Converted all `onclick` HTML handlers to Alpine.js `@click` directives for CSP compliance
- Added `CSP_ENFORCE` env toggle — starts in Report-Only mode to log violations without blocking, set to `true` after verifying no issues in browser console

[1.2.0]: https://github.com/johnfmorton/upload-drive-in/releases/tag/v1.2.0

## [1.1.1] - 2026-03-30

### Added
- ClamAV virus scanning integration — optional antivirus scanning for uploaded files via ClamAV daemon (socket or TCP), with fail-open/fail-closed modes
- `ClamAvService` for communicating with the ClamAV daemon using the INSTREAM protocol
- `config/filesecurity.php` for ClamAV configuration (enabled, connection type, timeout, max file size, fail mode)
- ClamAV environment variables in `.env.example`
- Unit tests for ClamAV service (disabled state, missing files, oversized files, fail-open, fail-closed, unreachable daemon)

### Fixed
- Corrected "Upload Drive-in" to "Upload Drive-In" across all views, language files, legal pages, manifest, and docs
- Removed duplicate "thank you" message in client batch upload confirmation email
- Standardized sign-off format across batch upload emails to use consistent comma-separated signature

### Changed
- Rewrote `README.md` as a project showcase with features, tech stack, architecture overview, and quick start
- Moved Google Drive API setup instructions from README to `docs/setup/google-drive-api-setup.md`
- Email templates redesigned with Warm Studio aesthetic to match the app UI — cream backgrounds (#FAF8F5), warm brown text (#625646), orange accent links (#E8772E)
- Email buttons restyled as pill-shaped with warm dark (#2D2A26) primary and orange accent success/error variants
- Email card containers now use 16px border radius and warm-tint shadows
- Typography in emails upgraded to DM Sans (body) and Outfit (headings) via Bunny Fonts
- Panel accents changed from dark blue-gray to orange (#E8772E)
- Footer, subcopy borders, and table headers use warm cream tones

### Removed
- 129 Kiro AI tool spec files (`.kiro/` directory) — completed feature specs not needed in shipped repo
- 4 unused preview-modal blade variants (backup, fixed, new, previous-version)
- 9 test documentation artifacts (summaries, reports, and a demo script)
- `DOCUMENTATION.md`, `LOGO-REDESIGN.md`, `SECURITY_REVIEW.md` — internal development notes
- `public/favicon.zip` — archive file not needed in public directory
- `CLAUDE.md`, `design-criteria.md`, `design-log.md` untracked from repo (kept locally)
- Updated `.gitignore` to exclude build output, screenshots, Playwright logs, and AI tool directories
- 21 implementation summary docs (fix reports, code reviews, optimization logs) — replaced by git history

### Security
- Updated `aws/aws-sdk-php` to 3.374.2 — fixes CloudFront policy document injection (CVE high)
- Updated `phpseclib/phpseclib` — fixes AES-CBC padding oracle timing attack (CVE high)
- Updated `league/commonmark` — fixes embed extension domain bypass and raw HTML filter bypass (CVE medium)
- Updated `firebase/php-jwt` to 7.x (via `google/apiclient`) — fixes weak encryption (CVE low)
- Updated `picomatch` to 4.0.4 — fixes method injection in POSIX character classes (CVE medium)

[1.1.1]: https://github.com/johnfmorton/upload-drive-in/releases/tag/v1.1.1

## [1.1.0] - 2026-03-10

### Changed
- Redesigned UI with "Warm Studio" aesthetic — cream/sand backgrounds, warm shadows, and refined color palette replacing generic gray gradients
- Typography upgraded to DM Sans (body) and Outfit (display headings) for a distinctive, modern feel
- Buttons restyled as pill-shaped (`rounded-full`) with warm dark primary and cream secondary variants
- Navigation bar now uses sticky positioning with frosted glass blur effect
- Cards, dropdowns, and modals use warmer borders, larger border-radius, and softer shadows
- Inputs use `rounded-xl` with warm cream borders and focus states
- Global CSS overrides warm up existing Tailwind gray patterns (cards, text, dividers, action buttons) across all views
- Page and card entrance animations for smoother transitions
- Subtle noise texture overlay for visual depth

[1.1.0]: https://github.com/johnfmorton/upload-drive-in/releases/tag/v1.1.0

## [1.0.2] - 2026-03-10

### Fixed
- S3 environment variable detection now works with cached config (`php artisan config:cache`) by replacing all `env()` calls with `config()` equivalents in the S3 configuration page, controller, and CloudStorageSetting model
- Complete test suite repair: 125/125 test files now passing (was 5/167)
- PHP 8.5 deprecation in database config (`PDO::MYSQL_ATTR_SSL_CA`)
- `CloudStorageErrorHandlerFactory` constructor argument type mismatch
- `ProactiveTokenRenewalService` undefined variable (`$refreshTime` used before assignment)
- `CloudStorageMonitoringDashboardService` returning arrays instead of User objects
- Missing `RecoveryResult` enum import
- Duplicate language key `token_refresh_failed_description` causing placeholder leak
- `EnvironmentFileService` not finding hidden backup files
- User model missing `role` in `$fillable` array
- Missing `admin.files.retry-failed` route

### Removed
- 42 obsolete and broken test files targeting deleted source code, changed constructors, or architectural mismatches
- Stale Vite build artifacts from git tracking (`public/build/` is gitignored)

### Added
- Test suite repair report (`docs/test-suite-errors.md`)

[1.0.2]: https://github.com/johnfmorton/upload-drive-in/releases/tag/v1.0.2

## [1.0.1] - 2026-03-10

### Added
- Smart Vite dev server startup script (`scripts/start-vite.sh`) with interactive port conflict handling — offers to kill blocking processes, use an alternate port, or quit
- `serve:smart` npm script for invoking the smart Vite startup

### Changed
- `make dev` now runs the smart Vite startup script and depends on the `build` target
- Content Security Policy allows Bunny Fonts (`fonts.bunny.net`) for styles and fonts
- Content Security Policy allows Vite dev server origin in local environment for HMR support

### Fixed
- File manager crash when no sort direction filter is provided (undefined array key in `FileManagerService`)
- File manager controller return type missing `RedirectResponse`, causing a secondary TypeError on exceptions
- Google Drive token decryption error (`DecryptException`) when APP_KEY changes — now gracefully returns "not connected"
- Docker Compose `version` attribute warning in `.ddev/docker-compose.redis.yaml`

### Security
- Fixed critical OAuth authentication bypass by adding HMAC-signed state parameters to Google Drive callbacks
- Fixed SQL injection vulnerability in file manager sort direction parameter
- Integrated FileSecurityService (extension blocking, MIME validation, magic byte checking, filename sanitization) into all five upload controllers
- Added encrypted casts for Google Drive access and refresh tokens stored at rest
- Removed sensitive fields (`role`, `two_factor_secret`, `two_factor_recovery_codes`) from User model mass assignment
- Fixed 2FA enforcement with timestamp-based verification and configurable timeout
- Added Content Security Policy (CSP) headers middleware
- Enforced session encryption by default
- Added rate limiting to setup routes, 2FA verification, and queue test endpoints
- Removed CSRF exclusion for setup admin route
- Stripped newlines from .env value updates to prevent .env injection
- Sanitized token refresh logging to avoid leaking credentials
- Removed debug header bypass in queue worker performance middleware
- Added password complexity requirements (mixed case, numbers, symbols, uncompromised check)
- Required password re-confirmation for 2FA disable action
- Restricted debug middleware logging to debug mode only
- Added SECURITY_REVIEW.md with comprehensive findings and remediation details
- Added ClamAV integration planning document (docs/CLAMAV_INTEGRATION.md)

[1.0.1]: https://github.com/johnfmorton/upload-drive-in/releases/tag/v1.0.1

## [1.0.0] - 2026-02-03

### Added
- Multi-cloud storage support (Google Drive and Amazon S3)
- Public upload forms with email validation
- Automatic file organization by submitter email
- Admin dashboard for system configuration and user management
- Employee portal for viewing uploads
- Client upload interface with drag-and-drop support
- Two-factor authentication (2FA) for admin accounts
- Google Drive folder selection and auto-save
- Amazon S3 bucket and folder configuration
- Automatic Google Drive token refresh (scheduled every 6 hours)
- Email notifications for uploads
- Test email feature in setup process
- Privacy policy and terms of service pages
- Setup detection and guided configuration flow

### Security
- Role-based access control (Admin, Employee, Client)
- CSRF protection on all forms
- Email verification for uploads
- Secure token storage for cloud provider credentials
