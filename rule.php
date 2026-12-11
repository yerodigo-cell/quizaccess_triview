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

use mod_quiz\form\preflight_check_form;
use mod_quiz\local\access_rule_base;
use mod_quiz\quiz_settings;
use quizaccess_triview\local\session_manager;

/**
 * Quiz access rule enforcing multi-angle proctoring preflight, attempt monitoring, and reporting access.
 */
class quizaccess_triview extends access_rule_base {
    /** @var int Maximum enrolled student options pre-rendered inline before switching to AJAX user search. */
    private const MAX_INLINE_USER_OPTIONS = 300;

    /** @var int|null Session ID validated during preflight form submission. */
    private ?int $validatedsessionid = null;

    /**
     * Factory method returning an instance when TriView Proctor is enabled on the quiz.
     *
     * @param quiz_settings $quizobj Quiz settings wrapper.
     * @param int $timenow Current timestamp.
     * @param bool $canignoretimelimits Whether user can ignore time limits.
     * @return self|null
     */
    public static function make(quiz_settings $quizobj, $timenow, $canignoretimelimits) {
        if (empty($quizobj->get_quiz()->triview_enabled)) {
            return null;
        }

        return new self($quizobj, $timenow);
    }

    /**
     * Adds TriView Proctor configuration fields to the quiz settings form.
     *
     * @param mod_quiz_mod_form $quizform Quiz module settings form.
     * @param MoodleQuickForm $mform Underlying QuickForm instance.
     * @return void
     */
    public static function add_settings_form_fields(mod_quiz_mod_form $quizform, MoodleQuickForm $mform) {
        global $DB;

        $context = $quizform->get_context();
        if (!has_capability('quizaccess/triview:manage', $context)) {
            return;
        }

        $mform->addElement('header', 'triviewheader', get_string('setting_header', 'quizaccess_triview'));

        $mform->addElement('advcheckbox', 'triview_enabled', get_string('enabled', 'quizaccess_triview'));
        $mform->addHelpButton('triview_enabled', 'enabled', 'quizaccess_triview');
        $mform->setDefault('triview_enabled', 0);

        $mform->addElement('advcheckbox', 'triview_reqwebcam', get_string('reqwebcam', 'quizaccess_triview'));
        $mform->addHelpButton('triview_reqwebcam', 'reqwebcam', 'quizaccess_triview');
        $mform->setDefault('triview_reqwebcam', 1);
        $mform->hideIf('triview_reqwebcam', 'triview_enabled', 'notchecked');

        $mform->addElement('advcheckbox', 'triview_reqsidecam', get_string('reqsidecam', 'quizaccess_triview'));
        $mform->addHelpButton('triview_reqsidecam', 'reqsidecam', 'quizaccess_triview');
        $mform->setDefault('triview_reqsidecam', 1);
        $mform->hideIf('triview_reqsidecam', 'triview_enabled', 'notchecked');

        $mform->addElement('advcheckbox', 'triview_reqscreen', get_string('reqscreen', 'quizaccess_triview'));
        $mform->addHelpButton('triview_reqscreen', 'reqscreen', 'quizaccess_triview');
        $mform->setDefault('triview_reqscreen', 1);
        $mform->hideIf('triview_reqscreen', 'triview_enabled', 'notchecked');

        $mform->addElement('advcheckbox', 'triview_strictmonitor', get_string('strictmonitor', 'quizaccess_triview'));
        $mform->addHelpButton('triview_strictmonitor', 'strictmonitor', 'quizaccess_triview');
        $mform->setDefault('triview_strictmonitor', 1);
        $mform->hideIf('triview_strictmonitor', 'triview_enabled', 'notchecked');
        $mform->hideIf('triview_strictmonitor', 'triview_reqscreen', 'notchecked');

        $mobilefallbackoptions = [
            0 => get_string('mobilefallback_none', 'quizaccess_triview'),
            1 => get_string('mobilefallback_users', 'quizaccess_triview'),
            2 => get_string('mobilefallback_all', 'quizaccess_triview'),
        ];
        $mform->addElement(
            'select',
            'triview_mobilefallback',
            get_string('mobilefallback', 'quizaccess_triview'),
            $mobilefallbackoptions
        );
        $mform->addHelpButton('triview_mobilefallback', 'mobilefallback', 'quizaccess_triview');
        $mform->setDefault('triview_mobilefallback', 0);
        $mform->hideIf('triview_mobilefallback', 'triview_enabled', 'notchecked');
        $mform->hideIf('triview_mobilefallback', 'triview_reqscreen', 'notchecked');

        $canviewemail = has_capability('moodle/site:viewuseridentity', $context) &&
            in_array('email', \core_user\fields::get_identity_fields($context), true);

        $course = $quizform->get_course();
        $cm = $quizform->get_coursemodule();
        $accessiblegroupids = session_manager::get_accessible_group_ids($course, $cm, $context);
        $grouprestricted = ($accessiblegroupids !== null);

        $userfields = 'u.id, u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic, ' .
            'u.middlename, u.alternatename, u.email';
        $formatoption = static function (\stdClass $user) use ($canviewemail): string {
            $label = fullname($user);
            if ($canviewemail && !empty($user->email)) {
                $label .= ' (' . $user->email . ')';
            }
            return $label;
        };

        $useroptions = [];
        $useajaxselector = false;

        if ($grouprestricted) {
            if (!empty($accessiblegroupids)) {
                foreach ($accessiblegroupids as $gid) {
                    $remaining = self::MAX_INLINE_USER_OPTIONS - count($useroptions);
                    if ($remaining <= 0) {
                        break;
                    }
                    $groupusers = get_enrolled_users(
                        $context,
                        'mod/quiz:attempt',
                        (int) $gid,
                        $userfields,
                        'u.lastname ASC, u.firstname ASC',
                        0,
                        $remaining,
                        true
                    );
                    foreach ($groupusers as $user) {
                        $uid = (int) $user->id;
                        if (!isset($useroptions[$uid])) {
                            $useroptions[$uid] = $formatoption($user);
                        }
                    }
                }
            }
        } else {
            $enrolledcount = count_enrolled_users($context, 'mod/quiz:attempt', 0, true);
            if ($enrolledcount > self::MAX_INLINE_USER_OPTIONS) {
                $useajaxselector = true;
            } else if ($enrolledcount > 0) {
                $enrolled = get_enrolled_users(
                    $context,
                    'mod/quiz:attempt',
                    0,
                    $userfields,
                    'u.lastname ASC, u.firstname ASC',
                    0,
                    self::MAX_INLINE_USER_OPTIONS,
                    true
                );
                foreach ($enrolled as $user) {
                    $useroptions[(int) $user->id] = $formatoption($user);
                }
            }
        }

        $instance = $quizform->get_instance();
        if (!empty($instance)) {
            $existingcfg = $DB->get_record('quizaccess_triview_cfg', ['quizid' => (int) $instance], 'mobileusers');
            if ($existingcfg && !empty($existingcfg->mobileusers)) {
                $savedids = session_manager::parse_mobile_user_ids($existingcfg->mobileusers);
                $missingids = array_values(array_diff($savedids, array_keys($useroptions)));
                if (!empty($missingids) && (!$grouprestricted || !empty($accessiblegroupids))) {
                    [$insql, $inparams] = $DB->get_in_or_equal($missingids, SQL_PARAMS_NAMED, 'musr');
                    $extrawhere = "u.deleted = 0 AND u.id {$insql}";
                    if ($grouprestricted) {
                        [$grpsql, $grpparams] = session_manager::get_accessible_group_filter_sql(
                            $course,
                            $cm,
                            $context,
                            'u.id',
                            'musrgrp'
                        );
                        if ($grpsql !== '') {
                            $extrawhere .= " AND {$grpsql}";
                            $inparams += $grpparams;
                        }
                    }
                    $extrausers = $DB->get_records_sql(
                        "SELECT {$userfields}
                           FROM {user} u
                          WHERE {$extrawhere}
                       ORDER BY u.lastname ASC, u.firstname ASC",
                        $inparams
                    );
                    foreach ($extrausers as $user) {
                        $useroptions[(int) $user->id] = $formatoption($user);
                    }
                }
            }
        }

        $autocompleteattrs = [
            'multiple' => true,
            'noselectionstring' => get_string('mobileusers_placeholder', 'quizaccess_triview'),
        ];
        if ($useajaxselector) {
            $autocompleteattrs['ajax'] = 'core_user/form_user_selector';
        }
        $mform->addElement(
            'autocomplete',
            'triview_mobileusers',
            get_string('mobileusers', 'quizaccess_triview'),
            $useroptions,
            $autocompleteattrs
        );
        $elindex = $mform->_elementIndex['triview_mobileusers'] ?? null;
        if ($elindex !== null && class_exists('\MoodleQuickForm_autocomplete')) {
            $replacement = new class (
                'triview_mobileusers',
                get_string('mobileusers', 'quizaccess_triview'),
                $useroptions,
                $autocompleteattrs
            ) extends \MoodleQuickForm_autocomplete {
                /**
                 * Decodes JSON-encoded user ID arrays from database settings before delegating to select::setValue().
                 *
                 * @param mixed $value JSON string, integer array, or scalar selection value.
                 * @return bool
                 */
                public function setValue($value) { // phpcs:ignore moodle.NamingConventions.ValidFunctionName.LowercaseMethod
                    if (is_string($value)) {
                        $trimmed = trim($value);
                        if ($trimmed === '' || $trimmed[0] === '[') {
                            $value = session_manager::parse_mobile_user_ids($trimmed);
                        }
                    } else if (is_array($value)) {
                        $value = session_manager::parse_mobile_user_ids($value);
                    }
                    if (is_array($value)) {
                        $value = array_map('strval', $value);
                    }
                    return parent::setValue($value);
                }
            };
            $mform->_elements[$elindex] = $replacement;
            $replacement->onQuickFormEvent('updateValue', null, $mform);
        }
        $mform->addHelpButton('triview_mobileusers', 'mobileusers', 'quizaccess_triview');
        $mform->setDefault('triview_mobileusers', []);
        $mform->hideIf('triview_mobileusers', 'triview_enabled', 'notchecked');
        $mform->hideIf('triview_mobileusers', 'triview_reqscreen', 'notchecked');
        $mform->hideIf('triview_mobileusers', 'triview_mobilefallback', 'neq', 1);

        $mform->addElement('advcheckbox', 'triview_reqfocus', get_string('reqfocus', 'quizaccess_triview'));
        $mform->addHelpButton('triview_reqfocus', 'reqfocus', 'quizaccess_triview');
        $mform->setDefault('triview_reqfocus', 1);
        $mform->hideIf('triview_reqfocus', 'triview_enabled', 'notchecked');

        $mform->addElement('advcheckbox', 'triview_reqclipboard', get_string('reqclipboard', 'quizaccess_triview'));
        $mform->addHelpButton('triview_reqclipboard', 'reqclipboard', 'quizaccess_triview');
        $mform->setDefault('triview_reqclipboard', 1);
        $mform->hideIf('triview_reqclipboard', 'triview_enabled', 'notchecked');

        $mform->addElement('advcheckbox', 'triview_reqantiscreenshot', get_string('reqantiscreenshot', 'quizaccess_triview'));
        $mform->addHelpButton('triview_reqantiscreenshot', 'reqantiscreenshot', 'quizaccess_triview');
        $mform->setDefault('triview_reqantiscreenshot', 1);
        $mform->hideIf('triview_reqantiscreenshot', 'triview_enabled', 'notchecked');

        $mform->addElement('advcheckbox', 'triview_reqwatermark', get_string('reqwatermark', 'quizaccess_triview'));
        $mform->addHelpButton('triview_reqwatermark', 'reqwatermark', 'quizaccess_triview');
        $mform->setDefault('triview_reqwatermark', 1);
        $mform->hideIf('triview_reqwatermark', 'triview_enabled', 'notchecked');

        $mform->addElement('advcheckbox', 'triview_reqnotranslate', get_string('reqnotranslate', 'quizaccess_triview'));
        $mform->addHelpButton('triview_reqnotranslate', 'reqnotranslate', 'quizaccess_triview');
        $mform->setDefault('triview_reqnotranslate', 1);
        $mform->hideIf('triview_reqnotranslate', 'triview_enabled', 'notchecked');

        $mform->addElement('advcheckbox', 'triview_reqaudio', get_string('reqaudio', 'quizaccess_triview'));
        $mform->addHelpButton('triview_reqaudio', 'reqaudio', 'quizaccess_triview');
        $mform->setDefault('triview_reqaudio', 0);
        $mform->hideIf('triview_reqaudio', 'triview_enabled', 'notchecked');

        $sensitivityoptions = [
            'low' => get_string('audiosensitivity_low', 'quizaccess_triview'),
            'medium' => get_string('audiosensitivity_medium', 'quizaccess_triview'),
            'high' => get_string('audiosensitivity_high', 'quizaccess_triview'),
        ];
        $mform->addElement(
            'select',
            'triview_audiosensitivity',
            get_string('audiosensitivity', 'quizaccess_triview'),
            $sensitivityoptions
        );
        $mform->addHelpButton('triview_audiosensitivity', 'audiosensitivity', 'quizaccess_triview');
        $mform->setDefault('triview_audiosensitivity', 'medium');
        $mform->hideIf('triview_audiosensitivity', 'triview_enabled', 'notchecked');
        $mform->hideIf('triview_audiosensitivity', 'triview_reqaudio', 'eq', 0);

        $mform->addElement('text', 'triview_shotinterval', get_string('shotinterval', 'quizaccess_triview'), ['size' => 5]);
        $mform->setType('triview_shotinterval', PARAM_INT);
        $mform->addHelpButton('triview_shotinterval', 'shotinterval', 'quizaccess_triview');
        $mform->setDefault('triview_shotinterval', 30);
        $mform->hideIf('triview_shotinterval', 'triview_enabled', 'notchecked');

        $mform->addElement('text', 'triview_retentiondays', get_string('retentiondays', 'quizaccess_triview'), ['size' => 5]);
        $mform->setType('triview_retentiondays', PARAM_INT);
        $mform->addHelpButton('triview_retentiondays', 'retentiondays', 'quizaccess_triview');
        $mform->setDefault('triview_retentiondays', 30);
        $mform->hideIf('triview_retentiondays', 'triview_enabled', 'notchecked');
    }

