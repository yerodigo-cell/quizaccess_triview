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

namespace quizaccess_triview\event;

/**
 * Event triggered when one or more proctoring sessions and their stored evidence files are permanently deleted.
 */
class sessions_deleted extends \core\event\base {
    /**
     * Initializes required event metadata.
     *
     * @return void
     */
    protected function init(): void {
        $this->data['crud'] = 'd';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
    }

    /**
     * Returns localized event name.
     *
     * @return string
     */
    public static function get_name(): string {
        return get_string('event_sessions_deleted', 'quizaccess_triview');
    }

    /**
     * Returns non-localized audit log description of the deletion action.
     *
     * @return string
     */
    public function get_description(): string {
        $count = isset($this->other['deletedcount']) ? (int) $this->other['deletedcount'] : 0;
        $scope = isset($this->other['scope']) ? (string) $this->other['scope'] : 'selected';
        if (!empty($this->relateduserid)) {
            return "The user with id '{$this->userid}' permanently deleted {$count} TriView proctoring session(s) " .
                "(scope: '{$scope}') belonging to the user with id '{$this->relateduserid}' " .
                "in the quiz with course module id '{$this->contextinstanceid}'.";
        }

        return "The user with id '{$this->userid}' permanently deleted {$count} TriView proctoring session(s) " .
            "(scope: '{$scope}') in the quiz with course module id '{$this->contextinstanceid}'.";
    }

    /**
     * Returns URL to the quiz TriView proctoring report.
     *
     * @return \moodle_url
     */
    public function get_url(): \moodle_url {
        return new \moodle_url('/mod/quiz/accessrule/triview/report.php', [
            'cmid' => (int) $this->contextinstanceid,
        ]);
    }

    /**
     * Validates event context and custom payload fields.
     *
     * @return void
     */
    protected function validate_data(): void {
        parent::validate_data();

        if ($this->contextlevel !== CONTEXT_MODULE) {
            throw new \coding_exception('Context level must be CONTEXT_MODULE.');
        }
        if (!isset($this->other['quizid'])) {
            throw new \coding_exception('The \'quizid\' value must be set in other.');
        }
        if (!isset($this->other['deletedcount'])) {
            throw new \coding_exception('The \'deletedcount\' value must be set in other.');
        }
    }
}
