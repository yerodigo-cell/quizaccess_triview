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

require_once(__DIR__ . '/../../../../config.php');

use quizaccess_triview\local\session_manager;

$cmid = optional_param('cmid', 0, PARAM_INT);
if ($cmid <= 0) {
    $cmid = required_param('id', PARAM_INT);
}
$filteruserid = optional_param('userid', 0, PARAM_INT);
$filterattemptid = optional_param('attemptid', 0, PARAM_INT);
$filtersessionid = optional_param('sessionid', 0, PARAM_INT);
$filtersourcetype = optional_param('sourcetype', '', PARAM_ALPHA);
$allowedsources = ['webcam', 'screen', 'sidecam', 'audio', 'focus', 'clipboard', 'translate', 'focusclipboard'];
if (!in_array($filtersourcetype, $allowedsources, true)) {
    $filtersourcetype = '';
}
$incidentsonly = optional_param('incidentsonly', 0, PARAM_BOOL);
$showunstarted = optional_param('showunstarted', 0, PARAM_BOOL);
$page = max(0, optional_param('page', 0, PARAM_INT));
$perpage = 60;
$sespage = max(0, optional_param('sespage', 0, PARAM_INT));
$sesperpage = 50;
$action = optional_param('action', '', PARAM_ALPHA);
$confirm = optional_param('confirm', 0, PARAM_BOOL);
$deletesessionid = optional_param('deletesessionid', 0, PARAM_INT);
$deletesessionids = optional_param_array('deletesessionids', [], PARAM_INT);
$deletesessionidlist = optional_param('deletesessionidlist', '', PARAM_SEQUENCE);
if (empty($deletesessionids) && $deletesessionidlist !== '') {
    $deletesessionids = array_map('intval', explode(',', $deletesessionidlist));
}
$deletesessionids = array_values(array_unique(array_filter(
    array_map('intval', $deletesessionids),
    static fn(int $id): bool => $id > 0
)));
$deleteuserid = optional_param('deleteuserid', 0, PARAM_INT);

[$course, $cm] = get_course_and_cm_from_cmid($cmid, 'quiz');
$quiz = $DB->get_record('quiz', ['id' => (int) $cm->instance], '*', MUST_EXIST);

require_login($course, true, $cm);
$context = context_module::instance($cm->id);
require_capability('quizaccess/triview:viewreport', $context);
$canmanage = has_capability('quizaccess/triview:manage', $context);
$quizid = (int) $quiz->id;
$accessiblegroupids = session_manager::get_accessible_group_ids($course, $cm, $context);
$grouprestricted = ($accessiblegroupids !== null);
$candeleteall = ($canmanage && !$grouprestricted);

$applygroupfilter = static function (
    array &$wheres,
    array &$params,
    string $alias,
    string $prefix
) use (
    $course,
    $cm,
    $context
): void {
    [$grpsql, $grpparams] = session_manager::get_accessible_group_filter_sql(
        $course,
        $cm,
        $context,
        "{$alias}.userid",
        $prefix
    );
    if ($grpsql !== '') {
        $wheres[] = $grpsql;
        $params += $grpparams;
    }
};

if ($grouprestricted) {
    if ($filteruserid > 0 && !session_manager::can_viewer_access_user($course, $cm, $context, $filteruserid)) {
        $filteruserid = 0;
    }
    if ($filterattemptid > 0) {
        $attemptuserid = (int) $DB->get_field('quiz_attempts', 'userid', ['id' => $filterattemptid, 'quiz' => $quizid]);
        if ($attemptuserid <= 0 || !session_manager::can_viewer_access_user($course, $cm, $context, $attemptuserid)) {
            $filterattemptid = 0;
        }
    }
}

// Clear a hidden session selection if it does not belong to this quiz, group scope, or student filter.
if ($filtersessionid > 0) {
    $sessioncheckparams = ['id' => $filtersessionid, 'quizid' => $quizid];
    if ($filteruserid > 0) {
        $sessioncheckparams['userid'] = $filteruserid;
    }
    $selectedsesrec = $DB->get_record('quizaccess_triview_ses', $sessioncheckparams, 'id, userid');
    if (
        !$selectedsesrec ||
        ($grouprestricted && !session_manager::can_viewer_access_user($course, $cm, $context, (int) $selectedsesrec->userid))
    ) {
        $filtersessionid = 0;
    }
}

$pageparams = ['cmid' => (int) $cm->id];
if ($filteruserid > 0) {
    $pageparams['userid'] = $filteruserid;
}
if ($filterattemptid > 0) {
    $pageparams['attemptid'] = $filterattemptid;
}
if ($filtersessionid > 0) {
    $pageparams['sessionid'] = $filtersessionid;
}
if ($filtersourcetype !== '') {
    $pageparams['sourcetype'] = $filtersourcetype;
}
if ($incidentsonly) {
    $pageparams['incidentsonly'] = 1;
}
if ($showunstarted) {
    $pageparams['showunstarted'] = 1;
}
if ($sespage > 0) {
    $pageparams['sespage'] = $sespage;
}
if ($page > 0) {
    $pageparams['page'] = $page;
}

$pageurl = new moodle_url('/mod/quiz/accessrule/triview/report.php', $pageparams);
$PAGE->set_url($pageurl);
$PAGE->set_title(get_string('report_title', 'quizaccess_triview') . ': ' . format_string($quiz->name));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_pagelayout('report');

// Compute chronological per-quiz sequential session numbers (1..N) across the accessible quiz scope.
$seqwhere = ['s.quizid = :quizid'];
$seqparams = ['quizid' => $quizid];
$applygroupfilter($seqwhere, $seqparams, 's', 'seqgrp');
if (!$showunstarted) {
    [$seqnonorphansql, $seqnonorphanparams] = session_manager::non_orphan_session_sql('s', 'seqstpre');
    $seqextraids = array_values(array_unique(array_filter(
        array_merge([$filtersessionid, $deletesessionid], $deletesessionids),
        static fn(int $id): bool => $id > 0
    )));
    if (!empty($seqextraids)) {
        [$inextrasql, $inextraparams] = $DB->get_in_or_equal($seqextraids, SQL_PARAMS_NAMED, 'seqinc');
        $seqwhere[] = "(s.id {$inextrasql} OR {$seqnonorphansql})";
        $seqparams += $inextraparams;
    } else {
        $seqwhere[] = $seqnonorphansql;
    }
    $seqparams += $seqnonorphanparams;
}
$seqsessionids = $DB->get_fieldset_sql(
    "SELECT s.id
       FROM {quizaccess_triview_ses} s
      WHERE " . implode(' AND ', $seqwhere) . "
   ORDER BY s.timecreated ASC, s.id ASC",
    $seqparams
);
$sessionnummap = [];
$seqcounter = 0;
foreach ($seqsessionids as $seqsid) {
    $seqcounter++;
    $sessionnummap[(int) $seqsid] = $seqcounter;
}

