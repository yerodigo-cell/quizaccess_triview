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

/**
 * Executes upgrade steps between quizaccess_triview plugin versions.
 *
 * @param int $oldversion Previously installed plugin version number.
 * @return bool True on success.
 */
function xmldb_quizaccess_triview_upgrade($oldversion) {
    global $DB;

    $dbman = $DB->get_manager();

    if ($oldversion < 2026111711) {
        $table = new xmldb_table('quizaccess_triview_cfg');

        $reqaudiofield = new xmldb_field('reqaudio', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'reqscreen');
        if (!$dbman->field_exists($table, $reqaudiofield)) {
            $dbman->add_field($table, $reqaudiofield);
        }

        $sensitivityfield = new xmldb_field(
            'audiosensitivity',
            XMLDB_TYPE_CHAR,
            '10',
            null,
            XMLDB_NOTNULL,
            null,
            'medium',
            'reqaudio'
        );
        if (!$dbman->field_exists($table, $sensitivityfield)) {
            $dbman->add_field($table, $sensitivityfield);
        }

        upgrade_plugin_savepoint(true, 2026111711, 'quizaccess', 'triview');
    }

    if ($oldversion < 2026111721) {
        $table = new xmldb_table('quizaccess_triview_cfg');

        $reqfocusfield = new xmldb_field('reqfocus', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '1', 'strictmonitor');
        if (!$dbman->field_exists($table, $reqfocusfield)) {
            $dbman->add_field($table, $reqfocusfield);
        }

        upgrade_plugin_savepoint(true, 2026111721, 'quizaccess', 'triview');
    }

    if ($oldversion < 2026111723) {
        $table = new xmldb_table('quizaccess_triview_cfg');

        $reqclipboardfield = new xmldb_field(
            'reqclipboard',
            XMLDB_TYPE_INTEGER,
            '1',
            null,
            XMLDB_NOTNULL,
            null,
            '1',
            'reqfocus'
        );
        if (!$dbman->field_exists($table, $reqclipboardfield)) {
            $dbman->add_field($table, $reqclipboardfield);
        }

        upgrade_plugin_savepoint(true, 2026111723, 'quizaccess', 'triview');
    }

    if ($oldversion < 2026111729) {
        $table = new xmldb_table('quizaccess_triview_cfg');

        $mobilefallbackfield = new xmldb_field(
            'mobilefallback',
            XMLDB_TYPE_INTEGER,
            '1',
            null,
            XMLDB_NOTNULL,
            null,
            '0',
            'strictmonitor'
        );
        if (!$dbman->field_exists($table, $mobilefallbackfield)) {
            $dbman->add_field($table, $mobilefallbackfield);
        }

        $mobileusersfield = new xmldb_field(
            'mobileusers',
            XMLDB_TYPE_TEXT,
            null,
            null,
            null,
            null,
            null,
            'mobilefallback'
        );
        if (!$dbman->field_exists($table, $mobileusersfield)) {
            $dbman->add_field($table, $mobileusersfield);
        }

        $sestable = new xmldb_table('quizaccess_triview_ses');
        $isfallbackmobilefield = new xmldb_field(
            'isfallbackmobile',
            XMLDB_TYPE_INTEGER,
            '1',
            null,
            XMLDB_NOTNULL,
            null,
            '0',
            'mobilepaired'
        );
        if (!$dbman->field_exists($sestable, $isfallbackmobilefield)) {
            $dbman->add_field($sestable, $isfallbackmobilefield);
        }

        upgrade_plugin_savepoint(true, 2026111729, 'quizaccess', 'triview');
    }

    if ($oldversion < 2026111900) {
        $table = new xmldb_table('quizaccess_triview_cfg');

        $reqnotranslatefield = new xmldb_field(
            'reqnotranslate',
            XMLDB_TYPE_INTEGER,
            '1',
            null,
            XMLDB_NOTNULL,
            null,
            '1',
            'reqclipboard'
        );
        if (!$dbman->field_exists($table, $reqnotranslatefield)) {
            $dbman->add_field($table, $reqnotranslatefield);
        }

        upgrade_plugin_savepoint(true, 2026111900, 'quizaccess', 'triview');
    }

    if ($oldversion < 2026112100) {
        $table = new xmldb_table('quizaccess_triview_tok');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('sessionid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('tokenhash', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timeexpires', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');

        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('sessionid', XMLDB_KEY_FOREIGN, ['sessionid'], 'quizaccess_triview_ses', ['id']);
        $table->add_key('userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
        $table->add_key('tokenhash', XMLDB_KEY_UNIQUE, ['tokenhash']);

        $table->add_index('session_expires', XMLDB_INDEX_NOTUNIQUE, ['sessionid', 'timeexpires']);
        $table->add_index('timeexpires', XMLDB_INDEX_NOTUNIQUE, ['timeexpires']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        $prefprefix = $DB->sql_like_escape('quizaccess_triview_tok_') . '%';
        $DB->delete_records_select(
            'user_preferences',
            $DB->sql_like('name', ':prefix', true, true, false),
            ['prefix' => $prefprefix]
        );

        upgrade_plugin_savepoint(true, 2026112100, 'quizaccess', 'triview');
    }

    if ($oldversion < 2026112200) {
        $table = new xmldb_table('quizaccess_triview_ses');
        $pcactiveuntilfield = new xmldb_field(
            'pcactiveuntil',
            XMLDB_TYPE_INTEGER,
            '10',
            null,
            XMLDB_NOTNULL,
            null,
            '0',
            'lastheartbeat'
        );
        if (!$dbman->field_exists($table, $pcactiveuntilfield)) {
            $dbman->add_field($table, $pcactiveuntilfield);
        }

        upgrade_plugin_savepoint(true, 2026112200, 'quizaccess', 'triview');
    }

    if ($oldversion < 2026112300) {
        $table = new xmldb_table('quizaccess_triview_cfg');

        $reqantiscreenshotfield = new xmldb_field(
            'reqantiscreenshot',
            XMLDB_TYPE_INTEGER,
            '1',
            null,
            XMLDB_NOTNULL,
            null,
            '1',
            'reqclipboard'
        );
        if (!$dbman->field_exists($table, $reqantiscreenshotfield)) {
            $dbman->add_field($table, $reqantiscreenshotfield);
        }

        $reqwatermarkfield = new xmldb_field(
            'reqwatermark',
            XMLDB_TYPE_INTEGER,
            '1',
            null,
            XMLDB_NOTNULL,
            null,
            '1',
            'reqantiscreenshot'
        );
        if (!$dbman->field_exists($table, $reqwatermarkfield)) {
            $dbman->add_field($table, $reqwatermarkfield);
        }

        upgrade_plugin_savepoint(true, 2026112300, 'quizaccess', 'triview');
    }

    return true;
}
