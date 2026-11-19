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

defined('MOODLE_INTERNAL') || die();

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
        ]);
    }

    /**
     * Rotates tokenhash on the existing active/paused session, extends expiry, and returns fresh QR markup.
     *
     * @param int $cmid Course module ID of the quiz.
     * @param int $sessionid TriView session ID.
     * @return array Fresh QR SVG, data URI, mobile URL, and updated token expiration.
     */
    public static function execute(int $cmid, int $sessionid): array {
        global $DB, $USER;

        $params = self::validate_parameters(self::execute_parameters(), [
            'cmid' => $cmid,
            'sessionid' => $sessionid,
        ]);

        list($course, $cm) = get_course_and_cm_from_cmid($params['cmid'], 'quiz');
        $context = \context_module::instance($cm->id);
        self::validate_context($context);

        if (!has_capability('mod/quiz:attempt', $context) && !has_capability('mod/quiz:preview', $context)) {
            throw new \required_capability_exception($context, 'mod/quiz:attempt', 'nopermissions', '');
        }

        $cfg = session_manager::get_quiz_config((int) $cm->instance);
        if (empty($cfg->enabled)) {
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
        session_manager::add_grace_token((int) $session->id, (int) $session->userid, (string) $session->tokenhash);
        $rawtoken = session_manager::generate_raw_token();
        $tokenhash = session_manager::hash_token($rawtoken);
        $tokenexpires = max((int) $session->tokenexpires, $now + self::RECONNECT_TTL_SECONDS);

        $DB->update_record('quizaccess_triview_ses', (object) [
            'id' => (int) $session->id,
            'tokenhash' => $tokenhash,
            'tokenexpires' => $tokenexpires,
            'timemodified' => $now,
        ]);

        $mobileurl = session_manager::build_mobile_url($rawtoken);
        $qrsvg = qr_generator::generate_svg($mobileurl);
        $qrdatauri = qr_generator::generate_data_uri($mobileurl);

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