// Handle privileged deletion actions (session, multiple sessions, student, or all quiz records) with CSRF + confirmation.
if (in_array($action, ['deletesession', 'deletesessions', 'deleteuser', 'deleteall'], true)) {
    require_capability('quizaccess/triview:manage', $context);

    $cancelurl = new moodle_url('/mod/quiz/accessrule/triview/report.php', $pageparams);
    $confirmurl = null;
    $confirmmsg = '';

    if ($action === 'deletesession') {
        $targetsession = $DB->get_record(
            'quizaccess_triview_ses',
            ['id' => $deletesessionid, 'quizid' => $quizid],
            '*',
            MUST_EXIST
        );
        if ($grouprestricted && !session_manager::can_viewer_access_user($course, $cm, $context, (int) $targetsession->userid)) {
            throw new \required_capability_exception($context, 'moodle/site:accessallgroups', 'nopermissions', '');
        }
        $targetuser = $DB->get_record('user', ['id' => (int) $targetsession->userid], '*', MUST_EXIST);
        $targetsessionnum = $sessionnummap[(int) $targetsession->id] ?? (int) $targetsession->id;

        if ($confirm && data_submitted()) {
            require_sesskey();
            session_manager::delete_session((int) $targetsession->id, $context);
            $redirectparams = $pageparams;
            if ($filtersessionid === (int) $targetsession->id) {
                unset($redirectparams['sessionid']);
            }
            \core\notification::success(
                get_string('report_delete_session_success', 'quizaccess_triview', $targetsessionnum)
            );
            redirect(new moodle_url('/mod/quiz/accessrule/triview/report.php', $redirectparams));
        }

        $confirmurl = new moodle_url('/mod/quiz/accessrule/triview/report.php', array_merge($pageparams, [
            'action' => 'deletesession',
            'deletesessionid' => (int) $targetsession->id,
            'confirm' => 1,
        ]));
        $confirmmsg = get_string('report_delete_session_confirm', 'quizaccess_triview', (object) [
            'sessionid' => $targetsessionnum,
            'student' => fullname($targetuser),
        ]);
    } else if ($action === 'deletesessions') {
        if (data_submitted()) {
            require_sesskey();
        }
        if (empty($deletesessionids)) {
            \core\notification::warning(get_string('report_delete_selected_none', 'quizaccess_triview'));
            redirect($cancelurl);
        }

        [$inidsql, $inidparams] = $DB->get_in_or_equal($deletesessionids, SQL_PARAMS_NAMED, 'delsel');
        $inidparams['quizid'] = $quizid;
        $targetsessions = $DB->get_records_select(
            'quizaccess_triview_ses',
            "quizid = :quizid AND id {$inidsql}",
            $inidparams,
            'id ASC',
            'id, userid'
        );
        if (empty($targetsessions)) {
            \core\notification::warning(get_string('report_delete_selected_none', 'quizaccess_triview'));
            redirect($cancelurl);
        }
        if ($grouprestricted) {
            foreach ($targetsessions as $tses) {
                if (!session_manager::can_viewer_access_user($course, $cm, $context, (int) $tses->userid)) {
                    throw new \required_capability_exception($context, 'moodle/site:accessallgroups', 'nopermissions', '');
                }
            }
        }

        $validdeleteids = array_map('intval', array_keys($targetsessions));
        $deletecount = count($validdeleteids);

        if ($confirm && data_submitted()) {
            require_sesskey();
            $deletedcount = session_manager::delete_sessions($quizid, $validdeleteids, $context);
            $redirectparams = $pageparams;
            if ($filtersessionid > 0 && in_array($filtersessionid, $validdeleteids, true)) {
                unset($redirectparams['sessionid']);
            }
            $successkey = ($deletedcount === 1) ? 'report_delete_selected_success_one' : 'report_delete_selected_success';
            \core\notification::success(get_string($successkey, 'quizaccess_triview', $deletedcount));
            redirect(new moodle_url('/mod/quiz/accessrule/triview/report.php', $redirectparams));
        }

        $confirmurl = new moodle_url('/mod/quiz/accessrule/triview/report.php', array_merge($pageparams, [
            'action' => 'deletesessions',
            'deletesessionidlist' => implode(',', $validdeleteids),
            'confirm' => 1,
        ]));
        if ($deletecount === 1) {
            $firstses = reset($targetsessions);
            $firstuser = $DB->get_record('user', ['id' => (int) $firstses->userid]);
            $firstnum = $sessionnummap[(int) $firstses->id] ?? (int) $firstses->id;
            if ($firstuser) {
                $confirmmsg = get_string('report_delete_session_confirm', 'quizaccess_triview', (object) [
                    'sessionid' => $firstnum,
                    'student' => fullname($firstuser),
                ]);
            } else {
                $confirmmsg = get_string('report_delete_selected_confirm_one', 'quizaccess_triview');
            }
        } else {
            $confirmmsg = get_string('report_delete_selected_confirm', 'quizaccess_triview', $deletecount);
        }
    } else if ($action === 'deleteuser') {
        $targetuserid = $deleteuserid > 0 ? $deleteuserid : $filteruserid;
        if ($grouprestricted && !session_manager::can_viewer_access_user($course, $cm, $context, $targetuserid)) {
            throw new \required_capability_exception($context, 'moodle/site:accessallgroups', 'nopermissions', '');
        }
        $targetuser = $DB->get_record('user', ['id' => $targetuserid], '*', MUST_EXIST);

        if ($confirm && data_submitted()) {
            require_sesskey();
            session_manager::delete_user_quiz_sessions($quizid, (int) $targetuser->id, $context);
            $redirectparams = ['cmid' => (int) $cm->id];
            if ($filtersourcetype !== '') {
                $redirectparams['sourcetype'] = $filtersourcetype;
            }
            if ($showunstarted) {
                $redirectparams['showunstarted'] = 1;
            }
            \core\notification::success(
                get_string('report_delete_user_success', 'quizaccess_triview', fullname($targetuser))
            );
            redirect(new moodle_url('/mod/quiz/accessrule/triview/report.php', $redirectparams));
        }

        $confirmurl = new moodle_url('/mod/quiz/accessrule/triview/report.php', array_merge($pageparams, [
            'action' => 'deleteuser',
            'deleteuserid' => (int) $targetuser->id,
            'confirm' => 1,
        ]));
        $confirmmsg = get_string('report_delete_user_confirm', 'quizaccess_triview', fullname($targetuser));
    } else if ($action === 'deleteall') {
        if ($grouprestricted) {
            throw new \required_capability_exception($context, 'moodle/site:accessallgroups', 'nopermissions', '');
        }
        if ($confirm && data_submitted()) {
            require_sesskey();
            session_manager::delete_all_quiz_sessions($quizid, $context);
            \core\notification::success(get_string('report_delete_all_success', 'quizaccess_triview'));
            redirect(new moodle_url('/mod/quiz/accessrule/triview/report.php', ['cmid' => (int) $cm->id]));
        }

        $confirmurl = new moodle_url('/mod/quiz/accessrule/triview/report.php', [
            'cmid' => (int) $cm->id,
            'action' => 'deleteall',
            'confirm' => 1,
        ]);
        $confirmmsg = get_string('report_delete_all_confirm', 'quizaccess_triview');
    }

    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('report_heading', 'quizaccess_triview'));
    echo $OUTPUT->confirm($confirmmsg, $confirmurl, $cancelurl);
    echo $OUTPUT->footer();
    exit;
}

