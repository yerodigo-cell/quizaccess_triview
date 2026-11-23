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
 * External API function quizaccess_triview_leave_attempt.
 */
class leave_attempt extends external_api {
    /**
     * Defines accepted input parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module ID of the quiz.'),
            'sessionid' => new external_value(PARAM_INT, 'TriView session ID.'),
            'immediate' => new external_value(
                PARAM_BOOL,
                'Immediately clear desktop presence on explicit exit or cancel.',
                VALUE_DEFAULT,
                false
            ),
        ]);
    }

    /**
     * Marks the student's desktop presence as leaving so the mobile side camera enters standby until resumed.
     *
     * @param int $cmid Course module ID of the quiz.
     * @param int $sessionid TriView session ID.
     * @param bool $immediate Whether to clear desktop presence immediately instead of applying reload grace.
     * @return array Status flag and updated pcactiveuntil timestamp.
     */
    public static function execute(int $cmid, int $sessionid, bool $immediate = false): array {
        global $DB, $USER;

        $params = self::validate_parameters(self::execute_parameters(), [
            'cmid' => $cmid,
            'sessionid' => $sessionid,
            'immediate' => $immediate,
        ]);

        [$course, $cm] = get_course_and_cm_from_cmid($params['cmid'], 'quiz');
        $context = \context_module::instance($cm->id);
        self::validate_context($context);

        if (!has_capability('mod/quiz:attempt', $context) && !has_capability('mod/quiz:preview', $context)) {
            throw new \required_capability_exception($context, 'mod/quiz:attempt', 'nopermissions', '');
        }

        // Release PHP session lock early so unload beacons never block the next page navigation.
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
            return [
                'ok' => false,
                'pcactiveuntil' => 0,
            ];
        }

        $now = time();
        session_manager::sync_session_with_attempt($session, $now);
        if (!session_manager::is_session_expired($session, $now)) {
            session_manager::mark_pc_leaving($session, (bool) $params['immediate'], $now);
        }

        return [
            'ok' => true,
            'pcactiveuntil' => (int) ($session->pcactiveuntil ?? 0),
        ];
    }

    /**
     * Defines the returned payload structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'ok' => new external_value(PARAM_BOOL, 'Whether the leave signal was processed'),
            'pcactiveuntil' => new external_value(PARAM_INT, 'Updated desktop presence expiration Unix timestamp'),
        ]);
    }
}
