# TriView Proctor (`quizaccess_triview`)

**Self-hosted, multi-angle exam proctoring access rule for Moodle 4.3 – 5.x — with zero external servers, zero third-party SaaS dependencies, and full GDPR compliance.**

TriView Proctor transforms Moodle's native Quiz module into a comprehensive remote invigilation environment by combining up to three visual angles (**front webcam**, **entire desktop monitor**, and a **cookieless mobile side camera** paired via QR code) alongside **event-triggered smart audio monitoring**, **focus/tab-switch protection**, and **clipboard/printing lock**. All snapshots, short audio clips, and telemetry events are compressed client-side and stored exclusively inside your own Moodle File API (`moodledata`).

---

## Key Features

### Multi-Angle Monitoring
- **Front Webcam (`webcam`):** Periodic compressed snapshots from the student's computer camera, with an unobtrusive collapsible live preview in the floating HUD.
- **Entire Screen Capture (`screen`):** Periodic desktop captures with optional **strict physical monitor enforcement** (`displaySurface === 'monitor'`), blocking individual tabs or windows. Integrated seamless quiz page navigation keeps the screen-sharing stream alive across multi-page attempts without re-prompting the student on every page.
- **Mobile Side Camera via QR Pairing (`sidecam`):** Students scan a locally generated SVG QR code (`\core_qrcode`) with a smartphone or tablet to frame their desk, hands, and workspace from the side.
  - **100% Cookieless:** Mobile endpoints (`mobile.php`, `mobile_api.php`) declare `NO_MOODLE_COOKIES` and never log into Moodle or touch session cookies — fully compatible with Moodle's `limitconcurrentlogins` policy.
  - **Cryptographic Authentication:** 256-bit random tokens (`bin2hex(random_bytes(32))`) are stored solely as SHA-256 digests (`tokenhash`) with time-bounded expiry and seamless reconnection support via grace token hashes.
  - **Mobile Ergonomics:** Includes Screen Wake Lock API support, front/rear camera switching, battery-saving screen dimming, and live heartbeat verification.

### Event-Triggered Smart Audio Monitoring (`audio`)
- **Privacy-First Local Analysis:** Disabled by default. When enabled, the student's browser analyzes microphone RMS levels locally via the Web Audio API — **no continuous audio is ever recorded or streamed**.
- **Short Incident Clips:** Records a compact 10-second audio clip (`WebM`, `M4A/MP4`, or `Ogg`, capped at 500 KB) only when sustained voice or ambient noise crosses the configured sensitivity threshold (`Low`, `Medium`, or `High`), with an automatic grace window when embedded quiz audio/video media plays.

### Active Exam Environment Protections
- **Focus & Window Guard (`focus`):** Detects tab switching, window minimizing, window blur, and abnormal split-screen resizing; displays an immediate blocking alert, logs an integrity incident, and captures screen evidence when screen sharing is active.
- **Clipboard & Printing Protection (`clipboard`):** Blocks copy, cut, paste, external text/file drop, right-click context menus, printing, and restricted browser shortcuts while keeping Moodle's interactive drag-and-drop question types and answer fields functioning normally.
- **Automatic Interruption Lock Overlay:** If any required monitoring channel drops or disconnects during an attempt, a blocking overlay pauses the exam view and guides the student to restore the interrupted source (including an on-demand QR code to reconnect the mobile side camera).

### Instructor Evidence Report & Disk Management
- **Dedicated Evidence Report (`report.php`):** Accessible directly from quiz settings navigation and the quiz intro CTA for users with `quizaccess/triview:viewreport`. Features session KPIs, student/attempt/angle/incident filters, an interactive lightbox gallery with keyboard (`←`/`→`/`Esc`) and touch swipe navigation, an HTML5 audio clip player with HTTP Range scrubbing support, and CSRF-protected deletion of single sessions, individual students, or all quiz records.
- **Automatic Disk Retention (`purge_captures_task`):** A daily non-blocking Moodle scheduled task reads each quiz's `retentiondays` setting (`> 0`) and purges expired binary files from `mdl_files` (`quizaccess_triview` / `captures`), matching capture rows, closed/expired empty sessions, and abandoned unstarted preflight checks older than 24 hours. Deleting a quiz automatically purges all associated stored files and database rows.