// Load distinct students who have TriView sessions in this quiz for the filter dropdown.
$studentwhere = ['s.quizid = :quizid'];
$studentparams = ['quizid' => $quizid];
$applygroupfilter($studentwhere, $studentparams, 's', 'stugrp');
if (!$showunstarted) {
    [$nonorphansql, $nonorphanparams] = session_manager::non_orphan_session_sql('s', 'stustpre');
    if ($filteruserid > 0) {
        $studentwhere[] = "(u.id = :selecteduserid OR {$nonorphansql})";
        $studentparams['selecteduserid'] = $filteruserid;
    } else {
        $studentwhere[] = $nonorphansql;
    }
    $studentparams += $nonorphanparams;
}

$studentrecords = $DB->get_records_sql(
    "SELECT DISTINCT u.id, u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename
       FROM {quizaccess_triview_ses} s
       JOIN {user} u ON u.id = s.userid
      WHERE " . implode(' AND ', $studentwhere) . "
   ORDER BY u.lastname ASC, u.firstname ASC",
    $studentparams
);

$students = [];
foreach ($studentrecords as $stu) {
    $students[] = [
        'id' => (int) $stu->id,
        'fullname' => fullname($stu),
        'selected' => ((int) $stu->id === $filteruserid),
    ];
}

// Build paginated session summary list and aggregate KPIs.
$seswhere = ['s.quizid = :quizid'];
$sesparams = ['quizid' => $quizid];
$applygroupfilter($seswhere, $sesparams, 's', 'sesgrp');
if ($filteruserid > 0) {
    $seswhere[] = 's.userid = :userid';
    $sesparams['userid'] = $filteruserid;
}
if ($filterattemptid > 0) {
    $seswhere[] = 's.attemptid = :attemptid';
    $sesparams['attemptid'] = $filterattemptid;
}
if (!$showunstarted) {
    [$nonorphansql, $nonorphanparams] = session_manager::non_orphan_session_sql('s', 'sesstpre');
    if ($filtersessionid > 0) {
        $seswhere[] = "(s.id = :selectedsessionid OR {$nonorphansql})";
        $sesparams['selectedsessionid'] = $filtersessionid;
    } else {
        $seswhere[] = $nonorphansql;
    }
    $sesparams += $nonorphanparams;
}

$seswheresql = implode(' AND ', $seswhere);
$totalsessions = (int) $DB->count_records_sql(
    "SELECT COUNT(s.id)
       FROM {quizaccess_triview_ses} s
      WHERE {$seswheresql}",
    $sesparams
);
$kpistats = $DB->get_record_sql(
    "SELECT COUNT(c.id) AS totalcaptures,
            COALESCE(SUM(CASE WHEN c.incidentflag = 1 THEN 1 ELSE 0 END), 0) AS totalincidents
       FROM {quizaccess_triview_cap} c
       JOIN {quizaccess_triview_ses} s ON s.id = c.sessionid
      WHERE {$seswheresql}",
    $sesparams
);
$totalcaptures = $kpistats ? (int) $kpistats->totalcaptures : 0;
$totalincidents = $kpistats ? (int) $kpistats->totalincidents : 0;

if ($totalsessions > 0) {
    $maxsespage = max(0, (int) ceil($totalsessions / $sesperpage) - 1);
    if ($sespage > $maxsespage) {
        $sespage = $maxsespage;
    }
} else {
    $sespage = 0;
}

$sesselectsql = "SELECT s.*,
                        qa.attempt AS attemptnum,
                        qa.state AS attemptstate,
                        qa.timestart AS attempttimestart,
                        qa.timefinish AS attempttimefinish,
                        u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename,
                        COUNT(c.id) AS capturescount,
                        COALESCE(SUM(CASE WHEN c.incidentflag = 1 THEN 1 ELSE 0 END), 0) AS incidentscount,
                        COALESCE(SUM(CASE WHEN c.fileid IS NOT NULL AND c.sourcetype = 'webcam' THEN 1 ELSE 0 END), 0)
                            AS webcamfiles,
                        COALESCE(SUM(CASE WHEN c.fileid IS NOT NULL AND c.sourcetype = 'screen' THEN 1 ELSE 0 END), 0)
                            AS screenfiles,
                        COALESCE(SUM(CASE WHEN c.fileid IS NOT NULL AND c.sourcetype = 'sidecam' THEN 1 ELSE 0 END), 0)
                            AS sidecamfiles
                   FROM {quizaccess_triview_ses} s
                   JOIN {user} u ON u.id = s.userid
              LEFT JOIN {quiz_attempts} qa ON qa.id = s.attemptid
              LEFT JOIN {quizaccess_triview_cap} c ON c.sessionid = s.id";
