# TriView Proctor (`quizaccess_triview`)

**Self-hosted, multi-angle exam proctoring access rule for Moodle 4.3 – 5.x — with zero external servers, zero third-party SaaS dependencies, and full GDPR compliance.**

TriView Proctor transforms Moodle's native Quiz module into a comprehensive remote invigilation environment by combining up to three visual angles (**front webcam**, **entire desktop monitor**, and a **cookieless mobile side camera** paired via QR code) alongside **event-triggered smart audio monitoring**, **focus/tab-switch protection**, **clipboard/printing lock**, **multi-layer anti-screenshot blur**, a **dynamic student identity watermark**, and **automatic browser/extension translation blocking**. All snapshots, short audio clips, and telemetry events are compressed client-side and stored exclusively inside your own Moodle File API (`moodledata`).

---

## Key Features

### Multi-Angle Monitoring
- **Front Webcam (`webcam`):** Periodic compressed snapshots from the student's computer camera, with an unobtrusive collapsible live preview in the floating HUD.
- **Entire Screen Capture (`screen`):** Periodic desktop captures with optional **strict physical monitor enforcement** (`displaySurface === 'monitor'`), blocking individual tabs or windows. Integrated seamless quiz page navigation keeps the screen-sharing stream alive across multi-page attempts without re-prompting the student on every page.
- **Mobile Side Camera via QR Pairing (`sidecam`):** Students scan a locally generated SVG QR code (`\core_qrcode`) with a smartphone or tablet to frame their desk, hands, and workspace from the side.
  - **100% Cookieless & Fragment Token Handoff:** Mobile endpoints (`mobile.php`, `mobile_api.php`) declare `NO_MOODLE_COOKIES` and never log into Moodle or touch session cookies — fully compatible with Moodle's `limitconcurrentlogins` policy. QR links pass pairing tokens solely inside the URL hash fragment (`#t=`), which `mobile/mobile.js` strips immediately via `history.replaceState` after authenticating via `POST` (`init`), keeping credentials out of server access logs and `Referer` headers.
  - **Exclusive Single-Device & Cryptographic Tokens:** 256-bit random tokens (`bin2hex(random_bytes(32))`) are stored solely as SHA-256 digests (`tokenhash`) with time-bounded expiry and indexed short-lived (120-second) grace token hashes in `quizaccess_triview_tok`. Completing the required pairing test capture (`pair_test`) — or re-initializing an already paired session — revokes prior/grace tokens and rotates to an exclusive `sessiontoken` pinned to a single active mobile device.
  - **Mobile Ergonomics & Desktop Presence Standby:** Includes Screen Wake Lock API support, front/rear camera switching, battery-saving screen dimming, live heartbeat verification, and desktop presence tracking (`pcactiveuntil` via `quizaccess_triview_leave_attempt`) that places the mobile camera in standby whenever the student leaves the exam without finishing.

### Event-Triggered Smart Audio Monitoring (`audio`)
- **Privacy-First Local Analysis:** Disabled by default. When enabled, the student's browser analyzes microphone RMS levels locally via the Web Audio API — **no continuous audio is ever recorded or streamed**.
- **Short Incident Clips:** Records a compact 10-second audio clip (`WebM`, `M4A/MP4`, or `Ogg`, capped at 500 KB) only when sustained voice or ambient noise crosses the configured sensitivity threshold (`Low`, `Medium`, or `High`), with an automatic grace window when embedded quiz audio/video media plays.

