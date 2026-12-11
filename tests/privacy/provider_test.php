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
 * Privacy API unit tests for quizaccess_triview.
 *
 * @package     quizaccess_triview
 * @copyright   2026 EduPlugins Studio
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_triview\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use quizaccess_triview\local\session_manager;

/**
 * Tests GDPR metadata, export, erasure, and mobileusers cleanup in quizaccess_triview\privacy\provider.
 *
 * @covers \quizaccess_triview\privacy\provider
 */
final class provider_test extends \core_privacy\tests\provider_testcase {
    /**
     * Generates a minimal valid 1x1 JPEG binary payload for capture storage tests.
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
     * Verifies all plugin tables and core_files subsystem link are declared in privacy metadata.
     */
    public function test_get_metadata(): void {
        $collection = new collection('quizaccess_triview');
        $collection = provider::get_metadata($collection);
        $items = $collection->get_collection();

        $names = array_map(static fn($item): string => $item->get_name(), $items);
        $this->assertContains('quizaccess_triview_ses', $names);
        $this->assertContains('quizaccess_triview_cap', $names);
        $this->assertContains('quizaccess_triview_cfg', $names);
        $this->assertContains('quizaccess_triview_tok', $names);
        $this->assertContains('core_files', $names);
    }

    /**
     * Verifies context discovery, userlist population, data export, and NULL cleanup of mobileusers on user erasure.
     */
    public function test_export_and_delete_data_for_user(): void {
        global $DB;

        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $student1 = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $student2 = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $context = \context_module::instance($quiz->cmid);

        $now = time();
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
            'mobilefallback' => 1,
            'mobileusers' => json_encode([(int) $student1->id]),
            'reqfocus' => 1,
            'reqclipboard' => 1,
            'reqantiscreenshot' => 1,
            'reqwatermark' => 1,
            'reqnotranslate' => 1,
            'retentiondays' => 30,
            'timemodified' => $now,
        ]);
        session_manager::clear_quiz_config_cache((int) $quiz->id);

        // Prime static cache before GDPR deletion to ensure scrub_mobile_users invalidates it.
        $cachedbefore = session_manager::get_quiz_config((int) $quiz->id);
        $this->assertTrue(session_manager::can_user_use_mobile_fallback($cachedbefore, (int) $student1->id));

        $res1 = session_manager::create_or_reuse_session((int) $quiz->id, (int) $student1->id, 0, true, true);
        $ses1 = $res1['session'];
        session_manager::add_grace_token((int) $ses1->id, (int) $student1->id, session_manager::hash_token(
            session_manager::generate_raw_token()
        ));
        session_manager::store_capture($ses1, 'webcam', $this->create_sample_jpeg(), 0, 'routine');

        $res2 = session_manager::create_or_reuse_session((int) $quiz->id, (int) $student2->id, 0, true, true);
        $ses2 = $res2['session'];

        // Context and userlist checks.
        $ctxlist1 = provider::get_contexts_for_userid((int) $student1->id);
        $this->assertContainsEquals($context->id, $ctxlist1->get_contextids());

        $userlist = new userlist($context, 'quizaccess_triview');
        provider::get_users_in_context($userlist);
        $this->assertEqualsCanonicalizing([(int) $student1->id, (int) $student2->id], $userlist->get_userids());

        // Export student1 data.
        $approved = new approved_contextlist($student1, 'quizaccess_triview', [$context->id]);
        provider::export_user_data($approved);
        $writer = writer::with_context($context);
        $this->assertTrue($writer->has_any_data());

        // Erase student1 data and verify mobileusers is reset to NULL and cache is invalidated.
        provider::delete_data_for_user($approved);

        $this->assertFalse($DB->record_exists('quizaccess_triview_ses', ['id' => (int) $ses1->id]));
        $this->assertFalse($DB->record_exists('quizaccess_triview_cap', ['sessionid' => (int) $ses1->id]));
        $this->assertFalse($DB->record_exists('quizaccess_triview_tok', ['sessionid' => (int) $ses1->id]));
        $this->assertTrue($DB->record_exists('quizaccess_triview_ses', ['id' => (int) $ses2->id]));

        $rawmobileusers = $DB->get_field('quizaccess_triview_cfg', 'mobileusers', ['quizid' => (int) $quiz->id]);
        $this->assertNull($rawmobileusers);

        $cachedafter = session_manager::get_quiz_config((int) $quiz->id);
        $this->assertFalse(session_manager::can_user_use_mobile_fallback($cachedafter, (int) $student1->id));

        // Erase remaining users via approved_userlist and full context wipe.
        $approvedusers = new approved_userlist($context, 'quizaccess_triview', [(int) $student2->id]);
        provider::delete_data_for_users($approvedusers);
        $this->assertFalse($DB->record_exists('quizaccess_triview_ses', ['quizid' => (int) $quiz->id]));

        session_manager::create_or_reuse_session((int) $quiz->id, (int) $student2->id, 0, true, true);
        provider::delete_data_for_all_users_in_context($context);
        $this->assertEquals(0, $DB->count_records('quizaccess_triview_ses', ['quizid' => (int) $quiz->id]));
    }
}
