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
 * TriView Proctor (quizaccess_triview) standalone mobile side-camera pairing page.
 *
 * @package     quizaccess_triview
 * @copyright   2026 EduPlugins Studio
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('NO_MOODLE_COOKIES', true);
define('NO_DEBUG_DISPLAY', true);

require_once(__DIR__ . '/../../../../config.php');

use quizaccess_triview\local\session_manager;

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header(
    "Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; " .
    "img-src 'self' data: blob:; media-src 'self' blob:; connect-src 'self'; " .
    "object-src 'none'; base-uri 'none'; frame-ancestors 'none'"
);

$lang = optional_param('lang', '', PARAM_LANG);
if (!empty($lang) && function_exists('force_current_language')) {
    force_current_language($lang);
}

$token = optional_param('t', '', PARAM_ALPHANUM);
$needsinit = ($token === '');
$session = null;

$quizname = '';
$cfg = null;
$stateerror = '';
$isfinished = false;

if (!$needsinit) {
    $ipaddr = getremoteaddr();
    $tokbucket = 'invtok_' . md5($ipaddr . ':' . substr($token, 0, 12));
    $ipbucket = 'invipall_' . md5($ipaddr);
    if (session_manager::is_rate_limited($tokbucket, 60) || session_manager::is_rate_limited($ipbucket, 300)) {
        http_response_code(429);
        $stateerror = get_string('error_rate_limited', 'quizaccess_triview');
    } else {
        $session = session_manager::get_session_by_raw_token($token);
        if (!$session) {
            session_manager::consume_rate_limit($tokbucket, 60, 60);
            session_manager::consume_rate_limit($ipbucket, 300, 60);
        }
    }
}

if ($session && empty($lang)) {
    $userlang = $DB->get_field('user', 'lang', ['id' => (int) $session->userid]);
    if (!empty($userlang) && function_exists('force_current_language')) {
        force_current_language($userlang);
    }
}

if (!$needsinit && $stateerror === '') {
    if (!$session) {
        $stateerror = get_string('mobile_error_invalid_token', 'quizaccess_triview');
    } else {
        session_manager::sync_session_with_attempt($session);
        $quiz = $DB->get_record('quiz', ['id' => (int) $session->quizid], 'id, name');
        if ($quiz) {
            $quizname = trim(strip_tags((string) $quiz->name));
        }
        $cfg = session_manager::get_quiz_config((int) $session->quizid);

        if ($session->status === session_manager::STATUS_FINISHED) {
            $isfinished = true;
        } else if (empty($cfg->enabled) || empty($cfg->reqsidecam) || session_manager::is_session_expired($session)) {
            $stateerror = get_string('mobile_error_expired', 'quizaccess_triview');
        }
    }
}

$activelang = function_exists('current_language') ? current_language() : $lang;
$title = get_string('mobile_title', 'quizaccess_triview');
$apiurlparams = !empty($activelang) ? ['lang' => $activelang] : [];
$apiurl = (new moodle_url('/mod/quiz/accessrule/triview/mobile_api.php', $apiurlparams))->out(false);

$csspath = __DIR__ . '/mobile/mobile.css';
$jspath = __DIR__ . '/mobile/mobile.js';
$cssver = file_exists($csspath) ? (int) filemtime($csspath) : 1;
$jsver = file_exists($jspath) ? (int) filemtime($jspath) : 1;
$cssurl = (new moodle_url('/mod/quiz/accessrule/triview/mobile/mobile.css', ['v' => $cssver]))->out(false);
$jsurl = (new moodle_url('/mod/quiz/accessrule/triview/mobile/mobile.js', ['v' => $jsver]))->out(false);

