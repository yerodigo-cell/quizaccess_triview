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

define('NO_MOODLE_COOKIES', true);

require_once(__DIR__ . '/../../../../config.php');

use quizaccess_triview\local\session_manager;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");

/**
 * Sends a JSON response and terminates execution.
 *
 * @param int $httpcode HTTP status code.
 * @param array $payload Response payload.
 * @return never
 */
function quizaccess_triview_mobile_json(int $httpcode, array $payload): void {
    http_response_code($httpcode);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Extracts raw binary WebP bytes from multipart upload or base64 JSON payload.
 *
 * @param array|null $jsonbody Decoded JSON request body, if any.
 * @return string|null Binary image bytes or null if missing/malformed.
 */
function quizaccess_triview_extract_webp_binary(?array $jsonbody): ?string {
    if (!empty($_FILES['image']) && isset($_FILES['image']['error']) && (int) $_FILES['image']['error'] === UPLOAD_ERR_OK) {
        $size = (int) ($_FILES['image']['size'] ?? 0);
        if ($size <= 0 || $size > session_manager::MAX_IMAGE_BYTES) {
            return null;
        }
        $tmp = $_FILES['image']['tmp_name'] ?? '';
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            return null;
        }
        $data = file_get_contents($tmp);
        return $data === false ? null : $data;
    }

    if ($jsonbody !== null && !empty($jsonbody['image']) && is_string($jsonbody['image'])) {
        return session_manager::decode_webp_base64($jsonbody['image']);
    }

    return null;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    quizaccess_triview_mobile_json(405, [
        'ok' => false,
        'error' => 'method_not_allowed',
        'message' => 'POST required.',
    ]);
}

$ipbucket = 'invip_' . md5(getremoteaddr());
if (session_manager::is_rate_limited($ipbucket, 40)) {
    quizaccess_triview_mobile_json(429, [
        'ok' => false,
        'error' => 'rate_limited',
        'message' => get_string('error_rate_limited', 'quizaccess_triview'),
    ]);
}

$maxjsonbytes = 786432;
$contentlength = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
if ($contentlength > $maxjsonbytes) {
    quizaccess_triview_mobile_json(413, [
        'ok' => false,
        'error' => 'payload_too_large',
        'message' => get_string('error_invalid_image', 'quizaccess_triview'),
    ]);
}

$jsonbody = null;
$contenttype = $_SERVER['CONTENT_TYPE'] ?? '';
if (stripos($contenttype, 'application/json') !== false) {
    $rawinput = file_get_contents('php://input', false, null, 0, $maxjsonbytes + 1);
    if ($rawinput === false || strlen($rawinput) > $maxjsonbytes) {
        quizaccess_triview_mobile_json(413, [
            'ok' => false,
            'error' => 'payload_too_large',
            'message' => get_string('error_invalid_image', 'quizaccess_triview'),
        ]);
    }
    $decoded = json_decode($rawinput ?: '', true);
    if (is_array($decoded)) {
        $jsonbody = $decoded;
    }
}

$token = ($jsonbody !== null && isset($jsonbody['t']))
    ? trim((string) $jsonbody['t'])
    : (isset($_POST['t']) ? trim((string) $_POST['t']) : '');
$action = ($jsonbody !== null && isset($jsonbody['action']))
    ? clean_param((string) $jsonbody['action'], PARAM_ALPHANUMEXT)
    : (isset($_POST['action']) ? clean_param((string) $_POST['action'], PARAM_ALPHANUMEXT) : '');
if ($jsonbody !== null && array_key_exists('cameraactive', $jsonbody)) {
    $cameraactive = !empty($jsonbody['cameraactive']);
} else if (array_key_exists('cameraactive', $_POST)) {
    $cameraactive = clean_param((string) $_POST['cameraactive'], PARAM_INT) === 1;
} else {
    $cameraactive = true;
}

$lang = ($jsonbody !== null && isset($jsonbody['lang']))
    ? clean_param((string) $jsonbody['lang'], PARAM_LANG)
    : optional_param('lang', '', PARAM_LANG);
if (!empty($lang) && function_exists('force_current_language')) {
    force_current_language($lang);
}

$session = session_manager::get_session_by_raw_token((string) $token);
if (!$session) {
    session_manager::consume_rate_limit($ipbucket, 40, 60);
    quizaccess_triview_mobile_json(401, [
        'ok' => false,
        'error' => 'invalid_token',
        'message' => get_string('mobile_error_invalid_token', 'quizaccess_triview'),
    ]);
}

