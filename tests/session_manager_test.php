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
 * Core security, quota, event, group isolation, and retention task tests for quizaccess_triview.
 *
 * @package     quizaccess_triview
 * @copyright   2026 EduPlugins Studio
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_triview;

use quizaccess_triview\event\report_viewed;
use quizaccess_triview\event\sessions_deleted;
use quizaccess_triview\local\session_manager;
use quizaccess_triview\task\purge_captures_task;

/**
 * Verifies session management, channel enforcement, quotas, audit events, group SQL, and scheduled purging.
 *
 * @covers \quizaccess_triview\local\session_manager
 * @covers \quizaccess_triview\task\purge_captures_task
 * @covers \quizaccess_triview\event\report_viewed
 * @covers \quizaccess_triview\event\sessions_deleted
 */
final class session_manager_test extends \advanced_testcase {
    /**
     * Generates a valid minimal 2x2 JPEG binary string.
     *
     * @return string Raw JPEG binary bytes.
     */
    private function create_sample_jpeg(): string {
        $im = imagecreatetruecolor(2, 2);
        ob_start();
        imagejpeg($im, null, 80);
        $bytes = (string) ob_get_clean();
        imagedestroy($im);
        return $bytes;
    }

    /**
     * Verifies 256-bit token hashing, channel enablement rules, and mobile fallback screen exemption.
     */
    public function test_tokens_and_channel_validation(): void {
        $this->resetAfterTest();

        $raw = session_manager::generate_raw_token();
        $this->assertTrue(session_manager::is_valid_token_format($raw));
        $this->assertSame(64, strlen(session_manager::hash_token($raw)));
        $this->assertNotSame($raw, session_manager::hash_token($raw));

        $cfg = (object) [
            'enabled' => 1,
            'reqwebcam' => 1,
            'reqsidecam' => 0,
            'reqscreen' => 1,
            'reqaudio' => 0,
            'reqfocus' => 1,
            'reqclipboard' => 1,
            'reqnotranslate' => 0,
        ];
        $normalsession = (object) ['isfallbackmobile' => 0];
        $fallbacksession = (object) ['isfallbackmobile' => 1];

        $this->assertTrue(session_manager::is_channel_enabled($cfg, 'webcam', $normalsession));
        $this->assertFalse(session_manager::is_channel_enabled($cfg, 'sidecam', $normalsession));
        $this->assertFalse(session_manager::is_channel_enabled($cfg, 'audio', $normalsession));
        $this->assertFalse(session_manager::is_channel_enabled($cfg, 'translate', $normalsession));
        $this->assertTrue(session_manager::is_channel_enabled($cfg, 'screen', $normalsession));
        $this->assertFalse(session_manager::is_channel_enabled($cfg, 'screen', $fallbacksession));
        $this->assertTrue(session_manager::is_channel_enabled($cfg, 'screen', $fallbacksession, true));
    }

    /**
     * Verifies cumulative byte storage quotas and per-minute incident capture throttling.
     */
    public function test_storage_quotas_and_incident_rate_limits(): void {
        global $DB;

        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);

        $res = session_manager::create_or_reuse_session((int) $quiz->id, (int) $student->id, 0, true, true);
        $session = $res['session'];
        $session->status = session_manager::STATUS_ACTIVE;
        $DB->update_record('quizaccess_triview_ses', $session);

        $cfg = session_manager::get_quiz_config((int) $quiz->id);
        $cfg->enabled = 1;

        // Oversized binary above 200 KiB must be rejected by image format validator.
        $oversized = $this->create_sample_jpeg() . str_repeat('A', session_manager::MAX_IMAGE_BYTES);
        $this->assertFalse(session_manager::validate_image_binary($oversized));

        // Incoming byte request exceeding MAX_SESSION_STORAGE_BYTES must return quota_exceeded.
        $quotaerr = session_manager::check_capture_rate_and_quota(
            $session,
            $cfg,
            'webcam',
            false,
            false,
            session_manager::MAX_SESSION_STORAGE_BYTES + 1
        );
        $this->assertSame('quota_exceeded', $quotaerr);

