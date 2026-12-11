<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * TriView Proctor (quizaccess_triview)
 *
 * @package     quizaccess_triview
 * @copyright   2026 EduPlugins Studio
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_triview\local;

/**
 * Coordinates proctoring sessions, SHA-256 mobile tokens, and file storage.
 */
class session_manager {
    /** @var string Session waiting on preflight checks. */
    public const STATUS_PREFLIGHT = 'preflight';

    /** @var string Session actively monitoring an in-progress attempt. */
    public const STATUS_ACTIVE = 'active';

    /** @var string Session paused due to monitoring interruption. */
    public const STATUS_PAUSED = 'paused';

    /** @var string Session completed when attempt finished. */
    public const STATUS_FINISHED = 'finished';

    /** @var string Session expired or superseded. */
    public const STATUS_EXPIRED = 'expired';

    /** @var int Default minimum token lifetime in seconds (6 hours). */
    public const TOKEN_TTL_SECONDS = 21600;

    /** @var int Minimum token lifetime once an exam attempt is active (4 hours). */
    public const ATTEMPT_TOKEN_MIN_TTL_SECONDS = 14400;

    /** @var int Maximum tolerated gap in seconds since the last mobile heartbeat. */
    public const HEARTBEAT_TIMEOUT_SECONDS = 28;

    /** @var int Maximum tolerated gap in seconds since the last desktop presence refresh. */
    public const PC_HEARTBEAT_TIMEOUT_SECONDS = 50;

    /** @var int Grace window in seconds during preflight-to-attempt handoff and page load. */
    public const PC_SETUP_GRACE_SECONDS = 60;

    /** @var int Short grace window in seconds on pagehide so normal reloads do not trigger standby. */
    public const PC_LEAVE_GRACE_SECONDS = 15;

    /** @var int Remaining seconds threshold below which active polls refresh pcactiveuntil. */
    private const PC_REFRESH_THRESHOLD_SECONDS = 25;

    /** @var int Lifetime in seconds for retained grace token hashes after QR rotation (2 minutes). */
    public const GRACE_TOKEN_TTL_SECONDS = 120;

    /** @var int Grace window in seconds for the claimed QR token after pair_test response latency. */
    public const PAIR_CLAIM_GRACE_SECONDS = 90;

    /** @var int Maximum number of prior grace token hashes retained per active session. */
    private const MAX_GRACE_TOKENS = 5;

    /** @var array<int, \stdClass> Per-request cache of quiz TriView configuration records. */
    private static array $quizconfigcache = [];

    /** @var int Maximum allowed size in bytes for a single WebP/JPEG snapshot (200 KiB). */
    public const MAX_IMAGE_BYTES = 204800;

    /** @var int Maximum allowed size in bytes for an event-triggered audio clip (500 KB). */
    public const MAX_AUDIO_BYTES = 512000;

    /** @var int Maximum cumulative stored file bytes permitted per proctoring session (100 MiB). */
    public const MAX_SESSION_STORAGE_BYTES = 104857600;

    /** @var int Maximum total capture/telemetry rows permitted per proctoring session. */
    public const MAX_CAPTURES_PER_SESSION = 2500;

    /** @var int Maximum capture rows permitted while a session is still in preflight status. */
    public const MAX_PREFLIGHT_CAPTURES_PER_SESSION = 6;

    /** @var int Maximum telemetry incident/recovery rows permitted per session. */
    public const MAX_INCIDENTS_PER_SESSION = 500;

    /** @var int Maximum incident-flagged image captures permitted per session. */
    public const MAX_INCIDENT_CAPTURES_PER_SESSION = 200;

    /** @var int Maximum incident-flagged image captures permitted per 60-second window per session. */
    public const MAX_INCIDENT_CAPTURES_PER_MINUTE = 15;

    /** @var int Maximum audio clip captures permitted per session. */
    public const MAX_AUDIO_CLIPS_PER_SESSION = 120;

    /** @var int Maximum character length stored in capture/incident notes. */
    public const MAX_NOTES_LENGTH = 500;

    /** @var int Minimum server-side cooldown in seconds between uploaded audio clips per session. */
    public const AUDIO_MIN_INTERVAL_SECONDS = 15;

    /** @var int Minimum server-side interval in seconds between incident image captures per angle. */
    public const INCIDENT_CAPTURE_MIN_INTERVAL_SECONDS = 3;

    /** @var array<string, array{sources: string[], incident: bool}> Whitelist of telemetry event types and allowed sources. */
    public const ALLOWED_INCIDENT_EVENTS = [
        'webcam_stopped' => ['sources' => ['webcam'], 'incident' => true],
        'screen_stopped' => ['sources' => ['screen'], 'incident' => true],
        'wrong_surface' => ['sources' => ['screen'], 'incident' => true],
        'mobile_fallback_active' => ['sources' => ['screen'], 'incident' => false],
        'heartbeat_lost' => ['sources' => ['sidecam'], 'incident' => true],
        'mobile_disconnected' => ['sources' => ['sidecam'], 'incident' => true],
        'audio_stopped' => ['sources' => ['audio'], 'incident' => true],
        'focus_lost' => ['sources' => ['focus'], 'incident' => true],
        'focus_restored' => ['sources' => ['focus'], 'incident' => false],
        'clipboard_blocked' => ['sources' => ['clipboard'], 'incident' => true],
        'translate_detected' => ['sources' => ['translate'], 'incident' => true],
        'translate_restored' => ['sources' => ['translate'], 'incident' => false],
        'source_restored' => ['sources' => ['webcam', 'screen', 'sidecam', 'audio'], 'incident' => false],
    ];

    /**
     * Generates a cryptographically secure 256-bit hex pairing token.
     *
     * @return string 64-character lowercase hexadecimal token.
     */
    public static function generate_raw_token(): string {
        return bin2hex(random_bytes(32));
    }

    /**
     * Hashes a raw pairing token using SHA-256 for database storage and lookup.
     *
     * @param string $rawtoken Plaintext 64-char hex token.
     * @return string 64-character SHA-256 hex digest.
     */
    public static function hash_token(string $rawtoken): string {
        return hash('sha256', $rawtoken);
    }

    /**
     * Validates that a raw token matches the expected 64-character hex shape.
     *
     * @param string $rawtoken Candidate token.
     * @return bool True if syntactically valid.
     */
    public static function is_valid_token_format(string $rawtoken): bool {
        return preg_match('/^[a-f0-9]{64}$/', $rawtoken) === 1;
    }

    /**
     * Builds the cookieless mobile pairing URL with the plaintext token in the URL fragment so it never hits HTTP GET logs.
     *
     * @param string $rawtoken Plaintext 64-char hex token.
     * @param string|null $lang Optional Moodle language code; defaults to current_language().
     * @return string Absolute URL to mobile.php.
     */
    public static function build_mobile_url(string $rawtoken, ?string $lang = null): string {
        $params = [];
        $resolvedlang = ($lang !== null && $lang !== '') ? $lang : (function_exists('current_language') ? current_language() : '');
        $resolvedlang = clean_param((string) $resolvedlang, PARAM_LANG);
        if ($resolvedlang !== '') {
            $params['lang'] = $resolvedlang;
        }
        $params['r'] = bin2hex(random_bytes(6));
        $url = new \moodle_url('/mod/quiz/accessrule/triview/mobile.php', $params, 't=' . $rawtoken);
        return $url->out(false);
    }

    /**
     * Parses a JSON string or array of user IDs into a deduplicated list of positive integers.
     *
     * @param mixed $raw JSON-encoded array, PHP array, or null.
     * @return int[] Clean list of positive integer user IDs.
     */
    public static function parse_mobile_user_ids($raw): array {
        if (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed === '') {
                return [];
            }
            $decoded = json_decode($trimmed, true);
            $items = is_array($decoded) ? $decoded : [];
        } else if (is_array($raw)) {
            $items = $raw;
        } else {
            return [];
        }

        $clean = [];
        foreach ($items as $item) {
            if ($item === '_qf__force_multiselect_submission') {
                continue;
            }
            $uid = (int) $item;
            if ($uid > 0 && !in_array($uid, $clean, true)) {
                $clean[] = $uid;
            }
        }

