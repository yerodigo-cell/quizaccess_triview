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

require_once($CFG->dirroot . '/mod/quiz/backup/moodle2/restore_mod_quiz_access_subplugin.class.php');

/**
 * Defines restore paths and post-execution remapping for TriView Proctor quiz settings, sessions, captures, and files.
 */
class restore_quizaccess_triview_subplugin extends restore_mod_quiz_access_subplugin {
    /** @var array<int, int> Map of new session ID => old attempt ID pending post-attempt remapping. */
    protected array $sessionattemptmap = [];

    /** @var array<int, \stdClass> Pending restored capture entries awaiting attemptid/fileid reconciliation. */
    protected array $pendingcaptures = [];

    /**
     * Defines XML paths handled when restoring quizaccess_triview within a quiz activity.
     *
     * @return restore_path_element[]
     */
    protected function define_quiz_subplugin_structure() {
        $paths = [];

        $paths[] = new restore_path_element('quizaccess_triview_cfg', $this->get_pathfor('/quizaccess_triview_cfg'));

        if ($this->get_setting_value('userinfo')) {
            $paths[] = new restore_path_element(
                'quizaccess_triview_ses',
                $this->get_pathfor('/sessions/quizaccess_triview_ses')
            );
            $paths[] = new restore_path_element(
                'quizaccess_triview_cap',
                $this->get_pathfor('/sessions/quizaccess_triview_ses/captures/quizaccess_triview_cap')
            );
        }

        return $paths;
    }

    /**
     * Restores or updates per-quiz TriView Proctor configuration for the new quiz ID.
     *
     * @param array|\stdClass $data Parsed XML data for quizaccess_triview_cfg.
     * @return void
     */
    public function process_quizaccess_triview_cfg($data): void {
        global $DB;

        $data = (object) $data;
        $quizid = (int) $this->get_new_parentid('quiz');

        $sensitivity = isset($data->audiosensitivity) ? (string) $data->audiosensitivity : 'medium';
        if (!in_array($sensitivity, ['low', 'medium', 'high'], true)) {
            $sensitivity = 'medium';
        }

        $rawfallback = isset($data->mobilefallback) ? (int) $data->mobilefallback : 0;
        if (!in_array($rawfallback, [0, 1, 2], true)) {
            $rawfallback = 0;
        }

        $mobilefallback = 0;
        $mobileusers = null;
        if ($rawfallback === 2) {
            $mobilefallback = 2;
        } else if ($rawfallback === 1 && $this->get_setting_value('userinfo')) {
            $decoded = !empty($data->mobileusers) ? json_decode((string) $data->mobileusers, true) : [];
            $mappedusers = [];
            if (is_array($decoded)) {
                foreach ($decoded as $olduserid) {
                    $olduid = (int) $olduserid;
                    if ($olduid <= 0) {
                        continue;
                    }
                    $newuid = (int) $this->get_mappingid('user', $olduid, 0);
                    if ($newuid > 0 && !in_array($newuid, $mappedusers, true)) {
                        $mappedusers[] = $newuid;
                    }
                }
            }
            if (!empty($mappedusers)) {
                $mobilefallback = 1;
                $mobileusers = json_encode(array_values($mappedusers));
            }
        }

        $record = (object) [
            'quizid' => $quizid,
            'enabled' => !empty($data->enabled) ? 1 : 0,
            'reqwebcam' => isset($data->reqwebcam) ? (!empty($data->reqwebcam) ? 1 : 0) : 1,
            'reqsidecam' => isset($data->reqsidecam) ? (!empty($data->reqsidecam) ? 1 : 0) : 1,
            'reqscreen' => isset($data->reqscreen) ? (!empty($data->reqscreen) ? 1 : 0) : 1,
            'reqaudio' => !empty($data->reqaudio) ? 1 : 0,
            'audiosensitivity' => $sensitivity,
            'shotinterval' => isset($data->shotinterval) ? max(10, min(300, (int) $data->shotinterval)) : 30,
            'strictmonitor' => isset($data->strictmonitor) ? (!empty($data->strictmonitor) ? 1 : 0) : 1,
            'mobilefallback' => $mobilefallback,
            'mobileusers' => $mobileusers,
            'reqfocus' => isset($data->reqfocus) ? (!empty($data->reqfocus) ? 1 : 0) : 1,
            'reqclipboard' => isset($data->reqclipboard) ? (!empty($data->reqclipboard) ? 1 : 0) : 1,
            'reqantiscreenshot' => isset($data->reqantiscreenshot) ? (!empty($data->reqantiscreenshot) ? 1 : 0) : 1,
            'reqwatermark' => isset($data->reqwatermark) ? (!empty($data->reqwatermark) ? 1 : 0) : 1,
            'reqnotranslate' => isset($data->reqnotranslate) ? (!empty($data->reqnotranslate) ? 1 : 0) : 1,
            'retentiondays' => isset($data->retentiondays) ? max(0, (int) $data->retentiondays) : 30,
            'timemodified' => isset($data->timemodified) ? (int) $data->timemodified : time(),
        ];

        $existing = $DB->get_record('quizaccess_triview_cfg', ['quizid' => $quizid]);
        if ($existing) {
            $record->id = (int) $existing->id;
            $DB->update_record('quizaccess_triview_cfg', $record);
        } else {
            $DB->insert_record('quizaccess_triview_cfg', $record);
        }
    }

