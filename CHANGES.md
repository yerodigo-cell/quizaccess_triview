# Changelog — TriView Proctor (`quizaccess_triview`)

All notable changes to this plugin are documented in this file.

## [1.0.2] — 2026-11-23 (`2026112300`, `MATURITY_STABLE`)

### Added
- **Anti-Screenshot Protection (`reqantiscreenshot`, upgrade `2026112300`):** Configurable per-quiz setting with 0 ms instant privacy blur on focus loss or protected modifier keys (`Cmd`, `Windows`, `Ctrl`, `Control`, `Alt`, `Option`), automatic unblur on safe combinations (such as `Cmd/Ctrl+Z` or `Cmd/Ctrl+R`), sticky privacy veil with discreet floating resume prompt (`privacy_veil_resume_hint`) when OS crop/screenshot gestures or `PrintScreen` interrupt, and `PrintScreen` / `Ctrl/Cmd+Shift+S` / `Cmd+Shift+3/4/5` shortcut detection and incident logging.
- **Dynamic Student Identity Watermark (`reqwatermark`, upgrade `2026112300`):** Configurable per-quiz HiDPI diagonal `<canvas>` overlay displaying student full name, username, user ID, attempt ID, and minute-refreshed timestamp, guarded against DOM removal or style/attribute tampering via `MutationObserver`.
- **Automatic Translation Protection (`reqnotranslate`, upgrade `2026111900`):** Injects W3C `translate="no"`, `.notranslate`, and `<meta name="google" content="notranslate">`, actively detects and blocks browser/extension translation during attempts (excluding rich-text editors), and adds a **Translation** filter pill in `report.php`.
- **Desktop Presence Standby (`pcactiveuntil`, upgrade `2026112200`):** New `quizaccess_triview_leave_attempt` external service (`db/services.php`, `'readonlysession' => true`) transitioning the mobile side camera to standby when leaving an unfinished exam.
- **Dedicated Grace Token Table (`quizaccess_triview_tok`, upgrade `2026112100`):** Indexed short-lived (120-second) mobile pairing grace token hashes replacing legacy `user_preferences`, covered by Privacy API (`classes/privacy/provider.php`) and daily cleanup in `purge_captures_task`.
- **MUC Rate Limiting (`db/caches.php`):** Application cache `ratelimit` throttling invalid mobile tokens and upload bursts.
- **Evidence Report & CI Enhancements:** Session pagination (`50` sessions/page) and **Missing evidence** warning badges in `report.php` / `templates/report.mustache`, plus GitHub Actions Moodle Plugin CI workflow (`.github/workflows/ci.yml`).

### Security
- **Cookieless Fragment Token Handoff & Exclusive Single-Device Lock:** QR links pass pairing tokens only inside the `#t=` URL hash fragment, stripped immediately by `mobile/mobile.js` via `history.replaceState` after `POST` (`init`); completing `pair_test` or re-initializing an already paired session revokes prior/grace tokens and rotates to an exclusive `sessiontoken` for one active mobile tab.
- **Group Isolation & HTTP Security Headers:** Enforces Moodle `SEPARATEGROUPS` access checks across `report.php` and `quizaccess_triview_pluginfile()`; adds `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer`, `X-Content-Type-Options: nosniff`, and strict/sandbox CSP headers across mobile and file-serving endpoints.
- **Quotas, Payload Validation & Privilege Checks:** Caps per-session records (`4000` captures, `500` incidents, `120` audio clips, `10` preflight captures, `500`-char notes), limits `mobile_api.php` request bodies to `768 KiB`, validates WebP/JPEG and WebM/MP4-M4A/Ogg payloads using `finfo` + container headers, requires `POST` + `require_sesskey()` on report deletions, gates user email visibility in `mobileusers` via `moodle/site:viewuseridentity`, omits `mobileusers` from backups when `userinfo` is excluded, and regenerates unique `tokenhash` digests on restore (`backup/moodle2/`).
- **Hardened Navigation & Input Controls:** Validates same-origin SPA navigation URLs with whitelisted AMD/YUI widget initialization only, and restricts `Cmd/Ctrl+A` outside editable answer fields under `reqclipboard`.

### Changed
- **Moodle Compatibility:** Expanded `$plugin->supported` in `version.php` to `[403, 503]` (Moodle 4.3 – 5.3).
- **Mobile Side Camera Ergonomics:** Improved landscape layout, capture pipeline, and battery-saving dim overlay in `mobile.php`, `mobile/mobile.css`, and `mobile/mobile.js`.
- **Localization & Documentation:** Expanded English (`en`) and Spanish (`es`) language packs to 341 alphabetically sorted strings with 1:1 parity, synchronized preflight consent notices and quiz summaries, and updated `README.md`.