        // Exceeding MAX_INCIDENT_CAPTURES_PER_MINUTE across angles must return rate_limited.
        $jpeg = $this->create_sample_jpeg();
        $angles = ['webcam', 'screen', 'focus'];
        for ($i = 0; $i < session_manager::MAX_INCIDENT_CAPTURES_PER_MINUTE; $i++) {
            session_manager::store_capture($session, $angles[$i % 3], $jpeg, 1, 'focus_lost: test');
        }
        $rateerr = session_manager::check_capture_rate_and_quota($session, $cfg, 'webcam', true, false, strlen($jpeg));
        $this->assertSame('rate_limited', $rateerr);
    }

    /**
     * Verifies server-side sidecam disconnect logging, audit event emission, and SEPARATEGROUPS EXISTS SQL isolation.
     */
    public function test_server_events_audit_logs_and_group_isolation(): void {
        global $DB;

        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course(['groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        $manager = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $student1 = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $student2 = $this->getDataGenerator()->create_and_enrol($course, 'student');

        $group1 = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $group2 = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        groups_add_member($group1->id, $teacher->id);
        groups_add_member($group1->id, $student1->id);
        groups_add_member($group2->id, $student2->id);

        $quiz = $this->getDataGenerator()->create_module('quiz', [
            'course' => $course->id,
            'groupmode' => SEPARATEGROUPS,
        ]);
        $cm = get_coursemodule_from_instance('quiz', $quiz->id, $course->id, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);

        // Non-editing teacher lacks moodle/site:accessallgroups by default in SEPARATEGROUPS.
        $this->assertTrue(session_manager::can_viewer_access_user($course, $cm, $context, (int) $student1->id, (int) $teacher->id));
        $this->assertFalse(
            session_manager::can_viewer_access_user($course, $cm, $context, (int) $student2->id, (int) $teacher->id)
        );

        [$existsql, $existparams] = session_manager::get_accessible_group_filter_sql(
            $course,
            $cm,
            $context,
            's.userid',
            'tgrp',
            (int) $teacher->id
        );
        $this->assertStringContainsString('EXISTS', $existsql);
        $this->assertNotEmpty($existparams);

        // Server-side sidecam disconnect and restoration events.
        $res = session_manager::create_or_reuse_session((int) $quiz->id, (int) $student1->id, 999, true, true);
        $session = $res['session'];
        $session->attemptid = 999;
        $session->status = session_manager::STATUS_PAUSED;
        $DB->update_record('quizaccess_triview_ses', $session);

        $this->assertTrue(session_manager::record_server_sidecam_event($session, 'mobile_disconnected', 'Lost', 0));
        $this->assertTrue(session_manager::has_open_sidecam_incident((int) $session->id));
        $this->assertFalse(session_manager::record_server_sidecam_event($session, 'heartbeat_lost', 'Duplicate', 0));
        $this->assertTrue(session_manager::record_server_sidecam_event($session, 'source_restored', 'Restored', 0));
        $this->assertFalse(session_manager::has_open_sidecam_incident((int) $session->id));

        // Audit events on view and deletion.
        $this->setUser($manager);
        $sink = $this->redirectEvents();

        $viewev = report_viewed::create([
            'context' => $context,
            'relateduserid' => (int) $student1->id,
            'other' => ['quizid' => (int) $quiz->id, 'sessionid' => (int) $session->id],
        ]);
        $viewev->trigger();

        session_manager::delete_session((int) $session->id, $context);
        $events = $sink->get_events();
        $sink->close();

        $eventclasses = array_map('get_class', $events);
        $this->assertContains(report_viewed::class, $eventclasses);
        $this->assertContains(sessions_deleted::class, $eventclasses);
    }

    /**
     * Verifies purge_captures_task purges closed expired sessions while preserving still-open attempt captures.
     */
    public function test_purge_captures_preserves_open_attempts(): void {
        global $DB;

        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $student1 = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $student2 = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);

        $now = time();
        $twodaysago = $now - (2 * DAYSECS);

        $DB->insert_record('quizaccess_triview_cfg', (object) [
            'quizid' => (int) $quiz->id,
            'enabled' => 1,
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
            'reqantiscreenshot' => 1,
            'reqwatermark' => 1,
            'reqnotranslate' => 1,
            'retentiondays' => 1,
            'timemodified' => $now,
        ]);

        // Session 1: active multi-day open attempt whose initial pair_test capture is >24h old.
        $resopen = session_manager::create_or_reuse_session((int) $quiz->id, (int) $student1->id, 0, true, true);
        $sesopen = $resopen['session'];
        $sesopen->status = session_manager::STATUS_ACTIVE;
        $sesopen->tokenexpires = $now + DAYSECS;
        $DB->update_record('quizaccess_triview_ses', $sesopen);

        $capopen = session_manager::store_capture($sesopen, 'sidecam', $this->create_sample_jpeg(), 0, 'pair_test');
        $DB->set_field('quizaccess_triview_cap', 'timecreated', $twodaysago, ['id' => (int) $capopen->id]);

        // Session 2: finished attempt whose capture is >24h old.
        $resfin = session_manager::create_or_reuse_session((int) $quiz->id, (int) $student2->id, 0, true, true);
        $sesfin = $resfin['session'];
        $sesfin->status = session_manager::STATUS_FINISHED;
        $sesfin->timemodified = $twodaysago;
        $DB->update_record('quizaccess_triview_ses', $sesfin);

        $capfin = session_manager::store_capture($sesfin, 'sidecam', $this->create_sample_jpeg(), 0, 'pair_test');
        $DB->set_field('quizaccess_triview_cap', 'timecreated', $twodaysago, ['id' => (int) $capfin->id]);

        ob_start();
        $task = new purge_captures_task();
        $task->execute();
        ob_end_clean();

        // Active open session capture must survive; finished session capture must be purged.
        $this->assertTrue($DB->record_exists('quizaccess_triview_cap', ['id' => (int) $capopen->id]));
        $this->assertTrue(session_manager::has_sidecam_image_capture((int) $sesopen->id));
        $this->assertFalse($DB->record_exists('quizaccess_triview_cap', ['id' => (int) $capfin->id]));
    }
}