### Enterprise Moodle Integration
- **Backup & Restore (`backup/moodle2/`):** Always backs up and restores per-quiz TriView settings; includes sessions, capture metadata, authorized mobile fallback users, and binary capture files when `userinfo` is enabled, with full ID remapping.
- **Full Privacy API (GDPR):** Implements all required Moodle Privacy interfaces with structured JSON + binary media ZIP exports and complete erasure (including scrubbing user IDs from `quizaccess_triview_cfg.mobileusers`).
- **Bilingual Support:** Complete, alphabetically sorted English (`en`) and Spanish (`es`) language packs with 1:1 key parity.

---

## Self-Hosted Zero-External-Server Architecture

TriView Proctor runs entirely on your existing Moodle web and database infrastructure:

| Layer | Implementation |
| --- | --- |
| **External Services** | All 5 AJAX endpoints in `db/services.php` declare `'readonlysession' => true` to prevent PHP session locking under high concurrent exam load. |
| **QR Code Generation** | Generated locally on the server using Moodle core's `\core_qrcode` (SVG output — zero outbound requests to third-party QR APIs). |
| **Client-Side Compression** | Images are resized on an in-memory `<canvas>` (max `1280px` longest edge for screens; max `640×480` for cameras) and compressed to WebP (with JPEG fallback, max `512 KiB`). |
| **Secure Storage & Delivery** | Binary captures live strictly in Moodle File API (`component = 'quizaccess_triview'`, `filearea = 'captures'`, `context_module`) and are served exclusively via `quizaccess_triview_pluginfile()` behind `require_login()` and `quizaccess/triview:viewreport`. |
| **Database Footprint** | Three normalized XMLDB tables (`quizaccess_triview_cfg`, `quizaccess_triview_ses`, `quizaccess_triview_cap`) with parameterized `$DB` queries only. |

---

## Requirements

- **Moodle:** 4.3, 4.4, 4.5 LTS, or 5.x (`requires = 2023100900`).
- **PHP:** 8.1 or higher (with standard `gd` / image inspection and `random_bytes` support).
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
Then visit **Site administration → Notifications** (or run `php admin/cli/upgrade.php`) to install the database tables (`quizaccess_triview_cfg`, `quizaccess_triview_ses`, `quizaccess_triview_cap`), capabilities, external services, and scheduled task.

> **Cron Recommendation:** Ensure Moodle's system cron runs regularly so the daily `quizaccess_triview\task\purge_captures_task` scheduled task enforces capture retention policies automatically.

---

## Per-Quiz Configuration

In any Quiz's **Settings → TriView Proctor Settings** section (requires `quizaccess/triview:manage`):