// Fall back to the monitored student's profile language when no explicit lang parameter was supplied.
if (empty($lang)) {
    $userlang = $DB->get_field('user', 'lang', ['id' => (int) $session->userid]);
    if (!empty($userlang) && function_exists('force_current_language')) {
        force_current_language($userlang);
    }
}

$now = time();
session_manager::sync_session_with_attempt($session, $now);
$cfg = session_manager::get_quiz_config((int) $session->quizid);

if (empty($cfg->enabled) || session_manager::is_session_expired($session, $now)) {
    if (
        !empty($cfg->enabled) &&
        $session->status !== session_manager::STATUS_FINISHED &&
        $session->status !== session_manager::STATUS_EXPIRED
    ) {
        $DB->update_record('quizaccess_triview_ses', (object) [
            'id' => (int) $session->id,
            'status' => session_manager::STATUS_EXPIRED,
            'timemodified' => $now,
        ]);
        $session->status = session_manager::STATUS_EXPIRED;
    }
    session_manager::clear_grace_tokens((int) $session->id, (int) $session->userid);

    quizaccess_triview_mobile_json(403, [
        'ok' => false,
        'expired' => true,
        'status' => (string) $session->status,
        'error' => 'session_expired',
        'message' => get_string('mobile_error_expired', 'quizaccess_triview'),
    ]);
}

$usedhash = session_manager::hash_token((string) $token);
$pcactive = session_manager::is_pc_active($session, $now);

