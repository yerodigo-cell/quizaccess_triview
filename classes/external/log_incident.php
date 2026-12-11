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
 * External API function quizaccess_triview_log_incident.
 */
class log_incident extends external_api {
    /**
     * Defines accepted input parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module ID of the quiz.'),
            'sessionid' => new external_value(PARAM_INT, 'TriView session ID.'),
            'sourcetype' => new external_value(
                PARAM_ALPHA,
                'Affected source: webcam, sidecam, screen, audio, focus, clipboard, or translate.'
            ),
            'eventtype' => new external_value(PARAM_ALPHANUMEXT, 'Incident or recovery event identifier.'),
            'notes' => new external_value(PARAM_TEXT, 'Optional diagnostic notes.', VALUE_DEFAULT, ''),
            'incidentflag' => new external_value(PARAM_BOOL, 'True for incident, false for recovery.', VALUE_DEFAULT, true),
            'attemptid' => new external_value(PARAM_INT, 'Quiz attempt ID.', VALUE_DEFAULT, 0),
        ]);
    }

    /**
     * Persists a proctoring incident or recovery telemetry entry and updates session status.
     *
     * @param int $cmid Course module ID.
     * @param int $sessionid Session ID.
     * @param string $sourcetype Source angle (webcam, sidecam, or screen).
     * @param string $eventtype Event identifier.
     * @param string $notes Optional details.
     * @param bool $incidentflag True if incident, false if source restored.
     * @param int $attemptid Quiz attempt ID.
     * @return array Recorded entry ID and updated session status.
     */
    public static function execute(
        int $cmid,
        int $sessionid,
        string $sourcetype,
        string $eventtype,
        string $notes = '',
        bool $incidentflag = true,
        int $attemptid = 0
    ): array {
        global $DB, $USER;

        $params = self::validate_parameters(self::execute_parameters(), [
            'cmid' => $cmid,
            'sessionid' => $sessionid,
            'sourcetype' => $sourcetype,
            'eventtype' => $eventtype,
            'notes' => $notes,
            'incidentflag' => $incidentflag,
            'attemptid' => $attemptid,
        ]);

        [$course, $cm] = get_course_and_cm_from_cmid($params['cmid'], 'quiz');
        $context = \context_module::instance($cm->id);
        self::validate_context($context);

        if (!has_capability('mod/quiz:attempt', $context) && !has_capability('mod/quiz:preview', $context)) {
            throw new \required_capability_exception($context, 'mod/quiz:attempt', 'nopermissions', '');
        }

        // Release PHP session lock early so incident logging does not block exam polling.
        \core\session\manager::write_close();

        if (!in_array($params['sourcetype'], ['webcam', 'sidecam', 'screen', 'audio', 'focus', 'clipboard', 'translate'], true)) {
            throw new \invalid_parameter_exception(
                'Invalid sourcetype; expected webcam, sidecam, screen, audio, focus, clipboard, or translate.'
            );
        }

        $eventtype = (string) $params['eventtype'];
        if (
            !isset(session_manager::ALLOWED_INCIDENT_EVENTS[$eventtype]) ||
            !in_array($params['sourcetype'], session_manager::ALLOWED_INCIDENT_EVENTS[$eventtype]['sources'], true)
        ) {
            throw new \invalid_parameter_exception('Invalid eventtype for sourcetype.');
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

        $allowfallbackevent = ($params['sourcetype'] === 'screen' && $eventtype === 'mobile_fallback_active');
        if (
            !$session ||
            session_manager::is_session_expired($session) ||
            !in_array($session->status, [session_manager::STATUS_ACTIVE, session_manager::STATUS_PAUSED], true) ||
            (int) $session->consenttime <= 0 ||
            empty($session->attemptid) ||
            !session_manager::is_channel_enabled($cfg, $params['sourcetype'], $session, $allowfallbackevent)
        ) {
            throw new \moodle_exception('error_session_invalid', 'quizaccess_triview');
        }

        if ((int) $params['attemptid'] > 0 && (int) $params['attemptid'] !== (int) $session->attemptid) {
            throw new \moodle_exception('error_session_invalid', 'quizaccess_triview');
        }

        $now = time();
        if (!session_manager::sync_session_with_attempt($session, $now)) {
            throw new \moodle_exception('error_session_invalid', 'quizaccess_triview');
        }
        session_manager::touch_pc_presence($session, session_manager::PC_HEARTBEAT_TIMEOUT_SECONDS, false, $now);

        $result = session_manager::record_incident(
            $session,
            $params['sourcetype'],
            $eventtype,
            (bool) $params['incidentflag'],
            (string) $params['notes']
        );

        return [
            'incidentid' => (int) $result['capture']->id,
            'status' => (string) $result['status'],
        ];
    }

    /**
     * Defines the returned payload structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'incidentid' => new external_value(PARAM_INT, 'Logged incident capture ID'),
            'status' => new external_value(PARAM_ALPHA, 'Updated session status'),
        ]);
    }
}
