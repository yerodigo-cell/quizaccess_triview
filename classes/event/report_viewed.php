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
 * Event triggered when an authorized instructor or manager views the TriView proctoring evidence report.
 */
class report_viewed extends \core\event\base {
    /**
     * Initializes required event metadata.
     *
     * @return void
     */
    protected function init(): void {
        $this->data['crud'] = 'r';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
    }

    /**
     * Returns localized event name.
     *
     * @return string
     */
    public static function get_name(): string {
        return get_string('event_report_viewed', 'quizaccess_triview');
    }

    /**
     * Returns non-localized audit log description of the report view action.
     *
     * @return string
     */
    public function get_description(): string {
        $sessionid = !empty($this->other['sessionid']) ? (int) $this->other['sessionid'] : 0;
        if (!empty($this->relateduserid) && $sessionid > 0) {
            return "The user with id '{$this->userid}' viewed the TriView proctoring evidence report " .
                "for the user with id '{$this->relateduserid}' (session id '{$sessionid}') " .
                "in the quiz with course module id '{$this->contextinstanceid}'.";
        }
        if (!empty($this->relateduserid)) {
            return "The user with id '{$this->userid}' viewed the TriView proctoring evidence report " .
                "for the user with id '{$this->relateduserid}' " .
                "in the quiz with course module id '{$this->contextinstanceid}'.";
        }

        return "The user with id '{$this->userid}' viewed the TriView proctoring evidence report " .
            "for the quiz with course module id '{$this->contextinstanceid}'.";
    }

    /**
     * Returns URL associated with the viewed proctoring report.
     *
     * @return \moodle_url
     */
    public function get_url(): \moodle_url {
        $params = ['cmid' => (int) $this->contextinstanceid];
        if (!empty($this->relateduserid)) {
            $params['userid'] = (int) $this->relateduserid;
        }
        if (!empty($this->other['sessionid'])) {
            $params['sessionid'] = (int) $this->other['sessionid'];
        }
        return new \moodle_url('/mod/quiz/accessrule/triview/report.php', $params);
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
    }
}