switch ($action) {
    case 'init':
        if (!session_manager::consume_rate_limit('mob_init_' . (int) $session->id, 20, 60)) {
            quizaccess_triview_mobile_json(429, [
                'ok' => false,
                'error' => 'rate_limited',
                'message' => get_string('error_rate_limited', 'quizaccess_triview'),
            ]);
        }

        $quizname = '';
        $quiz = $DB->get_record('quiz', ['id' => (int) $session->quizid], 'id, name');
        if ($quiz) {
            $cm = get_coursemodule_from_instance('quiz', (int) $quiz->id, 0, false, IGNORE_MISSING);
            $quizcontext = $cm ? context_module::instance((int) $cm->id, IGNORE_MISSING) : null;
            $quizname = $quizcontext
                ? format_string($quiz->name, true, ['context' => $quizcontext])
                : format_string($quiz->name, true);
        }

        $alreadyclaimed = ((int) $session->mobilepaired === 1) ||
            session_manager::has_sidecam_image_capture((int) $session->id);
        if (!$pcactive) {
            session_manager::suspend_mobile_for_pc_absence($session, $now);
        }
        $sessiontoken = null;
        if ($alreadyclaimed) {
            $sessiontoken = session_manager::rotate_exclusive_mobile_token($session, $now);
        }

        $response = [
            'ok' => true,
            'action' => 'init',
            'sessionid' => (int) $session->id,
            'status' => (string) $session->status,
            'mobilepaired' => (int) $session->mobilepaired === 1,
            'pcactive' => $pcactive,
            'standby' => !$pcactive,
            'lastheartbeat' => (int) $session->lastheartbeat,
            'shotinterval' => (int) $cfg->shotinterval,
            'quizname' => $quizname,
        ];
        if ($sessiontoken !== null) {
            $response['sessiontoken'] = $sessiontoken;
        }
        quizaccess_triview_mobile_json(200, $response);
        break;

    case 'disconnect':
        if ($session->tokenhash !== $usedhash) {
            quizaccess_triview_mobile_json(200, [
                'ok' => true,
                'action' => 'disconnect',
                'ignored' => true,
                'sessionid' => (int) $session->id,
                'status' => (string) $session->status,
                'mobilepaired' => (int) $session->mobilepaired === 1,
                'pcactive' => $pcactive,
                'standby' => !$pcactive,
            ]);
        }

        $newstatus = ($session->status === session_manager::STATUS_PREFLIGHT)
            ? session_manager::STATUS_PREFLIGHT
            : session_manager::STATUS_PAUSED;
        $DB->update_record('quizaccess_triview_ses', (object) [
            'id' => (int) $session->id,
            'mobilepaired' => 0,
            'status' => $newstatus,
            'timemodified' => $now,
        ]);
        $session->mobilepaired = 0;
        $session->status = $newstatus;

        quizaccess_triview_mobile_json(200, [
            'ok' => true,
            'action' => 'disconnect',
            'sessionid' => (int) $session->id,
            'status' => (string) $session->status,
            'mobilepaired' => false,
            'pcactive' => $pcactive,
            'standby' => !$pcactive,
            'timemodified' => $now,
        ]);
        break;

    case 'pair_test':
        if (!$pcactive) {
            session_manager::suspend_mobile_for_pc_absence($session, $now);
            quizaccess_triview_mobile_json(200, [
                'ok' => true,
                'action' => 'pair_test',
                'sessionid' => (int) $session->id,
                'status' => (string) $session->status,
                'mobilepaired' => false,
                'pcactive' => false,
                'standby' => true,
                'lastheartbeat' => (int) $session->lastheartbeat,
                'shotinterval' => (int) $cfg->shotinterval,
            ]);
        }

        $limiterror = session_manager::check_capture_rate_and_quota($session, $cfg, 'sidecam', false, true);
        if ($limiterror !== null) {
            quizaccess_triview_mobile_json(429, [
                'ok' => false,
                'error' => $limiterror,
                'message' => get_string('error_' . $limiterror, 'quizaccess_triview'),
            ]);
        }

        $binary = quizaccess_triview_extract_webp_binary($jsonbody);
        if ($binary === null || !session_manager::validate_image_binary($binary)) {
            quizaccess_triview_mobile_json(400, [
                'ok' => false,
                'error' => 'invalid_image',
                'message' => get_string('error_invalid_image', 'quizaccess_triview'),
            ]);
        }

        $cap = session_manager::store_capture($session, 'sidecam', $binary, 0, 'pair_test');
        $newstatus = (string) $session->status;
        $sessiontoken = null;
        if ($cameraactive) {
            if (
                $session->status === session_manager::STATUS_PAUSED &&
                !session_manager::has_open_non_sidecam_incidents((int) $session->id)
            ) {
                $newstatus = session_manager::STATUS_ACTIVE;
            }
            $sessiontoken = session_manager::rotate_exclusive_mobile_token($session, $now, $newstatus, true);
        }

        $response = [
            'ok' => true,
            'action' => 'pair_test',
            'sessionid' => (int) $session->id,
            'status' => (string) $session->status,
            'mobilepaired' => (int) $session->mobilepaired === 1,
            'pcactive' => true,
            'standby' => false,
            'lastheartbeat' => (int) $session->lastheartbeat,
            'shotinterval' => (int) $cfg->shotinterval,
            'captureid' => (int) $cap->id,
            'fileid' => (int) $cap->fileid,
        ];
        if ($sessiontoken !== null) {
            $response['sessiontoken'] = $sessiontoken;
        }
        quizaccess_triview_mobile_json(200, $response);
        break;

    case 'heartbeat':
        if (!session_manager::consume_rate_limit('mob_hb_' . (int) $session->id, 35, 60)) {
            quizaccess_triview_mobile_json(429, [
                'ok' => false,
                'error' => 'rate_limited',
                'message' => get_string('error_rate_limited', 'quizaccess_triview'),
            ]);
        }

        if (!$pcactive) {
            session_manager::suspend_mobile_for_pc_absence($session, $now);
            quizaccess_triview_mobile_json(200, [
                'ok' => true,
                'action' => 'heartbeat',
                'sessionid' => (int) $session->id,
                'status' => (string) $session->status,
                'mobilepaired' => false,
                'pcactive' => false,
                'standby' => true,
                'lastheartbeat' => (int) $session->lastheartbeat,
                'shotinterval' => (int) $cfg->shotinterval,
            ]);
        }

        $haspairedimage = ((int) $session->mobilepaired === 1) ||
            session_manager::has_sidecam_image_capture((int) $session->id);

        if (!$cameraactive || !$haspairedimage) {
            quizaccess_triview_mobile_json(200, [
                'ok' => true,
                'action' => 'heartbeat',
                'sessionid' => (int) $session->id,
                'status' => (string) $session->status,
                'mobilepaired' => (int) $session->mobilepaired === 1,
                'pcactive' => true,
                'standby' => false,
                'lastheartbeat' => (int) $session->lastheartbeat,
                'shotinterval' => (int) $cfg->shotinterval,
            ]);
        }

        $newstatus = (string) $session->status;
        if (
            $session->status === session_manager::STATUS_PAUSED &&
            !session_manager::has_open_non_sidecam_incidents((int) $session->id)
        ) {
            $newstatus = session_manager::STATUS_ACTIVE;
        }

        if ($session->tokenhash !== $usedhash) {
            session_manager::promote_token_hash($session, $usedhash);
            session_manager::clear_grace_tokens((int) $session->id, (int) $session->userid);
        }
        $update = (object) [
            'id' => (int) $session->id,
            'mobilepaired' => 1,
            'lastheartbeat' => $now,
            'status' => $newstatus,
            'timemodified' => $now,
        ];
        $DB->update_record('quizaccess_triview_ses', $update);
        $session->mobilepaired = 1;
        $session->lastheartbeat = $now;
        $session->status = $newstatus;

        quizaccess_triview_mobile_json(200, [
            'ok' => true,
            'action' => 'heartbeat',
            'sessionid' => (int) $session->id,
            'status' => (string) $session->status,
            'mobilepaired' => (int) $session->mobilepaired === 1,
            'pcactive' => true,
            'standby' => false,
            'lastheartbeat' => $now,
            'shotinterval' => (int) $cfg->shotinterval,
        ]);
        break;

    case 'capture':
        if (!$pcactive) {
            session_manager::suspend_mobile_for_pc_absence($session, $now);
            quizaccess_triview_mobile_json(200, [
                'ok' => true,
                'action' => 'capture',
                'captured' => false,
                'sessionid' => (int) $session->id,
                'status' => (string) $session->status,
                'mobilepaired' => false,
                'pcactive' => false,
                'standby' => true,
                'lastheartbeat' => (int) $session->lastheartbeat,
                'shotinterval' => (int) $cfg->shotinterval,
            ]);
        }

        if (
            ($session->status === session_manager::STATUS_PREFLIGHT && (int) $session->mobilepaired !== 1) ||
            !session_manager::has_sidecam_image_capture((int) $session->id) ||
            (
                !$cameraactive &&
                (int) $session->mobilepaired !== 1 &&
                !in_array($session->status, [session_manager::STATUS_ACTIVE, session_manager::STATUS_PAUSED], true)
            )
        ) {
            quizaccess_triview_mobile_json(400, [
                'ok' => false,
                'error' => 'not_paired',
                'message' => get_string('error_mobile_not_paired', 'quizaccess_triview'),
            ]);
        }

        $limiterror = session_manager::check_capture_rate_and_quota($session, $cfg, 'sidecam', false, false);
        if ($limiterror !== null) {
            quizaccess_triview_mobile_json(429, [
                'ok' => false,
                'error' => $limiterror,
                'message' => get_string('error_' . $limiterror, 'quizaccess_triview'),
            ]);
        }

        $binary = quizaccess_triview_extract_webp_binary($jsonbody);
        if ($binary === null || !session_manager::validate_image_binary($binary)) {
            quizaccess_triview_mobile_json(400, [
                'ok' => false,
                'error' => 'invalid_image',
                'message' => get_string('error_invalid_image', 'quizaccess_triview'),
            ]);
        }

        $cap = session_manager::store_capture($session, 'sidecam', $binary, 0, null);
        if ($cameraactive) {
            if ($session->tokenhash !== $usedhash) {
                session_manager::promote_token_hash($session, $usedhash);
                session_manager::clear_grace_tokens((int) $session->id, (int) $session->userid);
            }
            $newstatus = (string) $session->status;
            if (
                $session->status === session_manager::STATUS_PAUSED &&
                !session_manager::has_open_non_sidecam_incidents((int) $session->id)
            ) {
                $newstatus = session_manager::STATUS_ACTIVE;
            }
            $DB->update_record('quizaccess_triview_ses', (object) [
                'id' => (int) $session->id,
                'mobilepaired' => 1,
                'lastheartbeat' => $now,
                'status' => $newstatus,
                'timemodified' => $now,
            ]);
            $session->mobilepaired = 1;
            $session->lastheartbeat = $now;
            $session->status = $newstatus;
        }

        quizaccess_triview_mobile_json(200, [
            'ok' => true,
            'action' => 'capture',
            'captured' => true,
            'sessionid' => (int) $session->id,
            'status' => (string) $session->status,
            'mobilepaired' => (int) $session->mobilepaired === 1,
            'pcactive' => true,
            'standby' => false,
            'lastheartbeat' => (int) $session->lastheartbeat,
            'shotinterval' => (int) $cfg->shotinterval,
            'captureid' => (int) $cap->id,
            'fileid' => (int) $cap->fileid,
        ]);
        break;

    default:
        quizaccess_triview_mobile_json(400, [
            'ok' => false,
            'error' => 'invalid_action',
            'message' => 'Unsupported action.',
        ]);
        break;
}
