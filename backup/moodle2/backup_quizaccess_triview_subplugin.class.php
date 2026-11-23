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

require_once($CFG->dirroot . '/mod/quiz/backup/moodle2/backup_mod_quiz_access_subplugin.class.php');

/**
 * Defines backup structure for TriView Proctor quiz settings, sessions, captures, and stored media files.
 */
class backup_quizaccess_triview_subplugin extends backup_mod_quiz_access_subplugin {
    /**
     * Defines the XML structure and data sources for backing up quizaccess_triview within a quiz.
     *
     * @return backup_subplugin_element
     */
    protected function define_quiz_subplugin_structure() {
        parent::define_quiz_subplugin_structure();

        $userinfo = $this->get_setting_value('userinfo');

        $subplugin = $this->get_subplugin_element();
        $subpluginwrapper = new backup_nested_element($this->get_recommended_name());
        $subplugin->add_child($subpluginwrapper);

        // Always back up per-quiz TriView Proctor configuration; omit authorized user IDs when userinfo is excluded.
        $cfgfields = [
            'enabled',
            'reqwebcam',
            'reqsidecam',
            'reqscreen',
            'reqaudio',
            'audiosensitivity',
            'shotinterval',
            'strictmonitor',
            'mobilefallback',
        ];
        if ($userinfo) {
            $cfgfields[] = 'mobileusers';
        }
        $cfgfields = array_merge($cfgfields, [
            'reqfocus',
            'reqclipboard',
            'reqantiscreenshot',
            'reqwatermark',
            'reqnotranslate',
            'retentiondays',
            'timemodified',
        ]);
        $config = new backup_nested_element('quizaccess_triview_cfg', ['id'], $cfgfields);
        $subpluginwrapper->add_child($config);
        $config->set_source_table('quizaccess_triview_cfg', ['quizid' => backup::VAR_ACTIVITYID]);

        // Back up sessions, capture metadata/incidents, and stored media files only when userinfo is included.
        if ($userinfo) {
            $sessions = new backup_nested_element('sessions');
            $session = new backup_nested_element('quizaccess_triview_ses', ['id'], [
                'attemptid',
                'userid',
                'tokenexpires',
                'mobilepaired',
                'isfallbackmobile',
                'lastheartbeat',
                'status',
                'consenttime',
                'timecreated',
                'timemodified',
            ]);

            $captures = new backup_nested_element('captures');
            $capture = new backup_nested_element('quizaccess_triview_cap', ['id'], [
                'sessionid',
                'attemptid',
                'userid',
                'sourcetype',
                'fileid',
                'incidentflag',
                'notes',
                'timecreated',
                'filepath',
                'filename',
            ]);

            $subpluginwrapper->add_child($sessions);
            $sessions->add_child($session);
            $session->add_child($captures);
            $captures->add_child($capture);

            $session->set_source_table('quizaccess_triview_ses', ['quizid' => backup::VAR_ACTIVITYID]);
            $capture->set_source_sql(
                "SELECT c.id, c.sessionid, c.attemptid, c.userid, c.sourcetype,
                        c.fileid, c.incidentflag, c.notes, c.timecreated,
                        f.filepath, f.filename
                   FROM {quizaccess_triview_cap} c
              LEFT JOIN {files} f ON f.id = c.fileid
                  WHERE c.sessionid = :sessionid",
                ['sessionid' => backup::VAR_PARENTID]
            );

            $session->annotate_ids('user', 'userid');
            $capture->annotate_ids('user', 'userid');
            $session->annotate_files('quizaccess_triview', 'captures', 'id');
        }

        return $subplugin;
    }
}
