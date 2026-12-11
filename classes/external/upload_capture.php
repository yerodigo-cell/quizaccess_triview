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
 * External API function quizaccess_triview_upload_capture.
 */
class upload_capture extends external_api {
    /**
     * Defines accepted input parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module ID of the quiz.'),
            'sessionid' => new external_value(PARAM_INT, 'TriView session ID.'),
            'sourcetype' => new external_value(PARAM_ALPHA, 'Capture source: webcam, screen, audio, or focus.'),
            'imagedata' => new external_value(
                PARAM_RAW,
                'Base64-encoded image (WebP/JPEG) or audio (WebM/MP4) data URI or payload.'
            ),
            'attemptid' => new external_value(PARAM_INT, 'Quiz attempt ID.', VALUE_DEFAULT, 0),
            'incidentflag' => new external_value(PARAM_INT, 'Incident flag (1 for incident, 0 otherwise).', VALUE_DEFAULT, 0),
            'notes' => new external_value(PARAM_TEXT, 'Optional diagnostic or event notes.', VALUE_DEFAULT, ''),
        ]);
    }

    /**
     * Validates and stores an image or audio capture from webcam, screen, or audio into Moodle File API.
     *
     * @param int $cmid Course module ID.
     * @param int $sessionid Session ID.
     * @param string $sourcetype Source type (webcam, screen, or audio).
     * @param string $imagedata Base64 media data URI or payload.
     * @param int $attemptid Quiz attempt ID.
     * @param int $incidentflag Incident flag (1 if incident, 0 otherwise).
     * @param string $notes Optional diagnostic notes.
     * @return array Capture and stored file IDs.
     */
    public static function execute(
        int $cmid,
        int $sessionid,
        string $sourcetype,
        string $imagedata,
        int $attemptid = 0,
        int $incidentflag = 0,
        string $notes = ''
    ): array {
        global $DB, $USER;

        $params = self::validate_parameters(self::execute_parameters(), [
            'cmid' => $cmid,
            'sessionid' => $sessionid,
            'sourcetype' => $sourcetype,
            'imagedata' => $imagedata,
            'attemptid' => $attemptid,
            'incidentflag' => $incidentflag,
            'notes' => $notes,
        ]);

        [$course, $cm] = get_course_and_cm_from_cmid($params['cmid'], 'quiz');
        $context = \context_module::instance($cm->id);
        self::validate_context($context);

        if (!has_capability('mod/quiz:attempt', $context) && !has_capability('mod/quiz:preview', $context)) {
            throw new \required_capability_exception($context, 'mod/quiz:attempt', 'nopermissions', '');
        }

        // Release PHP session lock early so capture uploads never stall concurrent exam requests.
        \core\session\manager::write_close();

        if (!in_array($params['sourcetype'], ['webcam', 'screen', 'audio', 'focus'], true)) {
            throw new \invalid_parameter_exception('Invalid sourcetype; expected webcam, screen, audio, or focus.');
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
            session_manager::is_session_expired($session) ||
            !in_array($session->status, [session_manager::STATUS_ACTIVE, session_manager::STATUS_PAUSED], true) ||
            (int) $session->consenttime <= 0 ||
            empty($session->attemptid) ||
            !session_manager::is_channel_enabled($cfg, $params['sourcetype'], $session)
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

        $cleannotes = trim((string) $params['notes']);
        if (\core_text::strlen($cleannotes) > session_manager::MAX_NOTES_LENGTH) {
            $cleannotes = \core_text::substr($cleannotes, 0, session_manager::MAX_NOTES_LENGTH);
        }
        $storednotes = $cleannotes !== '' ? $cleannotes : null;
        $flag = ($params['sourcetype'] === 'audio') ? 1 : (!empty($params['incidentflag']) ? 1 : 0);

        $estimatedbytes = max(1, (int) floor(strlen((string) $params['imagedata']) * 3 / 4));
        $limiterror = session_manager::check_capture_rate_and_quota(
            $session,
            $cfg,
            $params['sourcetype'],
            $flag === 1,
            false,
            $estimatedbytes
        );
        if ($limiterror === 'rate_limited') {
            throw new \moodle_exception('error_rate_limited', 'quizaccess_triview');
        }
        if ($limiterror === 'quota_exceeded') {
            throw new \moodle_exception('error_quota_exceeded', 'quizaccess_triview');
        }

        if ($params['sourcetype'] === 'audio') {
            $binary = session_manager::decode_audio_base64((string) $params['imagedata']);
            if ($binary === null || !session_manager::validate_audio_binary($binary)) {
                throw new \moodle_exception('error_invalid_audio', 'quizaccess_triview');
            }
        } else {
            $binary = session_manager::decode_webp_base64((string) $params['imagedata']);
            if ($binary === null || !session_manager::validate_image_binary($binary)) {
                throw new \moodle_exception('error_invalid_image', 'quizaccess_triview');
            }
        }

        $cap = session_manager::store_capture($session, $params['sourcetype'], $binary, $flag, $storednotes);

        return [
            'captureid' => (int) $cap->id,
            'fileid' => (int) $cap->fileid,
            'status' => 'ok',
        ];
    }

    /**
     * Defines the returned payload structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'captureid' => new external_value(PARAM_INT, 'Capture record ID'),
            'fileid' => new external_value(PARAM_INT, 'Stored Moodle file ID'),
            'status' => new external_value(PARAM_ALPHA, 'Processing status'),
        ]);
    }
}
