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
    public const HEARTBEAT_TIMEOUT_SECONDS = 16;

    /** @var string Prefix used in user_preferences to retain grace token hashes after QR rotation. */
    private const GRACE_TOKEN_PREF_PREFIX = 'quizaccess_triview_tok_';

    /** @var int Maximum number of prior grace token hashes retained per active session. */
    private const MAX_GRACE_TOKENS = 5;

    /** @var int Maximum allowed size in bytes for a single WebP snapshot (512 KiB). */
    public const MAX_IMAGE_BYTES = 524288;

    /** @var int Maximum allowed size in bytes for an event-triggered audio clip (500 KB). */
    public const MAX_AUDIO_BYTES = 512000;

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
     * Builds the cookieless mobile pairing URL for a plaintext token, preserving the active Moodle UI language.
     *
     * @param string $rawtoken Plaintext 64-char hex token.
     * @param string|null $lang Optional Moodle language code; defaults to current_language().
     * @return string Absolute URL to mobile.php.
     */
    public static function build_mobile_url(string $rawtoken, ?string $lang = null): string {
        $params = ['t' => $rawtoken];
        $resolvedlang = ($lang !== null && $lang !== '') ? $lang : (function_exists('current_language') ? current_language() : '');
        $resolvedlang = clean_param((string) $resolvedlang, PARAM_LANG);
        if ($resolvedlang !== '') {
            $params['lang'] = $resolvedlang;
        }
        $url = new \moodle_url('/mod/quiz/accessrule/triview/mobile.php', $params);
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
     * Returns the TriView configuration for a quiz with safe defaults.
     *
     * @param int $quizid Quiz ID.
     * @return \stdClass Configuration object.
     */
    public static function get_quiz_config(int $quizid): \stdClass {
        global $DB;

        $record = $DB->get_record('quizaccess_triview_cfg', ['quizid' => $quizid]);
        if ($record) {
            $record->mobilefallback = isset($record->mobilefallback) ? (int) $record->mobilefallback : 0;
            $record->mobileusers = $record->mobileusers ?? null;
            $record->reqfocus = isset($record->reqfocus) ? (int) $record->reqfocus : 1;
            $record->reqclipboard = isset($record->reqclipboard) ? (int) $record->reqclipboard : 1;
            $record->reqnotranslate = isset($record->reqnotranslate) ? (int) $record->reqnotranslate : 1;
            return $record;
        }

        return (object) [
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
            'reqnotranslate' => 1,
            'retentiondays' => 30,
            'timemodified' => 0,
        ];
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
     * Stores an extra valid SHA-256 token hash in the session's grace list so an already-open mobile tab can auto-reconnect.
     *
     * @param int $sessionid Session ID.
     * @param int $userid Student user ID.
     * @param string $tokenhash 64-character SHA-256 hex digest to retain.
     * @return void
     */
    public static function add_grace_token(int $sessionid, int $userid, string $tokenhash): void {
        global $DB;

        if ($sessionid <= 0 || $userid <= 0 || !self::is_valid_token_format($tokenhash)) {
            return;
        }

        $prefname = self::GRACE_TOKEN_PREF_PREFIX . $sessionid;
        $existing = $DB->get_record('user_preferences', [
            'userid' => $userid,
            'name' => $prefname,
        ]);

        $hashes = [];
        if ($existing && !empty($existing->value)) {
            $decoded = json_decode((string) $existing->value, true);
            if (is_array($decoded)) {
                foreach ($decoded as $item) {
                    if (is_string($item) && self::is_valid_token_format($item) && $item !== $tokenhash) {
                        $hashes[] = $item;
                    }
                }
            }
        }

        array_unshift($hashes, $tokenhash);
        $hashes = array_slice($hashes, 0, self::MAX_GRACE_TOKENS);
        $encoded = json_encode($hashes);

        if ($existing) {
            $DB->update_record('user_preferences', (object) [
                'id' => (int) $existing->id,
                'value' => $encoded,
            ]);
        } else {
            $DB->insert_record('user_preferences', (object) [
                'userid' => $userid,
                'name' => $prefname,
                'value' => $encoded,
            ]);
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

        $params = ['name' => self::GRACE_TOKEN_PREF_PREFIX . $sessionid];
        if ($userid !== null && $userid > 0) {
            $params['userid'] = $userid;
        }
        $DB->delete_records('user_preferences', $params);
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
     * Authenticates and loads a session from its plaintext pairing token via SHA-256 lookup.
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

        // Fallback lookup for an already-open mobile tab whose token was rotated while backgrounded.
        $prefix = $DB->sql_like_escape(self::GRACE_TOKEN_PREF_PREFIX) . '%';
        $prefs = $DB->get_records_select(
            'user_preferences',
            $DB->sql_like('name', ':prefix', true, true, false),
            ['prefix' => $prefix]
        );
        if (empty($prefs)) {
            return null;
        }

        $prefixlen = strlen(self::GRACE_TOKEN_PREF_PREFIX);
        $now = time();
        foreach ($prefs as $pref) {
            $hashes = json_decode((string) $pref->value, true);
            if (!is_array($hashes)) {
                continue;
            }
            $matched = false;
            foreach ($hashes as $candidate) {
                if (is_string($candidate) && strlen($candidate) === 64 && hash_equals($candidate, $hash)) {
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                continue;
            }
            $sid = (int) substr((string) $pref->name, $prefixlen);
            if ($sid <= 0) {
                continue;
            }
            $session = self::get_session_by_id($sid);
            if ($session && (int) $session->userid === (int) $pref->userid && !self::is_session_expired($session, $now)) {
                return $session;
            }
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
     * @return array{session: \stdClass, rawtoken: ?string} Session record and raw token when newly generated.
     */
    public static function create_or_reuse_session(
        int $quizid,
        int $userid,
        int $attemptid = 0,
        ?bool $consentaccepted = null,
        bool $forcerefresh = false,
        int $preferredsessionid = 0,
        bool $isfallbackmobile = false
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
                empty($existing->attemptid) &&
                !$DB->record_exists('quizaccess_triview_cap', ['sessionid' => (int) $existing->id])
            ) {
                $canrotateinplace = true;
            }
        }

        // Rotate token in place for bound attempt sessions or unlinked zero-capture preflight sessions.
        if ($canrotateinplace) {
            $existing->tokenhash = $tokenhash;
            $existing->tokenexpires = $tokenexpires;
            $existing->mobilepaired = 0;
            $existing->isfallbackmobile = ($allowfallback || !empty($existing->isfallbackmobile)) ? 1 : 0;
            $existing->lastheartbeat = 0;
            $existing->consenttime = $consenttime;
            $existing->timemodified = $now;
            $DB->update_record('quizaccess_triview_ses', $existing);
            self::clear_grace_tokens((int) $existing->id, (int) $existing->userid);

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
            $shouldrefreshhb = ((int) $pairedsession->mobilepaired === 1) && (
                ((int) $pairedsession->id === $preferredsessionid) ||
                ((int) $pairedsession->lastheartbeat > 0 && ($now - (int) $pairedsession->lastheartbeat) <= 60)
            );

            if (!$attempthascaptures) {
                $transaction = $DB->start_delegated_transaction();
                $DB->delete_records('quizaccess_triview_ses', ['id' => (int) $attemptsession->id]);
                $pairedsession->attemptid = $attemptid;
                $pairedsession->status = self::STATUS_ACTIVE;
                $pairedsession->consenttime = $consenttime;
                $pairedsession->tokenexpires = $minexpiry;
                $pairedsession->isfallbackmobile = $isfallbackmobile;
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

                self::clear_grace_tokens((int) $attemptsession->id, $userid);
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

            $prefname = self::GRACE_TOKEN_PREF_PREFIX . (int) $pairedsession->id;
            $pairedpref = $DB->get_record('user_preferences', [
                'userid' => $userid,
                'name' => $prefname,
            ]);
            $pairedgracehashes = [];
            if ($pairedpref && !empty($pairedpref->value)) {
                $decoded = json_decode((string) $pairedpref->value, true);
                if (is_array($decoded)) {
                    $pairedgracehashes = $decoded;
                }
            }
            if (!empty($attemptsession->tokenhash) && self::is_valid_token_format((string) $attemptsession->tokenhash)) {
                self::add_grace_token((int) $attemptsession->id, $userid, (string) $attemptsession->tokenhash);
            }
            foreach (array_reverse($pairedgracehashes) as $gracehash) {
                if (is_string($gracehash) && self::is_valid_token_format($gracehash)) {
                    self::add_grace_token((int) $attemptsession->id, $userid, $gracehash);
                }
            }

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
            $DB->delete_records('quizaccess_triview_ses', ['id' => (int) $pairedsession->id]);

            $attemptsession->tokenhash = $pairedsession->tokenhash;
            $attemptsession->tokenexpires = $minexpiry;
            $attemptsession->mobilepaired = ((int) $pairedsession->mobilepaired === 1) ? 1 : (int) $attemptsession->mobilepaired;
            $attemptsession->lastheartbeat = $shouldrefreshhb
                ? $now
                : max((int) $attemptsession->lastheartbeat, (int) $pairedsession->lastheartbeat);
            $attemptsession->consenttime = $consenttime;
            $attemptsession->isfallbackmobile = $isfallbackmobile;
            $attemptsession->status = self::STATUS_ACTIVE;
            $attemptsession->timemodified = $now;
            $DB->update_record('quizaccess_triview_ses', $attemptsession);
            $transaction->allow_commit();

            $fs->delete_area_files($context->id, 'quizaccess_triview', 'captures', (int) $pairedsession->id);
            self::clear_grace_tokens((int) $pairedsession->id, $userid);

            return $attemptsession;
        }

        if (!$attemptsession && $pairedsession) {
            return $pairedsession;
        }

        if ($attemptsession) {
            $shouldrefreshhb = ((int) $attemptsession->mobilepaired === 1) && (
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
        $session->attemptid = $attemptid;
        $session->status = self::STATUS_ACTIVE;
        if ((int) $session->consenttime <= 0) {
            $session->consenttime = $now;
        }
        if (
            (int) $session->mobilepaired === 1 && (
                (int) $session->id === $sessionid ||
                ((int) $session->lastheartbeat > 0 && ($now - (int) $session->lastheartbeat) <= 60)
            )
        ) {
            $session->lastheartbeat = $now;
        }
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
     * Checks whether a given attempt has an existing active/paused session in the database.
     *
     * @param int $quizid Quiz ID.
     * @param int $userid User ID.
     * @param int $attemptid Attempt ID.
     * @return bool True if an open session is bound to the attempt.
     */
    public static function has_active_session_for_attempt(int $quizid, int $userid, int $attemptid): bool {
        global $DB;

        if ($attemptid <= 0) {
            return false;
        }

        return $DB->record_exists_select(
            'quizaccess_triview_ses',
            'quizid = :quizid AND userid = :userid AND attemptid = :attemptid
             AND status IN (:stact, :stpause) AND tokenexpires > :now',
            [
                'quizid' => $quizid,
                'userid' => $userid,
                'attemptid' => $attemptid,
                'stact' => self::STATUS_ACTIVE,
                'stpause' => self::STATUS_PAUSED,
                'now' => time(),
            ]
        );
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
        return self::decode_media_base64($imagedata, 'image');
    }

    /**
     * Decodes a base64 or data-URI audio payload (WebM, MP4/M4A, or Ogg) into raw binary bytes.
     *
     * @param string $audiodata Base64 data URI (including codecs parameters) or raw base64 string.
     * @return string|null Decoded binary bytes or null if invalid.
     */
    public static function decode_audio_base64(string $audiodata): ?string {
        $raw = trim($audiodata);
        if ($raw === '') {
            return null;
        }
        $pos = strpos($raw, 'base64,');
        if ($pos !== false) {
            $prefix = strtolower(substr($raw, 0, $pos));
            if (strpos($prefix, 'data:') === 0 && strpos($prefix, 'data:audio/') !== 0) {
                return null;
            }
            $clean = substr($raw, $pos + 7);
        } else {
            $clean = $raw;
        }
        $clean = preg_replace('/\s+/', '', $clean);
        if ($clean === null || $clean === '') {
            return null;
        }
        $decoded = base64_decode($clean, true);
        return $decoded === false ? null : $decoded;
    }

    /**
     * Decodes a base64 or media data-URI payload into raw binary bytes.
     *
     * @param string $payload Base64 data URI or raw base64 payload.
     * @param string $mediatype Expected media prefix ('image' or 'audio').
     * @return string|null Decoded binary bytes or null if malformed.
     */
    private static function decode_media_base64(string $payload, string $mediatype): ?string {
        $raw = trim($payload);
        if ($raw === '') {
            return null;
        }
        $pattern = '#^data:' . preg_quote($mediatype, '#') . '/[a-zA-Z0-9.+-]+(?:;[^,]+)*;base64,#i';
        $clean = preg_replace($pattern, '', $raw);
        if ($clean === null) {
            return null;
        }
        $clean = preg_replace('/\s+/', '', $clean);
        if ($clean === null || $clean === '') {
            return null;
        }
        $decoded = base64_decode($clean, true);
        return $decoded === false ? null : $decoded;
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

        foreach (['webcam', 'screen', 'audio', 'focus', 'translate'] as $sourcetype) {
            $records = $DB->get_records_select(
                'quizaccess_triview_cap',
                'sessionid = :sessionid AND sourcetype = :sourcetype AND (fileid IS NULL OR incidentflag = 0)',
                ['sessionid' => $sessionid, 'sourcetype' => $sourcetype],
                'id DESC',
                'id, incidentflag',
                0,
                1
            );
            if ($records) {
                $latest = reset($records);
                if ((int) $latest->incidentflag === 1) {
                    return true;
                }
            }
        }

        return false;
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

        $now = time();
        $sessionupdate = (object) [
            'id' => (int) $session->id,
            'timemodified' => $now,
        ];
        if ($sourcetype === 'screen' && $eventtype === 'mobile_fallback_active') {
            $cfg = self::get_quiz_config((int) $session->quizid);
            if (self::can_user_use_mobile_fallback($cfg, (int) $session->userid)) {
                $incidentflag = false;
                $session->isfallbackmobile = 1;
                $sessionupdate->isfallbackmobile = 1;
            }
        }
        $cleannotes = trim($eventtype . ($notes !== '' ? ': ' . $notes : ''));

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
        if ($len < 16 || $len > self::MAX_AUDIO_BYTES) {
            return null;
        }

        // WebM containers begin with the 4-byte EBML header signature.
        if (substr($binary, 0, 4) === "\x1A\x45\xDF\xA3") {
            return ['extension' => 'webm', 'mimetype' => 'audio/webm'];
        }

        // ISO Base Media File Format (MP4/M4A) places 'ftyp' at bytes 4..7.
        if (substr($binary, 4, 4) === 'ftyp') {
            return ['extension' => 'm4a', 'mimetype' => 'audio/mp4'];
        }

        // Ogg Opus/Vorbis containers begin with 'OggS'.
        if (substr($binary, 0, 4) === 'OggS') {
            return ['extension' => 'ogg', 'mimetype' => 'audio/ogg'];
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
        $DB->delete_records('quizaccess_triview_cap', ['sessionid' => $sessionid]);
        $DB->delete_records('quizaccess_triview_ses', ['id' => $sessionid]);
        $transaction->allow_commit();
        self::clear_grace_tokens($sessionid, $session ? (int) $session->userid : null);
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
        $DB->delete_records_list('quizaccess_triview_cap', 'sessionid', $sessionids);
        $DB->delete_records_list('quizaccess_triview_ses', 'id', $sessionids);
        $transaction->allow_commit();
        foreach ($sessionids as $sid) {
            self::clear_grace_tokens((int) $sid, $userid);
        }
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
        if (!empty($sessionids)) {
            $DB->delete_records_list('quizaccess_triview_cap', 'sessionid', $sessionids);
        }
        $DB->delete_records('quizaccess_triview_ses', ['quizid' => $quizid]);
        $transaction->allow_commit();
        foreach ($sessionids as $sid) {
            self::clear_grace_tokens((int) $sid);
        }
    }
}
