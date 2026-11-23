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
 * Extends quiz settings/secondary navigation with the TriView Proctor Report link.
 *
 * Accepts either a navigation_node (quiz module node) or a context object as the second argument.
 *
 * @param settings_navigation $settingsnav Settings navigation instance.
 * @param navigation_node|context $quiznodeorcontext Quiz navigation node or module context.
 * @return void
 */
function quizaccess_triview_extend_settings_navigation(settings_navigation $settingsnav, $quiznodeorcontext): void {
    global $DB;

    $page = $settingsnav->get_page();
    $cm = $page->cm ?? null;
    if (!$cm || $cm->modname !== 'quiz') {
        return;
    }

    $context = context_module::instance($cm->id);
    if (!has_capability('quizaccess/triview:viewreport', $context)) {
        return;
    }

    $quizid = (int) $cm->instance;
    $enabled = $DB->get_field('quizaccess_triview_cfg', 'enabled', ['quizid' => $quizid]);
    $hassessions = $DB->record_exists('quizaccess_triview_ses', ['quizid' => $quizid]);
    if (empty($enabled) && !$hassessions) {
        return;
    }

    $quiznode = ($quiznodeorcontext instanceof navigation_node)
        ? $quiznodeorcontext
        : $settingsnav->find('modulesettings', navigation_node::TYPE_SETTING);

    if (!$quiznode) {
        return;
    }

    $url = new moodle_url('/mod/quiz/accessrule/triview/report.php', ['cmid' => (int) $cm->id]);
    $node = navigation_node::create(
        get_string('report_title', 'quizaccess_triview'),
        $url,
        navigation_node::TYPE_SETTING,
        null,
        'quizaccess_triview_report',
        new pix_icon('i/report', '')
    );
    $quiznode->add_node($node);
}

/**
 * Serves captured proctoring images and audio clips securely via Moodle pluginfile.php.
 *
 * @param stdClass $course Course record.
 * @param stdClass|cm_info $cm Course module object.
 * @param context $context Context object.
 * @param string $filearea File area name (must be 'captures').
 * @param array $args Path segments ($itemid, optional subdirs, $filename).
 * @param bool $forcedownload Whether to force download headers.
 * @param array $options Additional send_stored_file options.
 * @return bool False if not found or invalid; otherwise streams file and exits.
 */
function quizaccess_triview_pluginfile($course, $cm, $context, $filearea, $args, $forcedownload, array $options = []) {
    if ($context->contextlevel !== CONTEXT_MODULE) {
        return false;
    }

    require_login($course, true, $cm);

    if ($filearea !== 'captures') {
        return false;
    }

    require_capability('quizaccess/triview:viewreport', $context);

    if (empty($args)) {
        return false;
    }

    $itemid = (int) array_shift($args);
    $filename = array_pop($args);
    if ($itemid <= 0 || $filename === null || $filename === '') {
        return false;
    }

    $session = \quizaccess_triview\local\session_manager::get_session_by_id($itemid);
    if (
        !$session ||
        (int) $session->quizid !== (int) $cm->instance ||
        !\quizaccess_triview\local\session_manager::can_viewer_access_user($course, $cm, $context, (int) $session->userid)
    ) {
        return false;
    }

    // Release the Moodle/PHP session lock after auth and group checks so concurrent
    // thumbnail requests never serialize behind each other waiting on session lock.
    \core\session\manager::write_close();

    $filepath = empty($args) ? '/' : '/' . implode('/', $args) . '/';

    $fs = get_file_storage();
    $file = $fs->get_file($context->id, 'quizaccess_triview', 'captures', $itemid, $filepath, $filename);
    if (!$file || $file->is_directory()) {
        return false;
    }

    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; media-src 'self'; img-src 'self'; style-src 'unsafe-inline'; sandbox");

    // Audio clips (.webm / .m4a / .ogg) need private cacheability and explicit audio MIME types so Safari and Chrome
    // honor HTTP Range requests for seeking on the HTML5 audio player scrubber.
    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    $audiomimetypes = [
        'webm' => 'audio/webm',
        'm4a' => 'audio/mp4',
        'ogg' => 'audio/ogg',
    ];
    if (isset($audiomimetypes[$ext])) {
        $lifetime = 3600;
        if (!isset($options['cacheability'])) {
            $options['cacheability'] = 'private';
        }
        $expectedmime = $audiomimetypes[$ext];
        if ($file->get_mimetype() !== $expectedmime) {
            send_file($file, $filename, $lifetime, 0, false, $forcedownload, $expectedmime, false, $options);
            return true;
        }
        send_stored_file($file, $lifetime, 0, $forcedownload, $options);
        return true;
    }

    // Each capture filename is immutable (unique timestamp + random hash) and never edited.
    // Cache privately for 24h so filter switches and reloads serve directly from browser cache.
    $imageoptions = array_merge($options, ['cacheability' => 'private']);
    send_stored_file($file, 86400, 0, $forcedownload, $imageoptions);
}