### Active Exam Environment Protections
- **Focus & Window Guard (`focus`):** Detects tab switching, window minimizing, window blur, and abnormal split-screen resizing; displays an immediate blocking alert, logs an integrity incident, and captures screen evidence when screen sharing is active.
- **Clipboard & Printing Protection (`clipboard`):** Blocks copy, cut, paste (including `Shift+Insert`), `Cmd/Ctrl+A` outside editable answer fields, external text/file drop, right-click context menus, printing, and restricted browser shortcuts while keeping Moodle's interactive drag-and-drop question types and answer fields functioning normally.
- **Anti-Screenshot Protection (`reqantiscreenshot`):** Applies an instant 0 ms privacy blur whenever focus leaves the exam or protected modifier keys (`Cmd`, `Windows`, `Ctrl`, `Control`, `Alt`, `Option`) are pressed. Safe combinations (such as `Cmd/Ctrl+Z` or `Cmd/Ctrl+R`) release automatically on completion, whereas OS-intercepted crop/capture gestures or `PrintScreen` keep a sticky privacy veil locked with a discreet floating resume prompt (`Protected view — click the exam or press any key to continue`) until the student interacts back with the exam. Also detects `PrintScreen`, `Ctrl/Cmd+Shift+S`, and macOS `Cmd+Shift+3/4/5` shortcuts and logs integrity incidents. *(Browser scope: standard web browsers cannot block OS-level screen-capture tools or physical phone/tablet screenshot buttons; pair with Safe Exam Browser when OS-level blocking is required.)*
- **Dynamic Student Identity Watermark (`reqwatermark`):** Overlays a subtle HiDPI diagonal `<canvas>` watermark across the exam containing the student's full name, username, user ID, attempt ID, and a live timestamp refreshed every minute, guarded against DOM removal or style/attribute tampering via `MutationObserver`.
- **Automatic Translation Protection (`reqnotranslate`):** Injects W3C `translate="no"`, `.notranslate`, and `<meta name="google" content="notranslate">` directives and actively detects and blocks browser auto-translation or translation extensions (such as Google Translate, DeepL, or Immersive Translate) while ignoring rich-text editors.
- **Automatic Interruption Lock Overlay:** If any required monitoring channel drops or disconnects during an attempt, a blocking overlay pauses the exam view and guides the student to restore the interrupted source (including an on-demand QR code to reconnect the mobile side camera).

### Instructor Evidence Report & Disk Management
- **Dedicated Evidence Report (`report.php`):** Accessible directly from quiz settings navigation and the quiz intro CTA for users with `quizaccess/triview:viewreport`, enforcing Moodle **Separate Groups (`SEPARATEGROUPS`)** isolation across session queries, counts, filters, deletions, and media serving. Features session KPIs, student/attempt/session/angle/incident filters (including a **Translation** filter pill), paginated session (`50`/page) and timeline (`60`/page) tables, **Missing evidence** warning badges, an interactive lightbox gallery with keyboard (`←`/`→`/`Esc`) and touch swipe navigation, an HTML5 audio clip player with HTTP Range scrubbing support, and POST-only CSRF-protected (`sesskey`) deletion of single sessions, individual students, or all quiz records.
- **Automatic Disk Retention (`purge_captures_task`):** A daily non-blocking Moodle scheduled task reads each quiz's `retentiondays` setting (`> 0`) and purges expired binary files from `mdl_files` (`quizaccess_triview` / `captures`), matching capture rows, closed/expired empty sessions, abandoned unstarted preflight checks older than 24 hours, and expired `quizaccess_triview_tok` grace token rows. Deleting a quiz automatically purges all associated stored files and database rows.

### Enterprise Moodle Integration
- **Backup & Restore (`backup/moodle2/`):** Always backs up and restores per-quiz TriView settings (including `reqantiscreenshot`, `reqwatermark`, and `reqnotranslate`); includes sessions, capture metadata, authorized `mobileusers` (automatically omitted when `userinfo` is excluded), and binary capture files when `userinfo` is enabled, regenerating unique restored `tokenhash` digests with full ID remapping.
- **Full Privacy API (GDPR):** Implements all required Moodle Privacy interfaces across all four database tables (`quizaccess_triview_ses`, `quizaccess_triview_cap`, `quizaccess_triview_cfg`, `quizaccess_triview_tok`) and `core_files`, with structured JSON + binary media ZIP exports and complete erasure (including scrubbing user IDs from `quizaccess_triview_cfg.mobileusers`).
- **Bilingual Support:** Complete, alphabetically sorted English (`en`) and Spanish (`es`) language packs (341 strings each with 1:1 key parity).

---

## Self-Hosted Zero-External-Server Architecture

TriView Proctor runs entirely on your existing Moodle web and database infrastructure:

| Layer | Implementation |
| --- | --- |
| **External Services** | All 6 AJAX endpoints in `db/services.php` (including `quizaccess_triview_leave_attempt`) declare `'readonlysession' => true` to prevent PHP session locking under high concurrent exam load. |
| **QR Code Generation** | Generated locally on the server using Moodle core's `\core_qrcode` (SVG output — zero outbound requests to third-party QR APIs). |
| **Client-Side Compression** | Images are resized on an in-memory `<canvas>` (max `1280px` longest edge for screens; max `640×480` for cameras) and compressed to WebP (with JPEG fallback, max `512 KiB`). |
| **Security & Rate Limiting** | MUC application cache (`ratelimit` in `db/caches.php`) throttles invalid tokens and upload bursts; per-session quotas cap records (`4000` captures, `500` incidents, `120` audio clips, `10` preflight captures, `500`-char notes); server-side `finfo` + container header validation verifies WebP/JPEG images and WebM/MP4-M4A/Ogg audio (`768 KiB` body limit on `mobile_api.php`); mobile endpoints send `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer`, `X-Content-Type-Options: nosniff`, and strict CSP headers; and SPA navigation validates same-origin URLs and whitelisted widget initializers only. |
| **Secure Storage & Delivery** | Binary captures live strictly in Moodle File API (`component = 'quizaccess_triview'`, `filearea = 'captures'`, `context_module`) and are served exclusively via `quizaccess_triview_pluginfile()` behind `require_login()`, `quizaccess/triview:viewreport`, and `SEPARATEGROUPS` checks with `X-Content-Type-Options: nosniff` and sandboxed CSP headers. |
| **Database Footprint** | Four normalized XMLDB tables (`quizaccess_triview_cfg`, `quizaccess_triview_ses`, `quizaccess_triview_cap`, `quizaccess_triview_tok`) with parameterized `$DB` queries only. |