| Setting | Default | Description |
| --- | --- | --- |
| **Enable TriView Proctor** (`enabled`) | Off | Requires students to pass the hardware, privacy consent, and QR pairing preflight before starting or resuming an attempt. |
| **Require front webcam** (`reqwebcam`) | On | Keeps the PC front camera active and captures periodic compressed snapshots. |
| **Require mobile side camera (QR)** (`reqsidecam`) | On | Requires pairing a secondary phone/tablet via QR code with active heartbeat monitoring. |
| **Require entire screen capture** (`reqscreen`) | On | Requires sharing the desktop screen periodically during the attempt. |
| **Strict entire monitor enforcement** (`strictmonitor`) | On | Rejects single-window or browser-tab shares, requiring full physical monitor sharing. |
| **Mobile contingency** (`mobilefallback`) | Not allowed | Configures screen-capture exemption for mobile devices without `getDisplayMedia`: `Not allowed`, `Authorized students only`, or `Allowed for the entire course`. |
| **Authorized students** (`mobileusers`) | Empty | Autocomplete student picker shown when Mobile contingency is set to *Authorized students only*. |
| **Alert and log focus loss** (`reqfocus`) | On | Displays an immediate alert, logs an incident, and captures screen evidence on tab switch, blur, or split-screen resize. |
| **Block copying, pasting, right-click & print** (`reqclipboard`) | On | Restricts clipboard, context menu, external drop, printing, and restricted shortcuts while preserving interactive Moodle questions. |
| **Enable smart audio monitoring** (`reqaudio`) | Off | Analyzes mic volume locally and records 10-second audio clips only on sustained voice or ambient noise. |
| **Audio detection sensitivity** (`audiosensitivity`) | Medium | Threshold for audio clip triggers: `Low`, `Medium` (recommended), or `High`. |
| **Base capture interval** (`shotinterval`) | `30` s | Average interval between snapshots (`10`–`300` s), randomized by ±30% so students cannot predict capture timing. |
| **Capture retention** (`retentiondays`) | `30` days | Days to retain stored captures before automatic daily purging (`0` = keep indefinitely). |

### Capabilities

| Capability | Default Roles | Purpose |
| --- | --- | --- |
| `quizaccess/triview:manage` | Editing Teacher, Manager | Configure TriView Proctor settings on quizzes and delete stored proctoring evidence in the report. |
| `quizaccess/triview:viewreport` | Teacher, Editing Teacher, Manager | View the TriView Proctor Evidence Report and inspect captured images and audio clips. |

---

## Mobile Contingency Mode

Mobile phones and Android tablets do not expose the browser `getDisplayMedia()` API for screen sharing. When an instructor authorizes **Mobile contingency** (either for specific students via `mobileusers` or for the entire course):

1. Authorized mobile/tablet students are exempted from desktop screen sharing during preflight and attempt monitoring.
2. **All other enabled protections remain strictly enforced:** front webcam, secondary phone side camera via QR pairing, smart audio monitoring (if enabled), focus/tab-switch detection, and clipboard protection.
3. The session is clearly flagged (`isfallbackmobile = 1`) with a **Mobile fallback** badge in the instructor's Evidence Report and exported in GDPR privacy reports.

---

## Privacy & GDPR Compliance

TriView Proctor implements Moodle's Privacy Subsystem in full (`classes/privacy/provider.php`):

- **Interfaces Implemented:**
  - `\core_privacy\local\metadata\provider`
  - `\core_privacy\local\request\plugin\provider`
  - `\core_privacy\local\request\core_userlist_provider`
- **Declared Data Stores:**
  - `quizaccess_triview_ses` (all session metadata columns, consent timestamp, heartbeat, mobile pairing and contingency flags)
  - `quizaccess_triview_cap` (capture metadata, source type, incident flag, notes, file references, timestamps)
  - `quizaccess_triview_cfg` (`mobileusers` authorized student IDs)
  - `core_files` subsystem (`captures` filearea containing images and event-triggered audio clips)
- **Data Portability (Export):** Exports structured JSON per session (using Moodle `transform::yesno` / `transform::datetime` and intentionally omitting raw `tokenhash`) plus all stored images and audio clips in the user's export ZIP.
- **Right to Erasure (Delete):** Supports `delete_data_for_all_users_in_context()`, `delete_data_for_user()`, and `delete_data_for_users()`, removing all stored binary files, capture rows, session rows, grace token preferences, and scrubbing deleted user IDs from `quizaccess_triview_cfg.mobileusers`.
- **Explicit Student Consent:** Students must explicitly accept the monitoring privacy consent checkbox (recording `consenttime`) before starting any proctored attempt.

---

## Author & License

- **Author:** Roger Díaz
- **Copyright:** © 2026 Roger Díaz
- **License:** [GNU General Public License v3 or later](http://www.gnu.org/copyleft/gpl.html)