### Fixed
- **TinyMCE Focus Detection:** Resolved `reqfocus` blind spot inside `qtype_essay` TinyMCE iframes (`amd/src/attempt_guard.js`).
- **Lint & AMD Build Hygiene:** Resolved Moodle `phpcs`, ESLint, Stylelint, Mustache lint, and HTML5 checks and rebuilt minified AMD bundles (`amd/build/`) with Moodle 4.5 Grunt.

## [1.0.0] — 2026-11-18 (`2026111800`, `MATURITY_STABLE`)

First stable release of **TriView Proctor (`quizaccess_triview`)** for Moodle 4.3 – 5.x.

### Added
- **Multi-Angle Proctoring Core:**
  - Step-by-step preflight verification UI (`templates/preflight.mustache`, `amd/src/preflight.js`) covering explicit privacy consent, front webcam verification, full-screen capability check, smart audio test meter, and QR mobile side-camera pairing.
  - Active attempt guard (`amd/src/attempt_guard.js`, `templates/lock_overlay.mustache`) with floating HUD, collapsible live webcam preview, randomized ±30% snapshot scheduling, strict physical monitor enforcement, seamless SPA quiz page navigation, and automatic interruption lock overlay with on-demand QR reconnection.
  - Cookieless mobile side-camera web app and JSON API (`mobile.php`, `mobile_api.php`) using `NO_MOODLE_COOKIES`, SHA-256 hashed 256-bit tokens, grace token continuity, Screen Wake Lock, screen dimming, and live heartbeat monitoring.
  - Local server-side SVG QR code generation via Moodle `\core_qrcode` with zero third-party network calls.
  - Non-blocking External Services (`db/services.php`) all declaring `'readonlysession' => true`.
- **Event-Triggered Smart Audio Monitoring:**
  - Opt-in local Web Audio API monitoring (`reqaudio`, `audiosensitivity`: Low/Medium/High) that records short 10-second WebM/M4A/Ogg audio clips only upon sustained voice or ambient noise, with an embedded exam media playback grace window.
- **Active Environment Protections:**
  - Focus loss, tab-switch, window-blur, and split-screen detection (`reqfocus`) with blocking alert, incident logging, and automatic screen evidence capture.
  - Clipboard, context menu, external drop, printing, and restricted shortcut blocking (`reqclipboard`) preserving Moodle interactive drag-and-drop questions and answer inputs.
- **Mobile Contingency Mode:**
  - Per-quiz `mobilefallback` options (disabled, authorized students via `mobileusers`, or entire course) exempting desktop screen capture for authorized mobile/tablet users while retaining all other monitoring channels and flagging sessions in reports.
- **Instructor Evidence Report (`report.php`):**
  - Session KPIs, student/attempt/session/angle/incident filters, angle-tagged timeline, keyboard and swipe-enabled lightbox gallery (`amd/src/report.js`), HTML5 audio player with HTTP Range seeking support (`quizaccess_triview_pluginfile()`), and CSRF-protected record/file deletion.
- **Automatic Disk Retention & Cleanup:**
  - Daily scheduled task (`quizaccess_triview\task\purge_captures_task` in `db/tasks.php`) purging expired binary captures, metadata rows, closed/expired empty sessions, grace tokens, and stale unstarted preflight sessions according to per-quiz `retentiondays`.
  - Complete file and database cleanup (`captures`, `_cap`, `_ses`, `_cfg`, and grace tokens) on quiz deletion via `quizaccess_triview::delete_settings()`.
- **Moodle Backup & Restore:**
  - Full Moodle 2 subplugin backup and restore support (`backup/moodle2/`) for quiz configuration, sessions, capture metadata, authorized `mobileusers`, and stored `captures` files with ID remapping.
- **Moodle Privacy API (GDPR):**
  - Full implementation of `\core_privacy\local\metadata\provider`, `\core_privacy\local\request\plugin\provider`, and `\core_privacy\local\request\core_userlist_provider` covering `quizaccess_triview_ses`, `quizaccess_triview_cap`, `quizaccess_triview_cfg`, and `core_files`, including full JSON + binary media ZIP export, erasure, and `mobileusers` scrubbing.
- **Localization & Standards:**
  - Complete bilingual English (`en`) and Spanish (`es`) language packs (291 alphabetically sorted strings with 1:1 parity).
  - Full Moodle 4.3 – 5.x coding standards compliance, minified AMD bundles synchronized with `amd/src/`, and GPLv3 licensing (`© 2026 Roger Díaz`).