$sesgroupbysql = "GROUP BY s.id, s.attemptid, s.quizid, s.userid, s.tokenhash, s.tokenexpires,
                           s.mobilepaired, s.isfallbackmobile, s.lastheartbeat, s.pcactiveuntil, s.status, s.consenttime,
                           s.timecreated, s.timemodified,
                           qa.attempt, qa.state, qa.timestart, qa.timefinish,
                           u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic,
                           u.middlename, u.alternatename";

$sesrecords = $totalsessions > 0
    ? $DB->get_records_sql(
        "{$sesselectsql}
          WHERE {$seswheresql}
       {$sesgroupbysql}
       ORDER BY s.timecreated DESC, s.id DESC",
        $sesparams,
        $sespage * $sesperpage,
        $sesperpage
    )
    : [];

$sessions = [];
$selectedsession = null;
$quizcfg = session_manager::get_quiz_config($quizid);
$now = time();
$missingthreshold = max(90, 2 * max(10, (int) ($quizcfg->shotinterval ?? 30)));
$statusmap = [
    session_manager::STATUS_PREFLIGHT => ['label' => get_string('status_preflight', 'quizaccess_triview'), 'badge' => 'pending'],
    session_manager::STATUS_ACTIVE => ['label' => get_string('status_active', 'quizaccess_triview'), 'badge' => 'ok'],
    session_manager::STATUS_PAUSED => ['label' => get_string('status_paused', 'quizaccess_triview'), 'badge' => 'error'],
    session_manager::STATUS_FINISHED => ['label' => get_string('status_finished', 'quizaccess_triview'), 'badge' => 'neutral'],
    session_manager::STATUS_EXPIRED => ['label' => get_string('status_expired', 'quizaccess_triview'), 'badge' => 'neutral'],
];

$sessioncloseparams = ['cmid' => (int) $cm->id];
if ($filteruserid > 0) {
    $sessioncloseparams['userid'] = $filteruserid;
}
if ($filterattemptid > 0) {
    $sessioncloseparams['attemptid'] = $filterattemptid;
}
if ($showunstarted) {
    $sessioncloseparams['showunstarted'] = 1;
}
if ($sespage > 0) {
    $sessioncloseparams['sespage'] = $sespage;
}
$closeurl = (new moodle_url('/mod/quiz/accessrule/triview/report.php', $sessioncloseparams))->out(false);
$clockformat = get_string_manager()->string_exists('strftimetime', 'langconfig')
    ? get_string('strftimetime', 'langconfig')
    : '%I:%M %p';