        return array_values($clean);
    }

    /**
     * Checks whether a given monitoring channel is enabled in the quiz configuration (and permitted for the session).
     *
     * @param \stdClass $cfg TriView quiz configuration object.
     * @param string $sourcetype Channel identifier (webcam, sidecam, screen, audio, focus, clipboard, translate).
     * @param \stdClass|null $session Optional session record to check mobile fallback exemption for screen captures.
     * @param bool $allowfallbackevent Whether screen telemetry for mobile_fallback_active is allowed on fallback sessions.
     * @return bool True if the channel is active for this quiz/session.
     */
    public static function is_channel_enabled(
        \stdClass $cfg,
        string $sourcetype,
        ?\stdClass $session = null,
        bool $allowfallbackevent = false
    ): bool {
        if (empty($cfg->enabled)) {
            return false;
        }

        switch ($sourcetype) {
            case 'webcam':
                return !empty($cfg->reqwebcam);
            case 'sidecam':
                return !empty($cfg->reqsidecam);
            case 'screen':
                if (empty($cfg->reqscreen)) {
                    return false;
                }
                if (!$allowfallbackevent && $session !== null && !empty($session->isfallbackmobile)) {
                    return false;
                }
                return true;
            case 'audio':
                return !empty($cfg->reqaudio);
            case 'focus':
                return !empty($cfg->reqfocus);
            case 'clipboard':
                return !empty($cfg->reqclipboard);
            case 'translate':
                return !empty($cfg->reqnotranslate);
            default:
                return false;
        }
    }

    /**
     * Determines whether a user is authorized to use mobile contingency when screen sharing is unavailable.
     *
     * @param \stdClass $cfg TriView quiz configuration object.
     * @param int $userid Student user ID.
     * @return bool True if authorized for mobile fallback.
     */
    public static function can_user_use_mobile_fallback(\stdClass $cfg, int $userid): bool {
        if ($userid <= 0 || empty($cfg->reqscreen)) {
            return false;
        }

        $mode = isset($cfg->mobilefallback) ? (int) $cfg->mobilefallback : 0;
        if ($mode === 2) {
            return true;
        }
        if ($mode === 1) {
            return in_array($userid, self::parse_mobile_user_ids($cfg->mobileusers ?? null), true);
        }

        return false;
    }

    /**
     * Clears the in-process static quiz configuration cache.
     *
     * @param int|null $quizid Specific quiz ID to invalidate, or null to clear all entries.
     * @return void
     */
    public static function clear_quiz_config_cache(?int $quizid = null): void {
        if ($quizid === null) {
            self::$quizconfigcache = [];
            return;
        }
        unset(self::$quizconfigcache[$quizid]);
    }

    /**
     * Returns the TriView configuration for a quiz with safe defaults.
     *
     * @param int $quizid Quiz ID.
     * @return \stdClass Configuration object.
     */
    public static function get_quiz_config(int $quizid): \stdClass {
        global $DB;

        if ($quizid > 0 && isset(self::$quizconfigcache[$quizid])) {
            return clone self::$quizconfigcache[$quizid];
        }

        $record = $DB->get_record('quizaccess_triview_cfg', ['quizid' => $quizid]);
        if ($record) {
            $record->mobilefallback = isset($record->mobilefallback) ? (int) $record->mobilefallback : 0;
            $record->mobileusers = $record->mobileusers ?? null;
            $record->reqfocus = isset($record->reqfocus) ? (int) $record->reqfocus : 1;
            $record->reqclipboard = isset($record->reqclipboard) ? (int) $record->reqclipboard : 1;
            $record->reqantiscreenshot = isset($record->reqantiscreenshot) ? (int) $record->reqantiscreenshot : 1;
            $record->reqwatermark = isset($record->reqwatermark) ? (int) $record->reqwatermark : 1;
            $record->reqnotranslate = isset($record->reqnotranslate) ? (int) $record->reqnotranslate : 1;
            if ($quizid > 0) {
                self::$quizconfigcache[$quizid] = clone $record;
            }
            return $record;
        }

        $fallback = (object) [
            'quizid' => $quizid,
            'enabled' => 0,
            'reqwebcam' => 1,
            'reqsidecam' => 1,
            'reqscreen' => 1,
            'reqaudio' => 0,
            'audiosensitivity' => 'medium',
            'shotinterval' => 30,
            'strictmonitor' => 1,
            'mobilefallback' => 0,
            'mobileusers' => null,
            'reqfocus' => 1,
            'reqclipboard' => 1,
            'reqantiscreenshot' => 1,
            'reqwatermark' => 1,
            'reqnotranslate' => 1,
            'retentiondays' => 30,
            'timemodified' => 0,
        ];
        if ($quizid > 0) {
            self::$quizconfigcache[$quizid] = clone $fallback;
        }
        return $fallback;
    }

    /**
     * Computes token expiration timestamp taking quiz time limit into account.
     *
     * @param int $quizid Quiz ID.
     * @param int $now Current Unix timestamp.
     * @return int Expiration Unix timestamp.
     */
    public static function compute_token_expiry(int $quizid, int $now): int {
        global $DB;

        $ttl = max(self::TOKEN_TTL_SECONDS, self::ATTEMPT_TOKEN_MIN_TTL_SECONDS);
        $timelimit = $DB->get_field('quiz', 'timelimit', ['id' => $quizid]);
        if (!empty($timelimit)) {
            $ttl = max($ttl, (int) $timelimit + 3600);
        }

        return $now + $ttl;
    }

    /**
     * Fetches a session record by primary key.
     *
     * @param int $sessionid Session ID.
     * @return \stdClass|null Session record or null.
     */
    public static function get_session_by_id(int $sessionid): ?\stdClass {
        global $DB;

        if ($sessionid <= 0) {
            return null;
        }

        return $DB->get_record('quizaccess_triview_ses', ['id' => $sessionid]) ?: null;
    }

    /**
     * Stores an extra valid SHA-256 token hash in quizaccess_triview_tok so an already-open mobile tab can auto-reconnect.
     *
     * @param int $sessionid Session ID.
     * @param int $userid Student user ID.
     * @param string $tokenhash 64-character SHA-256 hex digest to retain.
     * @param int|null $now Optional reference Unix timestamp.
     * @param int $ttlseconds Grace lifetime in seconds from $now.
     * @return void
     */
    public static function add_grace_token(
        int $sessionid,
        int $userid,
        string $tokenhash,
        ?int $now = null,
        int $ttlseconds = self::GRACE_TOKEN_TTL_SECONDS
    ): void {
        global $DB;

        if ($sessionid <= 0 || $userid <= 0 || !self::is_valid_token_format($tokenhash)) {
            return;
        }

        $now = $now ?? time();
        $expires = $now + max(10, $ttlseconds);

        $DB->delete_records_select(
            'quizaccess_triview_tok',
            'sessionid = :sessionid AND timeexpires <= :now',
            ['sessionid' => $sessionid, 'now' => $now]
        );

        $existing = $DB->get_record('quizaccess_triview_tok', ['tokenhash' => $tokenhash]);
        if ($existing) {
            $DB->update_record('quizaccess_triview_tok', (object) [
                'id' => (int) $existing->id,
                'sessionid' => $sessionid,
                'userid' => $userid,
                'timecreated' => $now,
                'timeexpires' => max((int) $existing->timeexpires, $expires),
            ]);
        } else {
            $DB->insert_record('quizaccess_triview_tok', (object) [
                'sessionid' => $sessionid,
                'userid' => $userid,
                'tokenhash' => $tokenhash,
                'timecreated' => $now,
                'timeexpires' => $expires,
            ]);
        }

        $rows = $DB->get_records(
            'quizaccess_triview_tok',
            ['sessionid' => $sessionid],
            'timecreated DESC, id DESC',
            'id'
        );
        if (count($rows) > self::MAX_GRACE_TOKENS) {
            $excess = array_slice(array_keys($rows), self::MAX_GRACE_TOKENS);
            $DB->delete_records_list('quizaccess_triview_tok', 'id', $excess);
        }
    }

    /**
     * Deletes any retained grace token hashes for a proctoring session.
     *
     * @param int $sessionid Session ID.
     * @param int|null $userid Optional user ID to narrow the deletion.
     * @return void
     */
    public static function clear_grace_tokens(int $sessionid, ?int $userid = null): void {
        global $DB;

        if ($sessionid <= 0) {
            return;
        }

        $params = ['sessionid' => $sessionid];
        if ($userid !== null && $userid > 0) {
            $params['userid'] = $userid;
        }
        $DB->delete_records('quizaccess_triview_tok', $params);
    }

    /**
     * Purges all expired short-lived grace token rows from quizaccess_triview_tok.
     *
     * @param int|null $now Reference Unix timestamp.
     * @return int Number of purged grace token rows.
     */
    public static function purge_expired_grace_tokens(?int $now = null): int {
        global $DB;

        $now = $now ?? time();
        $count = (int) $DB->count_records_select(
            'quizaccess_triview_tok',
            'timeexpires <= :now',
            ['now' => $now]
        );
        if ($count > 0) {
            $DB->delete_records_select(
                'quizaccess_triview_tok',
                'timeexpires <= :now',
                ['now' => $now]
            );
        }
        return $count;
    }

    /**
     * Promotes a validated grace token hash back to primary tokenhash on the session record.
     *
     * @param \stdClass $session Session record (updated in-place).
     * @param string $activehash SHA-256 hex digest currently used by the mobile client.
     * @return void
     */
    public static function promote_token_hash(\stdClass $session, string $activehash): void {
        global $DB;

        if (!self::is_valid_token_format($activehash) || $session->tokenhash === $activehash) {
            return;
        }

        $DB->delete_records('quizaccess_triview_tok', ['tokenhash' => $activehash]);

        if (!empty($session->tokenhash) && self::is_valid_token_format((string) $session->tokenhash)) {
            self::add_grace_token((int) $session->id, (int) $session->userid, (string) $session->tokenhash);
        }

        $DB->update_record('quizaccess_triview_ses', (object) [
            'id' => (int) $session->id,
            'tokenhash' => $activehash,
            'timemodified' => time(),
        ]);
        $session->tokenhash = $activehash;
    }

    /**
     * Rotates the session to a fresh exclusive mobile token while keeping a brief claim grace window for the caller token.
     *
     * Retaining the previous/caller hash briefly prevents false 401 errors on slow responses, network retries, or QR-to-browser
     * handoffs while allowing heartbeat/capture to promote the active client token safely.
     *
     * @param \stdClass $session Session record (updated in-place).
     * @param int $now Reference Unix timestamp.
     * @param string|null $newstatus Optional status value to set alongside rotation.
     * @param bool $markpaired Whether to mark mobilepaired = 1 and refresh lastheartbeat = $now.
     * @param string|null $usedhash Optional SHA-256 hash presented by the claiming mobile request.
     * @return string Newly generated plaintext 64-character hex token for the winning mobile client.
     */
    public static function rotate_exclusive_mobile_token(
        \stdClass $session,
        int $now,
        ?string $newstatus = null,
        bool $markpaired = false,
        ?string $usedhash = null
    ): string {
        global $DB;

        $rawtoken = self::generate_raw_token();
        $tokenhash = self::hash_token($rawtoken);
        $oldhash = (string) ($session->tokenhash ?? '');

        $update = (object) [
            'id' => (int) $session->id,
            'tokenhash' => $tokenhash,
            'timemodified' => $now,
        ];
        if ($markpaired) {
            $update->mobilepaired = 1;
            $update->lastheartbeat = $now;
        }
        if ($newstatus !== null) {
            $update->status = $newstatus;
        }

        $transaction = $DB->start_delegated_transaction();
        if (self::is_valid_token_format($oldhash)) {
            self::add_grace_token(
                (int) $session->id,
                (int) $session->userid,
                $oldhash,
                $now,
                self::PAIR_CLAIM_GRACE_SECONDS
            );
        }
        if ($usedhash !== null && $usedhash !== $oldhash && self::is_valid_token_format($usedhash)) {
            self::add_grace_token(
                (int) $session->id,
                (int) $session->userid,
                $usedhash,
                $now,
                self::PAIR_CLAIM_GRACE_SECONDS
            );
        }
        $DB->update_record('quizaccess_triview_ses', $update);
        $transaction->allow_commit();

        $session->tokenhash = $tokenhash;
        $session->timemodified = $now;
        if ($markpaired) {
            $session->mobilepaired = 1;
            $session->lastheartbeat = $now;
        }
        if ($newstatus !== null) {
            $session->status = $newstatus;
        }

        return $rawtoken;
    }

    /**
     * Authenticates and loads a session from its plaintext pairing token via indexed SHA-256 lookup.
     *
     * @param string $rawtoken Plaintext 64-char hex token.
     * @return \stdClass|null Matching session record or null.
     */
    public static function get_session_by_raw_token(string $rawtoken): ?\stdClass {
        global $DB;

        $rawtoken = trim($rawtoken);
        if (!self::is_valid_token_format($rawtoken)) {
            return null;
        }

        $hash = self::hash_token($rawtoken);
        $direct = $DB->get_record('quizaccess_triview_ses', ['tokenhash' => $hash]);
        if ($direct) {
            return $direct;
        }

        // Indexed O(1) fallback lookup for an already-open mobile tab whose token was recently rotated.
        $grace = $DB->get_record('quizaccess_triview_tok', ['tokenhash' => $hash]);
        if (!$grace) {
            return null;
        }

        $now = time();
        if ((int) $grace->timeexpires <= $now) {
            $DB->delete_records('quizaccess_triview_tok', ['id' => (int) $grace->id]);
            return null;
        }

        $session = self::get_session_by_id((int) $grace->sessionid);
        if ($session && (int) $session->userid === (int) $grace->userid && !self::is_session_expired($session, $now)) {
            return $session;
        }

        return null;
    }

    /**
     * Checks whether a session is finished or expired by status or timestamp.
     *
     * @param \stdClass $session Session record.
     * @param int|null $now Reference timestamp.
     * @return bool True if expired or finished.
     */
    public static function is_session_expired(\stdClass $session, ?int $now = null): bool {
        $now = $now ?? time();
        if (in_array($session->status, [self::STATUS_EXPIRED, self::STATUS_FINISHED], true)) {
            return true;
        }

        return (int) $session->tokenexpires <= $now;
    }

    /**
     * Checks whether the mobile device heartbeat is recent within allowed tolerance.
     *
     * @param \stdClass $session Session record.
     * @param int|null $now Reference timestamp.
     * @return bool True if lastheartbeat is within HEARTBEAT_TIMEOUT_SECONDS.
     */
    public static function is_heartbeat_fresh(\stdClass $session, ?int $now = null): bool {
        $now = $now ?? time();
        $last = (int) $session->lastheartbeat;
        return ((int) ($session->mobilepaired ?? 0) === 1) &&
            $last > 0 &&
            ($now - $last) <= self::HEARTBEAT_TIMEOUT_SECONDS;
    }

    /**
     * Checks whether the student's desktop exam or preflight page is actively present.
     *
     * @param \stdClass $session Session record.
     * @param int|null $now Reference Unix timestamp.
     * @return bool True if desktop presence has not expired.
     */
    public static function is_pc_active(\stdClass $session, ?int $now = null): bool {
        $now = $now ?? time();
        return ((int) ($session->pcactiveuntil ?? 0)) > $now;
    }

    /**
     * Refreshes the desktop presence window on the session, throttling DB writes during frequent polls.
     *
     * @param \stdClass $session Session record (updated in-place when written).
     * @param int $ttlseconds Desired presence duration in seconds from now.
     * @param bool $force Bypass throttling and always extend to $now + $ttlseconds.
     * @param int|null $now Reference Unix timestamp.
     * @return void
     */
    public static function touch_pc_presence(
        \stdClass $session,
        int $ttlseconds = self::PC_HEARTBEAT_TIMEOUT_SECONDS,
        bool $force = false,
        ?int $now = null
    ): void {
        global $DB;

        if (empty($session->id)) {
            return;
        }

        $now = $now ?? time();
        $currentuntil = (int) ($session->pcactiveuntil ?? 0);
        $targetuntil = $now + max(1, $ttlseconds);

        if (!$force && $currentuntil > ($now + self::PC_REFRESH_THRESHOLD_SECONDS)) {
            return;
        }

        $DB->update_record('quizaccess_triview_ses', (object) [
            'id' => (int) $session->id,
            'pcactiveuntil' => $targetuntil,
            'timemodified' => $now,
        ]);
        $session->pcactiveuntil = $targetuntil;
        $session->timemodified = $now;
    }

    /**
     * Marks the desktop page as leaving either immediately (explicit exit/cancel) or after a short reload grace window.
     *
     * @param \stdClass $session Session record (updated in-place).
     * @param bool $immediate True on explicit exit/cancel to immediately clear pcactiveuntil and mobilepaired.
     * @param int|null $now Reference Unix timestamp.
     * @return void
     */
    public static function mark_pc_leaving(\stdClass $session, bool $immediate = false, ?int $now = null): void {
        global $DB;

        if (empty($session->id) || self::is_session_expired($session, $now)) {
            return;
        }

        $now = $now ?? time();
        if ($immediate) {
            $DB->update_record('quizaccess_triview_ses', (object) [
                'id' => (int) $session->id,
                'pcactiveuntil' => 0,
                'mobilepaired' => 0,
                'timemodified' => $now,
            ]);
            $session->pcactiveuntil = 0;
            $session->mobilepaired = 0;
            $session->timemodified = $now;
            return;
        }

        $currentuntil = (int) ($session->pcactiveuntil ?? 0);
        $graceuntil = $now + self::PC_LEAVE_GRACE_SECONDS;
        if ($currentuntil <= $graceuntil) {
            return;
        }

        $DB->update_record('quizaccess_triview_ses', (object) [
            'id' => (int) $session->id,
            'pcactiveuntil' => $graceuntil,
            'timemodified' => $now,
        ]);
        $session->pcactiveuntil = $graceuntil;
        $session->timemodified = $now;
    }

    /**
     * Clears mobilepaired without expiring the session so the side camera remains in standby until the student resumes.
     *
     * @param \stdClass $session Session record (updated in-place).
     * @param int|null $now Reference Unix timestamp.
     * @return void
     */
    public static function suspend_mobile_for_pc_absence(\stdClass $session, ?int $now = null): void {
        global $DB;

        if (empty($session->id) || (int) ($session->mobilepaired ?? 0) === 0) {
            return;
        }

        $now = $now ?? time();
        $DB->update_record('quizaccess_triview_ses', (object) [
            'id' => (int) $session->id,
            'mobilepaired' => 0,
            'timemodified' => $now,
        ]);
        $session->mobilepaired = 0;
        $session->timemodified = $now;
    }

    /**
     * Finds the latest unexpired, unfinished session for a user and quiz.
     *
     * @param int $quizid Quiz ID.
     * @param int $userid User ID.
     * @param int $attemptid Optional attempt ID (0 for preflight before attempt creation).
     * @return \stdClass|null Session record or null.
     */
    public static function find_reusable_session(int $quizid, int $userid, int $attemptid = 0): ?\stdClass {
        global $DB;

        $now = time();
        if ($attemptid > 0) {
            $sql = "SELECT *
                      FROM {quizaccess_triview_ses}
                     WHERE quizid = :quizid
                       AND userid = :userid
                       AND status IN (:stpre, :stact, :stpause)
                       AND tokenexpires > :now
                       AND (attemptid = :attemptid OR attemptid IS NULL OR attemptid = 0)
                  ORDER BY CASE WHEN mobilepaired = 1 THEN 0 ELSE 1 END,
                           CASE WHEN attemptid = :attemptidord THEN 0 ELSE 1 END,
                           lastheartbeat DESC,
                           id DESC";
            $params = [
                'quizid' => $quizid,
                'userid' => $userid,
                'stpre' => self::STATUS_PREFLIGHT,
                'stact' => self::STATUS_ACTIVE,
                'stpause' => self::STATUS_PAUSED,
                'now' => $now,
                'attemptid' => $attemptid,
                'attemptidord' => $attemptid,
            ];
        } else {
            $sql = "SELECT *
                      FROM {quizaccess_triview_ses}
                     WHERE quizid = :quizid
                       AND userid = :userid
                       AND status = :stpre
                       AND tokenexpires > :now
                       AND (attemptid IS NULL OR attemptid = 0)
                  ORDER BY CASE WHEN mobilepaired = 1 THEN 0 ELSE 1 END,
                           lastheartbeat DESC,
                           id DESC";
            $params = [
                'quizid' => $quizid,
                'userid' => $userid,
                'stpre' => self::STATUS_PREFLIGHT,
                'now' => $now,
            ];
        }

        $records = $DB->get_records_sql($sql, $params, 0, 1);
        return $records ? reset($records) : null;
    }

    /**
     * Creates a new proctoring session or reuses an existing valid one.
     *
     * Only the SHA-256 hash of the generated token is stored in the database.
     *
     * @param int $quizid Quiz ID.
     * @param int $userid User ID.
     * @param int $attemptid Attempt ID (0 for preflight before attempt creation).
     * @param bool|null $consentaccepted Explicit consent state if provided; null preserves existing state.
     * @param bool $forcerefresh Force generating a new pairing token.
     * @param int $preferredsessionid Optional existing session ID to reuse when not refreshing.
     * @param bool $isfallbackmobile Whether the client is using authorized mobile contingency without screen capture.
     * @param bool $revokeexisting Immediately revoke prior mobile tokens instead of retaining a grace window.
     * @return array{session: \stdClass, rawtoken: ?string} Session record and raw token when newly generated.
     */
    public static function create_or_reuse_session(
        int $quizid,
        int $userid,
        int $attemptid = 0,
        ?bool $consentaccepted = null,
        bool $forcerefresh = false,
        int $preferredsessionid = 0,
        bool $isfallbackmobile = false,
        bool $revokeexisting = false
    ): array {
        global $DB;

        $now = time();
        $cfg = self::get_quiz_config($quizid);
        $allowfallback = $isfallbackmobile && self::can_user_use_mobile_fallback($cfg, $userid);
        $existing = null;

        if (!$forcerefresh && $preferredsessionid > 0) {
            $candidate = $DB->get_record('quizaccess_triview_ses', [
                'id' => $preferredsessionid,
                'quizid' => $quizid,
                'userid' => $userid,
            ]);
            if ($candidate && !self::is_session_expired($candidate, $now)) {
                $existing = $candidate;
            }
        }

        if (!$existing) {
            $existing = self::find_reusable_session($quizid, $userid, $attemptid);
        }

        if ($existing && !$forcerefresh) {
            $dirty = false;
            if ($consentaccepted === true && (int) $existing->consenttime === 0) {
                $existing->consenttime = $now;
                $dirty = true;
            } else if ($consentaccepted === false && (int) $existing->consenttime > 0) {
                $existing->consenttime = 0;
                $dirty = true;
            }
            if ($allowfallback && empty($existing->isfallbackmobile)) {
                $existing->isfallbackmobile = 1;
                $dirty = true;
            }
            if (((int) ($existing->pcactiveuntil ?? 0)) <= ($now + self::PC_REFRESH_THRESHOLD_SECONDS)) {
                $existing->pcactiveuntil = $now + self::PC_HEARTBEAT_TIMEOUT_SECONDS;
                $dirty = true;
            }
            if ($dirty) {
                $existing->timemodified = $now;
                $DB->update_record('quizaccess_triview_ses', $existing);
            }

            return [
                'session' => $existing,
                'rawtoken' => null,
            ];
        }

        $rawtoken = self::generate_raw_token();
        $tokenhash = self::hash_token($rawtoken);
        $tokenexpires = self::compute_token_expiry($quizid, $now);

        // Preserve consent timestamp when rotating QR unless explicitly toggled off.
        $consenttime = 0;
        if ($consentaccepted === true) {
            $consenttime = ($existing && (int) $existing->consenttime > 0) ? (int) $existing->consenttime : $now;
        } else if ($consentaccepted === null && $existing && (int) $existing->consenttime > 0) {
            $consenttime = (int) $existing->consenttime;
        }

        $canrotateinplace = false;
        if ($existing) {
            if ($attemptid > 0 && (int) $existing->attemptid === $attemptid) {
                $canrotateinplace = true;
            } else if (
                $attemptid === 0 &&
                $existing->status === self::STATUS_PREFLIGHT &&
                empty($existing->attemptid)
            ) {
                $canrotateinplace = true;
            }
        }

        // Rotate token in place for bound attempt sessions or active unlinked preflight sessions.
        if ($canrotateinplace) {
            $prevhash = (string) ($existing->tokenhash ?? '');
            $existing->tokenhash = $tokenhash;
            $existing->tokenexpires = $tokenexpires;
            if ($revokeexisting) {
                $existing->mobilepaired = 0;
                $existing->lastheartbeat = 0;
            }
            $existing->isfallbackmobile = ($allowfallback || !empty($existing->isfallbackmobile)) ? 1 : 0;
            $existing->pcactiveuntil = $now + self::PC_HEARTBEAT_TIMEOUT_SECONDS;
            $existing->consenttime = $consenttime;
            $existing->timemodified = $now;
            $DB->update_record('quizaccess_triview_ses', $existing);
            if ($revokeexisting) {
                self::clear_grace_tokens((int) $existing->id, (int) $existing->userid);
            } else if (self::is_valid_token_format($prevhash)) {
                self::add_grace_token((int) $existing->id, (int) $existing->userid, $prevhash, $now);
            }

            return [
                'session' => $existing,
                'rawtoken' => $rawtoken,
            ];
        }

        // Expire any stale preflight sessions for this user and quiz before issuing a fresh one.
        $stale = $DB->get_records('quizaccess_triview_ses', [
            'quizid' => $quizid,
            'userid' => $userid,
            'status' => self::STATUS_PREFLIGHT,
        ]);
        foreach ($stale as $old) {
            if ($attemptid === 0 || empty($old->attemptid) || (int) $old->attemptid === $attemptid) {
                $old->status = self::STATUS_EXPIRED;
                $old->timemodified = $now;
                $DB->update_record('quizaccess_triview_ses', $old);
                self::clear_grace_tokens((int) $old->id, (int) $old->userid);
            }
        }

        $record = (object) [
            'attemptid' => $attemptid > 0 ? $attemptid : null,
            'quizid' => $quizid,
            'userid' => $userid,
            'tokenhash' => $tokenhash,
            'tokenexpires' => $tokenexpires,
            'mobilepaired' => 0,
            'isfallbackmobile' => $allowfallback ? 1 : 0,
            'lastheartbeat' => 0,
            'pcactiveuntil' => $now + self::PC_HEARTBEAT_TIMEOUT_SECONDS,
            'status' => self::STATUS_PREFLIGHT,
            'consenttime' => $consenttime,
            'timecreated' => $now,
            'timemodified' => $now,
        ];
        $record->id = $DB->insert_record('quizaccess_triview_ses', $record);

        return [
            'session' => $record,
            'rawtoken' => $rawtoken,
        ];
    }

    /**
     * Reconciles any paired preflight/active session with an existing attempt-bound session so the QR mobile device
     * and attempt_guard always share the exact same active session record and tokenhash.
     *
     * @param int $quizid Quiz ID.
     * @param int $userid User ID.
     * @param int $attemptid Quiz attempt ID.
     * @param int $preferredsessionid Optional preferred session ID from preflight or PHP session.
     * @return \stdClass|null Reconciled session record or null.
     */
    public static function reconcile_paired_session_for_attempt(
        int $quizid,
        int $userid,
        int $attemptid,
        int $preferredsessionid = 0
    ): ?\stdClass {
        global $DB;

        if ($attemptid <= 0 || $quizid <= 0 || $userid <= 0) {
            return null;
        }

        $now = time();
        $attemptsessions = $DB->get_records_sql(
            "SELECT *
               FROM {quizaccess_triview_ses}
              WHERE quizid = :quizid
                AND userid = :userid
                AND attemptid = :attemptid
                AND status IN (:stact, :stpause, :stpre)
           ORDER BY CASE WHEN mobilepaired = 1 THEN 0 ELSE 1 END, lastheartbeat DESC, id DESC",
            [
                'quizid' => $quizid,
                'userid' => $userid,
                'attemptid' => $attemptid,
                'stact' => self::STATUS_ACTIVE,
                'stpause' => self::STATUS_PAUSED,
                'stpre' => self::STATUS_PREFLIGHT,
            ],
            0,
            1
        );
        $attemptsession = $attemptsessions ? reset($attemptsessions) : null;
        if (
            $attemptsession &&
            self::is_session_expired($attemptsession, $now) &&
            !in_array($attemptsession->status, [self::STATUS_ACTIVE, self::STATUS_PAUSED], true)
        ) {
            $attemptsession = null;
        }

        $pairedsession = null;
        if ($preferredsessionid > 0) {
            $candidate = $DB->get_record('quizaccess_triview_ses', [
                'id' => $preferredsessionid,
                'quizid' => $quizid,
                'userid' => $userid,
            ]);
            if (
                $candidate &&
                !self::is_session_expired($candidate, $now) &&
                (empty($candidate->attemptid) || (int) $candidate->attemptid === $attemptid) &&
                ((int) $candidate->mobilepaired === 1 || (int) $candidate->lastheartbeat > 0)
            ) {
                $pairedsession = $candidate;
            }
        }

        if (!$pairedsession) {
            $pairedrecords = $DB->get_records_sql(
                "SELECT *
                   FROM {quizaccess_triview_ses}
                  WHERE quizid = :quizid
                    AND userid = :userid
                    AND status IN (:stpre, :stact, :stpause)
                    AND tokenexpires > :now
                    AND (attemptid = :attemptid OR attemptid IS NULL OR attemptid = 0)
                    AND (mobilepaired = 1 OR lastheartbeat > 0)
               ORDER BY CASE WHEN mobilepaired = 1 THEN 0 ELSE 1 END,
                        lastheartbeat DESC,
                        CASE WHEN attemptid = :attemptidord THEN 0 ELSE 1 END,
                        id DESC",
                [
                    'quizid' => $quizid,
                    'userid' => $userid,
                    'stpre' => self::STATUS_PREFLIGHT,
                    'stact' => self::STATUS_ACTIVE,
                    'stpause' => self::STATUS_PAUSED,
                    'now' => $now,
                    'attemptid' => $attemptid,
                    'attemptidord' => $attemptid,
                ],
                0,
                1
            );
            $pairedsession = $pairedrecords ? reset($pairedrecords) : null;
        }

        if ($attemptsession && $pairedsession && (int) $attemptsession->id !== (int) $pairedsession->id) {
            $attempthascaptures = $DB->record_exists('quizaccess_triview_cap', ['sessionid' => (int) $attemptsession->id]);
            $minexpiry = max(
                (int) $attemptsession->tokenexpires,
                (int) $pairedsession->tokenexpires,
                self::compute_token_expiry($quizid, $now)
            );
            $consenttime = max((int) $attemptsession->consenttime, (int) $pairedsession->consenttime);
            if ($consenttime <= 0) {
                $consenttime = $now;
            }
            $isfallbackmobile = (!empty($attemptsession->isfallbackmobile) || !empty($pairedsession->isfallbackmobile)) ? 1 : 0;
            $shouldrefreshhb = ((int) $pairedsession->mobilepaired === 1) &&
                (self::is_pc_active($pairedsession, $now) || self::is_heartbeat_fresh($pairedsession, $now)) && (
                    ((int) $pairedsession->id === $preferredsessionid) ||
                    ((int) $pairedsession->lastheartbeat > 0 && ($now - (int) $pairedsession->lastheartbeat) <= 60)
                );

            if (!$attempthascaptures) {
                $transaction = $DB->start_delegated_transaction();
                self::clear_grace_tokens((int) $attemptsession->id, $userid);
                $DB->delete_records('quizaccess_triview_ses', ['id' => (int) $attemptsession->id]);
                $pairedsession->attemptid = $attemptid;
                $pairedsession->status = self::STATUS_ACTIVE;
                $pairedsession->consenttime = $consenttime;
                $pairedsession->tokenexpires = $minexpiry;
                $pairedsession->isfallbackmobile = $isfallbackmobile;
                $pairedsession->pcactiveuntil = $now + self::PC_SETUP_GRACE_SECONDS;
                if ($shouldrefreshhb) {
                    $pairedsession->lastheartbeat = $now;
                }
                $pairedsession->timemodified = $now;
                $DB->update_record('quizaccess_triview_ses', $pairedsession);
                $DB->execute(
                    "UPDATE {quizaccess_triview_cap}
                        SET attemptid = :attemptid
                      WHERE sessionid = :sessionid
                        AND (attemptid IS NULL OR attemptid = 0)",
                    ['attemptid' => $attemptid, 'sessionid' => (int) $pairedsession->id]
                );
                $transaction->allow_commit();

                return $pairedsession;
            }

            [$course, $cm] = get_course_and_cm_from_instance($quizid, 'quiz');
            $context = \context_module::instance($cm->id);
            $fs = get_file_storage();
            $pairedfiles = $fs->get_area_files(
                $context->id,
                'quizaccess_triview',
                'captures',
                (int) $pairedsession->id,
                'id ASC',
                false
            );
            $fileidmap = [];
            foreach ($pairedfiles as $file) {
                $newrecord = [
                    'contextid' => $context->id,
                    'component' => 'quizaccess_triview',
                    'filearea' => 'captures',
                    'itemid' => (int) $attemptsession->id,
                    'filepath' => $file->get_filepath(),
                    'filename' => $file->get_filename(),
                ];
                $existingfile = $fs->get_file(
                    $context->id,
                    'quizaccess_triview',
                    'captures',
                    (int) $attemptsession->id,
                    $file->get_filepath(),
                    $file->get_filename()
                );
                if (!$existingfile) {
                    $existingfile = $fs->create_file_from_storedfile($newrecord, $file);
                }
                if ($existingfile) {
                    $fileidmap[(int) $file->get_id()] = (int) $existingfile->get_id();
                }
            }

            $oldattempttokenhash = (string) ($attemptsession->tokenhash ?? '');

            $transaction = $DB->start_delegated_transaction();
            foreach ($fileidmap as $oldfileid => $newfileid) {
                $DB->set_field(
                    'quizaccess_triview_cap',
                    'fileid',
                    $newfileid,
                    ['sessionid' => (int) $pairedsession->id, 'fileid' => $oldfileid]
                );
            }
            $DB->execute(
                "UPDATE {quizaccess_triview_cap}
                    SET sessionid = :targetid, attemptid = :attemptid
                  WHERE sessionid = :sourceid",
                [
                    'targetid' => (int) $attemptsession->id,
                    'attemptid' => $attemptid,
                    'sourceid' => (int) $pairedsession->id,
                ]
            );
            $DB->set_field(
                'quizaccess_triview_tok',
                'sessionid',
                (int) $attemptsession->id,
                ['sessionid' => (int) $pairedsession->id, 'userid' => $userid]
            );
            self::clear_grace_tokens((int) $pairedsession->id);
            $DB->delete_records('quizaccess_triview_tok', ['tokenhash' => (string) $pairedsession->tokenhash]);
            $DB->delete_records('quizaccess_triview_ses', ['id' => (int) $pairedsession->id]);

            $attemptsession->tokenhash = $pairedsession->tokenhash;
            $attemptsession->tokenexpires = $minexpiry;
            $attemptsession->mobilepaired = ((int) $pairedsession->mobilepaired === 1) ? 1 : (int) $attemptsession->mobilepaired;
            $attemptsession->lastheartbeat = $shouldrefreshhb
                ? $now
                : max((int) $attemptsession->lastheartbeat, (int) $pairedsession->lastheartbeat);
            $attemptsession->pcactiveuntil = $now + self::PC_SETUP_GRACE_SECONDS;
            $attemptsession->consenttime = $consenttime;
            $attemptsession->isfallbackmobile = $isfallbackmobile;
            $attemptsession->status = self::STATUS_ACTIVE;
            $attemptsession->timemodified = $now;
            $DB->update_record('quizaccess_triview_ses', $attemptsession);
            $transaction->allow_commit();

            if (
                (int) $pairedsession->mobilepaired !== 1 &&
                $oldattempttokenhash !== '' &&
                self::is_valid_token_format($oldattempttokenhash)
            ) {
                self::add_grace_token((int) $attemptsession->id, $userid, $oldattempttokenhash, $now);
            }
            $fs->delete_area_files($context->id, 'quizaccess_triview', 'captures', (int) $pairedsession->id);

            return $attemptsession;
        }

        if (!$attemptsession && $pairedsession) {
            return $pairedsession;
        }

        if ($attemptsession) {
            $shouldrefreshhb = ((int) $attemptsession->mobilepaired === 1) &&
                self::is_pc_active($attemptsession, $now) && (
                    ((int) $attemptsession->id === $preferredsessionid) ||
                    ((int) $attemptsession->lastheartbeat > 0 && ($now - (int) $attemptsession->lastheartbeat) <= 60)
                );
            if ($shouldrefreshhb) {
                $minexpiry = max((int) $attemptsession->tokenexpires, self::compute_token_expiry($quizid, $now));
                $attemptsession->lastheartbeat = $now;
                $attemptsession->tokenexpires = $minexpiry;
                $attemptsession->status = self::STATUS_ACTIVE;
                $attemptsession->timemodified = $now;
                $DB->update_record('quizaccess_triview_ses', (object) [
                    'id' => (int) $attemptsession->id,
                    'lastheartbeat' => $now,
                    'tokenexpires' => $minexpiry,
                    'status' => self::STATUS_ACTIVE,
                    'timemodified' => $now,
                ]);
            }
            return $attemptsession;
        }

        return null;
    }

    /**
     * Binds a validated proctoring session to a quiz attempt and marks it active.
     *
     * @param int $sessionid Validated session ID.
     * @param int $attemptid Quiz attempt ID.
     * @param int $userid User ID.
     * @param int $quizid Quiz ID.
     * @return \stdClass|null Updated session record or null.
     */
    public static function activate_session_for_attempt(
        int $sessionid,
        int $attemptid,
        int $userid,
        int $quizid
    ): ?\stdClass {
        global $DB;

        if ($attemptid <= 0) {
            return null;
        }

        $session = self::reconcile_paired_session_for_attempt($quizid, $userid, $attemptid, $sessionid);
        if (!$session && $sessionid > 0) {
            $candidate = $DB->get_record('quizaccess_triview_ses', [
                'id' => $sessionid,
                'quizid' => $quizid,
                'userid' => $userid,
            ]);
            if (
                $candidate &&
                !self::is_session_expired($candidate) &&
                (empty($candidate->attemptid) || (int) $candidate->attemptid === $attemptid)
            ) {
                $session = $candidate;
            }
        }

        if (!$session) {
            $session = self::find_reusable_session($quizid, $userid, $attemptid);
        }

        if (!$session) {
            return null;
        }

        $now = time();
        $waspcactiveorfresh = self::is_pc_active($session, $now) || self::is_heartbeat_fresh($session, $now);
        $session->attemptid = $attemptid;
        $session->status = self::STATUS_ACTIVE;
        if ((int) $session->consenttime <= 0) {
            $session->consenttime = $now;
        }
        if (
            (int) $session->mobilepaired === 1 &&
            $waspcactiveorfresh && (
                (int) $session->id === $sessionid ||
                ((int) $session->lastheartbeat > 0 && ($now - (int) $session->lastheartbeat) <= 60)
            )
        ) {
            $session->lastheartbeat = $now;
        }
        $session->pcactiveuntil = $now + self::PC_SETUP_GRACE_SECONDS;
        $session->tokenexpires = max((int) $session->tokenexpires, self::compute_token_expiry($quizid, $now));
        $session->timemodified = $now;
        $DB->update_record('quizaccess_triview_ses', $session);

        // Backfill attemptid on any preflight test captures belonging to this session.
        $DB->execute(
            "UPDATE {quizaccess_triview_cap}
                SET attemptid = :attemptid
              WHERE sessionid = :sessionid
                AND (attemptid IS NULL OR attemptid = 0)",
            ['attemptid' => $attemptid, 'sessionid' => $session->id]
        );

        // Expire any other stray preflight sessions for this user and quiz.
        $DB->execute(
            "UPDATE {quizaccess_triview_ses}
                SET status = :expired, timemodified = :now
              WHERE quizid = :quizid
                AND userid = :userid
                AND id <> :keepid
                AND status = :preflight",
            [
                'expired' => self::STATUS_EXPIRED,
                'now' => $now,
                'quizid' => $quizid,
                'userid' => $userid,
                'keepid' => $session->id,
                'preflight' => self::STATUS_PREFLIGHT,
            ]
        );

        return $session;
    }

    /**
     * Ensures an in-progress attempt has its active proctoring session bound to attemptid.
     *
     * @param int $quizid Quiz ID.
     * @param int $userid User ID.
     * @param int $attemptid Attempt ID.
     * @param int $preferredsessionid Optional preferred session ID from preflight/PHP session.
     * @return \stdClass|null Linked session or null.
     */
    public static function ensure_attempt_linked(
        int $quizid,
        int $userid,
        int $attemptid,
        int $preferredsessionid = 0
    ): ?\stdClass {
        global $DB, $SESSION;

        $now = time();
        if ($preferredsessionid <= 0) {
            if (!empty($SESSION->quizaccess_triview_checked[$attemptid])) {
                $preferredsessionid = (int) $SESSION->quizaccess_triview_checked[$attemptid];
            } else if (!empty($SESSION->quizaccess_triview_pending[$quizid])) {
                $preferredsessionid = (int) $SESSION->quizaccess_triview_pending[$quizid];
            }
        }

        $reconciled = self::reconcile_paired_session_for_attempt($quizid, $userid, $attemptid, $preferredsessionid);
        if ($reconciled) {
            if (empty($reconciled->attemptid) || $reconciled->status === self::STATUS_PREFLIGHT) {
                return self::activate_session_for_attempt((int) $reconciled->id, $attemptid, $userid, $quizid);
            }
            $minexpiry = self::compute_token_expiry($quizid, $now);
            if ((int) $reconciled->tokenexpires < $minexpiry) {
                $reconciled->tokenexpires = $minexpiry;
                $reconciled->timemodified = $now;
                $DB->update_record('quizaccess_triview_ses', (object) [
                    'id' => (int) $reconciled->id,
                    'tokenexpires' => $minexpiry,
                    'timemodified' => $now,
                ]);
            }
            return $reconciled;
        }

        return self::activate_session_for_attempt($preferredsessionid, $attemptid, $userid, $quizid);
    }

    /**
     * Synchronizes session status with the linked Moodle quiz attempt, closing the session when the attempt is no longer active.
     *
     * @param \stdClass $session Session record (updated in-place when closed).
     * @param int|null $now Optional reference Unix timestamp.
     * @return bool True if the session has no linked attempt yet or the linked attempt is still in progress.
     */
    public static function sync_session_with_attempt(\stdClass $session, ?int $now = null): bool {
        global $DB;

        if (empty($session->attemptid)) {
            return true;
        }

        $state = $DB->get_field('quiz_attempts', 'state', [
            'id' => (int) $session->attemptid,
            'quiz' => (int) $session->quizid,
            'userid' => (int) $session->userid,
        ]);
        if ($state === 'inprogress') {
            return true;
        }

        $now = $now ?? time();
        if ($session->status !== self::STATUS_FINISHED) {
            $DB->update_record('quizaccess_triview_ses', (object) [
                'id' => (int) $session->id,
                'status' => self::STATUS_FINISHED,
                'timemodified' => $now,
            ]);
            $session->status = self::STATUS_FINISHED;
            $session->timemodified = $now;
        }
        self::clear_grace_tokens((int) $session->id, (int) $session->userid);
        return false;
    }

    /**
     * Checks whether a session has at least one stored side-camera image capture file.
     *
     * @param int $sessionid Session ID.
     * @return bool True if at least one sidecam capture with a stored file exists.
     */
    public static function has_sidecam_image_capture(int $sessionid): bool {
        global $DB;

        if ($sessionid <= 0) {
            return false;
        }

        return $DB->record_exists_select(
            'quizaccess_triview_cap',
            'sessionid = :sessionid AND sourcetype = :sourcetype AND fileid IS NOT NULL',
            ['sessionid' => $sessionid, 'sourcetype' => 'sidecam']
        );
    }

    /**
     * Resolves group IDs accessible to a viewer under Moodle SEPARATEGROUPS rules.
     *
     * Returns null when no group restriction applies (non-separate mode or user has accessallgroups).
     *
     * @param \stdClass $course Course record.
     * @param \stdClass|\cm_info|null $cm Course module record/cm_info, or null when creating a new module.
     * @param \context $context Module or course context.
     * @param int $viewerid Viewer user ID (defaults to current $USER).
     * @return int[]|null Null when unrestricted, or array of permitted group IDs.
     */
    public static function get_accessible_group_ids(
        \stdClass $course,
        $cm,
        \context $context,
        int $viewerid = 0
    ): ?array {
        global $USER;

        $uid = $viewerid > 0 ? $viewerid : (int) $USER->id;
        $groupmode = !empty($cm)
            ? groups_get_activity_groupmode($cm, $course)
            : groups_get_course_groupmode($course);
        if ($groupmode !== SEPARATEGROUPS) {
            return null;
        }
        if (has_capability('moodle/site:accessallgroups', $context, $uid)) {
            return null;
        }

        $groupingid = (!empty($cm) && !empty($cm->groupingid)) ? (int) $cm->groupingid : 0;
        $groups = groups_get_all_groups((int) $course->id, $uid, $groupingid, 'g.id');
        if (empty($groups)) {
            return [];
        }

        return array_values(array_unique(array_map('intval', array_keys($groups))));
    }

    /**
     * Builds an EXISTS subquery predicate restricting a user ID column to the viewer's SEPARATEGROUPS memberships.
     *
     * Avoids expanding potentially thousands of student user IDs into an IN (...) clause that could exceed
     * Oracle (1,000) or SQL Server (2,100) bound parameter limits.
     *
     * @param \stdClass $course Course record.
     * @param \stdClass|\cm_info|null $cm Course module record/cm_info, or null when creating a new module.
     * @param \context $context Module or course context.
     * @param string $useridcolumn Qualified SQL column reference (e.g. 's.userid' or 'u.id').
     * @param string $prefix Named parameter prefix.
     * @param int $viewerid Viewer user ID (defaults to current $USER).
     * @return array{0: string, 1: array<string, mixed>} SQL predicate (empty string if unrestricted) and parameters.
     */
    public static function get_accessible_group_filter_sql(
        \stdClass $course,
        $cm,
        \context $context,
        string $useridcolumn,
        string $prefix = 'accgrp',
        int $viewerid = 0
    ): array {
        global $DB, $USER;

        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*\.[a-zA-Z_][a-zA-Z0-9_]*$/', $useridcolumn)) {
            throw new \coding_exception('Invalid SQL column reference for group filter: ' . $useridcolumn);
        }

        $groupids = self::get_accessible_group_ids($course, $cm, $context, $viewerid);
        if ($groupids === null) {
            return ['', []];
        }
        if (empty($groupids)) {
            return ['1 = 0', []];
        }

        if (count($groupids) <= 500) {
            [$insql, $inparams] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, $prefix);
            $sql = "EXISTS (
                        SELECT 1
                          FROM {groups_members} gm
                         WHERE gm.userid = {$useridcolumn}
                           AND gm.groupid {$insql}
                    )";
            return [$sql, $inparams];
        }

        $uid = $viewerid > 0 ? $viewerid : (int) $USER->id;
        $groupingid = (!empty($cm) && !empty($cm->groupingid)) ? (int) $cm->groupingid : 0;
        $pviewer = $prefix . '_vuid';
        $pcourse = $prefix . '_cid';
        $params = [
            $pviewer => $uid,
            $pcourse => (int) $course->id,
        ];
        $groupingjoin = '';
        if ($groupingid > 0) {
            $pgrouping = $prefix . '_gid';
            $groupingjoin = "JOIN {groupings_groups} gg ON gg.groupid = g.id AND gg.groupingid = :{$pgrouping}";
            $params[$pgrouping] = $groupingid;
        }
        $sql = "EXISTS (
                    SELECT 1
                      FROM {groups_members} gm
                      JOIN {groups} g ON g.id = gm.groupid AND g.courseid = :{$pcourse}
                      JOIN {groups_members} gmv ON gmv.groupid = g.id AND gmv.userid = :{$pviewer}
                      {$groupingjoin}
                     WHERE gm.userid = {$useridcolumn}
                )";

        return [$sql, $params];
    }

    /**
     * Resolves student user IDs accessible to a viewer under Moodle SEPARATEGROUPS rules.
     *
     * Returns null when no group restriction applies (non-separate mode or user has accessallgroups).
     *
     * @param \stdClass $course Course record.
     * @param \stdClass|\cm_info $cm Course module record or cm_info.
     * @param \context_module $context Quiz module context.
     * @param int $viewerid Viewer user ID (defaults to current $USER).
     * @return int[]|null Null when unrestricted, or array of permitted user IDs.
     */
    public static function get_accessible_group_user_ids(
        \stdClass $course,
        $cm,
        \context_module $context,
        int $viewerid = 0
    ): ?array {
        global $DB;

        $groupids = self::get_accessible_group_ids($course, $cm, $context, $viewerid);
        if ($groupids === null) {
            return null;
        }
        if (empty($groupids)) {
            return [];
        }

        [$insql, $inparams] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, 'accgrp');
        $userids = $DB->get_fieldset_sql(
            "SELECT DISTINCT gm.userid
               FROM {groups_members} gm
              WHERE gm.groupid {$insql}",
            $inparams
        );

        return array_values(array_unique(array_map('intval', $userids)));
    }

    /**
     * Checks whether the viewer is allowed to access proctoring data for a target student under group mode rules.
     *
     * @param \stdClass $course Course record.
     * @param \stdClass|\cm_info $cm Course module record or cm_info.
     * @param \context_module $context Quiz module context.
     * @param int $targetuserid Monitored student user ID.
     * @param int $viewerid Viewer user ID (defaults to current $USER).
     * @return bool True if accessible.
     */
    public static function can_viewer_access_user(
        \stdClass $course,
        $cm,
        \context_module $context,
        int $targetuserid,
        int $viewerid = 0
    ): bool {
        global $DB;

        if ($targetuserid <= 0) {
            return false;
        }

        $groupids = self::get_accessible_group_ids($course, $cm, $context, $viewerid);
        if ($groupids === null) {
            return true;
        }
        if (empty($groupids)) {
            return false;
        }

        if (count($groupids) <= 500) {
            [$insql, $inparams] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, 'chkgrp');
            $inparams['targetuid'] = $targetuserid;
            return $DB->record_exists_select(
                'groups_members',
                "userid = :targetuid AND groupid {$insql}",
                $inparams
            );
        }

        [$existsql, $existparams] = self::get_accessible_group_filter_sql(
            $course,
            $cm,
            $context,
            'u.id',
            'chkgrp',
            $viewerid
        );
        $existparams['targetuid'] = $targetuserid;
        return $DB->record_exists_sql(
            "SELECT 1 FROM {user} u WHERE u.id = :targetuid AND {$existsql}",
            $existparams
        );
    }

    /**
     * Consumes one token from a MUC-backed fixed-window rate limiter bucket.
     *
     * @param string $bucket Unique bucket identifier.
     * @param int $maxhits Maximum hits allowed within the window.
     * @param int $windowseconds Window duration in seconds.
     * @return bool True if within limit, false if rate-limited.
     */
    public static function consume_rate_limit(string $bucket, int $maxhits, int $windowseconds): bool {
        if ($maxhits <= 0 || $windowseconds <= 0) {
            return false;
        }

        $now = time();
        $key = preg_replace('/[^a-zA-Z0-9_]/', '_', $bucket);
        try {
            $cache = \cache::make('quizaccess_triview', 'ratelimit');
            $entry = $cache->get($key);
            if (!is_array($entry) || empty($entry['reset']) || (int) $entry['reset'] <= $now) {
                $cache->set($key, ['count' => 1, 'reset' => $now + $windowseconds]);
                return true;
            }
            $count = (int) ($entry['count'] ?? 0) + 1;
            if ($count > $maxhits) {
                return false;
            }
            $entry['count'] = $count;
            $cache->set($key, $entry);
            return true;
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * Checks whether a MUC-backed rate limiter bucket has reached its maximum threshold without incrementing it.
     *
     * @param string $bucket Unique bucket identifier.
     * @param int $maxhits Maximum hits allowed within the current window.
     * @return bool True if currently rate-limited.
     */
    public static function is_rate_limited(string $bucket, int $maxhits): bool {
        if ($maxhits <= 0) {
            return true;
        }

        $now = time();
        $key = preg_replace('/[^a-zA-Z0-9_]/', '_', $bucket);
        try {
            $cache = \cache::make('quizaccess_triview', 'ratelimit');
            $entry = $cache->get($key);
            if (!is_array($entry) || empty($entry['reset']) || (int) $entry['reset'] <= $now) {
                return false;
            }
            return ((int) ($entry['count'] ?? 0)) >= $maxhits;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Enforces per-session capture quotas, cumulative storage byte caps, and per-source upload rate limits.
     *
     * @param \stdClass $session Session record.
     * @param \stdClass $cfg Quiz TriView configuration.
     * @param string $sourcetype Source type (webcam, sidecam, screen, audio, focus).
     * @param bool $isincident Whether the capture is triggered by an incident.
     * @param bool $ispairtest Whether the capture is an initial/reconnection pairing test.
     * @param int $incomingbytes Optional decoded binary size in bytes to validate against MAX_SESSION_STORAGE_BYTES.
     * @return string|null Error key ('rate_limited' or 'quota_exceeded') or null if allowed.
     */
    public static function check_capture_rate_and_quota(
        \stdClass $session,
        \stdClass $cfg,
        string $sourcetype,
        bool $isincident = false,
        bool $ispairtest = false,
        int $incomingbytes = 0
    ): ?string {
        global $DB;

        $sessionid = (int) $session->id;
        $now = time();
        $paircutoff = $now - 60;
        $inccutoff = $now - 60;
        $notecmp = $DB->sql_compare_text('c.notes', 32);
        $stats = $DB->get_record_sql(
            "SELECT COUNT(c.id) AS totalcaps,
                    COALESCE(SUM(f.filesize), 0) AS totalbytes,
                    COALESCE(SUM(CASE WHEN c.sourcetype = 'audio' THEN 1 ELSE 0 END), 0) AS audiocaps,
                    COALESCE(MAX(CASE WHEN c.sourcetype = 'audio' THEN c.timecreated ELSE 0 END), 0) AS lastaudio,
                    COALESCE(SUM(CASE WHEN c.sourcetype = 'sidecam' AND {$notecmp} = :pairnote
                        AND c.timecreated > :paircutoff THEN 1 ELSE 0 END), 0) AS recentpairs,
                    COALESCE(SUM(CASE WHEN c.fileid IS NOT NULL AND c.sourcetype <> 'audio' AND c.incidentflag = 1
                        THEN 1 ELSE 0 END), 0) AS totalinccaps,
                    COALESCE(SUM(CASE WHEN c.fileid IS NOT NULL AND c.sourcetype <> 'audio' AND c.incidentflag = 1
                        AND c.timecreated > :inccutoff THEN 1 ELSE 0 END), 0) AS recentinccaps,
                    COALESCE(MAX(CASE WHEN c.sourcetype = :stinc AND c.incidentflag = 1
                        THEN c.timecreated ELSE 0 END), 0) AS lastinc,
                    COALESCE(MAX(CASE WHEN c.sourcetype = :strut AND c.incidentflag = 0
                        AND (c.notes IS NULL OR {$notecmp} <> :rutpairnote) THEN c.timecreated ELSE 0 END), 0) AS lastrut
               FROM {quizaccess_triview_cap} c
          LEFT JOIN {files} f ON f.id = c.fileid
              WHERE c.sessionid = :sessionid",
            [
                'pairnote' => 'pair_test',
                'paircutoff' => $paircutoff,
                'inccutoff' => $inccutoff,
                'stinc' => $sourcetype,
                'strut' => $sourcetype,
                'rutpairnote' => 'pair_test',
                'sessionid' => $sessionid,
            ]
        );

        $totalcaps = $stats ? (int) $stats->totalcaps : 0;
        if ($totalcaps >= self::MAX_CAPTURES_PER_SESSION) {
            return 'quota_exceeded';
        }

        $totalbytes = $stats ? (int) $stats->totalbytes : 0;
        if (
            $totalbytes >= self::MAX_SESSION_STORAGE_BYTES ||
            ($incomingbytes > 0 && ($totalbytes + $incomingbytes) > self::MAX_SESSION_STORAGE_BYTES)
        ) {
            return 'quota_exceeded';
        }

        $recentpairs = $stats ? (int) $stats->recentpairs : 0;
        if ($session->status === self::STATUS_PREFLIGHT) {
            if ($totalcaps >= self::MAX_PREFLIGHT_CAPTURES_PER_SESSION) {
                return 'quota_exceeded';
            }
            if ($ispairtest && $recentpairs >= 5) {
                return 'rate_limited';
            }
            return null;
        }

        if ($sourcetype === 'audio') {
            $audiocount = $stats ? (int) $stats->audiocaps : 0;
            $lastaudio = $stats ? (int) $stats->lastaudio : 0;
            if ($audiocount >= self::MAX_AUDIO_CLIPS_PER_SESSION) {
                return 'quota_exceeded';
            }
            if ($lastaudio > 0 && ($now - $lastaudio) < self::AUDIO_MIN_INTERVAL_SECONDS) {
                return 'rate_limited';
            }
            return null;
        }

        if ($isincident) {
            $totalinccaps = $stats ? (int) $stats->totalinccaps : 0;
            if ($totalinccaps >= self::MAX_INCIDENT_CAPTURES_PER_SESSION) {
                return 'quota_exceeded';
            }
            $recentinccaps = $stats ? (int) $stats->recentinccaps : 0;
            if ($recentinccaps >= self::MAX_INCIDENT_CAPTURES_PER_MINUTE) {
                return 'rate_limited';
            }
            $lastinc = $stats ? (int) $stats->lastinc : 0;
            if ($lastinc > 0 && ($now - $lastinc) < self::INCIDENT_CAPTURE_MIN_INTERVAL_SECONDS) {
                return 'rate_limited';
            }
            return null;
        }

        if ($ispairtest) {
            if ($recentpairs >= 5) {
                return 'rate_limited';
            }
            return null;
        }

        $interval = max(10, (int) ($cfg->shotinterval ?? 30));
        $minwindow = max(3, (int) floor($interval * 0.4));
        $lastrut = $stats ? (int) $stats->lastrut : 0;
        if ($lastrut > 0 && ($now - $lastrut) < $minwindow) {
            return 'rate_limited';
        }

        return null;
    }

    /**
     * Checks whether a given attempt has an existing active consenting session with fresh telemetry/captures.
     *
     * @param int $quizid Quiz ID.
     * @param int $userid User ID.
     * @param int $attemptid Attempt ID.
     * @return bool True if an active consenting session with fresh monitoring signals is bound to the attempt.
     */
    public static function has_active_session_for_attempt(int $quizid, int $userid, int $attemptid): bool {
        global $DB, $SESSION;

        if ($attemptid <= 0) {
            return false;
        }

        $now = time();
        $records = $DB->get_records_sql(
            "SELECT s.*, qa.timestart AS attempttimestart
               FROM {quizaccess_triview_ses} s
               JOIN {quiz_attempts} qa ON qa.id = s.attemptid
              WHERE s.quizid = :quizid
                AND s.userid = :userid
                AND s.attemptid = :attemptid
                AND s.status = :stact
                AND s.consenttime > 0
                AND s.tokenexpires > :now
                AND qa.quiz = :qaquiz
                AND qa.userid = :qauserid
                AND qa.state = :stinprogress
           ORDER BY s.timemodified DESC, s.id DESC",
            [
                'quizid' => $quizid,
                'userid' => $userid,
                'attemptid' => $attemptid,
                'stact' => self::STATUS_ACTIVE,
                'now' => $now,
                'qaquiz' => $quizid,
                'qauserid' => $userid,
                'stinprogress' => 'inprogress',
            ],
            0,
            1
        );
        if (empty($records)) {
            return false;
        }

        $session = reset($records);
        $cfg = self::get_quiz_config($quizid);
        if (empty($cfg->enabled)) {
            return true;
        }

        if (!empty($cfg->reqsidecam)) {
            $hbtolerance = max(self::HEARTBEAT_TIMEOUT_SECONDS * 2, 60);
            if (
                (int) $session->mobilepaired !== 1 ||
                (int) $session->lastheartbeat <= 0 ||
                ($now - (int) $session->lastheartbeat) > $hbtolerance
            ) {
                return false;
            }
        } else if (((int) ($session->pcactiveuntil ?? 0)) <= ($now - self::PC_HEARTBEAT_TIMEOUT_SECONDS)) {
            return false;
        }

        $interval = max(10, (int) ($cfg->shotinterval ?? 30));
        $maxcapturegap = max(180, 4 * $interval);
        $activatedat = (!empty($SESSION->quizaccess_triview_activated[$attemptid]))
            ? (int) $SESSION->quizaccess_triview_activated[$attemptid]
            : 0;
        $windowstart = max((int) ($session->attempttimestart ?? 0), (int) $session->timecreated, $activatedat);

        if (($now - $windowstart) > $maxcapturegap) {
            $capturecutoff = $now - $maxcapturegap;
            if (!empty($cfg->reqwebcam)) {
                $freshwebcam = $DB->record_exists_select(
                    'quizaccess_triview_cap',
                    'sessionid = :sid AND sourcetype = :st AND fileid IS NOT NULL AND timecreated >= :cutoff',
                    ['sid' => (int) $session->id, 'st' => 'webcam', 'cutoff' => $capturecutoff]
                );
                if (!$freshwebcam) {
                    return false;
                }
            }
            if (!empty($cfg->reqscreen) && empty($session->isfallbackmobile)) {
                $freshscreen = $DB->record_exists_select(
                    'quizaccess_triview_cap',
                    'sessionid = :sid AND sourcetype = :st AND fileid IS NOT NULL AND timecreated >= :cutoff',
                    ['sid' => (int) $session->id, 'st' => 'screen', 'cutoff' => $capturecutoff]
                );
                if (!$freshscreen) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Marks open active/paused/preflight sessions for a user and quiz as finished once their attempt concludes.
     *
     * @param int $quizid Quiz ID.
     * @param int $userid User ID.
     */
    public static function finish_user_sessions(int $quizid, int $userid): void {
        global $DB;

        $now = time();
        $sessions = $DB->get_records_select(
            'quizaccess_triview_ses',
            'quizid = :quizid AND userid = :userid AND status IN (:stact, :stpause)',
            [
                'quizid' => $quizid,
                'userid' => $userid,
                'stact' => self::STATUS_ACTIVE,
                'stpause' => self::STATUS_PAUSED,
            ]
        );

        foreach ($sessions as $session) {
            $DB->update_record('quizaccess_triview_ses', (object) [
                'id' => (int) $session->id,
                'status' => self::STATUS_FINISHED,
                'timemodified' => $now,
            ]);
            self::clear_grace_tokens((int) $session->id, (int) $session->userid);
        }
    }

    /**
     * Decodes a base64 or data-URI WebP payload into raw binary bytes.
     *
     * @param string $imagedata Base64 data URI (data:image/webp;base64,...) or raw base64 string.
     * @return string|null Decoded binary bytes or null if invalid.
     */
    public static function decode_webp_base64(string $imagedata): ?string {
        return self::decode_media_base64($imagedata, 'image', self::MAX_IMAGE_BYTES);
    }

    /**
     * Decodes a base64 or data-URI audio payload (WebM, MP4/M4A, or Ogg) into raw binary bytes.
     *
     * @param string $audiodata Base64 data URI (including codecs parameters) or raw base64 string.
     * @return string|null Decoded binary bytes or null if invalid.
     */
    public static function decode_audio_base64(string $audiodata): ?string {
        return self::decode_media_base64($audiodata, 'audio', self::MAX_AUDIO_BYTES);
    }

    /**
     * Decodes a base64 or media data-URI payload into raw binary bytes with pre-decode length bounding.
     *
     * @param string $payload Base64 data URI or raw base64 payload.
     * @param string $mediatype Expected media prefix ('image' or 'audio').
     * @param int $maxbytes Maximum allowed decoded binary byte length.
     * @return string|null Decoded binary bytes or null if malformed or oversized.
     */
    private static function decode_media_base64(
        string $payload,
        string $mediatype,
        int $maxbytes = self::MAX_IMAGE_BYTES
    ): ?string {
        $raw = trim($payload);
        if ($raw === '') {
            return null;
        }

        $maxencodedlen = (int) ceil($maxbytes * 4 / 3) + 512;
        if (strlen($raw) > $maxencodedlen) {
            return null;
        }

        $pos = strpos($raw, 'base64,');
        if ($pos !== false) {
            $prefix = strtolower(substr($raw, 0, $pos));
            $expectedprefix = 'data:' . $mediatype . '/';
            if (strpos($prefix, 'data:') === 0 && strpos($prefix, $expectedprefix) !== 0) {
                return null;
            }
            $pattern = '#^data:' . preg_quote($mediatype, '#') . '/[a-zA-Z0-9.+-]+(?:;[^,]+)*;base64,#i';
            $clean = preg_replace($pattern, '', $raw);
        } else {
            $clean = $raw;
        }

        if ($clean === null) {
            return null;
        }
        $clean = preg_replace('/\s+/', '', $clean);
        if ($clean === null || $clean === '' || strlen($clean) > $maxencodedlen) {
            return null;
        }
        $decoded = base64_decode($clean, true);
        if ($decoded === false || strlen($decoded) > $maxbytes) {
            return null;
        }
        return $decoded;
    }

    /**
     * Checks whether the mobile sidecam channel currently has an unresolved incident on the session.
     *
     * @param int $sessionid Session ID.
     * @return bool True if the latest sidecam telemetry row is an open incident.
     */
    public static function has_open_sidecam_incident(int $sessionid): bool {
        global $DB;

        if ($sessionid <= 0) {
            return false;
        }

        $records = $DB->get_records_sql(
            "SELECT id, incidentflag
               FROM {quizaccess_triview_cap}
              WHERE sessionid = :sessionid
                AND sourcetype = :sourcetype
                AND fileid IS NULL
           ORDER BY id DESC",
            ['sessionid' => $sessionid, 'sourcetype' => 'sidecam'],
            0,
            1
        );
        if (empty($records)) {
            return false;
        }

        $latest = reset($records);
        return ((int) $latest->incidentflag === 1);
    }

    /**
     * Persists a server-detected sidecam disconnection, heartbeat timeout, or restoration telemetry row safely.
     *
     * Ensures mobile disconnections and heartbeat blackouts during active attempts leave an immutable server-side audit
     * trail even when the student's desktop browser blocks client-side quizaccess_triview_log_incident requests.
     *
     * @param \stdClass $session Session record.
     * @param string $eventtype One of 'mobile_disconnected', 'heartbeat_lost', or 'source_restored'.
     * @param string $notes Optional localized or diagnostic description.
     * @param int $cooldownsecs Minimum interval in seconds between server-generated events of this type.
     * @param int|null $timestamp Optional event Unix timestamp (defaults to current time).
     * @return bool True if a telemetry record was inserted.
     */
    public static function record_server_sidecam_event(
        \stdClass $session,
        string $eventtype,
        string $notes = '',
        int $cooldownsecs = 15,
        ?int $timestamp = null
    ): bool {
        global $DB;

        if (
            empty($session->id) ||
            empty($session->attemptid) ||
            !in_array($eventtype, ['mobile_disconnected', 'heartbeat_lost', 'source_restored'], true)
        ) {
            return false;
        }

        $sessionid = (int) $session->id;
        $hasopen = self::has_open_sidecam_incident($sessionid);
        if ($eventtype === 'source_restored') {
            if (!$hasopen) {
                return false;
            }
        } else if ($hasopen) {
            return false;
        }

        if (
            $cooldownsecs > 0 &&
            !self::consume_rate_limit('srvside_' . $eventtype . '_' . $sessionid, 1, $cooldownsecs)
        ) {
            return false;
        }

        $incidentcount = (int) $DB->count_records_select(
            'quizaccess_triview_cap',
            'sessionid = :sessionid AND fileid IS NULL',
            ['sessionid' => $sessionid]
        );
        if ($incidentcount >= self::MAX_INCIDENTS_PER_SESSION) {
            return false;
        }

        $now = $timestamp ?? time();
        $isincident = !empty(self::ALLOWED_INCIDENT_EVENTS[$eventtype]['incident']);
        $rawnotes = trim($notes);
        $cleannotes = trim($eventtype . ($rawnotes !== '' ? ': ' . $rawnotes : ''));
        if (\core_text::strlen($cleannotes) > self::MAX_NOTES_LENGTH) {
            $cleannotes = \core_text::substr($cleannotes, 0, self::MAX_NOTES_LENGTH);
        }

        $cap = (object) [
            'sessionid' => $sessionid,
            'attemptid' => (int) $session->attemptid,
            'userid' => (int) $session->userid,
            'sourcetype' => 'sidecam',
            'fileid' => null,
            'incidentflag' => $isincident ? 1 : 0,
            'notes' => $cleannotes,
            'timecreated' => $now,
        ];
        $DB->insert_record('quizaccess_triview_cap', $cap);

        return true;
    }

    /**
     * Checks whether any non-sidecam monitoring source (webcam, screen, audio, focus, or translate)
     * has an unresolved blocking incident.
     *
     * @param int $sessionid Session ID.
     * @return bool True if at least one PC source currently has an open interruption incident.
     */
    public static function has_open_non_sidecam_incidents(int $sessionid): bool {
        global $DB;

        if ($sessionid <= 0) {
            return false;
        }

        $maxrows = $DB->get_records_sql(
            "SELECT sourcetype, MAX(id) AS maxid
               FROM {quizaccess_triview_cap}
              WHERE sessionid = :sessionid
                AND sourcetype IN ('webcam', 'screen', 'audio', 'focus', 'translate')
                AND (fileid IS NULL OR incidentflag = 0)
           GROUP BY sourcetype",
            ['sessionid' => $sessionid]
        );
        if (empty($maxrows)) {
            return false;
        }

        $ids = array_map(static fn(\stdClass $row): int => (int) $row->maxid, $maxrows);
        [$insql, $inparams] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'opinc');
        return $DB->record_exists_select('quizaccess_triview_cap', "id {$insql} AND incidentflag = 1", $inparams);
    }

    /**
     * Records a telemetry incident or source-recovery event and updates session status.
     *
     * @param \stdClass $session Session record.
     * @param string $sourcetype Source angle: webcam, sidecam, screen, audio, focus, clipboard, or translate.
     * @param string $eventtype Event code (e.g. webcam_stopped, audio_stopped, focus_lost, clipboard_blocked,
     *     translate_detected, translate_restored, heartbeat_lost, source_restored).
     * @param bool $incidentflag True for incident, false for recovery.
     * @param string $notes Optional extra diagnostic note.
     * @return array{capture: \stdClass, status: string} Inserted record and updated session status.
     */
    public static function record_incident(
        \stdClass $session,
        string $sourcetype,
        string $eventtype,
        bool $incidentflag = true,
        string $notes = ''
    ): array {
        global $DB;

        if (!in_array($sourcetype, ['webcam', 'sidecam', 'screen', 'audio', 'focus', 'clipboard', 'translate'], true)) {
            throw new \coding_exception('Invalid sourcetype: ' . $sourcetype);
        }

        if (!isset(self::ALLOWED_INCIDENT_EVENTS[$eventtype])) {
            throw new \invalid_parameter_exception('Invalid eventtype: ' . $eventtype);
        }
        $eventmeta = self::ALLOWED_INCIDENT_EVENTS[$eventtype];
        if (!in_array($sourcetype, $eventmeta['sources'], true)) {
            throw new \invalid_parameter_exception('Invalid sourcetype/eventtype combination.');
        }

        if (!self::consume_rate_limit('inc_' . (int) $session->id, 30, 60)) {
            throw new \moodle_exception('error_rate_limited', 'quizaccess_triview');
        }
        $incidentcount = (int) $DB->count_records_select(
            'quizaccess_triview_cap',
            'sessionid = :sessionid AND fileid IS NULL',
            ['sessionid' => (int) $session->id]
        );
        if ($incidentcount >= self::MAX_INCIDENTS_PER_SESSION) {
            throw new \moodle_exception('error_quota_exceeded', 'quizaccess_triview');
        }

        $now = time();
        $incidentflag = (bool) $eventmeta['incident'];
        $sessionupdate = (object) [
            'id' => (int) $session->id,
            'timemodified' => $now,
        ];

        if ($sourcetype === 'screen' && $eventtype === 'mobile_fallback_active') {
            $cfg = self::get_quiz_config((int) $session->quizid);
            if (!self::can_user_use_mobile_fallback($cfg, (int) $session->userid)) {
                throw new \invalid_parameter_exception('Mobile fallback is not authorized for this user.');
            }
            $session->isfallbackmobile = 1;
            $sessionupdate->isfallbackmobile = 1;
        }

        if ($sourcetype === 'sidecam' && $eventtype === 'source_restored') {
            if ((int) $session->mobilepaired !== 1 || !self::is_heartbeat_fresh($session, $now)) {
                throw new \moodle_exception('error_mobile_not_paired', 'quizaccess_triview');
            }
        }

        $rawnotes = trim($notes);
        if (\core_text::strlen($rawnotes) > self::MAX_NOTES_LENGTH) {
            $rawnotes = \core_text::substr($rawnotes, 0, self::MAX_NOTES_LENGTH);
        }
        $cleannotes = trim($eventtype . ($rawnotes !== '' ? ': ' . $rawnotes : ''));
        if (\core_text::strlen($cleannotes) > self::MAX_NOTES_LENGTH) {
            $cleannotes = \core_text::substr($cleannotes, 0, self::MAX_NOTES_LENGTH);
        }

        $cap = (object) [
            'sessionid' => (int) $session->id,
            'attemptid' => !empty($session->attemptid) ? (int) $session->attemptid : null,
            'userid' => (int) $session->userid,
            'sourcetype' => $sourcetype,
            'fileid' => null,
            'incidentflag' => $incidentflag ? 1 : 0,
            'notes' => $cleannotes,
            'timecreated' => $now,
        ];
        $cap->id = $DB->insert_record('quizaccess_triview_cap', $cap);

        $newstatus = self::STATUS_PAUSED;
        if (!$incidentflag || $sourcetype === 'clipboard') {
            $cfg = self::get_quiz_config((int) $session->quizid);
            $sidecamblocked = !empty($cfg->reqsidecam) &&
                ((int) $session->mobilepaired !== 1 || !self::is_heartbeat_fresh($session, $now));
            $otherblocked = self::has_open_non_sidecam_incidents((int) $session->id);
            $newstatus = ($sidecamblocked || $otherblocked) ? self::STATUS_PAUSED : self::STATUS_ACTIVE;
        }
        $sessionupdate->status = $newstatus;
        $DB->update_record('quizaccess_triview_ses', $sessionupdate);

        return [
            'capture' => $cap,
            'status' => $newstatus,
        ];
    }

    /**
     * Detects and validates WebP or JPEG binary payloads within size and dimension limits.
     *
     * @param string $binary Raw binary image bytes.
     * @return array{extension: string, mimetype: string}|null Detected image metadata, or null if invalid.
     */
    public static function detect_image_format(string $binary): ?array {
        $len = strlen($binary);
        if ($len < 16 || $len > self::MAX_IMAGE_BYTES) {
            return null;
        }

        $iswebp = (substr($binary, 0, 4) === 'RIFF' && substr($binary, 8, 4) === 'WEBP');
        $isjpeg = (substr($binary, 0, 3) === "\xFF\xD8\xFF");

        if (!$iswebp && !$isjpeg) {
            return null;
        }

        if (function_exists('getimagesizefromstring')) {
            $info = @getimagesizefromstring($binary);
            if ($info === false) {
                return null;
            }
            if ((int) $info[0] <= 0 || (int) $info[1] <= 0 || (int) $info[0] > 1920 || (int) $info[1] > 1920) {
                return null;
            }
            $imgtype = (int) $info[2];
            if ($iswebp && $imgtype === IMAGETYPE_WEBP) {
                return ['extension' => 'webp', 'mimetype' => 'image/webp'];
            }
            if ($isjpeg && $imgtype === IMAGETYPE_JPEG) {
                return ['extension' => 'jpg', 'mimetype' => 'image/jpeg'];
            }
            return null;
        }

        return $iswebp
            ? ['extension' => 'webp', 'mimetype' => 'image/webp']
            : ['extension' => 'jpg', 'mimetype' => 'image/jpeg'];
    }

    /**
     * Validates that binary payload is a genuine WebP or JPEG image within size and dimension limits.
     *
     * @param string $binary Raw binary image bytes.
     * @return bool True if valid WebP or JPEG image.
     */
    public static function validate_image_binary(string $binary): bool {
        return self::detect_image_format($binary) !== null;
    }

    /**
     * Backwards-compatible alias validating WebP or JPEG capture binaries.
     *
     * @param string $binary Raw binary image bytes.
     * @return bool True if valid capture image.
     */
    public static function validate_webp_binary(string $binary): bool {
        return self::validate_image_binary($binary);
    }

    /**
     * Detects and validates WebM (EBML), MP4/M4A (ftyp), or Ogg (OggS) audio clip binary payloads within size limits.
     *
     * @param string $binary Raw binary audio bytes.
     * @return array{extension: string, mimetype: string}|null Detected audio metadata, or null if invalid.
     */
    public static function detect_audio_format(string $binary): ?array {
        $len = strlen($binary);
        if ($len < 32 || $len > self::MAX_AUDIO_BYTES) {
            return null;
        }

        if (class_exists('\finfo')) {
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $detectedmime = strtolower((string) $finfo->buffer($binary));
            if (
                strpos($detectedmime, 'text/') === 0 ||
                strpos($detectedmime, 'image/svg') === 0 ||
                in_array($detectedmime, [
                    'application/xhtml+xml',
                    'application/javascript',
                    'application/x-javascript',
                    'application/x-php',
                    'application/x-httpd-php',
                    'application/x-executable',
                    'application/x-sharedlib',
                    'application/xml',
                ], true)
            ) {
                return null;
            }
        }

        // WebM / Matroska containers begin with the 4-byte EBML header signature and declare webm/matroska DocType.
        if (substr($binary, 0, 4) === "\x1A\x45\xDF\xA3") {
            $head = substr($binary, 0, 64);
            if (stripos($head, 'webm') !== false || stripos($head, 'matroska') !== false) {
                return ['extension' => 'webm', 'mimetype' => 'audio/webm'];
            }
            return null;
        }

        // ISO Base Media File Format (MP4/M4A) places 'ftyp' at bytes 4..7 with a bounded box size and audio/mp4 brand.
        if (substr($binary, 4, 4) === 'ftyp') {
            $boxinfo = unpack('Nsize', substr($binary, 0, 4));
            $boxsize = is_array($boxinfo) ? (int) ($boxinfo['size'] ?? 0) : 0;
            $brand = substr($binary, 8, 4);
            $allowedbrands = ['M4A ', 'isom', 'iso2', 'iso5', 'iso6', 'mp41', 'mp42', 'dash', 'qt  '];
            if ($boxsize >= 16 && $boxsize <= min($len, 256) && in_array($brand, $allowedbrands, true)) {
                return ['extension' => 'm4a', 'mimetype' => 'audio/mp4'];
            }
            return null;
        }

        // Ogg Opus/Vorbis containers begin with 'OggS', version 0, BOS flag, and OpusHead or Vorbis header.
        if (substr($binary, 0, 4) === 'OggS' && $binary[4] === "\x00" && (ord($binary[5]) & 0x02) !== 0) {
            $head = substr($binary, 0, 64);
            if (strpos($head, 'OpusHead') !== false || strpos($head, "\x01vorbis") !== false) {
                return ['extension' => 'ogg', 'mimetype' => 'audio/ogg'];
            }
            return null;
        }

        return null;
    }

    /**
     * Validates that binary payload is a genuine WebM or MP4/M4A audio recording within size limits.
     *
     * @param string $binary Raw binary audio bytes.
     * @return bool True if valid WebM or MP4/M4A audio.
     */
    public static function validate_audio_binary(string $binary): bool {
        return self::detect_audio_format($binary) !== null;
    }

    /**
     * Stores an image or audio capture in Moodle File API (context_module) and records metadata in quizaccess_triview_cap.
     *
     * @param \stdClass $session Session record.
     * @param string $sourcetype One of 'webcam', 'sidecam', 'screen', 'audio', or 'focus'.
     * @param string $binary Validated image (WebP/JPEG) or audio (WebM/M4A) binary bytes.
     * @param int $incidentflag 1 if incident, 0 otherwise.
     * @param string|null $notes Optional diagnostic notes.
     * @return \stdClass Inserted quizaccess_triview_cap record.
     */
    public static function store_capture(
        \stdClass $session,
        string $sourcetype,
        string $binary,
        int $incidentflag = 0,
        ?string $notes = null
    ): \stdClass {
        global $DB;

        if (!in_array($sourcetype, ['webcam', 'sidecam', 'screen', 'audio', 'focus'], true)) {
            throw new \coding_exception('Invalid sourcetype: ' . $sourcetype);
        }

        if ($sourcetype === 'audio') {
            $format = self::detect_audio_format($binary);
            if ($format === null) {
                throw new \coding_exception('Invalid capture audio binary format.');
            }
        } else {
            $format = self::detect_image_format($binary);
            if ($format === null) {
                throw new \coding_exception('Invalid capture image binary format.');
            }
        }

        if ($notes !== null) {
            $notes = trim($notes);
            if (\core_text::strlen($notes) > self::MAX_NOTES_LENGTH) {
                $notes = \core_text::substr($notes, 0, self::MAX_NOTES_LENGTH);
            }
            if ($notes === '') {
                $notes = null;
            }
        }

        [$course, $cm] = get_course_and_cm_from_instance((int) $session->quizid, 'quiz');
        $context = \context_module::instance($cm->id);
        $now = time();

        $fs = get_file_storage();
        $filename = sprintf(
            '%s_%d_%d_%s.%s',
            $sourcetype,
            (int) $session->id,
            $now,
            substr(bin2hex(random_bytes(4)), 0, 8),
            $format['extension']
        );

        $filerecord = [
            'contextid' => $context->id,
            'component' => 'quizaccess_triview',
            'filearea' => 'captures',
            'itemid' => (int) $session->id,
            'filepath' => '/' . $sourcetype . '/',
            'filename' => $filename,
            'mimetype' => $format['mimetype'],
            'userid' => (int) $session->userid,
            'timecreated' => $now,
            'timemodified' => $now,
        ];
        $storedfile = $fs->create_file_from_string($filerecord, $binary);

        $cap = (object) [
            'sessionid' => (int) $session->id,
            'attemptid' => !empty($session->attemptid) ? (int) $session->attemptid : null,
            'userid' => (int) $session->userid,
            'sourcetype' => $sourcetype,
            'fileid' => (int) $storedfile->get_id(),
            'incidentflag' => $incidentflag ? 1 : 0,
            'notes' => $notes,
            'timecreated' => $now,
        ];
        $cap->id = $DB->insert_record('quizaccess_triview_cap', $cap);

        return $cap;
    }

    /**
     * Returns SQL predicate and parameters excluding orphan unstarted preflight sessions.
     *
     * Orphan sessions are those still in preflight status with no linked attempt and zero captures.
     *
     * @param string $sesalias Table alias for quizaccess_triview_ses.
     * @param string $statusparam Named placeholder for preflight status.
     * @return array{0: string, 1: array<string, string>} SQL predicate and bound parameters.
     */
    public static function non_orphan_session_sql(string $sesalias = 's', string $statusparam = 'stpreflight'): array {
        $sql = "NOT (
            {$sesalias}.status = :{$statusparam}
            AND ({$sesalias}.attemptid IS NULL OR {$sesalias}.attemptid = 0)
            AND NOT EXISTS (
                SELECT 1
                  FROM {quizaccess_triview_cap} capcheck
                 WHERE capcheck.sessionid = {$sesalias}.id
            )
        )";
        return [$sql, [$statusparam => self::STATUS_PREFLIGHT]];
    }

    /**
     * Deletes a single proctoring session along with its stored capture files and DB records.
     *
     * @param int $sessionid Session ID to delete.
     * @param \context_module $context Quiz module context.
     * @return void
     */
    public static function delete_session(int $sessionid, \context_module $context): void {
        global $DB;

        if ($sessionid <= 0) {
            return;
        }

        $cm = get_coursemodule_from_id('quiz', $context->instanceid);
        $session = $DB->get_record('quizaccess_triview_ses', ['id' => $sessionid]);
        if ($cm && $session && (int) $session->quizid !== (int) $cm->instance) {
            throw new \coding_exception('Session does not belong to the specified quiz context.');
        }

        // Remove physical stored files in moodledata before deleting metadata rows.
        $fs = get_file_storage();
        $fs->delete_area_files($context->id, 'quizaccess_triview', 'captures', $sessionid);

        $transaction = $DB->start_delegated_transaction();
        self::clear_grace_tokens($sessionid, $session ? (int) $session->userid : null);
        $DB->delete_records('quizaccess_triview_cap', ['sessionid' => $sessionid]);
        $DB->delete_records('quizaccess_triview_ses', ['id' => $sessionid]);
        $transaction->allow_commit();

        if ($session) {
            $event = \quizaccess_triview\event\sessions_deleted::create([
                'context' => $context,
                'relateduserid' => (int) $session->userid > 0 ? (int) $session->userid : null,
                'other' => [
                    'quizid' => (int) $session->quizid,
                    'scope' => 'single',
                    'deletedcount' => 1,
                    'sessionids' => [$sessionid],
                ],
            ]);
            $event->trigger();
        }
    }

    /**
     * Deletes multiple proctoring sessions along with their stored capture files and DB records.
     *
     * @param int $quizid Quiz ID.
     * @param int[] $sessionids Session IDs to delete.
     * @param \context_module $context Quiz module context.
     * @return int Number of deleted sessions.
     */
    public static function delete_sessions(int $quizid, array $sessionids, \context_module $context): int {
        global $DB;

        $cleanids = array_values(array_unique(array_filter(
            array_map('intval', $sessionids),
            static fn(int $id): bool => $id > 0
        )));
        if ($quizid <= 0 || empty($cleanids)) {
            return 0;
        }

        $cm = get_coursemodule_from_id('quiz', $context->instanceid);
        if ($cm && (int) $cm->instance !== $quizid) {
            throw new \coding_exception('Quiz ID does not match the specified quiz context.');
        }

        [$insql, $inparams] = $DB->get_in_or_equal($cleanids, SQL_PARAMS_NAMED, 'delsid');
        $inparams['quizid'] = $quizid;
        $records = $DB->get_records_select(
            'quizaccess_triview_ses',
            "quizid = :quizid AND id {$insql}",
            $inparams,
            '',
            'id, userid'
        );
        if (empty($records)) {
            return 0;
        }

        $validids = array_map('intval', array_keys($records));

        // Remove physical stored files in moodledata before deleting metadata rows.
        $fs = get_file_storage();
        foreach ($validids as $sid) {
            $fs->delete_area_files($context->id, 'quizaccess_triview', 'captures', $sid);
        }

        $transaction = $DB->start_delegated_transaction();
        $userids = [];
        foreach ($records as $rec) {
            self::clear_grace_tokens((int) $rec->id, (int) $rec->userid);
            if ((int) $rec->userid > 0) {
                $userids[(int) $rec->userid] = (int) $rec->userid;
            }
        }
        $DB->delete_records_list('quizaccess_triview_cap', 'sessionid', $validids);
        $DB->delete_records_list('quizaccess_triview_ses', 'id', $validids);
        $transaction->allow_commit();

        $deletedcount = count($validids);
        $relateduserid = (count($userids) === 1) ? (int) reset($userids) : null;
        $event = \quizaccess_triview\event\sessions_deleted::create([
            'context' => $context,
            'relateduserid' => $relateduserid,
            'other' => [
                'quizid' => $quizid,
                'scope' => 'selected',
                'deletedcount' => $deletedcount,
                'sessionids' => array_slice($validids, 0, 200),
            ],
        ]);
        $event->trigger();

        return $deletedcount;
    }

    /**
     * Deletes all proctoring sessions, capture rows, and stored files for one student in a quiz.
     *
     * @param int $quizid Quiz ID.
     * @param int $userid Student user ID.
     * @param \context_module $context Quiz module context.
     * @return void
     */
    public static function delete_user_quiz_sessions(int $quizid, int $userid, \context_module $context): void {
        global $DB;

        if ($quizid <= 0 || $userid <= 0) {
            return;
        }

        $cm = get_coursemodule_from_id('quiz', $context->instanceid);
        if ($cm && (int) $cm->instance !== $quizid) {
            throw new \coding_exception('Quiz ID does not match the specified quiz context.');
        }

        $sessionids = $DB->get_fieldset_select(
            'quizaccess_triview_ses',
            'id',
            'quizid = :quizid AND userid = :userid',
            ['quizid' => $quizid, 'userid' => $userid]
        );

        if (empty($sessionids)) {
            return;
        }

        $fs = get_file_storage();
        foreach ($sessionids as $sid) {
            $fs->delete_area_files($context->id, 'quizaccess_triview', 'captures', (int) $sid);
        }

        $transaction = $DB->start_delegated_transaction();
        foreach ($sessionids as $sid) {
            self::clear_grace_tokens((int) $sid, $userid);
        }
        $DB->delete_records_list('quizaccess_triview_cap', 'sessionid', $sessionids);
        $DB->delete_records_list('quizaccess_triview_ses', 'id', $sessionids);
        $transaction->allow_commit();

        $cleanids = array_map('intval', $sessionids);
        $event = \quizaccess_triview\event\sessions_deleted::create([
            'context' => $context,
            'relateduserid' => $userid,
            'other' => [
                'quizid' => $quizid,
                'scope' => 'user',
                'deletedcount' => count($cleanids),
                'sessionids' => array_slice($cleanids, 0, 200),
            ],
        ]);
        $event->trigger();
    }

    /**
     * Deletes all proctoring files, capture metadata, and sessions for an entire quiz.
     *
     * @param int $quizid Quiz ID.
     * @param \context_module $context Quiz module context.
     * @return void
     */
    public static function delete_all_quiz_sessions(int $quizid, \context_module $context): void {
        global $DB;

        if ($quizid <= 0) {
            return;
        }

        $cm = get_coursemodule_from_id('quiz', $context->instanceid);
        if ($cm && (int) $cm->instance !== $quizid) {
            throw new \coding_exception('Quiz ID does not match the specified quiz context.');
        }

        $fs = get_file_storage();
        $fs->delete_area_files($context->id, 'quizaccess_triview', 'captures');

        $sessionids = $DB->get_fieldset_select(
            'quizaccess_triview_ses',
            'id',
            'quizid = :quizid',
            ['quizid' => $quizid]
        );

        $transaction = $DB->start_delegated_transaction();
        foreach ($sessionids as $sid) {
            self::clear_grace_tokens((int) $sid);
        }
        if (!empty($sessionids)) {
            $DB->delete_records_list('quizaccess_triview_cap', 'sessionid', $sessionids);
        }
        $DB->delete_records('quizaccess_triview_ses', ['quizid' => $quizid]);
        $transaction->allow_commit();

        $cleanids = array_map('intval', $sessionids);
        $event = \quizaccess_triview\event\sessions_deleted::create([
            'context' => $context,
            'other' => [
                'quizid' => $quizid,
                'scope' => 'all',
                'deletedcount' => count($cleanids),
                'sessionids' => array_slice($cleanids, 0, 200),
            ],
        ]);
        $event->trigger();
    }
}