    /**
     * Validates TriView settings submitted on the quiz form.
     *
     * @param array $errors Existing validation errors.
     * @param array $data Submitted form values.
     * @param array $files Uploaded files.
     * @param mod_quiz_mod_form $quizform Quiz module settings form.
     * @return array Updated errors array.
     */
    public static function validate_settings_form_fields(
        array $errors,
        array $data,
        $files,
        mod_quiz_mod_form $quizform
    ) {
        if (!empty($data['triview_enabled'])) {
            $interval = isset($data['triview_shotinterval']) ? (int) $data['triview_shotinterval'] : 0;
            if ($interval < 10 || $interval > 300) {
                $errors['triview_shotinterval'] = get_string('shotinterval_error', 'quizaccess_triview');
            }

            if (isset($data['triview_retentiondays']) && (int) $data['triview_retentiondays'] < 0) {
                $errors['triview_retentiondays'] = get_string('retentiondays_error', 'quizaccess_triview');
            }
        }

        return $errors;
    }

    /**
     * Persists TriView settings into quizaccess_triview_cfg when quiz is saved.
     *
     * @param \stdClass $quiz Quiz record including submitted form properties.
     * @return void
     */
    public static function save_settings($quiz) {
        global $DB;

        if (!property_exists($quiz, 'triview_enabled')) {
            return;
        }

        $cm = null;
        $context = null;
        $cmid = !empty($quiz->coursemodule) ? (int) $quiz->coursemodule : 0;
        if ($cmid > 0) {
            $cm = get_coursemodule_from_id('quiz', $cmid, 0, false, IGNORE_MISSING);
        } else if (!empty($quiz->id)) {
            $cm = get_coursemodule_from_instance('quiz', (int) $quiz->id, 0, false, IGNORE_MISSING);
            $cmid = $cm ? (int) $cm->id : 0;
        }
        if ($cmid > 0) {
            $context = \context_module::instance($cmid, IGNORE_MISSING);
        }
        if ($context && isloggedin() && !isguestuser() && !has_capability('quizaccess/triview:manage', $context)) {
            return;
        }

        $now = time();
        $existing = $DB->get_record('quizaccess_triview_cfg', ['quizid' => (int) $quiz->id]);

        $sensitivity = isset($quiz->triview_audiosensitivity) ? (string) $quiz->triview_audiosensitivity : 'medium';
        if (!in_array($sensitivity, ['low', 'medium', 'high'], true)) {
            $sensitivity = 'medium';
        }

        $mobilefallback = isset($quiz->triview_mobilefallback) ? (int) $quiz->triview_mobilefallback : 0;
        if (!in_array($mobilefallback, [0, 1, 2], true)) {
            $mobilefallback = 0;
        }
        if ($mobilefallback === 1) {
            $cleanusers = session_manager::parse_mobile_user_ids($quiz->triview_mobileusers ?? []);
            if (!empty($cleanusers)) {
                [$uinsql, $uinparams] = $DB->get_in_or_equal($cleanusers, SQL_PARAMS_NAMED, 'svusr');
                $cleanusers = array_map('intval', $DB->get_fieldset_select(
                    'user',
                    'id',
                    "deleted = 0 AND id {$uinsql}",
                    $uinparams
                ));
            }
            if ($context && $cm && isloggedin() && !isguestuser()) {
                $course = get_course((int) $cm->course);
                $accessiblegids = session_manager::get_accessible_group_ids($course, $cm, $context);
                if ($accessiblegids !== null) {
                    $cleanusers = array_values(array_filter(
                        $cleanusers,
                        static fn(int $uid): bool => session_manager::can_viewer_access_user($course, $cm, $context, $uid)
                    ));
                    if ($existing && !empty($existing->mobileusers)) {
                        $prevusers = session_manager::parse_mobile_user_ids($existing->mobileusers);
                        foreach ($prevusers as $prevuid) {
                            if (!session_manager::can_viewer_access_user($course, $cm, $context, $prevuid)) {
                                $cleanusers[] = $prevuid;
                            }
                        }
                        $cleanusers = array_values(array_unique($cleanusers));
                    }
                }
            }
            $mobileusers = empty($cleanusers) ? null : json_encode($cleanusers);
        } else {
            $mobileusers = null;
        }

        $record = (object) [
            'quizid' => (int) $quiz->id,
            'enabled' => !empty($quiz->triview_enabled) ? 1 : 0,
            'reqwebcam' => isset($quiz->triview_reqwebcam) ? (!empty($quiz->triview_reqwebcam) ? 1 : 0) : 1,
            'reqsidecam' => isset($quiz->triview_reqsidecam) ? (!empty($quiz->triview_reqsidecam) ? 1 : 0) : 1,
            'reqscreen' => isset($quiz->triview_reqscreen) ? (!empty($quiz->triview_reqscreen) ? 1 : 0) : 1,
            'reqaudio' => !empty($quiz->triview_reqaudio) ? 1 : 0,
            'audiosensitivity' => $sensitivity,
            'shotinterval' => isset($quiz->triview_shotinterval)
                ? max(10, min(300, (int) $quiz->triview_shotinterval))
                : 30,
            'strictmonitor' => isset($quiz->triview_strictmonitor) ? (!empty($quiz->triview_strictmonitor) ? 1 : 0) : 1,
            'mobilefallback' => $mobilefallback,
            'mobileusers' => $mobileusers,
            'reqfocus' => isset($quiz->triview_reqfocus) ? (!empty($quiz->triview_reqfocus) ? 1 : 0) : 1,
            'reqclipboard' => isset($quiz->triview_reqclipboard) ? (!empty($quiz->triview_reqclipboard) ? 1 : 0) : 1,
            'reqantiscreenshot' => isset($quiz->triview_reqantiscreenshot)
                ? (!empty($quiz->triview_reqantiscreenshot) ? 1 : 0)
                : 1,
            'reqwatermark' => isset($quiz->triview_reqwatermark) ? (!empty($quiz->triview_reqwatermark) ? 1 : 0) : 1,
            'reqnotranslate' => isset($quiz->triview_reqnotranslate) ? (!empty($quiz->triview_reqnotranslate) ? 1 : 0) : 1,
            'retentiondays' => isset($quiz->triview_retentiondays) ? max(0, (int) $quiz->triview_retentiondays) : 30,
            'timemodified' => $now,
        ];

        if ($existing) {
            $record->id = $existing->id;
            $DB->update_record('quizaccess_triview_cfg', $record);
        } else {
            $DB->insert_record('quizaccess_triview_cfg', $record);
        }
        session_manager::clear_quiz_config_cache((int) $quiz->id);
    }