$jsconfig = [
    'token' => $session ? $token : '',
    'needsInit' => $needsinit,
    'apiUrl' => $apiurl,
    'shotInterval' => $cfg ? (int) $cfg->shotinterval : 30,
    'initialStatus' => $session ? (string) $session->status : ($needsinit ? 'preflight' : 'expired'),
    'initialPaired' => $session ? ((int) $session->mobilepaired === 1) : false,
    'strings' => [
        'activatePair' => get_string('mobile_activate_pair', 'quizaccess_triview'),
        'activeBadge' => get_string('mobile_active_badge', 'quizaccess_triview'),
        'cameraFront' => get_string('mobile_camera_front', 'quizaccess_triview'),
        'cameraRear' => get_string('mobile_camera_rear', 'quizaccess_triview'),
        'closeTab' => get_string('mobile_close_tab', 'quizaccess_triview'),
        'connectedWaiting' => get_string('mobile_connected_waiting', 'quizaccess_triview'),
        'errorCamera' => get_string('mobile_error_camera', 'quizaccess_triview'),
        'errorExpired' => get_string('mobile_error_expired', 'quizaccess_triview'),
        'errorInvalidToken' => get_string('mobile_error_invalid_token', 'quizaccess_triview'),
        'errorRateLimited' => get_string('error_rate_limited', 'quizaccess_triview'),
        'errorTitle' => get_string('mobile_error_title', 'quizaccess_triview'),
        'errorUpload' => get_string('mobile_error_upload', 'quizaccess_triview'),
        'finishedMessage' => get_string('mobile_finished_message', 'quizaccess_triview'),
        'finishedTitle' => get_string('mobile_finished_title', 'quizaccess_triview'),
        'heartbeatLost' => get_string('mobile_heartbeat_lost', 'quizaccess_triview'),
        'heartbeatOk' => get_string('mobile_heartbeat_ok', 'quizaccess_triview'),
        'lastCapture' => get_string('mobile_last_capture', 'quizaccess_triview'),
        'monitoringActive' => get_string('mobile_monitoring_active', 'quizaccess_triview'),
        'pairingStep' => get_string('mobile_pairing_step', 'quizaccess_triview'),
        'pausedBadge' => get_string('mobile_paused_badge', 'quizaccess_triview'),
        'pendingBadge' => get_string('mobile_pending_badge', 'quizaccess_triview'),
        'pendingLabel' => get_string('preflight_status_pending', 'quizaccess_triview'),
        'sendTest' => get_string('mobile_send_test', 'quizaccess_triview'),
        'standbyBadge' => get_string('mobile_standby_badge', 'quizaccess_triview'),
        'standbyHint' => get_string('mobile_standby_hint', 'quizaccess_triview'),
        'standbyMessage' => get_string('mobile_standby_message', 'quizaccess_triview'),
        'standbyPausedHint' => get_string('mobile_standby_paused_hint', 'quizaccess_triview'),
        'standbyReconnect' => get_string('mobile_standby_reconnect', 'quizaccess_triview'),
        'standbyTitle' => get_string('mobile_standby_title', 'quizaccess_triview'),
        'switchCamera' => get_string('mobile_camera_switch', 'quizaccess_triview'),
        'connecting' => get_string('mobile_status_connecting', 'quizaccess_triview'),
        'wakelockActive' => get_string('mobile_wakelock_active', 'quizaccess_triview'),
        'wakelockInactive' => get_string('mobile_wakelock_inactive', 'quizaccess_triview'),
        'wakelockShortActive' => get_string('mobile_wakelock_short_active', 'quizaccess_triview'),
        'wakelockShortInactive' => get_string('mobile_wakelock_short_inactive', 'quizaccess_triview'),
        'wakelockShortManual' => get_string('mobile_wakelock_short_manual', 'quizaccess_triview'),
        'wakelockUnsupported' => get_string('mobile_wakelock_unsupported', 'quizaccess_triview'),
    ],
];

$initialpillclass = 'tv-pill--pending';
$initialbadgestr = 'mobile_pending_badge';
if ($stateerror !== '') {
    $initialpillclass = 'tv-pill--error';
    $initialbadgestr = 'mobile_paused_badge';
} else if ($isfinished) {
    $initialpillclass = 'tv-pill--completed';
    $initialbadgestr = 'mobile_finished_title';
}

$completediconsvg =
    '<svg width="148" height="84" viewBox="0 0 148 84" fill="none" xmlns="http://www.w3.org/2000/svg">' .
    '<circle cx="74" cy="42" r="30" fill="rgba(6, 58, 50, 0.65)" stroke="#34D399" stroke-width="4"/>' .
    '<path class="tv-check-path" d="M61.5 42.5l8.5 8.5 17-17" stroke="#34D399" stroke-width="4.5" ' .
    'stroke-linecap="round" stroke-linejoin="round"/>' .
    '<path d="M30 29L21 25M27 42L16 42M30 55L21 59" stroke="#34D399" stroke-width="3" ' .
    'stroke-linecap="round" stroke-opacity="0.85"/>' .
    '<path d="M118 29L127 25M121 42L132 42M118 55L127 59" stroke="#34D399" stroke-width="3" ' .
    'stroke-linecap="round" stroke-opacity="0.85"/>' .
    '</svg>';