---

## Requirements

- **Moodle:** 4.3, 4.4, 4.5 LTS, or 5.x (`requires = 2023100900`, `supported = [403, 503]`).
- **PHP:** 8.1 or higher (with `gd`, `fileinfo`, and `random_bytes` support).
- **HTTPS (Mandatory):** Modern browsers restrict `navigator.mediaDevices.getUserMedia()`, `getDisplayMedia()`, and the Screen Wake Lock API to **secure origins (`https://`)** (or `localhost` during local development). Both desktop and mobile devices must access Moodle over valid HTTPS.
- **Supported Browsers:**
  - **Desktop (full monitoring):** Recent Chrome, Edge, Firefox, or Safari on Windows, macOS, Linux, or ChromeOS.
  - **Mobile Side Camera:** Any modern iOS Safari or Android Chrome/Edge browser with camera access.

---

## Installation

Install the plugin into **`mod/quiz/accessrule/triview`**:

### Option A — Moodle Web Installer (ZIP)
1. Package the plugin folder so its root directory inside the archive is named `triview`.
2. In Moodle, navigate to **Site administration → Plugins → Install plugins**.
3. Upload the ZIP archive and complete the installation wizard.

### Option B — Manual / Git Deployment
```bash
cd /path/to/moodle
git clone <repository-url> mod/quiz/accessrule/triview
```
Then visit **Site administration → Notifications** (or run `php admin/cli/upgrade.php`) to install or upgrade the database tables (`quizaccess_triview_cfg`, `quizaccess_triview_ses`, `quizaccess_triview_cap`, `quizaccess_triview_tok`), `ratelimit` MUC cache definition, capabilities, external services, and scheduled task.

> **Cron Recommendation:** Ensure Moodle's system cron runs regularly so the daily `quizaccess_triview\task\purge_captures_task` scheduled task enforces capture retention policies automatically.

---

## Per-Quiz Configuration

In any Quiz's **Settings → TriView Proctor Settings** section (requires `quizaccess/triview:manage`):

| Setting | Default | Description |
| --- | --- | --- |
| **Enable TriView Proctor** (`enabled`) | Off | Requires students to pass the hardware, privacy consent, and QR pairing preflight before starting or resuming an attempt. |
| **Require front webcam** (`reqwebcam`) | On | Keeps the PC front camera active and captures periodic compressed snapshots. |
| **Require mobile side camera (QR)** (`reqsidecam`) | On | Requires pairing a secondary phone/tablet via QR code with exclusive single-device lock and live heartbeat monitoring. |
| **Require entire screen capture** (`reqscreen`) | On | Requires sharing the desktop screen periodically during the attempt. |
| **Strict entire monitor enforcement** (`strictmonitor`) | On | Rejects single-window or browser-tab shares, requiring full physical monitor sharing. |
| **Mobile contingency (without screen capture)** (`mobilefallback`) | Not allowed | Configures screen-capture exemption for mobile devices without `getDisplayMedia`: `Not allowed`, `Authorized students only` (recommended over course-wide exemption), or `Allowed for the entire course`. |
| **Students authorized for mobile contingency** (`mobileusers`) | Empty | Autocomplete student picker shown when Mobile contingency is set to *Authorized students only* (emails displayed only when permitted by `moodle/site:viewuseridentity`). |
| **Alert and log focus loss / tab switching** (`reqfocus`) | On | Displays an immediate alert, logs an incident, and captures screen evidence on tab switch, blur, or split-screen resize. |
| **Block copying, pasting, right-clicking, and printing** (`reqclipboard`) | On | Restricts clipboard, `Cmd/Ctrl+A` outside editable fields, context menu, external drop, printing, and restricted shortcuts while preserving interactive Moodle questions. |
| **Protect against screenshots (instant blur & shortcuts)** (`reqantiscreenshot`) | On | Blurs exam content immediately on focus loss or protected modifier keys, keeps a sticky veil with a resume prompt when OS crop/capture shortcuts interrupt, and logs `PrintScreen` / browser screenshot shortcuts. |
| **Display dynamic student identity watermark** (`reqwatermark`) | On | Overlays a tamper-resistant diagonal identity watermark (name, username, user ID, attempt ID, and live timestamp) across the exam. |
| **Block automatic browser and extension translation** (`reqnotranslate`) | On | Disables browser auto-translation (`translate="no"`) and blocks translation extensions during the attempt. |
| **Enable smart audio monitoring (event-based clips)** (`reqaudio`) | Off | Analyzes mic volume locally and records 10-second audio clips only on sustained voice or ambient noise. |
| **Audio detection sensitivity** (`audiosensitivity`) | Medium | Threshold for audio clip triggers: `Low`, `Medium` (recommended), or `High`. |
| **Base capture interval (seconds)** (`shotinterval`) | `30` s | Average interval between snapshots (`10`–`300` s), randomized by ±30% so students cannot predict capture timing. |
| **Capture retention (days)** (`retentiondays`) | `30` days | Days to retain stored captures before automatic daily purging (`0` = keep indefinitely). |