    /**
     * Removes TriView configuration, stored capture files, and related proctoring records when a quiz is deleted.
     *
     * @param \stdClass $quiz Quiz record being deleted.
     * @return void
     */
    public static function delete_settings($quiz) {
        global $DB;

        $quizid = (int) $quiz->id;
        $fs = get_file_storage();

        $cmid = !empty($quiz->cmid) ? (int) $quiz->cmid : 0;
        if ($cmid <= 0) {
            $cm = get_coursemodule_from_instance('quiz', $quizid, 0, false, IGNORE_MISSING);
            $cmid = $cm ? (int) $cm->id : 0;
        }

        $context = $cmid > 0 ? \context_module::instance($cmid, IGNORE_MISSING) : null;
        if ($context) {
            $fs->delete_area_files($context->id, 'quizaccess_triview', 'captures');
        }

        $sessionids = $DB->get_fieldset_select('quizaccess_triview_ses', 'id', 'quizid = :quizid', ['quizid' => $quizid]);
        if (!empty($sessionids)) {
            if (!$context) {
                $caps = $DB->get_records_list('quizaccess_triview_cap', 'sessionid', $sessionids, '', 'id, fileid');
                foreach ($caps as $cap) {
                    if (!empty($cap->fileid)) {
                        $file = $fs->get_file_by_id((int) $cap->fileid);
                        if ($file) {
                            $file->delete();
                        }
                    }
                }
            }
            $DB->delete_records_list('quizaccess_triview_cap', 'sessionid', $sessionids);
            foreach ($sessionids as $sid) {
                session_manager::clear_grace_tokens((int) $sid);
            }
        }
        $DB->delete_records('quizaccess_triview_ses', ['quizid' => $quizid]);
        $DB->delete_records('quizaccess_triview_cfg', ['quizid' => $quizid]);
        session_manager::clear_quiz_config_cache($quizid);
    }

