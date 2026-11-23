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

defined('MOODLE_INTERNAL') || die();

$functions = [
    'quizaccess_triview_create_session' => [
        'classname' => 'quizaccess_triview\external\create_session',
        'methodname' => 'execute',
        'description' => 'Creates or reuses a TriView proctoring session and generates a local SVG QR pairing code.',
        'type' => 'write',
        'ajax' => true,
        'loginrequired' => true,
        'readonlysession' => true,
    ],
    'quizaccess_triview_get_session_status' => [
        'classname' => 'quizaccess_triview\external\get_session_status',
        'methodname' => 'execute',
        'description' => 'Polls mobile pairing status, heartbeat freshness, and channel readiness.',
        'type' => 'write',
        'ajax' => true,
        'loginrequired' => true,
        'readonlysession' => true,
    ],
    'quizaccess_triview_upload_capture' => [
        'classname' => 'quizaccess_triview\external\upload_capture',
        'methodname' => 'execute',
        'description' => 'Receives and stores a client-compressed image capture or event-triggered audio clip.',
        'type' => 'write',
        'ajax' => true,
        'loginrequired' => true,
        'readonlysession' => true,
    ],
    'quizaccess_triview_log_incident' => [
        'classname' => 'quizaccess_triview\external\log_incident',
        'methodname' => 'execute',
        'description' => 'Logs a proctoring incident or source recovery event.',
        'type' => 'write',
        'ajax' => true,
        'loginrequired' => true,
        'readonlysession' => true,
    ],
    'quizaccess_triview_refresh_mobile_qr' => [
        'classname' => 'quizaccess_triview\external\refresh_mobile_qr',
        'methodname' => 'execute',
        'description' => 'Rotates mobile pairing token and returns a fresh QR code for active or paused sessions.',
        'type' => 'write',
        'ajax' => true,
        'loginrequired' => true,
        'readonlysession' => true,
    ],
    'quizaccess_triview_leave_attempt' => [
        'classname' => 'quizaccess_triview\external\leave_attempt',
        'methodname' => 'execute',
        'description' => 'Marks desktop exam or preflight presence as leaving so the mobile side camera deactivates until resumed.',
        'type' => 'write',
        'ajax' => true,
        'loginrequired' => true,
        'readonlysession' => true,
    ],
];