### Capabilities

| Capability | Default Roles | Purpose |
| --- | --- | --- |
| `quizaccess/triview:manage` | Editing Teacher, Manager | Configure TriView Proctor settings on quizzes and delete stored proctoring evidence in the report. |
| `quizaccess/triview:viewreport` | Teacher, Editing Teacher, Manager | View the TriView Proctor Evidence Report and inspect captured images and audio clips. |

---

## Mobile Contingency Mode

Mobile phones and Android tablets do not expose the browser `getDisplayMedia()` API for screen sharing. When an instructor authorizes **Mobile contingency** (preferably for specific students via `mobileusers`, or for the entire course):

1. Authorized mobile/tablet students are exempted from desktop screen sharing during preflight and attempt monitoring.
2. **All other enabled protections remain strictly enforced:** front webcam, secondary phone side camera via QR pairing, smart audio monitoring (if enabled), focus/tab-switch detection, clipboard protection, anti-screenshot privacy blur, dynamic identity watermark, and automatic translation blocking. *(Note: mobile OS hardware screenshot buttons cannot be intercepted by browsers, so the dynamic identity watermark, mobile side camera, and focus/split-screen guard provide deterrence and traceability on phones and tablets.)*
3. The session is clearly flagged (`isfallbackmobile = 1`) with a **Mobile fallback** badge in the instructor's Evidence Report and exported in GDPR privacy reports.

---

## Privacy & GDPR Compliance

TriView Proctor implements Moodle's Privacy Subsystem in full (`classes/privacy/provider.php`):

- **Interfaces Implemented:**
  - `\core_privacy\local\metadata\provider`
  - `\core_privacy\local\request\plugin\provider`
  - `\core_privacy\local\request\core_userlist_provider`
- **Declared Data Stores:**
  - `quizaccess_triview_ses` (session metadata columns, consent timestamp, heartbeat, desktop presence deadline, mobile pairing and contingency flags)
  - `quizaccess_triview_cap` (capture metadata, source type, incident flag, notes, file references, timestamps)
  - `quizaccess_triview_cfg` (`mobileusers` authorized student IDs)
  - `quizaccess_triview_tok` (short-lived 120-second mobile pairing grace token hashes)
  - `core_files` subsystem (`captures` filearea containing images and event-triggered audio clips)
- **Data Portability (Export):** Exports structured JSON per session (using Moodle `transform::yesno` / `transform::datetime` and intentionally omitting raw `tokenhash`) plus all stored images and audio clips in the user's export ZIP.
- **Right to Erasure (Delete):** Supports `delete_data_for_all_users_in_context()`, `delete_data_for_user()`, and `delete_data_for_users()`, removing all stored binary files, capture rows, session rows, `quizaccess_triview_tok` grace token rows, and scrubbing deleted user IDs from `quizaccess_triview_cfg.mobileusers`.
- **Explicit Student Consent:** Students must explicitly accept the monitoring privacy consent checkbox (recording `consenttime`) before starting any proctored attempt.

---

## Author & License

- **Author:** EduPlugins Studio
- **Copyright:** © 2026 EduPlugins Studio
- **License:** [GNU General Public License v3 or later](http://www.gnu.org/copyleft/gpl.html)