$closetablabel = s(get_string('mobile_close_tab', 'quizaccess_triview'));
$closetabbutton =
    '<button type="button" id="tv-close-tab-btn" class="tv-btn tv-btn--close-tab tv-js-close-tab">' .
    '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" ' .
    'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' .
    '<path d="M3 8h16"/>' .
    '<path d="M11 18H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v5"/>' .
    '<path d="M15 15l4.5 4.5M19.5 15L15 19.5"/>' .
    '</svg>' .
    '<span>' . $closetablabel . '</span>' .
    '</button>';

$htmllang = s(current_language());
$htmltitle = s($title);
$cssurlattr = s($cssurl);
$jsurlattr = s($jsurl);
$subtitlehtml = $quizname !== ''
    ? '<p id="tv-quiz-subtitle" class="tv-subtitle">' . s($quizname) . '</p>'
    : '<p id="tv-quiz-subtitle" class="tv-subtitle tv-hidden"></p>';
$initialbadgelabel = s(get_string($initialbadgestr, 'quizaccess_triview'));
$bodyclassattr = ($stateerror !== '' || $isfinished) ? ' class="tv-state-page"' : '';

$mainhtml = '';
if ($stateerror !== '') {
    $errortitle = s(get_string('mobile_error_title', 'quizaccess_triview'));
    $errormsg = s($stateerror);
    $mainhtml = <<<HTML
        <main class="tv-state-wrap">
            <section class="tv-state-card tv-state-card--error" role="alert">
                <span class="tv-state-icon tv-state-icon--error" aria-hidden="true">
                    <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                        stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
                        <path d="M9.5 9.5l5 5M14.5 9.5l-5 5"/>
                    </svg>
                </span>
                <h2 class="tv-state-title">{$errortitle}</h2>
                <p class="tv-state-msg">{$errormsg}</p>
            </section>
        </main>
HTML;
} else if ($isfinished) {
    $finishedtitle = s(get_string('mobile_finished_title', 'quizaccess_triview'));
    $finishedmsg = s(get_string('mobile_finished_message', 'quizaccess_triview'));
    $mainhtml = <<<HTML
        <main class="tv-state-wrap">
            <section class="tv-state-card">
                <span class="tv-state-icon tv-state-icon--ok" aria-hidden="true">
                    {$completediconsvg}
                </span>
                <h2 class="tv-state-title">{$finishedtitle}</h2>
                <p class="tv-state-msg">{$finishedmsg}</p>
                {$closetabbutton}
            </section>
        </main>
HTML;
} else {
    $framingguide = s(get_string('mobile_framing_guide', 'quizaccess_triview'));
    $instructions = s(get_string('mobile_instructions', 'quizaccess_triview'));
    $activatepair = s(get_string('mobile_activate_pair', 'quizaccess_triview'));
    $pairingstep = s(get_string('mobile_pairing_step', 'quizaccess_triview'));
    $heartbeatlabel = s(get_string('mobile_heartbeat_label', 'quizaccess_triview'));
    $pendinglabel = s(get_string('preflight_status_pending', 'quizaccess_triview'));
    $lastcapture = s(get_string('mobile_last_capture', 'quizaccess_triview'));
    $wakelocklabel = s(get_string('mobile_wakelock_label', 'quizaccess_triview'));
    $cameraswitch = s(get_string('mobile_camera_switch', 'quizaccess_triview'));
    $dimbutton = s(get_string('mobile_dim_button', 'quizaccess_triview'));
    $dimtitle = s(get_string('mobile_dim_title', 'quizaccess_triview'));
    $dimactivehint = s(get_string('mobile_dim_active_hint', 'quizaccess_triview'));
    $standbytitle = s(get_string('mobile_standby_title', 'quizaccess_triview'));
    $standbymsg = s(get_string('mobile_standby_message', 'quizaccess_triview'));
    $standbyhint = s(get_string('mobile_standby_hint', 'quizaccess_triview'));
    $standbyreconnect = s(get_string('mobile_standby_reconnect', 'quizaccess_triview'));
    $handtappath =
        'M19 33.5V14.5a2.5 2.5 0 0 1 5 0V24a2.1 2.1 0 0 1 4.2 0v1.5' .
        'a2.05 2.05 0 0 1 4.1 0V27a1.95 1.95 0 0 1 3.9 0v5.5' .
        'c0 5.5-3.6 9.8-9.5 9.8h-4.4c-3.8 0-6.9-2.1-8.9-5.4' .
        'l-2.6-4.2a2.2 2.2 0 0 1 3.4-2.7L19 33.5Z';
    $configjson = json_encode(
        $jsconfig,
        JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
    );

    $mainhtml = <<<HTML
        <main id="tv-active-view" class="tv-main">
            <div class="tv-stage">
                <div id="tv-viewfinder" class="tv-viewfinder">
                    <video id="tv-video" autoplay playsinline muted></video>
                    <span class="tv-corner tv-corner--tl" aria-hidden="true"></span>
                    <span class="tv-corner tv-corner--tr" aria-hidden="true"></span>
                    <span class="tv-corner tv-corner--bl" aria-hidden="true"></span>
                    <span class="tv-corner tv-corner--br" aria-hidden="true"></span>

                    <div class="tv-framing-chip">
                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                            stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M4 8V6a2 2 0 0 1 2-2h2M16 4h2a2 2 0 0 1 2 2v2"/>
                            <path d="M20 16v2a2 2 0 0 1-2 2h-2M8 20H6a2 2 0 0 1-2-2v-2"/>
                            <circle cx="12" cy="12" r="3"/>
                        </svg>
                        <span>{$framingguide}</span>
                    </div>

                    <div id="tv-init-overlay" class="tv-init-overlay">
                        <span class="tv-init-icon" aria-hidden="true">
                            <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M23 7l-7 5 7 5V7z"/>
                                <rect x="1" y="5" width="15" height="14" rx="3" ry="3"/>
                            </svg>
                        </span>
                        <p class="tv-init-copy">{$instructions}</p>
                        <button type="button" id="tv-test-btn" class="tv-btn tv-btn--primary">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/>
                                <circle cx="12" cy="13" r="4"/>
                            </svg>
                            <span>{$activatepair}</span>
                        </button>
                    </div>
                </div>
            </div>

            <aside class="tv-dock">
                <div id="tv-status-banner" class="tv-status-bar tv-status-bar--info" role="status" aria-live="polite">
                    <span id="tv-status-icon" class="tv-status-icon" aria-hidden="true">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                            stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="12" cy="12" r="10"/>
                            <line x1="12" y1="16" x2="12" y2="12"/>
                            <line x1="12" y1="8" x2="12.01" y2="8"/>
                        </svg>
                    </span>
                    <span id="tv-status-text" class="tv-status-text">{$pairingstep}</span>
                </div>

                <div class="tv-telemetry-grid">
                    <div id="tv-telemetry-heartbeat" class="tv-tile">
                        <span class="tv-tile-head">
                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/>
                            </svg>
                            <span>{$heartbeatlabel}</span>
                        </span>
                        <span id="tv-heartbeat-status" class="tv-tile-val">{$pendinglabel}</span>
                    </div>

                    <div id="tv-telemetry-capture" class="tv-tile">
                        <span class="tv-tile-head">
                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <circle cx="12" cy="12" r="9"/>
                                <circle cx="12" cy="12" r="3"/>
                            </svg>
                            <span>{$lastcapture}</span>
                        </span>
                        <span class="tv-tile-val">
                            <span id="tv-last-capture">&mdash;</span> &middot; <span id="tv-capture-count">0</span>
                        </span>
                    </div>

                    <div id="tv-telemetry-wakelock" class="tv-tile">
                        <span class="tv-tile-head">
                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <circle cx="12" cy="12" r="4"/>
                                <path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41"/>
                                <path d="M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"/>
                            </svg>
                            <span>{$wakelocklabel}</span>
                        </span>
                        <span id="tv-wakelock-status" class="tv-tile-val">{$pendinglabel}</span>
                    </div>
                </div>

                <div class="tv-controls">
                    <button type="button" id="tv-switch-btn" class="tv-btn tv-btn--dock tv-btn--switch">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                            stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M11 19H4a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2h5"/>
                            <path d="M13 5h7a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2h-5"/>
                            <circle cx="12" cy="12" r="3"/>
                            <path d="M18 22l-3-3 3-3M6 2l3 3-3 3"/>
                        </svg>
                        <span class="tv-btn-label">{$cameraswitch}</span>
                    </button>

                    <button type="button" id="tv-dim-btn" class="tv-btn tv-btn--dock tv-btn--dim">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                            stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/>
                        </svg>
                        <span class="tv-btn-label">{$dimbutton}</span>
                    </button>
                </div>
            </aside>
        </main>

        <main id="tv-standby-view" class="tv-state-wrap tv-hidden">
            <section class="tv-state-card tv-state-card--standby" role="status" aria-live="polite">
                <span class="tv-state-icon tv-state-icon--standby" aria-hidden="true">
                    <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                        stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M16 16v1a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2h2"/>
                        <path d="M9.5 5H14a2 2 0 0 1 2 2v3.5l1 1L23 7v10"/>
                        <line x1="1" y1="1" x2="23" y2="23"/>
                    </svg>
                </span>
                <h2 id="tv-standby-title" class="tv-state-title">{$standbytitle}</h2>
                <p id="tv-standby-msg" class="tv-state-msg">{$standbymsg}</p>
                <p id="tv-standby-hint" class="tv-standby-hint">{$standbyhint}</p>
                <button type="button" id="tv-standby-reconnect-btn" class="tv-btn tv-btn--primary tv-btn--standby-reconnect">
                    <span>{$standbyreconnect}</span>
                </button>
            </section>
        </main>

        <main id="tv-finished-view" class="tv-state-wrap tv-hidden">
            <section id="tv-finished-card" class="tv-state-card">
                <span id="tv-finished-icon" class="tv-state-icon tv-state-icon--ok" aria-hidden="true">
                    {$completediconsvg}
                </span>
                <h2 id="tv-finished-title" class="tv-state-title"></h2>
                <p id="tv-finished-msg" class="tv-state-msg"></p>
                {$closetabbutton}
            </section>
        </main>

        <button type="button" id="tv-dim-overlay" class="tv-dim-overlay tv-hidden">
            <span class="tv-dim-ring-outer" aria-hidden="true">
                <span class="tv-dim-ring-inner">
                    <svg class="tv-dim-shield-svg" width="42" height="42" viewBox="0 0 24 24" fill="none"
                        xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
                        <defs>
                            <linearGradient id="tv-dim-shield-grad" x1="0%" y1="0%" x2="0%" y2="100%">
                                <stop offset="0%" stop-color="#67E8F9"/>
                                <stop offset="100%" stop-color="#3B82F6"/>
                            </linearGradient>
                        </defs>
                        <path d="M12 2.8L4 6.2v5.4c0 4.8 3.4 9 8 10 4.6-1 8-5.2 8-10V6.2L12 2.8z"
                            stroke="url(#tv-dim-shield-grad)" stroke-width="1.8"
                            stroke-linecap="round" stroke-linejoin="round"/>
                        <circle cx="12" cy="11.6" r="3.1" stroke="url(#tv-dim-shield-grad)" stroke-width="1.75"/>
                        <circle cx="12" cy="11.6" r="1.15" fill="url(#tv-dim-shield-grad)"/>
                    </svg>
                </span>
            </span>
            <span class="tv-dim-title">{$dimtitle}</span>
            <span class="tv-dim-tap" aria-hidden="true">
                <svg width="46" height="46" viewBox="0 0 48 48" fill="none"
                    xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
                    <path d="M11.2 12.3A10.5 10.5 0 0 1 31.8 12.3" stroke="#38BDF8" stroke-width="1.8"
                        stroke-opacity="0.65" stroke-linecap="round"/>
                    <path d="M15.1 13.1A6.5 6.5 0 0 1 27.9 13.1" stroke="#38BDF8" stroke-width="2"
                        stroke-linecap="round"/>
                    <path d="{$handtappath}" stroke="#F8FAFC" stroke-width="2"
                        stroke-linecap="round" stroke-linejoin="round"/>
                    <path d="M24 24v3.5M28.2 25.5v3M32.3 27v2.5" stroke="#F8FAFC" stroke-width="1.8"
                        stroke-linecap="round"/>
                </svg>
            </span>
            <span class="tv-dim-hint">{$dimactivehint}</span>
            <span class="tv-dim-meta">
                <span class="tv-dim-dot" aria-hidden="true"></span>
                <span>{$lastcapture}: <span id="tv-dim-count">0</span></span>
            </span>
        </button>

        <canvas id="tv-canvas" width="640" height="480" hidden></canvas>
        <script id="tv-mobile-config" type="application/json">{$configjson}</script>
HTML;
}

