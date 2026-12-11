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

namespace quizaccess_triview\task;

use quizaccess_triview\local\session_manager;

/**
 * Enforces per-quiz capture retention policies configured in quizaccess_triview_cfg.
 */
class purge_captures_task extends \core\task\scheduled_task {
    /** @var int Batch size for deleting capture database rows. */
    private const BATCH_SIZE = 500;

    /**
     * Returns localized task name shown in Site administration.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_purge_captures', 'quizaccess_triview');
    }

    /**
     * Purges expired stored WebP files, capture metadata rows, and empty stale sessions.
     *
     * @return void
     */
    public function execute(): void {
        global $DB;

        $daysecs = defined('DAYSECS') ? DAYSECS : 86400;
        $now = time();
        $fs = get_file_storage();

        $totalfiles = 0;
        $totalcaps = 0;
        $totalsessions = 0;

        $configs = $DB->get_records_select('quizaccess_triview_cfg', 'retentiondays > 0');
        foreach ($configs as $cfg) {
            $quizid = (int) $cfg->quizid;
            $cutoff = $now - ((int) $cfg->retentiondays * $daysecs);

            $rs = $DB->get_recordset_sql(
                "SELECT c.id, c.fileid
                   FROM {quizaccess_triview_cap} c
                   JOIN {quizaccess_triview_ses} s ON s.id = c.sessionid
              LEFT JOIN {quiz_attempts} qa ON qa.id = s.attemptid
                  WHERE s.quizid = :quizid
                    AND c.timecreated < :cutoff
                    AND (
                        s.status IN (:stfin, :stexp)
                        OR (s.tokenexpires > 0 AND s.tokenexpires < :now AND (qa.id IS NULL OR qa.state <> :stinprogress))
                    )",
                [
                    'quizid' => $quizid,
                    'cutoff' => $cutoff,
                    'stfin' => session_manager::STATUS_FINISHED,
                    'stexp' => session_manager::STATUS_EXPIRED,
                    'now' => $now,
                    'stinprogress' => 'inprogress',
                ]
            );

            $batch = [];
            foreach ($rs as $cap) {
                $batch[] = $cap;
                if (count($batch) >= self::BATCH_SIZE) {
                    [$filesdeleted, $capsdeleted] = $this->delete_capture_batch($batch, $fs);
                    $totalfiles += $filesdeleted;
                    $totalcaps += $capsdeleted;
                    $batch = [];
                }
            }
            $rs->close();

            if (!empty($batch)) {
                [$filesdeleted, $capsdeleted] = $this->delete_capture_batch($batch, $fs);
                $totalfiles += $filesdeleted;
                $totalcaps += $capsdeleted;
            }

            // Clean up closed or expired sessions whose captures have all been purged.
            $emptysessions = $DB->get_fieldset_sql(
                "SELECT s.id
                   FROM {quizaccess_triview_ses} s
                  WHERE s.quizid = :quizid
                    AND (s.status IN (:stfin, :stexp) OR (s.tokenexpires > 0 AND s.tokenexpires < :expcutoff))
                    AND s.timemodified < :cutoff
                    AND NOT EXISTS (
                        SELECT 1 FROM {quizaccess_triview_cap} c WHERE c.sessionid = s.id
                    )",
                [
                    'quizid' => $quizid,
                    'stfin' => session_manager::STATUS_FINISHED,
                    'stexp' => session_manager::STATUS_EXPIRED,
                    'expcutoff' => $cutoff,
                    'cutoff' => $cutoff,
                ]
            );

            if (!empty($emptysessions)) {
                $cm = get_coursemodule_from_instance('quiz', $quizid, 0, false, IGNORE_MISSING);
                $context = $cm ? \context_module::instance((int) $cm->id, IGNORE_MISSING) : null;
                foreach (array_chunk($emptysessions, self::BATCH_SIZE) as $chunk) {
                    foreach ($chunk as $sid) {
                        if ($context) {
                            $fs->delete_area_files($context->id, 'quizaccess_triview', 'captures', (int) $sid);
                        }
                        session_manager::clear_grace_tokens((int) $sid);
                    }
                    $DB->delete_records_list('quizaccess_triview_ses', 'id', $chunk);
                    $totalsessions += count($chunk);
                }
            }
        }

        // Purge abandoned unstarted preflight sessions older than 24 hours regardless of quiz retentiondays.
        $preflightcutoff = $now - $daysecs;
        $stalepreflight = $DB->get_records_select(
            'quizaccess_triview_ses',
            'status = :stpre AND (attemptid IS NULL OR attemptid = 0) AND timecreated < :tccutoff AND timemodified < :tmcutoff',
            [
                'stpre' => session_manager::STATUS_PREFLIGHT,
                'tccutoff' => $preflightcutoff,
                'tmcutoff' => $preflightcutoff,
            ],
            '',
            'id, quizid'
        );

        $contextcache = [];
        foreach (array_chunk($stalepreflight, self::BATCH_SIZE) as $chunk) {
            $chunkids = array_map(static function (\stdClass $rec): int {
                return (int) $rec->id;
            }, $chunk);
            $caps = $DB->get_records_list('quizaccess_triview_cap', 'sessionid', $chunkids, '', 'id, fileid');
            if (!empty($caps)) {
                [$filesdeleted, $capsdeleted] = $this->delete_capture_batch($caps, $fs);
                $totalfiles += $filesdeleted;
                $totalcaps += $capsdeleted;
            }
            foreach ($chunk as $rec) {
                $qkey = (int) $rec->quizid;
                if (!array_key_exists($qkey, $contextcache)) {
                    $cm = get_coursemodule_from_instance('quiz', $qkey, 0, false, IGNORE_MISSING);
                    $contextcache[$qkey] = $cm ? \context_module::instance((int) $cm->id, IGNORE_MISSING) : null;
                }
                if ($contextcache[$qkey]) {
                    $fs->delete_area_files($contextcache[$qkey]->id, 'quizaccess_triview', 'captures', (int) $rec->id);
                }
                session_manager::clear_grace_tokens((int) $rec->id);
            }
            $DB->delete_records_list('quizaccess_triview_ses', 'id', $chunkids);
            $totalsessions += count($chunkids);
        }

        $purgedtokens = session_manager::purge_expired_grace_tokens($now);

        mtrace(
            "quizaccess_triview: purged {$totalfiles} files, {$totalcaps} capture rows, " .
            "{$totalsessions} sessions, {$purgedtokens} grace tokens."
        );
    }

    /**
     * Deletes a batch of capture records and their underlying stored Moodle files.
     *
     * @param array $caps Array of capture objects containing id and fileid.
     * @param \file_storage $fs Moodle file storage instance.
     * @return array{0: int, 1: int} Counts of deleted files and deleted capture rows.
     */
    private function delete_capture_batch(array $caps, \file_storage $fs): array {
        global $DB;

        $filesdeleted = 0;
        $deleteids = [];
        foreach ($caps as $cap) {
            if (!empty($cap->fileid)) {
                $file = $fs->get_file_by_id((int) $cap->fileid);
                if ($file) {
                    $file->delete();
                    $filesdeleted++;
                }
            }
            $deleteids[] = (int) $cap->id;
        }

        if (!empty($deleteids)) {
            $DB->delete_records_list('quizaccess_triview_cap', 'id', $deleteids);
        }

        return [$filesdeleted, count($deleteids)];
    }
}