$formatsessionrow = static function (\stdClass $srow) use (
    $cm,
    $statusmap,
    $filteruserid,
    $filterattemptid,
    $filtersourcetype,
    $incidentsonly,
    $showunstarted,
    $sespage,
    $pageparams,
    $canmanage,
    $sessionnummap,
    $closeurl,
    $clockformat,
    $filtersessionid,
    $quizcfg,
    $now,
    $missingthreshold
): array {
    $capcount = (int) $srow->capturescount;
    $inccount = (int) $srow->incidentscount;
    $attemptclosed = !empty($srow->attemptid) && !empty($srow->attemptstate) && $srow->attemptstate !== 'inprogress';
    $effectivestatus = (string) $srow->status;
    if ($attemptclosed && $effectivestatus !== session_manager::STATUS_FINISHED) {
        $effectivestatus = session_manager::STATUS_FINISHED;
        $st = $statusmap[session_manager::STATUS_FINISHED];
    } else if ($effectivestatus === session_manager::STATUS_ACTIVE && !session_manager::is_pc_active($srow, $now)) {
        if (!empty($srow->attemptid) && ($srow->attemptstate ?? '') === 'inprogress') {
            $st = ['label' => get_string('status_standby', 'quizaccess_triview'), 'badge' => 'warning'];
        } else if ((int) ($srow->tokenexpires ?? 0) > 0 && (int) $srow->tokenexpires <= $now) {
            $st = $statusmap[session_manager::STATUS_EXPIRED];
        } else {
            $st = ['label' => get_string('status_standby', 'quizaccess_triview'), 'badge' => 'warning'];
        }
    } else {
        $st = $statusmap[$effectivestatus] ?? ['label' => $effectivestatus, 'badge' => 'neutral'];
    }
    $sessionfilterparams = [
        'cmid' => (int) $cm->id,
        'sessionid' => (int) $srow->id,
    ];
    if ($filteruserid > 0) {
        $sessionfilterparams['userid'] = $filteruserid;
    }
    if ($filterattemptid > 0) {
        $sessionfilterparams['attemptid'] = $filterattemptid;
    }
    if ($filtersourcetype !== '') {
        $sessionfilterparams['sourcetype'] = $filtersourcetype;
    }
    if ($incidentsonly) {
        $sessionfilterparams['incidentsonly'] = 1;
    }
    if ($showunstarted) {
        $sessionfilterparams['showunstarted'] = 1;
    }
    if ($sespage > 0) {
        $sessionfilterparams['sespage'] = $sespage;
    }
    $filterurl = (new moodle_url(
        '/mod/quiz/accessrule/triview/report.php',
        $sessionfilterparams,
        'triview-timeline'
    ))->out(false);
    $deleteurl = $canmanage
        ? (new moodle_url('/mod/quiz/accessrule/triview/report.php', array_merge($pageparams, [
            'action' => 'deletesession',
            'deletesessionid' => (int) $srow->id,
        ])))->out(false)
        : '';

    $studentname = fullname($srow);
    $dbsessionid = (int) $srow->id;
    $sessionnum = $sessionnummap[$dbsessionid] ?? $dbsessionid;
    $sessiontooltip = get_string('report_session_id_tooltip', 'quizaccess_triview', $dbsessionid);

    $dbattemptid = !empty($srow->attemptid) ? (int) $srow->attemptid : 0;
    $attemptnum = !empty($srow->attemptnum) ? (int) $srow->attemptnum : 0;
    $hasattempt = ($attemptnum > 0 && $dbattemptid > 0);
    $attemptreviewurl = $hasattempt
        ? (new moodle_url('/mod/quiz/review.php', ['attempt' => $dbattemptid]))->out(false)
        : '';
    $attemptlabel = $hasattempt
        ? get_string('report_attempt_number', 'quizaccess_triview', $attemptnum)
        : '—';
    $attempttooltip = $hasattempt
        ? get_string('report_attempt_id_tooltip', 'quizaccess_triview', $dbattemptid)
        : '';

    $hasconsenttime = !empty($srow->consenttime);
    $consenttimefull = $hasconsenttime ? userdate((int) $srow->consenttime) : '—';
    $consenttimedate = $hasconsenttime ? trim(userdate((int) $srow->consenttime, '%d %b %Y')) : '';
    $consenttimeclock = $hasconsenttime ? trim(userdate((int) $srow->consenttime, $clockformat)) : '';

    $haslastheartbeat = !empty($srow->lastheartbeat);
    $lastheartbeatfull = $haslastheartbeat ? userdate((int) $srow->lastheartbeat) : '—';
    $lastheartbeatdate = $haslastheartbeat ? trim(userdate((int) $srow->lastheartbeat, '%d %b %Y')) : '';
    $lastheartbeatclock = $haslastheartbeat ? trim(userdate((int) $srow->lastheartbeat, $clockformat)) : '';

    $interval = max(10, (int) ($quizcfg->shotinterval ?? 30));
    $startts = !empty($srow->attempttimestart)
        ? max((int) $srow->attempttimestart, (int) $srow->timecreated)
        : (int) $srow->timecreated;
    if (!empty($srow->attempttimefinish) && (int) $srow->attempttimefinish > 0) {
        $endts = (int) $srow->attempttimefinish;
    } else if (in_array($effectivestatus, [session_manager::STATUS_FINISHED, session_manager::STATUS_EXPIRED], true)) {
        $endts = max($startts, (int) $srow->timemodified);
    } else {
        $endts = $now;
    }
    $elapsed = max(0, $endts - $startts);

    $iscompletedoraged = ($effectivestatus === session_manager::STATUS_FINISHED) ||
        (
            in_array($effectivestatus, [session_manager::STATUS_ACTIVE, session_manager::STATUS_PAUSED], true) &&
            ($now - (int) $srow->timecreated) >= $missingthreshold
        );
    $hasmissingevidence = false;
    if ($iscompletedoraged && !empty($quizcfg->enabled)) {
        $minexpected = ($hasattempt && $elapsed >= (3 * $interval))
            ? max(2, (int) floor(($elapsed / $interval) * 0.35))
            : 1;
        if (!empty($quizcfg->reqwebcam) && (int) ($srow->webcamfiles ?? 0) < $minexpected) {
            $hasmissingevidence = true;
        }
        if (!empty($quizcfg->reqscreen) && empty($srow->isfallbackmobile) && (int) ($srow->screenfiles ?? 0) < $minexpected) {
            $hasmissingevidence = true;
        }
        if (!empty($quizcfg->reqsidecam) && (int) ($srow->sidecamfiles ?? 0) < $minexpected) {
            $hasmissingevidence = true;
        }
    }

    $isselected = ($dbsessionid === $filtersessionid);
    return [
        'id' => $dbsessionid,
        'userid' => (int) $srow->userid,
        'sessionnum' => $sessionnum,
        'sessiontooltip' => $sessiontooltip,
        'attemptid' => $hasattempt ? $dbattemptid : 0,
        'attemptnum' => $attemptnum,
        'attemptlabel' => $attemptlabel,
        'attempttooltip' => $attempttooltip,
        'hasattempt' => $hasattempt,
        'attemptreviewurl' => $attemptreviewurl,
        'studentname' => $studentname,
        'statuslabel' => $st['label'],
        'statusbadge' => $st['badge'],
        'isfallbackmobile' => !empty($srow->isfallbackmobile),
        'hasmissingevidence' => $hasmissingevidence,
        'hasconsenttime' => $hasconsenttime,
        'consenttime' => $consenttimefull,
        'consenttimedate' => $consenttimedate,
        'consenttimeclock' => $consenttimeclock,
        'haslastheartbeat' => $haslastheartbeat,
        'lastheartbeat' => $lastheartbeatfull,
        'lastheartbeatdate' => $lastheartbeatdate,
        'lastheartbeatclock' => $lastheartbeatclock,
        'capturescount' => $capcount,
        'incidentscount' => $inccount,
        'hasincidents' => ($inccount > 0),
        'filterurl' => $filterurl,
        'closeurl' => $closeurl,
        'rowurl' => $isselected ? $closeurl : $filterurl,
        'deleteurl' => $deleteurl,
        'selectlabel' => get_string('report_select_session', 'quizaccess_triview', (object) [
            'sessionid' => $sessionnum,
            'student' => $studentname,
        ]),
        'isselected' => $isselected,
    ];
};

foreach ($sesrecords as $srow) {
    $sessionitem = $formatsessionrow($srow);
    $sessions[] = $sessionitem;
    if ($sessionitem['isselected']) {
        $selectedsession = $sessionitem;
    }
}

if ($filtersessionid > 0 && $selectedsession === null) {
    $selwhere = ['s.id = :targetsesid', 's.quizid = :targetquizid'];
    $selparams = ['targetsesid' => $filtersessionid, 'targetquizid' => $quizid];
    $applygroupfilter($selwhere, $selparams, 's', 'selgrp');
    $selrow = $DB->get_record_sql(
        "{$sesselectsql}
          WHERE " . implode(' AND ', $selwhere) . "
       {$sesgroupbysql}",
        $selparams
    );
    if ($selrow) {
        $selectedsession = $formatsessionrow($selrow);
    }
}

$hassessionspagination = false;
$sessionspaginationbar = '';
$sessionspaginationsummary = '';
if ($totalsessions > $sesperpage) {
    $hassessionspagination = true;
    $sespagingparams = $pageparams;
    unset($sespagingparams['sespage']);
    $sespagingurl = new moodle_url('/mod/quiz/accessrule/triview/report.php', $sespagingparams, 'triview-sessions-heading');
    $sessionspaginationbar = $OUTPUT->paging_bar($totalsessions, $sespage, $sesperpage, $sespagingurl, 'sespage');
    $sesfrom = ($sespage * $sesperpage) + 1;
    $sesto = min($totalsessions, ($sespage + 1) * $sesperpage);
    $sessionspaginationsummary = get_string('report_showing_sessions_page', 'quizaccess_triview', (object) [
        'from' => $sesfrom,
        'to' => $sesto,
        'total' => $totalsessions,
    ]);
}

// On-demand chronological capture and incident timeline (Master-Detail).
$showtimeline = ($filtersessionid > 0 || $filteruserid > 0 || $filterattemptid > 0 || !empty($incidentsonly));
$timeline = [];
$totaltimelinecount = 0;
$haspagination = false;
$paginationbar = '';
$paginationsummary = '';
$quickpills = [];

