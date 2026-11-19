# Changelog — TriView Proctor (`quizaccess_triview`)

All notable changes to this plugin are documented in this file.

## [1.0.0] — 2026-11-18 (`2026111735`, `MATURITY_STABLE`)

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
