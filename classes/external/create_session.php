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
 * External API function quizaccess_triview_create_session.
 */
class create_session extends external_api {
    /**
     * Defines accepted input parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module ID of the quiz.'),
            'attemptid' => new external_value(PARAM_INT, 'Quiz attempt ID if resuming, 0 for new attempt.', VALUE_DEFAULT, 0),
            'consentaccepted' => new external_value(
                PARAM_BOOL,
                'Whether the student accepted privacy consent.',
                VALUE_DEFAULT,
                false
            ),
            'forcerefresh' => new external_value(
                PARAM_BOOL,
                'Force generating a fresh pairing token and QR code.',
                VALUE_DEFAULT,
                false
            ),
            'sessionid' => new external_value(
                PARAM_INT,
                'Existing TriView session ID to sync when not forcing a refresh.',
                VALUE_DEFAULT,
                0
            ),
            'isfallbackmobile' => new external_value(
                PARAM_BOOL,
                'Whether session is using authorized mobile fallback without screen capture.',
                VALUE_DEFAULT,
                false
            ),
            'revokeexisting' => new external_value(
                PARAM_BOOL,
                'Immediately revoke prior mobile tokens when forcing a refresh.',
                VALUE_DEFAULT,
                false
            ),
        ]);
    }

    /**
     * Creates or reuses the user's proctoring session and returns SVG QR metadata.
     *
     * @param int $cmid Course module ID of the quiz.
     * @param int $attemptid Existing attempt ID or 0.
     * @param bool $consentaccepted Consent toggle state.
     * @param bool $forcerefresh Force rotating the pairing token.
     * @param int $sessionid Existing session ID to reuse when not refreshing.
     * @param bool $isfallbackmobile Whether authorized mobile contingency is active.
     * @param bool $revokeexisting Immediately revoke previous mobile tokens instead of keeping a grace window.
     * @return array Session details and local SVG QR markup when token is available.
     */
    public static function execute(
        int $cmid,
        int $attemptid = 0,
        bool $consentaccepted = false,
        bool $forcerefresh = false,
        int $sessionid = 0,
        bool $isfallbackmobile = false,
        bool $revokeexisting = false
    ): array {
        global $CFG, $DB, $SESSION, $USER;

        $params = self::validate_parameters(self::execute_parameters(), [
            'cmid' => $cmid,
            'attemptid' => $attemptid,
            'consentaccepted' => $consentaccepted,
            'forcerefresh' => $forcerefresh,
            'sessionid' => $sessionid,
            'isfallbackmobile' => $isfallbackmobile,
            'revokeexisting' => $revokeexisting,
        ]);

        [$course, $cm] = get_course_and_cm_from_cmid($params['cmid'], 'quiz');
        $context = \context_module::instance($cm->id);
        self::validate_context($context);

        if (!has_capability('mod/quiz:attempt', $context) && !has_capability('mod/quiz:preview', $context)) {
            throw new \required_capability_exception($context, 'mod/quiz:attempt', 'nopermissions', '');
        }

        // Snapshot any cached tokens before closing the PHP session lock for concurrent requests.
        $savedtokens = (!empty($SESSION->quizaccess_triview_tokens) && is_array($SESSION->quizaccess_triview_tokens))
            ? $SESSION->quizaccess_triview_tokens
            : [];
        \core\session\manager::write_close();

        $cfg = session_manager::get_quiz_config((int) $cm->instance);
        if (empty($cfg->enabled)) {
            throw new \moodle_exception('error_session_invalid', 'quizaccess_triview');
        }

        $targetattemptid = (int) $params['attemptid'];
        if ($targetattemptid > 0) {
            $attempt = $DB->get_record('quiz_attempts', [
                'id' => $targetattemptid,
                'quiz' => (int) $cm->instance,
                'userid' => (int) $USER->id,
            ], 'id, state', MUST_EXIST);
            if ($attempt->state !== 'inprogress') {
                throw new \moodle_exception('error_session_invalid', 'quizaccess_triview');
            }
        } else if (!has_capability('mod/quiz:preview', $context)) {
            require_once($CFG->dirroot . '/mod/quiz/locallib.php');
            $quizobj = \mod_quiz\quiz_settings::create_for_cmid((int) $cm->id, (int) $USER->id);
            $attemptsallowed = (int) $quizobj->get_num_attempts_allowed();
            if ($attemptsallowed > 0) {
                $finishedattempts = quiz_get_user_attempts((int) $cm->instance, (int) $USER->id, 'finished', true);
                if (count($finishedattempts) >= $attemptsallowed) {
                    throw new \moodle_exception('nomoreattempts', 'quiz');
                }
            }
        }

        $willrotateorcreate = !empty($params['forcerefresh']);
        if (!$willrotateorcreate) {
            $reusable = null;
            if ((int) $params['sessionid'] > 0) {
                $cand = $DB->get_record('quizaccess_triview_ses', [
                    'id' => (int) $params['sessionid'],
                    'quizid' => (int) $cm->instance,
                    'userid' => (int) $USER->id,
                ]);
                if ($cand && !session_manager::is_session_expired($cand)) {
                    $reusable = $cand;
                }
            }
            if (!$reusable) {
                $reusable = session_manager::find_reusable_session((int) $cm->instance, (int) $USER->id, $targetattemptid);
            }
            $willrotateorcreate = ($reusable === null);
        }
        if (
            $willrotateorcreate &&
            !session_manager::consume_rate_limit('create_ses_' . (int) $USER->id . '_' . (int) $cm->instance, 20, 600)
        ) {
            throw new \moodle_exception('error_rate_limited', 'quizaccess_triview');
        }

        $result = session_manager::create_or_reuse_session(
            (int) $cm->instance,
            (int) $USER->id,
            $targetattemptid,
            (bool) $params['consentaccepted'],
            (bool) $params['forcerefresh'],
            (int) $params['sessionid'],
            (bool) $params['isfallbackmobile'],
            (bool) $params['revokeexisting']
        );

        $session = $result['session'];
        $rawtoken = $result['rawtoken'];

        if ($rawtoken === null && !empty($savedtokens[$session->id])) {
            $candidate = (string) $savedtokens[$session->id];
            if (session_manager::hash_token($candidate) === $session->tokenhash) {
                $rawtoken = $candidate;
            }
        }

        $mobileurl = '';
        $qrsvg = '';
        if ($rawtoken !== null && !empty($cfg->reqsidecam)) {
            $mobileurl = session_manager::build_mobile_url($rawtoken);
            $qrsvg = qr_generator::generate_svg($mobileurl);
        }

        return [
            'sessionid' => (int) $session->id,
            'status' => (string) $session->status,
            'consentaccepted' => (int) $session->consenttime > 0,
            'mobilepaired' => (int) $session->mobilepaired === 1,
            'isfallbackmobile' => !empty($session->isfallbackmobile),
            'heartbeatfresh' => session_manager::is_heartbeat_fresh($session),
            'tokenexpires' => (int) $session->tokenexpires,
            'qrsvg' => $qrsvg,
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
            'consentaccepted' => new external_value(PARAM_BOOL, 'Whether privacy consent was accepted'),
            'mobilepaired' => new external_value(PARAM_BOOL, 'Whether mobile side camera completed test capture'),
            'isfallbackmobile' => new external_value(
                PARAM_BOOL,
                'Whether mobile fallback mode is active for this session',
                VALUE_OPTIONAL
            ),
            'heartbeatfresh' => new external_value(PARAM_BOOL, 'Whether mobile heartbeat is within tolerance'),
            'tokenexpires' => new external_value(PARAM_INT, 'Token expiration Unix timestamp'),
            'qrsvg' => new external_value(PARAM_RAW, 'Inline SVG QR code markup (empty if reused without rotation)'),
            'mobileurl' => new external_value(PARAM_RAW, 'Mobile pairing URL (empty if reused without rotation)'),
        ]);
    }
}
