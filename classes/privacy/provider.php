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

namespace quizaccess_triview\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use quizaccess_triview\local\session_manager;

/**
 * Declares, exports, and deletes personal proctoring sessions, capture metadata, images, and event-triggered audio clips.
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    /**
     * Returns metadata about personal data stored by quizaccess_triview.
     *
     * @param collection $collection Metadata collection.
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table(
            'quizaccess_triview_ses',
            [
                'attemptid' => 'privacy:metadata:quizaccess_triview_ses:attemptid',
                'consenttime' => 'privacy:metadata:quizaccess_triview_ses:consenttime',
                'isfallbackmobile' => 'privacy:metadata:quizaccess_triview_ses:isfallbackmobile',
                'lastheartbeat' => 'privacy:metadata:quizaccess_triview_ses:lastheartbeat',
                'mobilepaired' => 'privacy:metadata:quizaccess_triview_ses:mobilepaired',
                'pcactiveuntil' => 'privacy:metadata:quizaccess_triview_ses:pcactiveuntil',
                'quizid' => 'privacy:metadata:quizaccess_triview_ses:quizid',
                'status' => 'privacy:metadata:quizaccess_triview_ses:status',
                'timecreated' => 'privacy:metadata:quizaccess_triview_ses:timecreated',
                'timemodified' => 'privacy:metadata:quizaccess_triview_ses:timemodified',
                'tokenexpires' => 'privacy:metadata:quizaccess_triview_ses:tokenexpires',
                'tokenhash' => 'privacy:metadata:quizaccess_triview_ses:tokenhash',
                'userid' => 'privacy:metadata:quizaccess_triview_ses:userid',
            ],
            'privacy:metadata:quizaccess_triview_ses'
        );

        $collection->add_database_table(
            'quizaccess_triview_cap',
            [
                'attemptid' => 'privacy:metadata:quizaccess_triview_cap:attemptid',
                'fileid' => 'privacy:metadata:quizaccess_triview_cap:fileid',
                'incidentflag' => 'privacy:metadata:quizaccess_triview_cap:incidentflag',
                'notes' => 'privacy:metadata:quizaccess_triview_cap:notes',
                'sessionid' => 'privacy:metadata:quizaccess_triview_cap:sessionid',
                'sourcetype' => 'privacy:metadata:quizaccess_triview_cap:sourcetype',
                'timecreated' => 'privacy:metadata:quizaccess_triview_cap:timecreated',
                'userid' => 'privacy:metadata:quizaccess_triview_cap:userid',
            ],
            'privacy:metadata:quizaccess_triview_cap'
        );

        $collection->add_database_table(
            'quizaccess_triview_cfg',
            [
                'mobileusers' => 'privacy:metadata:quizaccess_triview_cfg:mobileusers',
                'quizid' => 'privacy:metadata:quizaccess_triview_cfg:quizid',
                'timemodified' => 'privacy:metadata:quizaccess_triview_cfg:timemodified',
            ],
            'privacy:metadata:quizaccess_triview_cfg'
        );

        $collection->add_database_table(
            'quizaccess_triview_tok',
            [
                'sessionid' => 'privacy:metadata:quizaccess_triview_tok:sessionid',
                'userid' => 'privacy:metadata:quizaccess_triview_tok:userid',
                'tokenhash' => 'privacy:metadata:quizaccess_triview_tok:tokenhash',
                'timecreated' => 'privacy:metadata:quizaccess_triview_tok:timecreated',
                'timeexpires' => 'privacy:metadata:quizaccess_triview_tok:timeexpires',
            ],
            'privacy:metadata:quizaccess_triview_tok'
        );

        $collection->add_subsystem_link('core_files', [], 'privacy:metadata:core_files');

        return $collection;
    }

    /**
     * Returns module contexts that contain proctoring records for the specified user.
     *
     * @param int $userid User ID.
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        global $DB;

        $contextlist = new contextlist();

        $sql = "SELECT DISTINCT ctx.id
                  FROM {context} ctx
                  JOIN {course_modules} cm ON cm.id = ctx.instanceid AND ctx.contextlevel = :contextlevel
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                  JOIN {quizaccess_triview_ses} s ON s.quizid = cm.instance
                 WHERE s.userid = :userid1
                    OR EXISTS (
                        SELECT 1
                          FROM {quizaccess_triview_cap} c
                         WHERE c.sessionid = s.id
                           AND c.userid = :userid2
                    )";

        $contextlist->add_from_sql($sql, [
            'contextlevel' => CONTEXT_MODULE,
            'modname' => 'quiz',
            'userid1' => $userid,
            'userid2' => $userid,
        ]);

        $cfgrecords = $DB->get_records_select(
            'quizaccess_triview_cfg',
            $DB->sql_isnotempty('quizaccess_triview_cfg', 'mobileusers', true, true),
            [],
            '',
            'id, quizid, mobileusers'
        );
        $cfgquizids = [];
        foreach ($cfgrecords as $cfg) {
            if (in_array($userid, session_manager::parse_mobile_user_ids($cfg->mobileusers), true)) {
                $cfgquizids[] = (int) $cfg->quizid;
            }
        }
        if (!empty($cfgquizids)) {
            [$quizsql, $quizparams] = $DB->get_in_or_equal(
                array_values(array_unique($cfgquizids)),
                SQL_PARAMS_NAMED,
                'cfgq'
            );
            $sqlcfg = "SELECT DISTINCT ctx.id
                         FROM {context} ctx
                         JOIN {course_modules} cm ON cm.id = ctx.instanceid AND ctx.contextlevel = :contextlevel
                         JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                         JOIN {quizaccess_triview_cfg} cfg ON cfg.quizid = cm.instance
                        WHERE cfg.quizid $quizsql";
            $contextlist->add_from_sql($sqlcfg, array_merge([
                'contextlevel' => CONTEXT_MODULE,
                'modname' => 'quiz',
            ], $quizparams));
        }

        return $contextlist;
    }

    /**
     * Populates the list of users who have proctoring data within the given module context.
     *
     * @param userlist $userlist User list to populate.
     * @return void
     */
    public static function get_users_in_context(userlist $userlist): void {
        global $DB;

        $context = $userlist->get_context();
        if (!$context instanceof \context_module) {
            return;
        }

        $sqlses = "SELECT s.userid
                     FROM {course_modules} cm
                     JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                     JOIN {quizaccess_triview_ses} s ON s.quizid = cm.instance
                    WHERE cm.id = :cmid";
        $userlist->add_from_sql('userid', $sqlses, ['modname' => 'quiz', 'cmid' => $context->instanceid]);

        $sqlcap = "SELECT c.userid
                     FROM {course_modules} cm
                     JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                     JOIN {quizaccess_triview_ses} s ON s.quizid = cm.instance
                     JOIN {quizaccess_triview_cap} c ON c.sessionid = s.id
                    WHERE cm.id = :cmid";
        $userlist->add_from_sql('userid', $sqlcap, ['modname' => 'quiz', 'cmid' => $context->instanceid]);

        $sqlcfg = "SELECT cfg.id, cfg.mobileusers
                     FROM {course_modules} cm
                     JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                     JOIN {quizaccess_triview_cfg} cfg ON cfg.quizid = cm.instance
                    WHERE cm.id = :cmid";
        $cfg = $DB->get_record_sql($sqlcfg, ['modname' => 'quiz', 'cmid' => $context->instanceid]);
        if ($cfg && !empty($cfg->mobileusers)) {
            $authorizedids = session_manager::parse_mobile_user_ids($cfg->mobileusers);
            if (!empty($authorizedids)) {
                $userlist->add_users($authorizedids);
            }
        }
    }

    /**
     * Exports all personal sessions, capture metadata, and stored image/audio files for approved contexts.
     *
     * @param approved_contextlist $contextlist Approved contexts for export.
     * @return void
     */
    public static function export_user_data(approved_contextlist $contextlist): void {
        global $DB;

        $userid = (int) $contextlist->get_user()->id;
        $contexts = $contextlist->get_contexts();
        if (empty($contexts)) {
            return;
        }

        $rootlabel = get_string('pluginname', 'quizaccess_triview');
        $sessionslabel = get_string('privacy:path:sessions', 'quizaccess_triview');
        $captureslabel = get_string('privacy:path:captures', 'quizaccess_triview');

        foreach ($contexts as $context) {
            if (!$context instanceof \context_module) {
                continue;
            }
            $cm = get_coursemodule_from_id('quiz', $context->instanceid);
            if (!$cm) {
                continue;
            }

            $quizid = (int) $cm->instance;
            $cfg = $DB->get_record('quizaccess_triview_cfg', ['quizid' => $quizid], 'id, mobileusers');
            $authorizedids = $cfg ? session_manager::parse_mobile_user_ids($cfg->mobileusers ?? null) : [];
            $ismobileauthorized = in_array($userid, $authorizedids, true);

            $sessions = $DB->get_records('quizaccess_triview_ses', [
                'quizid' => $quizid,
                'userid' => $userid,
            ], 'timecreated ASC, id ASC');

            if (empty($sessions) && !$ismobileauthorized) {
                continue;
            }

            $sessionexport = [];
            foreach ($sessions as $ses) {
                $sessionexport[] = (object) [
                    'sessionid' => (int) $ses->id,
                    'attemptid' => !empty($ses->attemptid) ? (int) $ses->attemptid : null,
                    'status' => $ses->status,
                    'mobilepaired' => transform::yesno((int) $ses->mobilepaired === 1),
                    'isfallbackmobile' => transform::yesno(!empty($ses->isfallbackmobile)),
                    'consenttime' => !empty($ses->consenttime) ? transform::datetime((int) $ses->consenttime) : null,
                    'lastheartbeat' => !empty($ses->lastheartbeat) ? transform::datetime((int) $ses->lastheartbeat) : null,
                    'timecreated' => transform::datetime((int) $ses->timecreated),
                    'timemodified' => transform::datetime((int) $ses->timemodified),
                ];

                $subcontext = [$rootlabel, $captureslabel, 'session_' . $ses->id];
                writer::with_context($context)->export_area_files(
                    $subcontext,
                    'quizaccess_triview',
                    'captures',
                    (int) $ses->id
                );

                $caps = $DB->get_records('quizaccess_triview_cap', [
                    'sessionid' => (int) $ses->id,
                    'userid' => $userid,
                ], 'timecreated ASC, id ASC');

                if (!empty($caps)) {
                    $capexport = [];
                    foreach ($caps as $cap) {
                        $capexport[] = (object) [
                            'id' => (int) $cap->id,
                            'attemptid' => !empty($cap->attemptid) ? (int) $cap->attemptid : null,
                            'sourcetype' => $cap->sourcetype,
                            'fileid' => !empty($cap->fileid) ? (int) $cap->fileid : null,
                            'incidentflag' => transform::yesno((int) $cap->incidentflag === 1),
                            'notes' => $cap->notes,
                            'timecreated' => transform::datetime((int) $cap->timecreated),
                        ];
                    }
                    writer::with_context($context)->export_data($subcontext, (object) ['captures' => $capexport]);
                }
            }

            $exportobj = (object) ['sessions' => $sessionexport];
            if ($ismobileauthorized) {
                $exportobj->mobilefallback_authorized = transform::yesno(true);
            }
            writer::with_context($context)->export_data(
                [$rootlabel, $sessionslabel],
                $exportobj
            );
        }
    }

    /**
     * Deletes all proctoring data and stored image/audio files for every user within the given quiz module context.
     *
     * @param \context $context Context to wipe.
     * @return void
     */
    public static function delete_data_for_all_users_in_context(\context $context): void {
        global $DB;

        if (!$context instanceof \context_module) {
            return;
        }
        $cm = get_coursemodule_from_id('quiz', $context->instanceid);
        if (!$cm) {
            return;
        }

        $quizid = (int) $cm->instance;
        $fs = get_file_storage();
        $fs->delete_area_files($context->id, 'quizaccess_triview', 'captures');

        $sessionids = $DB->get_fieldset_select(
            'quizaccess_triview_ses',
            'id',
            'quizid = :quizid',
            ['quizid' => $quizid]
        );
        if (!empty($sessionids)) {
            $DB->delete_records_list('quizaccess_triview_cap', 'sessionid', $sessionids);
            foreach ($sessionids as $sid) {
                session_manager::clear_grace_tokens((int) $sid);
            }
        }
        $DB->delete_records('quizaccess_triview_ses', ['quizid' => $quizid]);
        self::scrub_mobile_users($quizid, null);
    }

    /**
     * Deletes personal proctoring data and stored image/audio files for a single user across approved contexts.
     *
     * @param approved_contextlist $contextlist Approved contexts for deletion.
     * @return void
     */
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        global $DB;

        $userid = (int) $contextlist->get_user()->id;
        $contexts = $contextlist->get_contexts();
        if (empty($contexts)) {
            return;
        }

        $fs = get_file_storage();

        foreach ($contexts as $context) {
            if (!$context instanceof \context_module) {
                continue;
            }
            $cm = get_coursemodule_from_id('quiz', $context->instanceid);
            if (!$cm) {
                continue;
            }

            $quizid = (int) $cm->instance;
            $sessionids = $DB->get_fieldset_select(
                'quizaccess_triview_ses',
                'id',
                'quizid = :quizid AND userid = :userid',
                ['quizid' => $quizid, 'userid' => $userid]
            );

            if (!empty($sessionids)) {
                foreach ($sessionids as $sid) {
                    $fs->delete_area_files($context->id, 'quizaccess_triview', 'captures', (int) $sid);
                    session_manager::clear_grace_tokens((int) $sid, $userid);
                }
                $DB->delete_records_list('quizaccess_triview_cap', 'sessionid', $sessionids);
                $DB->delete_records_list('quizaccess_triview_ses', 'id', $sessionids);
            }
            self::scrub_mobile_users($quizid, [$userid]);
        }
    }

    /**
     * Deletes personal proctoring data and stored image/audio files for multiple users within a single context.
     *
     * @param approved_userlist $userlist Approved users in context.
     * @return void
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        global $DB;

        $context = $userlist->get_context();
        if (!$context instanceof \context_module) {
            return;
        }
        $cm = get_coursemodule_from_id('quiz', $context->instanceid);
        if (!$cm) {
            return;
        }

        $userids = $userlist->get_userids();
        if (empty($userids)) {
            return;
        }

        $quizid = (int) $cm->instance;
        [$usersql, $userparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'usr');
        $params = array_merge(['quizid' => $quizid], $userparams);

        $sessionids = $DB->get_fieldset_select(
            'quizaccess_triview_ses',
            'id',
            "quizid = :quizid AND userid $usersql",
            $params
        );

        if (!empty($sessionids)) {
            $fs = get_file_storage();
            foreach ($sessionids as $sid) {
                $fs->delete_area_files($context->id, 'quizaccess_triview', 'captures', (int) $sid);
                session_manager::clear_grace_tokens((int) $sid);
            }
            $DB->delete_records_list('quizaccess_triview_cap', 'sessionid', $sessionids);
            $DB->delete_records_list('quizaccess_triview_ses', 'id', $sessionids);
        }
        self::scrub_mobile_users($quizid, $userids);
    }

    /**
     * Scrubs deleted user IDs (or clears all IDs when null) from quizaccess_triview_cfg.mobileusers.
     *
     * @param int $quizid Quiz ID.
     * @param int[]|null $removeuserids User IDs to remove, or null to clear all authorized user IDs.
     * @return void
     */
    private static function scrub_mobile_users(int $quizid, ?array $removeuserids = null): void {
        global $DB;

        if ($quizid <= 0) {
            return;
        }

        $cfg = $DB->get_record('quizaccess_triview_cfg', ['quizid' => $quizid], 'id, mobileusers');
        if (!$cfg || $cfg->mobileusers === null || trim((string) $cfg->mobileusers) === '') {
            return;
        }

        $currentids = session_manager::parse_mobile_user_ids($cfg->mobileusers);
        if ($removeuserids === null) {
            $remaining = [];
        } else {
            $removelookup = array_flip(array_map('intval', $removeuserids));
            $remaining = array_values(array_filter($currentids, static function (int $uid) use ($removelookup): bool {
                return !isset($removelookup[$uid]);
            }));
        }

        if ($removeuserids === null || $remaining !== $currentids) {
            $newvalue = empty($remaining) ? null : json_encode($remaining);
            $DB->set_field('quizaccess_triview_cfg', 'mobileusers', $newvalue, ['id' => (int) $cfg->id]);
            session_manager::clear_quiz_config_cache($quizid);
        }
    }
}