    /**
     * Restores a proctoring session with a freshly generated unique tokenhash and cleared pairing state.
     *
     * @param array|\stdClass $data Parsed XML data for quizaccess_triview_ses.
     * @return int|null Optional restore_structure_step::SKIP_ALL_CHILDREN flag if user cannot be mapped.
     */
    public function process_quizaccess_triview_ses($data) {
        global $DB;

        $data = (object) $data;
        $oldid = (int) $data->id;
        $quizid = (int) $this->get_new_parentid('quiz');

        $userid = (int) $this->get_mappingid('user', $data->userid, 0);
        if ($userid <= 0) {
            return restore_structure_step::SKIP_ALL_CHILDREN;
        }

        $oldattemptid = !empty($data->attemptid) ? (int) $data->attemptid : 0;
        $mappedattemptid = $oldattemptid > 0 ? (int) $this->get_mappingid('quiz_attempt', $oldattemptid, 0) : 0;

        $allowedstatuses = [
            \quizaccess_triview\local\session_manager::STATUS_PREFLIGHT,
            \quizaccess_triview\local\session_manager::STATUS_ACTIVE,
            \quizaccess_triview\local\session_manager::STATUS_PAUSED,
            \quizaccess_triview\local\session_manager::STATUS_FINISHED,
            \quizaccess_triview\local\session_manager::STATUS_EXPIRED,
        ];
        $status = isset($data->status) ? (string) $data->status : \quizaccess_triview\local\session_manager::STATUS_FINISHED;
        if (!in_array($status, $allowedstatuses, true)) {
            $status = \quizaccess_triview\local\session_manager::STATUS_FINISHED;
        }

        $record = (object) [
            'attemptid' => $mappedattemptid > 0 ? $mappedattemptid : null,
            'quizid' => $quizid,
            'userid' => $userid,
            'tokenhash' => $this->generate_unique_tokenhash(),
            'tokenexpires' => isset($data->tokenexpires) ? (int) $data->tokenexpires : 0,
            'mobilepaired' => 0,
            'isfallbackmobile' => !empty($data->isfallbackmobile) ? 1 : 0,
            'lastheartbeat' => isset($data->lastheartbeat) ? (int) $data->lastheartbeat : 0,
            'pcactiveuntil' => 0,
            'status' => $status,
            'consenttime' => isset($data->consenttime) ? (int) $data->consenttime : 0,
            'timecreated' => isset($data->timecreated) ? (int) $data->timecreated : 0,
            'timemodified' => isset($data->timemodified) ? (int) $data->timemodified : 0,
        ];

        $newitemid = (int) $DB->insert_record('quizaccess_triview_ses', $record);
        $this->set_mapping('quizaccess_triview_ses', $oldid, $newitemid, true);

        if ($oldattemptid > 0 && $mappedattemptid <= 0) {
            $this->sessionattemptmap[$newitemid] = $oldattemptid;
        }

        return null;
    }

    /**
     * Restores a proctoring capture or telemetry incident record linked to its restored session.
     *
     * @param array|\stdClass $data Parsed XML data for quizaccess_triview_cap.
     * @return void
     */
    public function process_quizaccess_triview_cap($data): void {
        global $DB;

        $data = (object) $data;
        $oldid = (int) $data->id;

        $oldsessionid = !empty($data->sessionid)
            ? (int) $data->sessionid
            : (int) $this->get_old_parentid('quizaccess_triview_ses');
        $newsessionid = $oldsessionid > 0
            ? (int) $this->get_mappingid('quizaccess_triview_ses', $oldsessionid, 0)
            : (int) $this->get_new_parentid('quizaccess_triview_ses');
        if ($newsessionid <= 0) {
            return;
        }

        $userid = (int) $this->get_mappingid('user', $data->userid, 0);
        if ($userid <= 0) {
            return;
        }

        $oldattemptid = !empty($data->attemptid) ? (int) $data->attemptid : 0;
        $mappedattemptid = $oldattemptid > 0 ? (int) $this->get_mappingid('quiz_attempt', $oldattemptid, 0) : 0;

        $allowedsourcetypes = ['webcam', 'sidecam', 'screen', 'audio', 'focus', 'clipboard', 'translate'];
        $sourcetype = isset($data->sourcetype) ? (string) $data->sourcetype : '';
        if (!in_array($sourcetype, $allowedsourcetypes, true)) {
            return;
        }

        $record = (object) [
            'sessionid' => $newsessionid,
            'attemptid' => $mappedattemptid > 0 ? $mappedattemptid : null,
            'userid' => $userid,
            'sourcetype' => $sourcetype,
            'fileid' => null,
            'incidentflag' => !empty($data->incidentflag) ? 1 : 0,
            'notes' => $data->notes ?? null,
            'timecreated' => isset($data->timecreated) ? (int) $data->timecreated : 0,
        ];

        $newcapid = (int) $DB->insert_record('quizaccess_triview_cap', $record);
        $this->set_mapping('quizaccess_triview_cap', $oldid, $newcapid);

        $this->pendingcaptures[] = (object) [
            'capid' => $newcapid,
            'oldsessionid' => $oldsessionid,
            'newsessionid' => $newsessionid,
            'oldattemptid' => $oldattemptid,
            'mappedattemptid' => $mappedattemptid,
            'sourcetype' => (string) $data->sourcetype,
            'oldfileid' => !empty($data->fileid) ? (int) $data->fileid : 0,
            'filepath' => isset($data->filepath) ? (string) $data->filepath : '',
            'filename' => isset($data->filename) ? (string) $data->filename : '',
            'timecreated' => isset($data->timecreated) ? (int) $data->timecreated : 0,
        ];
    }

