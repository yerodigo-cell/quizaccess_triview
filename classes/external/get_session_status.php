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
use quizaccess_triview\local\session_manager;

/**
 * External API function quizaccess_triview_get_session_status.
 */
class get_session_status extends external_api {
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
     * Returns current pairing, consent, and heartbeat telemetry for the caller's session.
     *
     * @param int $cmid Course module ID of the quiz.
     * @param int $sessionid TriView session ID.
     * @return array Current session status payload.
     */
    public static function execute(int $cmid, int $sessionid): array {
        global $DB, $USER;

        $params = self::validate_parameters(self::execute_parameters(), [
            'cmid' => $cmid,
            'sessionid' => $sessionid,
        ]);

        [$course, $cm] = get_course_and_cm_from_cmid($params['cmid'], 'quiz');
        $context = \context_module::instance($cm->id);
        self::validate_context($context);

        if (!has_capability('mod/quiz:attempt', $context) && !has_capability('mod/quiz:preview', $context)) {
            throw new \required_capability_exception($context, 'mod/quiz:attempt', 'nopermissions', '');
        }

        // Release PHP session lock early so concurrent polls and exam navigation never serialize.
        \core\session\manager::write_close();

        $cfg = session_manager::get_quiz_config((int) $cm->instance);
        if (empty($cfg->enabled)) {
            throw new \moodle_exception('error_session_invalid', 'quizaccess_triview');
        }

        $session = $DB->get_record('quizaccess_triview_ses', [
            'id' => (int) $params['sessionid'],
            'quizid' => (int) $cm->instance,
            'userid' => (int) $USER->id,
        ]);

        if (!$session) {
            throw new \moodle_exception('error_session_invalid', 'quizaccess_triview');
        }

        $now = time();
        session_manager::sync_session_with_attempt($session, $now);
        $expired = session_manager::is_session_expired($session, $now);
        if (!$expired) {
            session_manager::touch_pc_presence($session, session_manager::PC_HEARTBEAT_TIMEOUT_SECONDS, false, $now);
        }
        $lastheartbeat = (int) $session->lastheartbeat;
        $secondsago = $lastheartbeat > 0 ? max(0, $now - $lastheartbeat) : -1;
        $alive = !$expired &&
            ((int) $session->mobilepaired === 1) &&
            $lastheartbeat > 0 &&
            (($now - $lastheartbeat) <= session_manager::HEARTBEAT_TIMEOUT_SECONDS);

        if (
            !$expired &&
            !$alive &&
            !empty($cfg->reqsidecam) &&
            !empty($session->attemptid) &&
            $session->status === session_manager::STATUS_ACTIVE &&
            $lastheartbeat > 0
        ) {
            $DB->update_record('quizaccess_triview_ses', (object) [
                'id' => (int) $session->id,
                'status' => session_manager::STATUS_PAUSED,
                'timemodified' => $now,
            ]);
            $session->status = session_manager::STATUS_PAUSED;
            session_manager::record_server_sidecam_event(
                $session,
                'heartbeat_lost',
                get_string('incident_heartbeat_lost', 'quizaccess_triview'),
                15,
                $now
            );
        }

        return [
            'sessionid' => (int) $session->id,
            'status' => (string) $session->status,
            'consentaccepted' => (int) $session->consenttime > 0,
            'mobilepaired' => $alive,
            'lastheartbeat' => $lastheartbeat,
            'heartbeatfresh' => $alive,
            'secondsago' => $secondsago,
            'expired' => $expired,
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
            'consentaccepted' => new external_value(PARAM_BOOL, 'Whether privacy consent was accepted'),
            'mobilepaired' => new external_value(PARAM_BOOL, 'Whether mobile side camera completed pairing test'),
            'lastheartbeat' => new external_value(PARAM_INT, 'Unix timestamp of last mobile heartbeat'),
            'heartbeatfresh' => new external_value(PARAM_BOOL, 'True if last heartbeat is within tolerance'),
            'secondsago' => new external_value(PARAM_INT, 'Seconds elapsed since last heartbeat, or -1 if none'),
            'expired' => new external_value(PARAM_BOOL, 'True if session is expired or finished'),
        ]);
    }
}