$closetimelineparams = ['cmid' => (int) $cm->id];
if ($showunstarted) {
    $closetimelineparams['showunstarted'] = 1;
}
if ($sespage > 0) {
    $closetimelineparams['sespage'] = $sespage;
}
$closetimelineurl = (new moodle_url('/mod/quiz/accessrule/triview/report.php', $closetimelineparams))->out(false);

if ($showtimeline) {
    $capwhere = ['s.quizid = :quizid'];
    $capparams = ['quizid' => $quizid];
    $applygroupfilter($capwhere, $capparams, 's', 'capgrp');
    if ($filteruserid > 0) {
        $capwhere[] = 'c.userid = :userid';
        $capparams['userid'] = $filteruserid;
    }
    if ($filterattemptid > 0) {
        $capwhere[] = 'c.attemptid = :attemptid';
        $capparams['attemptid'] = $filterattemptid;
    }
    if ($filtersessionid > 0) {
        $capwhere[] = 'c.sessionid = :sessionid';
        $capparams['sessionid'] = $filtersessionid;
    }
    if ($filtersourcetype === 'focus') {
        $capwhere[] = "(c.sourcetype = :sourcetype OR (c.sourcetype = :focusscreen AND c.incidentflag = 1 AND " .
            $DB->sql_like('c.notes', ':focusprefix') . "))";
        $capparams['sourcetype'] = 'focus';
        $capparams['focusscreen'] = 'screen';
        $capparams['focusprefix'] = $DB->sql_like_escape('focus_lost:') . '%';
    } else if ($filtersourcetype === 'focusclipboard') {
        $capwhere[] = "(c.sourcetype IN (:stfocus, :stclipboard) OR (c.sourcetype = :focusscreen AND c.incidentflag = 1 AND " .
            $DB->sql_like('c.notes', ':focusprefix') . "))";
        $capparams['stfocus'] = 'focus';
        $capparams['stclipboard'] = 'clipboard';
        $capparams['focusscreen'] = 'screen';
        $capparams['focusprefix'] = $DB->sql_like_escape('focus_lost:') . '%';
    } else if ($filtersourcetype !== '') {
        $capwhere[] = 'c.sourcetype = :sourcetype';
        $capparams['sourcetype'] = $filtersourcetype;
    }
    if ($incidentsonly) {
        $capwhere[] = 'c.incidentflag = 1';
    }

    $capwheresql = implode(' AND ', $capwhere);
    $totaltimelinecount = (int) $DB->count_records_sql(
        "SELECT COUNT(c.id)
           FROM {quizaccess_triview_cap} c
           JOIN {quizaccess_triview_ses} s ON s.id = c.sessionid
          WHERE {$capwheresql}",
        $capparams
    );

    if ($totaltimelinecount > 0) {
        $maxpage = max(0, (int) ceil($totaltimelinecount / $perpage) - 1);
        if ($page > $maxpage) {
            $page = $maxpage;
        }

        $caprecords = $DB->get_records_sql(
            "SELECT c.*,
                    s.status AS sessionstatus,
                    s.attemptid AS sessionattemptid,
                    qa.attempt AS attemptnum,
                    u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename,
                    f.filepath, f.filename
               FROM {quizaccess_triview_cap} c
               JOIN {quizaccess_triview_ses} s ON s.id = c.sessionid
               JOIN {user} u ON u.id = c.userid
          LEFT JOIN {quiz_attempts} qa ON qa.id = s.attemptid
          LEFT JOIN {files} f ON f.id = c.fileid
              WHERE {$capwheresql}
           ORDER BY c.timecreated ASC, c.id ASC",
            $capparams,
            $page * $perpage,
            $perpage
        );

        $anglelabels = [
            'webcam' => get_string('capture_webcam', 'quizaccess_triview'),
            'sidecam' => get_string('capture_sidecam', 'quizaccess_triview'),
            'screen' => get_string('capture_screen', 'quizaccess_triview'),
            'audio' => get_string('capture_audio', 'quizaccess_triview'),
            'focus' => get_string('capture_focus', 'quizaccess_triview'),
            'clipboard' => get_string('capture_clipboard', 'quizaccess_triview'),
            'translate' => get_string('capture_translate', 'quizaccess_triview'),
        ];

        $timeformat = get_string('strftimedatetimeshort', 'langconfig');
        $audiotimeformat = get_string_manager()->string_exists('strftimedatetimeshortaccurate', 'langconfig')
            ? get_string('strftimedatetimeshortaccurate', 'langconfig')
            : '%d/%m/%y, %H:%M:%S';

        foreach ($caprecords as $cap) {
            $fileurl = '';
            if (!empty($cap->fileid) && !empty($cap->filename)) {
                $filepath = !empty($cap->filepath) ? $cap->filepath : '/';
                $url = moodle_url::make_pluginfile_url(
                    $context->id,
                    'quizaccess_triview',
                    'captures',
                    (int) $cap->sessionid,
                    $filepath,
                    $cap->filename
                );
                $fileurl = $url->out(false);
            }

            $isaudio = ($cap->sourcetype === 'audio');
            $rawnotes = (string) ($cap->notes ?? '');
            $isfocus = ($cap->sourcetype === 'focus') ||
                ((int) $cap->incidentflag === 1 && strpos($rawnotes, 'focus_lost:') === 0);
            $isclipboard = ($cap->sourcetype === 'clipboard');
            $istranslate = ($cap->sourcetype === 'translate');
            $displaynotes = preg_replace(
                '/^(?:focus_lost|focus_restored|clipboard_blocked|translate_detected|translate_restored|' .
                'mobile_disconnected|heartbeat_lost|source_restored):?\s*/',
                '',
                $rawnotes
            );
            $displaynotes = trim((string) $displaynotes);
            $formattedtime = userdate((int) $cap->timecreated, $isaudio ? $audiotimeformat : $timeformat);
            $angle = $anglelabels[$cap->sourcetype] ?? (string) $cap->sourcetype;

            $capdbsessionid = (int) $cap->sessionid;
            $capsessionnum = $sessionnummap[$capdbsessionid] ?? $capdbsessionid;
            $capsessiontooltip = get_string('report_session_id_tooltip', 'quizaccess_triview', $capdbsessionid);

            $capdbattemptid = !empty($cap->sessionattemptid)
                ? (int) $cap->sessionattemptid
                : (!empty($cap->attemptid) ? (int) $cap->attemptid : 0);
            $capattemptnum = !empty($cap->attemptnum) ? (int) $cap->attemptnum : 0;
            $caphasattempt = ($capattemptnum > 0 && $capdbattemptid > 0);
            $capattemptlabel = $caphasattempt
                ? get_string('report_attempt_number', 'quizaccess_triview', $capattemptnum)
                : '—';
            $capattempttooltip = $caphasattempt
                ? get_string('report_attempt_id_tooltip', 'quizaccess_triview', $capdbattemptid)
                : '';

            $timeline[] = [
                'id' => (int) $cap->id,
                'sessionid' => $capdbsessionid,
                'sessionnum' => $capsessionnum,
                'sessiontooltip' => $capsessiontooltip,
                'attemptid' => $caphasattempt ? $capdbattemptid : 0,
                'attemptnum' => $capattemptnum,
                'attemptlabel' => $capattemptlabel,
                'attempttooltip' => $capattempttooltip,
                'hasattempt' => $caphasattempt,
                'studentname' => fullname($cap),
                'sourcetype' => (string) $cap->sourcetype,
                'anglelabel' => $angle,
                'isaudio' => $isaudio,
                'isfocus' => $isfocus,
                'isclipboard' => $isclipboard,
                'istranslate' => $istranslate,
                'hasaudio' => ($isaudio && $fileurl !== ''),
                'hasimage' => (!$isaudio && $fileurl !== ''),
                'fileurl' => $fileurl,
                'imageurl' => !$isaudio ? $fileurl : '',
                'isincident' => ((int) $cap->incidentflag === 1),
                'notes' => $displaynotes,
                'hasnotes' => $displaynotes !== '',
                'timeformatted' => $formattedtime,
            ];
        }

        if ($totaltimelinecount > $perpage) {
            $haspagination = true;
            $pagingparams = $pageparams;
            unset($pagingparams['page']);
            $pagingurl = new moodle_url('/mod/quiz/accessrule/triview/report.php', $pagingparams, 'triview-timeline');
            $paginationbar = $OUTPUT->paging_bar($totaltimelinecount, $page, $perpage, $pagingurl, 'page');
            $from = ($page * $perpage) + 1;
            $to = min($totaltimelinecount, ($page + 1) * $perpage);
            $paginationsummary = get_string('report_showing_page', 'quizaccess_triview', (object) [
                'from' => $from,
                'to' => $to,
                'total' => $totaltimelinecount,
            ]);
        }
    } else {
        $page = 0;
    }

    $pillbaseparams = ['cmid' => (int) $cm->id];
    if ($filtersessionid > 0) {
        $pillbaseparams['sessionid'] = $filtersessionid;
    }
    if ($filteruserid > 0) {
        $pillbaseparams['userid'] = $filteruserid;
    }
    if ($filterattemptid > 0) {
        $pillbaseparams['attemptid'] = $filterattemptid;
    }
    if ($showunstarted) {
        $pillbaseparams['showunstarted'] = 1;
    }
    if ($sespage > 0) {
        $pillbaseparams['sespage'] = $sespage;
    }

    $pilldefs = [
        [
            'label' => get_string('report_pill_all', 'quizaccess_triview'),
            'sourcetype' => '',
            'incidentsonly' => 0,
            'isactive' => ($filtersourcetype === '' && !$incidentsonly),
        ],
        [
            'label' => get_string('report_pill_incidents', 'quizaccess_triview'),
            'sourcetype' => '',
            'incidentsonly' => 1,
            'isactive' => ($filtersourcetype === '' && (bool) $incidentsonly),
        ],
        [
            'label' => get_string('report_pill_webcam', 'quizaccess_triview'),
            'sourcetype' => 'webcam',
            'incidentsonly' => 0,
            'isactive' => ($filtersourcetype === 'webcam' && !$incidentsonly),
        ],
        [
            'label' => get_string('report_pill_screen', 'quizaccess_triview'),
            'sourcetype' => 'screen',
            'incidentsonly' => 0,
            'isactive' => ($filtersourcetype === 'screen' && !$incidentsonly),
        ],
        [
            'label' => get_string('report_pill_sidecam', 'quizaccess_triview'),
            'sourcetype' => 'sidecam',
            'incidentsonly' => 0,
            'isactive' => ($filtersourcetype === 'sidecam' && !$incidentsonly),
        ],
        [
            'label' => get_string('report_pill_audio', 'quizaccess_triview'),
            'sourcetype' => 'audio',
            'incidentsonly' => 0,
            'isactive' => ($filtersourcetype === 'audio' && !$incidentsonly),
        ],
        [
            'label' => get_string('report_pill_focus_clipboard', 'quizaccess_triview'),
            'sourcetype' => 'focusclipboard',
            'incidentsonly' => 0,
            'isactive' => ($filtersourcetype === 'focusclipboard' && !$incidentsonly),
        ],
        [
            'label' => get_string('report_pill_translate', 'quizaccess_triview'),
            'sourcetype' => 'translate',
            'incidentsonly' => 0,
            'isactive' => ($filtersourcetype === 'translate' && !$incidentsonly),
        ],
    ];

    foreach ($pilldefs as $pilldef) {
        $pillparams = $pillbaseparams;
        if ($pilldef['sourcetype'] !== '') {
            $pillparams['sourcetype'] = $pilldef['sourcetype'];
        }
        if (!empty($pilldef['incidentsonly'])) {
            $pillparams['incidentsonly'] = 1;
        }
        $pillurl = new moodle_url('/mod/quiz/accessrule/triview/report.php', $pillparams, 'triview-timeline');
        $quickpills[] = [
            'label' => $pilldef['label'],
            'url' => $pillurl->out(false),
            'isactive' => $pilldef['isactive'],
            'isincidentpill' => !empty($pilldef['incidentsonly']),
        ];
    }
}