    /**
     * Returns SQL fragments to load TriView quiz settings alongside the quiz record.
     *
     * @param int $quizid Quiz ID.
     * @return array{0: string, 1: string, 2: array}
     */
    public static function get_settings_sql($quizid) {
        return [
            'triviewcfg.enabled AS triview_enabled, ' .
            'triviewcfg.reqwebcam AS triview_reqwebcam, ' .
            'triviewcfg.reqsidecam AS triview_reqsidecam, ' .
            'triviewcfg.reqscreen AS triview_reqscreen, ' .
            'triviewcfg.reqaudio AS triview_reqaudio, ' .
            'triviewcfg.audiosensitivity AS triview_audiosensitivity, ' .
            'triviewcfg.shotinterval AS triview_shotinterval, ' .
            'triviewcfg.strictmonitor AS triview_strictmonitor, ' .
            'triviewcfg.mobilefallback AS triview_mobilefallback, ' .
            'triviewcfg.mobileusers AS triview_mobileusers, ' .
            'triviewcfg.reqfocus AS triview_reqfocus, ' .
            'triviewcfg.reqclipboard AS triview_reqclipboard, ' .
            'triviewcfg.reqantiscreenshot AS triview_reqantiscreenshot, ' .
            'triviewcfg.reqwatermark AS triview_reqwatermark, ' .
            'triviewcfg.reqnotranslate AS triview_reqnotranslate, ' .
            'triviewcfg.retentiondays AS triview_retentiondays',
            'LEFT JOIN {quizaccess_triview_cfg} triviewcfg ON triviewcfg.quizid = quiz.id',
            [],
        ];
    }

    /**
     * Returns descriptive notices and teacher report button on the quiz view page.
     *
     * @return array
     */
    public function description() {
        global $DB;

        $messages = [get_string('rule_active_notice', 'quizaccess_triview')];

        $sources = [];
        if (!empty($this->quiz->triview_reqwebcam)) {
            $sources[] = get_string('capture_webcam', 'quizaccess_triview');
        }
        if (!empty($this->quiz->triview_reqsidecam)) {
            $sources[] = get_string('capture_sidecam', 'quizaccess_triview');
        }
        if (!empty($this->quiz->triview_reqscreen)) {
            $sources[] = get_string('capture_screen', 'quizaccess_triview');
        }
        if (!empty($this->quiz->triview_reqaudio)) {
            $sources[] = get_string('capture_audio', 'quizaccess_triview');
        }
        if (!isset($this->quiz->triview_reqfocus) || !empty($this->quiz->triview_reqfocus)) {
            $sources[] = get_string('capture_focus', 'quizaccess_triview');
        }
        if (!isset($this->quiz->triview_reqclipboard) || !empty($this->quiz->triview_reqclipboard)) {
            $sources[] = get_string('capture_clipboard', 'quizaccess_triview');
        }
        if (!isset($this->quiz->triview_reqantiscreenshot) || !empty($this->quiz->triview_reqantiscreenshot)) {
            $sources[] = get_string('capture_antiscreenshot', 'quizaccess_triview');
        }
        if (!isset($this->quiz->triview_reqwatermark) || !empty($this->quiz->triview_reqwatermark)) {
            $sources[] = get_string('capture_watermark', 'quizaccess_triview');
        }
        if (!isset($this->quiz->triview_reqnotranslate) || !empty($this->quiz->triview_reqnotranslate)) {
            $sources[] = get_string('capture_translate', 'quizaccess_triview');
        }

        if (!empty($sources)) {
            $messages[] = get_string('rule_sources_summary', 'quizaccess_triview', implode(', ', $sources));
        }

        $context = $this->quizobj->get_context();
        if (has_capability('quizaccess/triview:viewreport', $context)) {
            $quizid = (int) $this->quiz->id;
            [$grpsql, $groupparams] = session_manager::get_accessible_group_filter_sql(
                $this->quizobj->get_course(),
                $this->quizobj->get_cm(),
                $context,
                's.userid',
                'descgrp'
            );
            if ($grpsql === '1 = 0') {
                $sessionscount = 0;
                $incidentscount = 0;
            } else {
                $groupwhere = ($grpsql !== '') ? " AND {$grpsql}" : '';
                [$nonorphansql, $nonorphanparams] = session_manager::non_orphan_session_sql('s', 'descstpre');
                $sessionscount = (int) $DB->count_records_sql(
                    "SELECT COUNT(s.id)
                       FROM {quizaccess_triview_ses} s
                      WHERE s.quizid = :quizid
                        AND {$nonorphansql}{$groupwhere}",
                    ['quizid' => $quizid] + $nonorphanparams + $groupparams
                );
                $incidentscount = (int) $DB->count_records_sql(
                    "SELECT COUNT(c.id)
                       FROM {quizaccess_triview_cap} c
                       JOIN {quizaccess_triview_ses} s ON s.id = c.sessionid
                      WHERE s.quizid = :quizid
                        AND c.incidentflag = 1{$groupwhere}",
                    ['quizid' => $quizid] + $groupparams
                );
            }

            $reporturl = new moodle_url('/mod/quiz/accessrule/triview/report.php', [
                'cmid' => (int) $this->quizobj->get_cmid(),
            ]);
            $stats = get_string('report_stats_summary', 'quizaccess_triview', (object) [
                'sessions' => $sessionscount,
                'incidents' => $incidentscount,
            ]);
            $button = html_writer::link(
                $reporturl,
                get_string('report_view_button', 'quizaccess_triview') . ' (' . $stats . ')',
                ['class' => 'btn btn-outline-primary btn-sm mt-2']
            );
            $messages[] = html_writer::div($button, 'quizaccess-triview-report-cta');
        }

        return $messages;
    }

