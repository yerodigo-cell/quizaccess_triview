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

namespace quizaccess_triview\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use quizaccess_triview\local\qr_generator;
use quizaccess_triview\local\session_manager;

/**
 * External API function quizaccess_triview_refresh_mobile_qr.
 */
class refresh_mobile_qr extends external_api {
    /** @var int Minimum token validity extension on reconnection (2 hours). */
    private const RECONNECT_TTL_SECONDS = 7200;

    /**
     * Defines accepted input parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module ID of the quiz.'),
            'sessionid' => new external_value(PARAM_INT, 'TriView session ID.'),
            'revokeexisting' => new external_value(
                PARAM_BOOL,
                'Immediately revoke all prior mobile tokens.',
                VALUE_DEFAULT,
                false
            ),
        ]);
    }

    /**
     * Rotates tokenhash on the existing active/paused session, extends expiry within bounds, and returns fresh QR markup.
     *
     * @param int $cmid Course module ID of the quiz.
     * @param int $sessionid TriView session ID.
     * @param bool $revokeexisting Whether to immediately revoke prior grace tokens instead of retaining them.
     * @return array Fresh QR SVG, data URI, mobile URL, and updated token expiration.
     */
    public static function execute(int $cmid, int $sessionid, bool $revokeexisting = false): array {
        global $DB, $USER;

        $params = self::validate_parameters(self::execute_parameters(), [
            'cmid' => $cmid,
            'sessionid' => $sessionid,
            'revokeexisting' => $revokeexisting,
        ]);

        [$course, $cm] = get_course_and_cm_from_cmid($params['cmid'], 'quiz');
        $context = \context_module::instance($cm->id);
        self::validate_context($context);

        if (!has_capability('mod/quiz:attempt', $context) && !has_capability('mod/quiz:preview', $context)) {
            throw new \required_capability_exception($context, 'mod/quiz:attempt', 'nopermissions', '');
        }

        // Release PHP session lock early so QR generation does not block concurrent exam requests.
        \core\session\manager::write_close();

        $cfg = session_manager::get_quiz_config((int) $cm->instance);
        if (empty($cfg->enabled) || empty($cfg->reqsidecam)) {
            throw new \moodle_exception('error_session_invalid', 'quizaccess_triview');
        }

        $session = $DB->get_record('quizaccess_triview_ses', [
            'id' => (int) $params['sessionid'],
            'quizid' => (int) $cm->instance,
            'userid' => (int) $USER->id,
        ]);

        if (
            !$session ||
            !in_array(
                $session->status,
                [session_manager::STATUS_PREFLIGHT, session_manager::STATUS_ACTIVE, session_manager::STATUS_PAUSED],
                true
            )
        ) {
            throw new \moodle_exception('error_session_invalid', 'quizaccess_triview');
        }

        $now = time();
        if (
            session_manager::is_session_expired($session, $now) ||
            !session_manager::sync_session_with_attempt($session, $now)
        ) {
            throw new \moodle_exception('error_session_expired', 'quizaccess_triview');
        }
        session_manager::touch_pc_presence($session, session_manager::PC_HEARTBEAT_TIMEOUT_SECONDS, false, $now);

        if (!session_manager::consume_rate_limit('refresh_qr_' . (int) $session->id, 20, 120)) {
            throw new \moodle_exception('error_rate_limited', 'quizaccess_triview');
        }

        $timelimit = (int) $DB->get_field('quiz', 'timelimit', ['id' => (int) $cm->instance]);
        $maxttl = max(
            session_manager::TOKEN_TTL_SECONDS,
            $timelimit > 0 ? $timelimit + 7200 : session_manager::TOKEN_TTL_SECONDS
        );
        $maxallowedexpiry = (int) $session->timecreated + $maxttl;
        $proposedexpiry = max((int) $session->tokenexpires, $now + self::RECONNECT_TTL_SECONDS);
        $tokenexpires = min($maxallowedexpiry, $proposedexpiry);
        if ($tokenexpires <= $now) {
            throw new \moodle_exception('error_session_expired', 'quizaccess_triview');
        }

        if (!empty($params['revokeexisting'])) {
            session_manager::clear_grace_tokens((int) $session->id, (int) $session->userid);
        } else {
            session_manager::add_grace_token((int) $session->id, (int) $session->userid, (string) $session->tokenhash, $now);
        }

        $rawtoken = session_manager::generate_raw_token();
        $tokenhash = session_manager::hash_token($rawtoken);

        $update = (object) [
            'id' => (int) $session->id,
            'tokenhash' => $tokenhash,
            'tokenexpires' => $tokenexpires,
            'timemodified' => $now,
        ];
        if (!empty($params['revokeexisting'])) {
            $update->mobilepaired = 0;
        }
        $DB->update_record('quizaccess_triview_ses', $update);

        $mobileurl = session_manager::build_mobile_url($rawtoken);
        $qrsvg = qr_generator::generate_svg($mobileurl);
        $qrdatauri = 'data:image/svg+xml;base64,' . base64_encode($qrsvg);

        return [
            'sessionid' => (int) $session->id,
            'status' => (string) $session->status,
            'tokenexpires' => $tokenexpires,
            'qrsvg' => $qrsvg,
            'qrdatauri' => $qrdatauri,
            'mobileurl' => $mobileurl,
        ];
    }

    /**
     * Defines the returned payload structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'sessionid' => new external_value(PARAM_INT, 'TriView session ID'),
            'status' => new external_value(PARAM_ALPHA, 'Session status'),
            'tokenexpires' => new external_value(PARAM_INT, 'Updated token expiration Unix timestamp'),
            'qrsvg' => new external_value(PARAM_RAW, 'Inline SVG QR code markup'),
            'qrdatauri' => new external_value(PARAM_RAW, 'Base64 SVG data URI for QR image rendering'),
            'mobileurl' => new external_value(PARAM_RAW, 'Mobile reconnection URL'),
        ]);
    }
}