$contexttitle = '';
$contextsubtitle = '';
if ($showtimeline && $selectedsession === null) {
    $selectedstudentname = '';
    if ($filteruserid > 0) {
        foreach ($students as $stuitem) {
            if ($stuitem['id'] === $filteruserid) {
                $selectedstudentname = $stuitem['fullname'];
                break;
            }
        }
    }
    if ($selectedstudentname !== '') {
        $contexttitle = $selectedstudentname;
    } else if ($incidentsonly) {
        $contexttitle = get_string('filter_incidents_only', 'quizaccess_triview');
    } else {
        $contexttitle = get_string('report_timeline_heading', 'quizaccess_triview');
    }
    $subparts = [];
    if ($filtersessionid > 0) {
        $subparts[] = '#' . ($sessionnummap[$filtersessionid] ?? $filtersessionid);
    }
    if ($filterattemptid > 0) {
        $filterattemptnum = (int) $DB->get_field('quiz_attempts', 'attempt', ['id' => $filterattemptid, 'quiz' => $quizid]);
        if ($filterattemptnum > 0) {
            $subparts[] = get_string('report_attempt_number', 'quizaccess_triview', $filterattemptnum);
        } else {
            $subparts[] = get_string('report_attempt_id_tooltip', 'quizaccess_triview', $filterattemptid);
        }
    }
    if ($incidentsonly && $selectedstudentname !== '') {
        $subparts[] = get_string('filter_incidents_only', 'quizaccess_triview');
    }
    $subparts[] = $totaltimelinecount . ' ' . get_string('capturescount', 'quizaccess_triview');
    $contextsubtitle = implode(' · ', $subparts);
}