    /**
     * Determines whether the preflight verification screen is required before entering an attempt.
     *
     * @param int|null $attemptid Attempt ID (null/0 for a new attempt).
     * @return bool
     */
    public function is_preflight_check_required($attemptid) {
        global $SESSION, $USER;

        if (!empty($SESSION->triview_passed[$this->quiz->id])) {
            return false;
        }

        if (!empty($attemptid)) {
            if (
                session_manager::has_active_session_for_attempt(
                    (int) $this->quiz->id,
                    (int) $USER->id,
                    (int) $attemptid
                )
            ) {
                return false;
            }
        } else if (!$this->quizobj->is_preview_user()) {
            $attemptsallowed = (int) $this->quizobj->get_num_attempts_allowed();
            if ($attemptsallowed > 0) {
                $finishedattempts = quiz_get_user_attempts((int) $this->quiz->id, (int) $USER->id, 'finished', true);
                if (count($finishedattempts) >= $attemptsallowed) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Adds the step-by-step TriView preflight check UI and hidden session tracking fields.
     *
     * @param preflight_check_form $quizform Preflight form instance.
     * @param MoodleQuickForm $mform Underlying QuickForm object.
     * @param int|null $attemptid Attempt ID if resuming, null/0 if new.
     * @return void
     */
    public function add_preflight_check_form_fields(
        preflight_check_form $quizform,
        MoodleQuickForm $mform,
        $attemptid
    ) {
        global $OUTPUT, $PAGE, $USER;

        $quizid = (int) $this->quiz->id;
        $userid = (int) $USER->id;
        $cmid = (int) $this->quizobj->get_cmid();
        $attemptidint = !empty($attemptid) ? (int) $attemptid : 0;

        $reqwebcam = !empty($this->quiz->triview_reqwebcam);
        $reqsidecam = !empty($this->quiz->triview_reqsidecam);
        $reqscreen = !empty($this->quiz->triview_reqscreen);
        $reqaudio = !empty($this->quiz->triview_reqaudio);
        $strictmonitor = !empty($this->quiz->triview_strictmonitor);
        $reqfocus = !isset($this->quiz->triview_reqfocus) || !empty($this->quiz->triview_reqfocus);
        $reqclipboard = !isset($this->quiz->triview_reqclipboard) || !empty($this->quiz->triview_reqclipboard);
        $reqantiscreenshot = !isset($this->quiz->triview_reqantiscreenshot) || !empty($this->quiz->triview_reqantiscreenshot);
        $reqwatermark = !isset($this->quiz->triview_reqwatermark) || !empty($this->quiz->triview_reqwatermark);
        $reqnotranslate = !isset($this->quiz->triview_reqnotranslate) || !empty($this->quiz->triview_reqnotranslate);

        // During a POST validation cycle, never rotate the session token that the student already paired.
        $submittedsessionid = optional_param('triview_sessionid', 0, PARAM_INT);
        $session = null;

        if ($submittedsessionid > 0) {
            $candidate = session_manager::get_session_by_id($submittedsessionid);
            if ($candidate && (int) $candidate->quizid === $quizid && (int) $candidate->userid === $userid) {
                $session = $candidate;
            }
        }

        if (!$session) {
            $session = session_manager::find_reusable_session($quizid, $userid, $attemptidint);
        }

        // Do not pre-create a DB session during form rendering (e.g. quiz view.php load);
        // preflight.js calls quizaccess_triview_create_session once the student opens the preflight form.
        $qrsvg = '';
        $mobileurl = '';

        $sessionid = $session ? (int) $session->id : 0;
        $consentaccepted = $session && (int) $session->consenttime > 0;
        $mobilepaired = $session && (int) $session->mobilepaired === 1 && session_manager::is_heartbeat_fresh($session);
        $canusemobilefallback = $this->can_use_mobile_fallback($userid);
        $isfallbackmobile = $session && !empty($session->isfallbackmobile) && $canusemobilefallback;
        $rootid = html_writer::random_id('quizaccess-triview-preflight');

        $templatecontext = [
            'rootid' => $rootid,
            'cmid' => $cmid,
            'quizid' => $quizid,
            'attemptid' => $attemptidint,
            'sessionid' => $sessionid,
            'reqwebcam' => $reqwebcam,
            'reqsidecam' => $reqsidecam,
            'reqscreen' => $reqscreen,
            'reqaudio' => $reqaudio,
            'strictmonitor' => $strictmonitor,
            'reqfocus' => $reqfocus,
            'reqclipboard' => $reqclipboard,
            'reqantiscreenshot' => $reqantiscreenshot,
            'reqwatermark' => $reqwatermark,
            'reqnotranslate' => $reqnotranslate,
            'canusemobilefallback' => $canusemobilefallback,
            'isfallbackmobile' => $isfallbackmobile,
            'consentaccepted' => $consentaccepted,
            'mobilepaired' => $mobilepaired,
            'qrsvg' => $qrsvg,
            'mobileurl' => $mobileurl,
        ];

        $html = $OUTPUT->render_from_template('quizaccess_triview/preflight', $templatecontext);
        $mform->addElement('html', $html);
        $mform->addElement('static', 'triview_status', '', '');

        $mform->addElement('hidden', 'triview_sessionid');
        $mform->setType('triview_sessionid', PARAM_INT);
        $mform->setDefault('triview_sessionid', $sessionid);

        $mform->addElement('hidden', 'triview_consent_ok');
        $mform->setType('triview_consent_ok', PARAM_INT);
        $mform->setDefault('triview_consent_ok', $consentaccepted ? 1 : 0);

        $mform->addElement('hidden', 'triview_isfallbackmobile');
        $mform->setType('triview_isfallbackmobile', PARAM_INT);
        $mform->setDefault('triview_isfallbackmobile', $isfallbackmobile ? 1 : 0);

        $jsconfig = [
            'rootId' => $rootid,
            'cmid' => $cmid,
            'quizid' => $quizid,
            'attemptid' => $attemptidint,
            'sessionid' => $sessionid,
            'reqwebcam' => $reqwebcam,
            'reqsidecam' => $reqsidecam,
            'reqscreen' => $reqscreen,
            'reqaudio' => $reqaudio,
            'strictmonitor' => $strictmonitor,
            'reqfocus' => $reqfocus,
            'reqclipboard' => $reqclipboard,
            'reqantiscreenshot' => $reqantiscreenshot,
            'reqwatermark' => $reqwatermark,
            'reqnotranslate' => $reqnotranslate,
            'canusemobilefallback' => $canusemobilefallback,
            'isfallbackmobile' => $isfallbackmobile,
            'consentaccepted' => $consentaccepted,
            'mobilepaired' => $mobilepaired,
        ];
        $PAGE->requires->js_call_amd('quizaccess_triview/preflight', 'init', [$jsconfig]);
    }

    /**
     * Validates server-side that a consenting, non-expired session (and live mobile pairing if required) exists.
     *
     * @param array $data Submitted preflight form data.
     * @param array $files Uploaded files.
     * @param array $errors Existing validation errors.
     * @param int|null $attemptid Attempt ID if resuming.
     * @return array Updated errors array.
     */
    public function validate_preflight_check($data, $files, $errors, $attemptid) {
        global $DB, $SESSION, $USER;

        $sessionid = !empty($data['triview_sessionid']) ? (int) $data['triview_sessionid'] : 0;
        $session = session_manager::get_session_by_id($sessionid);

        if (
            !$session ||
            (int) $session->userid !== (int) $USER->id ||
            (int) $session->quizid !== (int) $this->quiz->id ||
            session_manager::is_session_expired($session)
        ) {
            $errors['triview_status'] = get_string('error_session_expired', 'quizaccess_triview');
            return $errors;
        }

        $consentok = !empty($data['triview_consent_ok']);
        if (!$consentok && (int) $session->consenttime <= 0) {
            $errors['triview_status'] = get_string('consent_required_error', 'quizaccess_triview');
            return $errors;
        }

        $now = time();
        $sessionupdates = [];
        if ($consentok && (int) $session->consenttime <= 0) {
            $sessionupdates['consenttime'] = $now;
        }
        $isfallbackmobile = !empty($data['triview_isfallbackmobile']) && $this->can_use_mobile_fallback((int) $USER->id);
        if ($isfallbackmobile && empty($session->isfallbackmobile)) {
            $sessionupdates['isfallbackmobile'] = 1;
        }
        if (!empty($sessionupdates)) {
            $sessionupdates['id'] = (int) $session->id;
            $sessionupdates['timemodified'] = $now;
            $DB->update_record('quizaccess_triview_ses', (object) $sessionupdates);
        }

        if (!empty($this->quiz->triview_reqsidecam)) {
            if (
                (int) $session->mobilepaired !== 1 ||
                !session_manager::is_heartbeat_fresh($session) ||
                !session_manager::has_sidecam_image_capture((int) $session->id)
            ) {
                $errors['triview_status'] = get_string('error_mobile_not_paired', 'quizaccess_triview');
                return $errors;
            }
        }

        session_manager::touch_pc_presence($session, session_manager::PC_SETUP_GRACE_SECONDS, true, $now);

        $this->validatedsessionid = (int) $session->id;
        if (!isset($SESSION->quizaccess_triview_pending) || !is_array($SESSION->quizaccess_triview_pending)) {
            $SESSION->quizaccess_triview_pending = [];
        }
        $SESSION->quizaccess_triview_pending[$this->quiz->id] = (int) $session->id;

        return $errors;
    }

    /**
     * Marks preflight as passed in PHP session and activates the DB session for the attempt.
     *
     * @param int|null $attemptid Quiz attempt ID.
     * @return void
     */
    public function notify_preflight_check_passed($attemptid) {
        global $DB, $SESSION, $USER;

        if (!isset($SESSION->triview_passed) || !is_array($SESSION->triview_passed)) {
            $SESSION->triview_passed = [];
        }
        $SESSION->triview_passed[$this->quiz->id] = time();

        $attemptid = !empty($attemptid) ? (int) $attemptid : 0;
        $sessionid = $this->validatedsessionid
            ?? ($SESSION->quizaccess_triview_pending[$this->quiz->id] ?? optional_param('triview_sessionid', 0, PARAM_INT));

        $session = null;
        if ($attemptid > 0) {
            $session = session_manager::activate_session_for_attempt(
                (int) $sessionid,
                $attemptid,
                (int) $USER->id,
                (int) $this->quiz->id
            );
            if ($session) {
                if (!isset($SESSION->quizaccess_triview_checked) || !is_array($SESSION->quizaccess_triview_checked)) {
                    $SESSION->quizaccess_triview_checked = [];
                }
                $SESSION->quizaccess_triview_checked[$attemptid] = (int) $session->id;
                if (!isset($SESSION->quizaccess_triview_activated) || !is_array($SESSION->quizaccess_triview_activated)) {
                    $SESSION->quizaccess_triview_activated = [];
                }
                $SESSION->quizaccess_triview_activated[$attemptid] = time();
            }
            unset($SESSION->quizaccess_triview_pending[$this->quiz->id]);
        } else if ((int) $sessionid > 0) {
            $candidate = session_manager::get_session_by_id((int) $sessionid);
            if ($candidate && (int) $candidate->userid === (int) $USER->id && (int) $candidate->quizid === (int) $this->quiz->id) {
                $now = time();
                $update = (object) [
                    'id' => (int) $candidate->id,
                    'status' => session_manager::STATUS_ACTIVE,
                    'consenttime' => ((int) $candidate->consenttime > 0) ? (int) $candidate->consenttime : $now,
                    'pcactiveuntil' => $now + session_manager::PC_SETUP_GRACE_SECONDS,
                    'tokenexpires' => max(
                        (int) $candidate->tokenexpires,
                        session_manager::compute_token_expiry((int) $this->quiz->id, $now)
                    ),
                    'timemodified' => $now,
                ];
                if ((int) $candidate->mobilepaired === 1) {
                    $update->lastheartbeat = $now;
                }
                $DB->update_record('quizaccess_triview_ses', $update);
                // Expire any older unlinked sessions for this quiz/user so setup_attempt_page selects this one.
                $DB->execute(
                    "UPDATE {quizaccess_triview_ses}
                        SET status = :expired, timemodified = :now
                      WHERE quizid = :quizid
                        AND userid = :userid
                        AND id <> :keepid
                        AND (attemptid IS NULL OR attemptid = 0)
                        AND status IN (:stpre, :stact, :stpause)",
                    [
                        'expired' => session_manager::STATUS_EXPIRED,
                        'now' => $now,
                        'quizid' => (int) $this->quiz->id,
                        'userid' => (int) $USER->id,
                        'keepid' => (int) $candidate->id,
                        'stpre' => session_manager::STATUS_PREFLIGHT,
                        'stact' => session_manager::STATUS_ACTIVE,
                        'stpause' => session_manager::STATUS_PAUSED,
                    ]
                );
                if (!isset($SESSION->quizaccess_triview_pending) || !is_array($SESSION->quizaccess_triview_pending)) {
                    $SESSION->quizaccess_triview_pending = [];
                }
                $SESSION->quizaccess_triview_pending[$this->quiz->id] = (int) $candidate->id;
                $session = $candidate;
            }
        }
    }

    /**
     * Injects active surveillance AMD module exclusively on live attempt pages and ensures attemptid linkage.
     *
     * @param moodle_page $page Current Moodle page object.
     * @return void
     */
    public function setup_attempt_page($page) {
        global $CFG, $DB, $SESSION, $USER;

        if ($page->pagetype !== 'mod-quiz-attempt') {
            return;
        }

        $attemptid = optional_param('attempt', 0, PARAM_INT);
        if ($attemptid <= 0 && !empty($page->url)) {
            $attemptid = (int) $page->url->get_param('attempt');
        }
        if ($attemptid <= 0) {
            return;
        }

        $attempt = $DB->get_record('quiz_attempts', [
            'id' => $attemptid,
            'quiz' => (int) $this->quiz->id,
            'userid' => (int) $USER->id,
        ]);
        if (!$attempt || $attempt->state !== 'inprogress') {
            return;
        }

        $preferredsessionid = 0;
        if (!empty($SESSION->quizaccess_triview_checked[$attemptid])) {
            $preferredsessionid = (int) $SESSION->quizaccess_triview_checked[$attemptid];
        } else if (!empty($SESSION->quizaccess_triview_pending[$this->quiz->id])) {
            $preferredsessionid = (int) $SESSION->quizaccess_triview_pending[$this->quiz->id];
        }
        $frompreflight = ($preferredsessionid > 0) || !empty($SESSION->triview_passed[$this->quiz->id]);

        $session = session_manager::ensure_attempt_linked(
            (int) $this->quiz->id,
            (int) $USER->id,
            $attemptid,
            $preferredsessionid
        );
        if (!$session && empty($this->quiz->triview_reqsidecam) && $frompreflight) {
            $created = session_manager::create_or_reuse_session(
                (int) $this->quiz->id,
                (int) $USER->id,
                $attemptid,
                true,
                false
            );
            if (!empty($created['session'])) {
                $session = session_manager::activate_session_for_attempt(
                    (int) $created['session']->id,
                    $attemptid,
                    (int) $USER->id,
                    (int) $this->quiz->id
                );
            }
        }

        if (!$session) {
            unset($SESSION->triview_passed[$this->quiz->id]);
            unset($SESSION->quizaccess_triview_checked[$attemptid]);
            unset($SESSION->quizaccess_triview_pending[$this->quiz->id]);
            redirect(
                new moodle_url('/mod/quiz/view.php', ['id' => (int) $this->quizobj->get_cmid()]),
                get_string('error_session_expired', 'quizaccess_triview'),
                null,
                \core\output\notification::NOTIFY_WARNING
            );
        }

        $now = time();
        $waspcactive = session_manager::is_pc_active($session, $now);
        $freshlyactive = $waspcactive && ((int) $session->lastheartbeat > 0 && ($now - (int) $session->lastheartbeat) <= 60);
        $sessionupdate = (object) [
            'id' => (int) $session->id,
            'pcactiveuntil' => $now + session_manager::PC_SETUP_GRACE_SECONDS,
            'timemodified' => $now,
        ];
        if ((int) $session->mobilepaired === 1 && ($frompreflight || $freshlyactive)) {
            $sessionupdate->lastheartbeat = $now;
            $session->lastheartbeat = $now;
        } else if (!$frompreflight && !$waspcactive && (int) $session->mobilepaired === 1) {
            $sessionupdate->mobilepaired = 0;
            $session->mobilepaired = 0;
        }
        $DB->update_record('quizaccess_triview_ses', $sessionupdate);
        $session->pcactiveuntil = $sessionupdate->pcactiveuntil;
        $session->timemodified = $now;
        $sidecampaired = ((int) $session->mobilepaired === 1) && session_manager::is_heartbeat_fresh($session, $now);

        if (!isset($SESSION->quizaccess_triview_checked) || !is_array($SESSION->quizaccess_triview_checked)) {
            $SESSION->quizaccess_triview_checked = [];
        }
        $SESSION->quizaccess_triview_checked[$attemptid] = (int) $session->id;
        if ($frompreflight) {
            if (!isset($SESSION->quizaccess_triview_activated) || !is_array($SESSION->quizaccess_triview_activated)) {
                $SESSION->quizaccess_triview_activated = [];
            }
            $SESSION->quizaccess_triview_activated[$attemptid] = $now;
        }
        unset($SESSION->quizaccess_triview_pending[$this->quiz->id]);
        unset($SESSION->triview_passed[$this->quiz->id]);

        $reqfocus = !isset($this->quiz->triview_reqfocus) || !empty($this->quiz->triview_reqfocus);
        $reqclipboard = !isset($this->quiz->triview_reqclipboard) || !empty($this->quiz->triview_reqclipboard);
        $reqantiscreenshot = !isset($this->quiz->triview_reqantiscreenshot) || !empty($this->quiz->triview_reqantiscreenshot);
        $reqwatermark = !isset($this->quiz->triview_reqwatermark) || !empty($this->quiz->triview_reqwatermark);
        $reqnotranslate = !isset($this->quiz->triview_reqnotranslate) || !empty($this->quiz->triview_reqnotranslate);
        $canusemobilefallback = $this->can_use_mobile_fallback((int) $USER->id);
        $isfallbackmobile = !empty($session->isfallbackmobile) && $canusemobilefallback;

        $page->add_body_class('quizaccess-triview-active');
        $initiallylocked = (!empty($this->quiz->triview_reqscreen) && !$isfallbackmobile) ||
            (!empty($this->quiz->triview_reqsidecam) && !$sidecampaired);
        if ($initiallylocked) {
            $page->add_body_class('quizaccess-triview-locked');
        }
        if ($reqclipboard) {
            $page->add_body_class('quizaccess-triview-noprint');
            $page->add_body_class('quizaccess-triview-noclipboard');
        }
        if ($reqnotranslate) {
            $page->add_body_class('notranslate');
            $page->add_body_class('quizaccess-triview-notranslate');
            $existinghead = (string) ($CFG->additionalhtmlhead ?? '');
            if (!preg_match('/<meta\b[^>]*name=["\']google["\'][^>]*notranslate/i', $existinghead)) {
                $CFG->additionalhtmlhead = $existinghead . "\n" . html_writer::empty_tag('meta', [
                    'name' => 'google',
                    'content' => 'notranslate',
                ]);
            }
        }

        $audiosensitivity = (string) ($this->quiz->triview_audiosensitivity ?? 'medium');
        if (!in_array($audiosensitivity, ['low', 'medium', 'high'], true)) {
            $audiosensitivity = 'medium';
        }

        $guardconfig = [
            'cmid' => (int) $this->quizobj->get_cmid(),
            'quizid' => (int) $this->quiz->id,
            'attemptid' => $attemptid,
            'sessionid' => (int) $session->id,
            'reqwebcam' => !empty($this->quiz->triview_reqwebcam),
            'reqsidecam' => !empty($this->quiz->triview_reqsidecam),
            'sidecampaired' => $sidecampaired,
            'reqscreen' => !empty($this->quiz->triview_reqscreen),
            'reqaudio' => !empty($this->quiz->triview_reqaudio),
            'reqfocus' => $reqfocus,
            'reqclipboard' => $reqclipboard,
            'reqantiscreenshot' => $reqantiscreenshot,
            'reqwatermark' => $reqwatermark,
            'reqnotranslate' => $reqnotranslate,
            'canusemobilefallback' => $canusemobilefallback,
            'isfallbackmobile' => $isfallbackmobile,
            'audiosensitivity' => $audiosensitivity,
            'strictmonitor' => !empty($this->quiz->triview_strictmonitor),
            'shotinterval' => max(10, min(300, (int) ($this->quiz->triview_shotinterval ?? 30))),
            'watermark' => [
                'fullname' => fullname($USER),
                'username' => (string) ($USER->username ?? ''),
                'userid' => (int) $USER->id,
                'attemptid' => $attemptid,
            ],
            'strings' => [
                'hudTitle' => get_string('guard_hud_title', 'quizaccess_triview'),
                'hudCamHide' => get_string('guard_hud_cam_hide', 'quizaccess_triview'),
                'hudCamLive' => get_string('guard_hud_cam_live', 'quizaccess_triview'),
                'hudCamShow' => get_string('guard_hud_cam_show', 'quizaccess_triview'),
                'hudCamToggle' => get_string('guard_hud_cam_toggle', 'quizaccess_triview'),
                'hudMicLabel' => get_string('guard_hud_mic', 'quizaccess_triview'),
                'hudMicRecording' => get_string('guard_hud_mic_recording', 'quizaccess_triview'),
                'statusOk' => get_string('guard_status_ok', 'quizaccess_triview'),
                'statusPaused' => get_string('guard_status_paused', 'quizaccess_triview'),
                'statusPending' => get_string('guard_status_pending', 'quizaccess_triview'),
                'webcamLabel' => get_string('capture_webcam', 'quizaccess_triview'),
                'sidecamLabel' => get_string('capture_sidecam', 'quizaccess_triview'),
                'screenLabel' => get_string('capture_screen', 'quizaccess_triview'),
                'audioLabel' => get_string('capture_audio', 'quizaccess_triview'),
                'lockTitle' => get_string('lock_title', 'quizaccess_triview'),
                'lockSubtitle' => get_string('lock_subtitle', 'quizaccess_triview'),
                'lockStatusHeading' => get_string('lock_status_heading', 'quizaccess_triview'),
                'screenTitle' => get_string('guard_screen_title', 'quizaccess_triview'),
                'screenPrompt' => get_string('guard_screen_prompt', 'quizaccess_triview'),
                'lockMessageWebcam' => get_string('lock_message_webcam', 'quizaccess_triview'),
                'lockMessageScreen' => get_string('lock_message_screen', 'quizaccess_triview'),
                'lockMessageHeartbeat' => get_string('lock_message_heartbeat', 'quizaccess_triview'),
                'lockMessageAudio' => get_string('lock_message_audio', 'quizaccess_triview'),
                'screenDenied' => get_string('error_screen_denied', 'quizaccess_triview'),
                'screenIpadSafari' => get_string('error_screen_ipad_safari', 'quizaccess_triview'),
                'audioIpadDenied' => get_string('error_audio_ipad_denied', 'quizaccess_triview'),
                'audioIpadSafari' => get_string('error_audio_ipad_safari', 'quizaccess_triview'),
                'noFullMonitor' => get_string('error_nofullmonitor', 'quizaccess_triview'),
                'actionScreen' => get_string('lock_action_screen', 'quizaccess_triview'),
                'actionWebcam' => get_string('lock_action_webcam', 'quizaccess_triview'),
                'actionAudio' => get_string('lock_action_audio', 'quizaccess_triview'),
                'actionExit' => get_string('lock_action_exit', 'quizaccess_triview'),
                'closeExit' => get_string('lock_close_exit', 'quizaccess_triview'),
                'audioIncidentNote' => get_string('audio_incident_note', 'quizaccess_triview'),
                'focusAckBtn' => get_string('focus_ack_button', 'quizaccess_triview'),
                'focusAlertCount' => get_string('focus_alert_count', 'quizaccess_triview'),
                'focusAlertMessage' => get_string('focus_alert_message', 'quizaccess_triview'),
                'focusAlertSubtitle' => get_string('focus_alert_subtitle', 'quizaccess_triview'),
                'focusAlertTitle' => get_string('focus_alert_title', 'quizaccess_triview'),
                'focusIncidentNoteBlur' => get_string('incident_focus_window_blur', 'quizaccess_triview'),
                'focusIncidentNoteSplitScreen' => get_string('incident_focus_split_screen', 'quizaccess_triview'),
                'focusIncidentNoteTab' => get_string('incident_focus_tab_hidden', 'quizaccess_triview'),
                'focusRestoredNote' => get_string('incident_focus_restored', 'quizaccess_triview'),
                'mobileFallbackNote' => get_string('incident_mobile_fallback_active', 'quizaccess_triview'),
                'sensitivityLow' => get_string('sensitivity_low', 'quizaccess_triview'),
                'sensitivityMedium' => get_string('sensitivity_medium', 'quizaccess_triview'),
                'sensitivityHigh' => get_string('sensitivity_high', 'quizaccess_triview'),
                'sidecamHint' => get_string('lock_sidecam_hint', 'quizaccess_triview'),
                'sidecamQrAlt' => get_string('lock_sidecam_qr_alt', 'quizaccess_triview'),
                'sidecamQrError' => get_string('lock_sidecam_qr_error', 'quizaccess_triview'),
                'sidecamQrLoading' => get_string('lock_sidecam_qr_loading', 'quizaccess_triview'),
                'sidecamRefreshQr' => get_string('lock_sidecam_refresh_qr', 'quizaccess_triview'),
                'sidecamTitle' => get_string('lock_sidecam_title', 'quizaccess_triview'),
                'clipboardToast' => get_string('clipboard_blocked_toast', 'quizaccess_triview'),
                'clipboardNoteCopy' => get_string('incident_clipboard_copy', 'quizaccess_triview'),
                'clipboardNoteCut' => get_string('incident_clipboard_cut', 'quizaccess_triview'),
                'clipboardNotePaste' => get_string('incident_clipboard_paste', 'quizaccess_triview'),
                'clipboardNoteContextmenu' => get_string('incident_clipboard_contextmenu', 'quizaccess_triview'),
                'clipboardNotePrint' => get_string('incident_clipboard_print', 'quizaccess_triview'),
                'clipboardNoteScreenshot' => get_string('incident_clipboard_screenshot', 'quizaccess_triview'),
                'clipboardNoteShortcut' => get_string('incident_clipboard_shortcut', 'quizaccess_triview'),
                'clipboardNoteDrop' => get_string('incident_clipboard_drop', 'quizaccess_triview'),
                'screenshotToast' => get_string('screenshot_blocked_toast', 'quizaccess_triview'),
                'privacyVeilHint' => get_string('privacy_veil_resume_hint', 'quizaccess_triview'),
                'translateAlertTitle' => get_string('translate_alert_title', 'quizaccess_triview'),
                'translateAlertSubtitle' => get_string('translate_alert_subtitle', 'quizaccess_triview'),
                'translateAlertMessage' => get_string('translate_alert_message', 'quizaccess_triview'),
                'translateAlertCount' => get_string('translate_alert_count', 'quizaccess_triview'),
                'translateReloadBtn' => get_string('translate_reload_button', 'quizaccess_triview'),
                'translateIncidentNote' => get_string('incident_translate_detected', 'quizaccess_triview'),
                'translateRestoredNote' => get_string('incident_translate_restored', 'quizaccess_triview'),
                'guardInitErrorTitle' => get_string('guard_init_error_title', 'quizaccess_triview'),
                'guardInitErrorMessage' => get_string('guard_init_error_message', 'quizaccess_triview'),
                'guardInitReloadBtn' => get_string('guard_init_reload_btn', 'quizaccess_triview'),
            ],
        ];
        $page->requires->js_call_amd('quizaccess_triview/attempt_guard', 'init', [$guardconfig]);
    }

    /**
     * Clears preflight pass flags and finishes active sessions when the quiz attempt concludes.
     *
     * @return void
     */
    public function current_attempt_finished() {
        global $SESSION, $USER;

        unset($SESSION->triview_passed[$this->quiz->id]);
        unset($SESSION->quizaccess_triview_checked);
        unset($SESSION->quizaccess_triview_activated);
        unset($SESSION->quizaccess_triview_pending[$this->quiz->id]);
        session_manager::finish_user_sessions((int) $this->quiz->id, (int) $USER->id);
    }

    /**
     * Checks whether the specified user is permitted to use mobile contingency when screen capture is unavailable.
     *
     * @param int $userid User ID.
     * @return bool True if authorized.
     */
    private function can_use_mobile_fallback(int $userid): bool {
        if ($userid <= 0 || empty($this->quiz->triview_reqscreen)) {
            return false;
        }

        $mode = isset($this->quiz->triview_mobilefallback) ? (int) $this->quiz->triview_mobilefallback : 0;
        if ($mode === 2) {
            return true;
        }
        if ($mode === 1) {
            return in_array(
                $userid,
                session_manager::parse_mobile_user_ids($this->quiz->triview_mobileusers ?? null),
                true
            );
        }

        return false;
    }
}