echo <<<HTML
<!DOCTYPE html>
<html lang="{$htmllang}">
<head>
    <meta charset="utf-8">
    <meta name="viewport"
        content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no, viewport-fit=cover">
    <meta name="theme-color" content="#041029">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="referrer" content="no-referrer">
    <title>{$htmltitle}</title>
    <link rel="stylesheet" href="{$cssurlattr}">
</head>
<body{$bodyclassattr}>
<div class="tv-bg-waves" aria-hidden="true">
    <svg viewBox="0 0 400 860" preserveAspectRatio="none" xmlns="http://www.w3.org/2000/svg">
        <defs>
            <linearGradient id="tv-top-wave-fill" x1="0%" y1="0%" x2="100%" y2="100%">
                <stop offset="0%" stop-color="#1D6FEB" stop-opacity="0"/>
                <stop offset="45%" stop-color="#1D6FEB" stop-opacity="0.14"/>
                <stop offset="100%" stop-color="#38BDF8" stop-opacity="0.22"/>
            </linearGradient>
            <linearGradient id="tv-top-wave-stroke" x1="0%" y1="100%" x2="100%" y2="0%">
                <stop offset="0%" stop-color="#1D6FEB" stop-opacity="0.15"/>
                <stop offset="65%" stop-color="#1D6FEB" stop-opacity="0.72"/>
                <stop offset="100%" stop-color="#38BDF8" stop-opacity="0.95"/>
            </linearGradient>
            <linearGradient id="tv-bottom-wave-fill" x1="0%" y1="0%" x2="100%" y2="100%">
                <stop offset="0%" stop-color="#1D6FEB" stop-opacity="0.24"/>
                <stop offset="55%" stop-color="#3B82F6" stop-opacity="0.12"/>
                <stop offset="100%" stop-color="#041029" stop-opacity="0"/>
            </linearGradient>
            <linearGradient id="tv-bottom-wave-stroke" x1="0%" y1="100%" x2="100%" y2="0%">
                <stop offset="0%" stop-color="#3B82F6" stop-opacity="0.95"/>
                <stop offset="45%" stop-color="#1D6FEB" stop-opacity="0.72"/>
                <stop offset="100%" stop-color="#1D6FEB" stop-opacity="0.15"/>
            </linearGradient>
        </defs>
        <path d="M0 310 C130 278 255 152 400 120 L400 350 L0 440 Z" fill="url(#tv-top-wave-fill)"/>
        <path d="M0 310 C130 278 255 152 400 120" fill="none"
            stroke="url(#tv-top-wave-stroke)" stroke-width="10" stroke-opacity="0.25"/>
        <path d="M0 310 C130 278 255 152 400 120" fill="none"
            stroke="url(#tv-top-wave-stroke)" stroke-width="2.5"/>
        <path d="M0 770 C135 735 240 595 400 610 L400 860 L0 860 Z" fill="url(#tv-bottom-wave-fill)"/>
        <path d="M0 770 C135 735 240 595 400 610" fill="none"
            stroke="url(#tv-bottom-wave-stroke)" stroke-width="12" stroke-opacity="0.28"/>
        <path d="M0 770 C135 735 240 595 400 610" fill="none"
            stroke="url(#tv-bottom-wave-stroke)" stroke-width="3"/>
    </svg>