    /**
     * Restores related capture files, remaps attempt IDs, and links capture rows to new file IDs.
     *
     * Quiz attempts are restored after quiz subplugin paths in restore_quiz_activity_structure_step,
     * so quiz_attempt mappings and restored file records are only guaranteed to exist here.
     *
     * @return void
     */
    protected function after_execute_quiz(): void {
        global $DB;

        if (!$this->get_setting_value('userinfo')) {
            return;
        }

        $this->add_related_files('quizaccess_triview', 'captures', 'quizaccess_triview_ses');

        foreach ($this->sessionattemptmap as $newsessionid => $oldattemptid) {
            $newattemptid = (int) $this->get_mappingid('quiz_attempt', $oldattemptid, 0);
            if ($newattemptid > 0) {
                $DB->set_field('quizaccess_triview_ses', 'attemptid', $newattemptid, ['id' => $newsessionid]);
            }
        }

        if (empty($this->pendingcaptures)) {
            return;
        }

        $fs = get_file_storage();
        $contextid = (int) $this->task->get_contextid();
        $sessionfilescache = [];

        foreach ($this->pendingcaptures as $cap) {
            $update = new \stdClass();
            $dirty = false;

            if ($cap->oldattemptid > 0 && $cap->mappedattemptid <= 0) {
                $newattemptid = (int) $this->get_mappingid('quiz_attempt', $cap->oldattemptid, 0);
                if ($newattemptid > 0) {
                    $update->attemptid = $newattemptid;
                    $dirty = true;
                }
            }

            $storedfile = null;
            if ($cap->filename !== '') {
                $filepath = $cap->filepath !== '' ? $cap->filepath : '/' . $cap->sourcetype . '/';
                $pathnamehash = $fs::get_pathname_hash(
                    $contextid,
                    'quizaccess_triview',
                    'captures',
                    $cap->newsessionid,
                    $filepath,
                    $cap->filename
                );
                $candidate = $fs->get_file_by_hash($pathnamehash);
                if ($candidate && !$candidate->is_directory()) {
                    $storedfile = $candidate;
                }
            } else if ($cap->oldfileid > 0) {
                if (!isset($sessionfilescache[$cap->newsessionid])) {
                    $sessionfilescache[$cap->newsessionid] = $fs->get_area_files(
                        $contextid,
                        'quizaccess_triview',
                        'captures',
                        $cap->newsessionid,
                        'id ASC',
                        false
                    );
                }
                $prefix = sprintf('%s_%d_%d_', $cap->sourcetype, $cap->oldsessionid, $cap->timecreated);
                foreach ($sessionfilescache[$cap->newsessionid] as $candidate) {
                    if (strpos($candidate->get_filename(), $prefix) === 0) {
                        $storedfile = $candidate;
                        break;
                    }
                }
            }

            if ($storedfile) {
                $update->fileid = (int) $storedfile->get_id();
                $dirty = true;
            }

            if ($dirty) {
                $update->id = $cap->capid;
                $DB->update_record('quizaccess_triview_cap', $update);
            }
        }
    }

    /**
     * Generates a fresh 64-character SHA-256 hex token hash guaranteed unique in quizaccess_triview_ses.
     *
     * @return string 64-character lowercase hexadecimal SHA-256 hash.
     */
    private function generate_unique_tokenhash(): string {
        global $DB;

        do {
            $tokenhash = hash('sha256', random_bytes(32));
        } while ($DB->record_exists('quizaccess_triview_ses', ['tokenhash' => $tokenhash]));

        return $tokenhash;
    }
}