$backurl = new moodle_url('/mod/quiz/view.php', ['id' => (int) $cm->id]);
$reseturl = new moodle_url('/mod/quiz/accessrule/triview/report.php', ['cmid' => (int) $cm->id]);
$deleteallurl = $candeleteall
    ? (new moodle_url('/mod/quiz/accessrule/triview/report.php', [
        'cmid' => (int) $cm->id,
        'action' => 'deleteall',
    ]))->out(false)
    : '';

$sourcetypes = [
    [
        'value' => '',
        'label' => get_string('filter_all_sources', 'quizaccess_triview'),
        'selected' => ($filtersourcetype === ''),
    ],
    [
        'value' => 'webcam',
        'label' => get_string('capture_webcam', 'quizaccess_triview'),
        'selected' => ($filtersourcetype === 'webcam'),
    ],
    [
        'value' => 'screen',
        'label' => get_string('capture_screen', 'quizaccess_triview'),
        'selected' => ($filtersourcetype === 'screen'),
    ],
    [
        'value' => 'sidecam',
        'label' => get_string('capture_sidecam', 'quizaccess_triview'),
        'selected' => ($filtersourcetype === 'sidecam'),
    ],
    [
        'value' => 'audio',
        'label' => get_string('capture_audio', 'quizaccess_triview'),
        'selected' => ($filtersourcetype === 'audio'),
    ],
    [
        'value' => 'focus',
        'label' => get_string('capture_focus', 'quizaccess_triview'),
        'selected' => ($filtersourcetype === 'focus'),
    ],
    [
        'value' => 'clipboard',
        'label' => get_string('capture_clipboard', 'quizaccess_triview'),
        'selected' => ($filtersourcetype === 'clipboard'),
    ],
    [
        'value' => 'translate',
        'label' => get_string('capture_translate', 'quizaccess_triview'),
        'selected' => ($filtersourcetype === 'translate'),
    ],
];
if ($filtersourcetype === 'focusclipboard') {
    $sourcetypes[] = [
        'value' => 'focusclipboard',
        'label' => get_string('report_pill_focus_clipboard', 'quizaccess_triview'),
        'selected' => true,
    ];
}

$bulkhiddenfields = [];
foreach ($pageparams as $paramname => $paramvalue) {
    $bulkhiddenfields[] = [
        'name' => (string) $paramname,
        'value' => (string) $paramvalue,
    ];
}

$templatecontext = [
    'cmid' => (int) $cm->id,
    'quizname' => format_string($quiz->name, true, ['context' => $context]),
    'canmanage' => $canmanage,
    'candeleteall' => $candeleteall,
    'sesskey' => sesskey(),
    'bulkhiddenfields' => $bulkhiddenfields,
    'strselectedcountone' => get_string('report_selected_count_one', 'quizaccess_triview'),
    'strselectedcount' => get_string('report_selected_count', 'quizaccess_triview', '__COUNT__'),
    'backurl' => $backurl->out(false),
    'reseturl' => $reseturl->out(false),
    'closetimelineurl' => $closetimelineurl,
    'deleteallurl' => $deleteallurl,
    'formaction' => (new moodle_url('/mod/quiz/accessrule/triview/report.php'))->out(false),
    'students' => $students,
    'sourcetypes' => $sourcetypes,
    'filtersessionid' => $filtersessionid > 0 ? $filtersessionid : '',
    'incidentsonly' => (bool) $incidentsonly,
    'showunstarted' => (bool) $showunstarted,
    'hasfiltersession' => (
        $filtersessionid > 0 ||
        $filteruserid > 0 ||
        $filterattemptid > 0 ||
        $incidentsonly ||
        $filtersourcetype !== ''
    ),
    'totalsessions' => $totalsessions,
    'totalcaptures' => $totalcaptures,
    'totalincidents' => $totalincidents,
    'sessions' => $sessions,
    'hassessions' => !empty($sessions),
    'hassessionspagination' => $hassessionspagination,
    'sessionspaginationbar' => $sessionspaginationbar,
    'sessionspaginationsummary' => $sessionspaginationsummary,
    'showtimeline' => $showtimeline,
    'hasselectedsession' => ($selectedsession !== null),
    'selectedsession' => $selectedsession,
    'contexttitle' => $contexttitle,
    'contextsubtitle' => $contextsubtitle,
    'quickpills' => $quickpills,
    'totaltimelinecount' => $totaltimelinecount,
    'haspagination' => $haspagination,
    'paginationbar' => $paginationbar,
    'paginationsummary' => $paginationsummary,
    'timeline' => $timeline,
    'hastimeline' => !empty($timeline),
];

$viewrelateduserid = null;
if ($selectedsession !== null && !empty($selectedsession['userid'])) {
    $viewrelateduserid = (int) $selectedsession['userid'];
} else if ($filteruserid > 0) {
    $viewrelateduserid = $filteruserid;
}
$viewevent = \quizaccess_triview\event\report_viewed::create([
    'context' => $context,
    'relateduserid' => $viewrelateduserid,
    'other' => [
        'quizid' => $quizid,
        'sessionid' => $filtersessionid,
        'attemptid' => $filterattemptid,
        'sourcetype' => $filtersourcetype,
        'incidentsonly' => (int) $incidentsonly,
    ],
]);
$viewevent->trigger();

$PAGE->requires->js_call_amd('quizaccess_triview/report', 'init', []);

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('quizaccess_triview/report', $templatecontext);
echo $OUTPUT->footer();