</div>
<div class="tv-app">
    <header class="tv-topbar">
        <div class="tv-brand">
            <span class="tv-brand-logo" aria-hidden="true">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                    stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M12 3L4 6.5v5.3c0 4.6 3.4 8.7 8 9.7 4.6-1 8-5.1 8-9.7V6.5L12 3z"/>
                    <circle cx="12" cy="11.5" r="2.8"/>
                    <circle cx="12" cy="11.5" r="0.9" fill="currentColor" stroke="none"/>
                </svg>
            </span>
            <div class="tv-brand-text">
                <h1 class="tv-title">TriView</h1>
                {$subtitlehtml}
            </div>
        </div>
        <span id="tv-live-badge" class="tv-pill {$initialpillclass}">
            <span class="tv-pill-check" aria-hidden="true">
                <svg width="18" height="18" viewBox="0 0 18 18" fill="none">
                    <circle cx="9" cy="9" r="9" fill="#34D399"/>
                    <path d="M5.5 9.2l2.2 2.2 4.8-4.8" stroke="#042F2E" stroke-width="2"
                        stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
            </span>
            <span class="tv-led" aria-hidden="true"></span>
            <span id="tv-badge-text">{$initialbadgelabel}</span>
        </span>
    </header>
{$mainhtml}
</div>
<script src="{$jsurlattr}"></script>
</body>
</html>

HTML;
