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

define('NO_MOODLE_COOKIES', true);

require_once(__DIR__ . '/../../../../config.php');

use quizaccess_triview\local\session_manager;

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Referrer-Policy: no-referrer');

$lang = optional_param('lang', '', PARAM_LANG);
if (!empty($lang) && function_exists('force_current_language')) {
    force_current_language($lang);
}

$token = optional_param('t', '', PARAM_RAW_TRIMMED);
$session = session_manager::get_session_by_raw_token($token);

$quizname = '';
$cfg = null;
$stateerror = '';
$isfinished = false;

if ($session && empty($lang)) {
    $userlang = $DB->get_field('user', 'lang', ['id' => (int) $session->userid]);
    if (!empty($userlang) && function_exists('force_current_language')) {
        force_current_language($userlang);
    }
}

if (!$session) {
    $stateerror = get_string('mobile_error_invalid_token', 'quizaccess_triview');
} else {
    $quiz = $DB->get_record('quiz', ['id' => (int) $session->quizid], 'id, name');
    $quizname = $quiz ? format_string($quiz->name) : '';
    $cfg = session_manager::get_quiz_config((int) $session->quizid);

    if ($session->status === session_manager::STATUS_FINISHED) {
        $isfinished = true;
    } else if (session_manager::is_session_expired($session)) {
        $stateerror = get_string('mobile_error_expired', 'quizaccess_triview');
    }
}

$activelang = function_exists('current_language') ? current_language() : $lang;
$title = get_string('mobile_title', 'quizaccess_triview');
$apiurlparams = !empty($activelang) ? ['lang' => $activelang] : [];
$apiurl = (new moodle_url('/mod/quiz/accessrule/triview/mobile_api.php', $apiurlparams))->out(false);

$jsconfig = [
    'token' => $session ? $token : '',
    'apiUrl' => $apiurl,
    'shotInterval' => $cfg ? (int) $cfg->shotinterval : 30,
    'initialStatus' => $session ? (string) $session->status : 'expired',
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
?>
<!DOCTYPE html>
<html lang="<?php echo s(current_language()); ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no, viewport-fit=cover">
    <meta name="theme-color" content="#041029">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="referrer" content="no-referrer">
    <title><?php echo s($title); ?></title>
    <style>
        :root {
            color-scheme: dark;
            --tv-bg-top: #041029;
            --tv-bg-bottom: #02091A;
            --tv-card: #0E2142;
            --tv-tile: #0D1F3C;
            --tv-glass: rgba(14, 33, 66, 0.92);
            --tv-border: rgba(77, 161, 216, 0.24);
            --tv-border-viewfinder: rgba(255, 255, 255, 0.14);
            --tv-text: #F8FAFC;
            --tv-muted: #94A3B8;
            --tv-cyan: #4DA1D8;
            --tv-emerald: #34D399;
            --tv-lead-green: #4ADE80;
            --tv-amber: #F1BE41;
            --tv-red: #F87171;
        }
        * {
            box-sizing: border-box;
            -webkit-tap-highlight-color: transparent;
        }
        html,
        body {
            margin: 0;
            padding: 0;
            width: 100%;
            height: 100%;
            overflow: hidden;
            background: var(--tv-bg-top);
            color: var(--tv-text);
            font-family: Inter, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            line-height: 1.35;
            overscroll-behavior: none;
        }
        body {
            background: linear-gradient(180deg, var(--tv-bg-top) 0%, var(--tv-bg-bottom) 100%);
        }
        .tv-bg-waves {
            position: fixed;
            inset: 0;
            width: 100%;
            height: 100%;
            pointer-events: none;
            z-index: 0;
            overflow: hidden;
        }
        .tv-bg-waves svg {
            width: 100%;
            height: 100%;
            display: block;
        }
        .tv-app {
            position: relative;
            z-index: 1;
            display: flex;
            flex-direction: column;
            gap: 0.6rem;
            width: 100%;
            max-width: 960px;
            height: 100vh;
            height: 100dvh;
            margin: 0 auto;
            padding:
                max(0.55rem, env(safe-area-inset-top))
                max(0.7rem, env(safe-area-inset-right))
                max(0.6rem, env(safe-area-inset-bottom))
                max(0.7rem, env(safe-area-inset-left));
        }

        /* Top Deep Navy Header Card */
        .tv-topbar {
            flex: 0 0 auto;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.75rem;
            padding: 0.65rem 0.9rem;
            border-radius: 22px;
            background: rgba(9, 25, 56, 0.86);
            border: 1px solid rgba(59, 130, 246, 0.28);
            box-shadow: 0 12px 30px rgba(2, 8, 22, 0.55), inset 0 1px 0 rgba(147, 197, 253, 0.14);
            backdrop-filter: blur(12px);
            -webkit-backdrop-filter: blur(12px);
        }
        .tv-brand {
            display: flex;
            align-items: center;
            gap: 0.68rem;
            flex: 1 1 auto;
            min-width: 0;
            padding-right: 0.75rem;
            border-right: 1px solid rgba(77, 161, 216, 0.2);
        }
        .tv-brand-logo {
            width: 36px;
            height: 36px;
            flex-shrink: 0;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border-radius: 11px;
            background: linear-gradient(135deg, #38BDF8 0%, #418EEE 45%, #4F46E5 100%);
            border: 1px solid rgba(186, 230, 253, 0.35);
            box-shadow: 0 6px 16px rgba(56, 189, 248, 0.25);
            color: #FFFFFF;
        }
        .tv-brand-text {
            flex: 1 1 auto;
            min-width: 0;
        }
        .tv-title {
            margin: 0;
            font-size: 0.98rem;
            font-weight: 700;
            letter-spacing: -0.01em;
            color: var(--tv-text);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .tv-subtitle {
            margin: 0.08rem 0 0;
            font-size: 0.75rem;
            color: var(--tv-muted);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        /* Dynamic LED Status Pill */
        .tv-pill {
            display: inline-flex;
            align-items: center;
            gap: 0.42rem;
            padding: 0.34rem 0.74rem;
            border-radius: 9999px;
            font-size: 0.72rem;
            font-weight: 700;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            white-space: nowrap;
            flex-shrink: 0;
            border: 1px solid transparent;
        }
        .tv-led {
            width: 8px;
            height: 8px;
            border-radius: 50%;
            flex-shrink: 0;
        }
        .tv-pill-check {
            display: none;
            width: 18px;
            height: 18px;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }
        .tv-pill--completed {
            background: rgba(6, 78, 59, 0.55);
            border: 1.5px solid rgba(52, 211, 153, 0.72);
            color: #E6FFFA;
            box-shadow: 0 0 18px rgba(16, 185, 129, 0.18), inset 0 0 10px rgba(16, 185, 129, 0.12);
            padding: 0.36rem 0.8rem 0.36rem 0.52rem;
            font-size: 0.68rem;
            letter-spacing: 0.03em;
        }
        .tv-pill--completed .tv-pill-check {
            display: inline-flex;
        }
        .tv-pill--completed .tv-led {
            display: none;
        }
        @media (max-width: 390px) {
            .tv-brand {
                padding-right: 0.55rem;
                gap: 0.55rem;
            }
            .tv-pill--completed {
                font-size: 0.62rem;
                padding: 0.32rem 0.64rem 0.32rem 0.44rem;
            }
        }
        .tv-pill--pending {
            background: rgba(180, 130, 32, 0.28);
            border-color: #D99B26;
            color: #FDE68A;
        }
        .tv-pill--pending .tv-led {
            background: #F1BE41;
            box-shadow: 0 0 8px rgba(241, 190, 65, 0.75);
        }
        .tv-pill--live {
            background: rgba(16, 185, 129, 0.20);
            border-color: #10B981;
            color: #A7F3D0;
        }
        .tv-pill--live .tv-led {
            background: #34D399;
            box-shadow: 0 0 0 0 rgba(52, 211, 153, 0.75);
            animation: tv-pulse 1.8s infinite;
        }
        .tv-pill--error {
            background: rgba(239, 68, 68, 0.22);
            border-color: #EF4444;
            color: #FECACA;
        }
        .tv-pill--error .tv-led {
            background: #F87171;
            box-shadow: 0 0 8px rgba(248, 113, 113, 0.75);
        }
        @keyframes tv-pulse {
            0% {
                box-shadow: 0 0 0 0 rgba(52, 211, 153, 0.75);
            }
            70% {
                box-shadow: 0 0 0 7px rgba(52, 211, 153, 0);
            }
            100% {
                box-shadow: 0 0 0 0 rgba(52, 211, 153, 0);
            }
        }

        /* Main Camera + Dock Split */
        .tv-main {
            flex: 1 1 auto;
            min-height: 0;
            display: flex;
            flex-direction: column;
            gap: 0.65rem;
        }
        .tv-stage {
            flex: 1 1 auto;
            min-height: 0;
            display: flex;
        }
        .tv-viewfinder {
            position: relative;
            width: 100%;
            height: 100%;
            min-height: 160px;
            border-radius: 22px;
            overflow: hidden;
            background: #040B19;
            border: 1px solid var(--tv-border-viewfinder);
            box-shadow: 0 18px 40px rgba(2, 8, 20, 0.55);
        }
        .tv-viewfinder video {
            width: 100%;
            height: 100%;
            object-fit: cover;
            display: block;
            background: #040B19;
        }

        /* Optical Corner Framing Marks */
        .tv-corner {
            position: absolute;
            width: 24px;
            height: 24px;
            pointer-events: none;
            z-index: 3;
            border-color: rgba(255, 255, 255, 0.9);
            border-style: solid;
            border-width: 0;
            transition: border-color 0.22s ease, filter 0.22s ease;
        }
        .tv-corner--tl {
            top: 14px;
            left: 14px;
            border-top-width: 3px;
            border-left-width: 3px;
            border-top-left-radius: 8px;
        }
        .tv-corner--tr {
            top: 14px;
            right: 14px;
            border-top-width: 3px;
            border-right-width: 3px;
            border-top-right-radius: 8px;
        }
        .tv-corner--bl {
            bottom: 14px;
            left: 14px;
            border-bottom-width: 3px;
            border-left-width: 3px;
            border-bottom-left-radius: 8px;
        }
        .tv-corner--br {
            bottom: 14px;
            right: 14px;
            border-bottom-width: 3px;
            border-right-width: 3px;
            border-bottom-right-radius: 8px;
        }
        .tv-viewfinder.is-capture-flash .tv-corner {
            border-color: #34D399;
            filter: drop-shadow(0 0 8px rgba(52, 211, 153, 0.85));
        }

        /* Framing Guide Pill inside Viewfinder */
        .tv-framing-chip {
            position: absolute;
            top: 12px;
            left: 50%;
            transform: translateX(-50%);
            z-index: 4;
            display: inline-flex;
            align-items: center;
            gap: 0.38rem;
            max-width: calc(100% - 76px);
            padding: 0.32rem 0.72rem;
            border-radius: 9999px;
            background: rgba(51, 65, 85, 0.78);
            backdrop-filter: blur(8px);
            -webkit-backdrop-filter: blur(8px);
            border: 1px solid rgba(255, 255, 255, 0.14);
            color: #F8FAFC;
            font-size: 0.71rem;
            font-weight: 500;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            pointer-events: none;
        }

        /* Initial / Pre-Pair Camera Overlay */
        .tv-init-overlay {
            position: absolute;
            inset: 0;
            z-index: 5;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            text-align: center;
            padding: 1.25rem;
            background: rgba(8, 23, 49, 0.82);
            backdrop-filter: blur(10px);
            -webkit-backdrop-filter: blur(10px);
            gap: 0.85rem;
            transition: background 0.25s ease;
        }
        .tv-init-overlay.is-stream-ready {
            justify-content: flex-end;
            background: linear-gradient(to top, rgba(6, 17, 36, 0.84) 0%, rgba(6, 17, 36, 0) 54%);
            backdrop-filter: none;
            -webkit-backdrop-filter: none;
            padding: 1rem 1rem 1.1rem;
        }
        .tv-init-overlay.is-stream-ready .tv-init-icon,
        .tv-init-overlay.is-stream-ready .tv-init-copy {
            display: none;
        }
        .tv-init-icon {
            width: 58px;
            height: 58px;
            border-radius: 16px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            background: rgba(77, 161, 216, 0.16);
            border: 1px solid rgba(77, 161, 216, 0.38);
            color: #7DD3FC;
        }
        .tv-init-copy {
            margin: 0;
            max-width: 320px;
            font-size: 0.85rem;
            color: #CBD5E1;
        }

        /* Bottom / Side Dock */
        .tv-dock {
            flex: 0 0 auto;
            display: flex;
            flex-direction: column;
            gap: 0.62rem;
            padding: 0.72rem;
            border-radius: 20px;
            background: var(--tv-card);
            border: 1px solid var(--tv-border);
            box-shadow: 0 12px 32px rgba(2, 8, 20, 0.45);
        }
        .tv-status-bar {
            display: flex;
            align-items: center;
            gap: 0.52rem;
            padding: 0.56rem 0.78rem;
            border-radius: 16px;
            font-size: 0.8rem;
            font-weight: 500;
            border: 1px solid transparent;
        }
        .tv-status-icon {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }
        .tv-status-bar--info {
            background: rgba(35, 61, 107, 0.58);
            border-color: rgba(77, 161, 216, 0.34);
            color: #E2E8F0;
        }
        .tv-status-bar--info .tv-status-icon {
            color: #4DA1D8;
        }
        .tv-status-bar--ok {
            background: #12313A;
            border-color: #1E7E6C;
            color: #E2E8F0;
        }
        .tv-status-bar--ok .tv-status-icon {
            color: #34D399;
        }
        .tv-status-lead {
            color: #4ADE80;
            font-weight: 700;
        }
        .tv-status-bar--error {
            background: rgba(127, 29, 29, 0.38);
            border-color: rgba(239, 68, 68, 0.55);
            color: #FECACA;
        }
        .tv-status-bar--error .tv-status-icon {
            color: #F87171;
        }
        .tv-status-text {
            min-width: 0;
            flex: 1;
        }

        /* 3-Tile Telemetry Micro-Grid */
        .tv-telemetry-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 10px;
        }
        .tv-tile {
            display: flex;
            flex-direction: column;
            gap: 0.24rem;
            padding: 0.52rem 0.6rem;
            border-radius: 14px;
            background: var(--tv-tile);
            border: 1px solid var(--tv-border);
            min-width: 0;
        }
        .tv-tile-head {
            display: flex;
            align-items: center;
            gap: 0.32rem;
            color: var(--tv-muted);
            font-size: 0.65rem;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .tv-tile-head svg {
            color: var(--tv-cyan);
            flex-shrink: 0;
        }
        .tv-tile-val {
            font-size: 0.78rem;
            font-weight: 600;
            color: var(--tv-text);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            font-variant-numeric: tabular-nums;
        }
        .tv-tile.is-warn .tv-tile-head svg {
            color: var(--tv-amber);
        }
        .tv-tile.is-error .tv-tile-head svg {
            color: var(--tv-red);
        }

        /* Tactile Symmetric Bottom Controls */
        .tv-controls {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 12px;
            align-items: stretch;
        }
        .tv-btn {
            appearance: none;
            width: 100%;
            min-width: 0;
            border: 1px solid transparent;
            border-radius: 14px;
            min-height: 50px;
            padding: 0 0.75rem;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 0.45rem;
            font-family: inherit;
            font-size: 0.84rem;
            font-weight: 600;
            line-height: 1.2;
            cursor: pointer;
            color: var(--tv-text);
            transition: transform 0.12s ease, opacity 0.15s ease, filter 0.15s ease;
        }
        .tv-btn:active:not(:disabled) {
            transform: scale(0.98);
        }
        .tv-btn:disabled {
            opacity: 0.55;
            cursor: not-allowed;
        }
        .tv-btn:focus-visible,
        .tv-dim-overlay:focus-visible {
            outline: 2px solid #38BDF8;
            outline-offset: 2px;
        }
        .tv-btn svg {
            flex-shrink: 0;
        }
        .tv-btn--primary {
            max-width: 310px;
            height: 50px;
            background: linear-gradient(180deg, #3372D2 0%, #1F4FB6 100%);
            border-color: #4C8DF6;
            box-shadow: 0 10px 24px rgba(31, 79, 182, 0.38);
            font-size: 0.88rem;
            color: #FFFFFF;
        }
        .tv-btn--dock {
            height: 50px;
            min-height: 50px;
        }
        .tv-btn--switch {
            background: linear-gradient(180deg, #3372D2 0%, #1F4FB6 100%);
            border-color: #4C8DF6;
            color: #FFFFFF;
            box-shadow: 0 6px 18px rgba(31, 79, 182, 0.34);
        }
        .tv-btn--switch:hover:not(:disabled) {
            filter: brightness(1.07);
        }
        .tv-btn--dim {
            background: #233D6B;
            border-color: rgba(125, 173, 245, 0.28);
            color: #F8FAFC;
        }
        .tv-btn--dim:hover:not(:disabled) {
            filter: brightness(1.09);
        }
        .tv-btn-label {
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        @media (max-width: 374px) {
            .tv-controls {
                gap: 8px;
            }
            .tv-btn--dock {
                padding: 0 0.45rem;
                gap: 0.35rem;
                font-size: 0.76rem;
            }
        }

        /* Battery Saver Dim Overlay */
        .tv-dim-overlay {
            appearance: none;
            border: 0;
            margin: 0;
            width: 100%;
            height: 100%;
            font-family: inherit;
            position: fixed;
            inset: 0;
            z-index: 90;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            text-align: center;
            padding: 1.5rem;
            gap: 0.75rem;
            background: rgba(3, 8, 18, 0.92);
            color: rgba(226, 232, 240, 0.78);
            cursor: pointer;
        }
        .tv-dim-icon {
            width: 44px;
            height: 44px;
            border-radius: 50%;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border: 1px solid rgba(52, 211, 153, 0.34);
            background: rgba(16, 185, 129, 0.12);
            color: #34D399;
        }
        .tv-dim-text {
            margin: 0;
            max-width: 280px;
            font-size: 0.9rem;
            font-weight: 500;
        }
        .tv-dim-meta {
            display: inline-flex;
            align-items: center;
            gap: 0.4rem;
            font-size: 0.75rem;
            color: rgba(148, 163, 184, 0.78);
            font-variant-numeric: tabular-nums;
        }

        /* Dedicated State Cards (Error / Expired / Finished) */
        .tv-state-wrap {
            flex: 1 1 auto;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 1rem 0;
        }
        .tv-state-card {
            width: 100%;
            max-width: 400px;
            padding: 2.35rem 1.65rem 2.2rem;
            border-radius: 26px;
            text-align: center;
            background:
                radial-gradient(circle at 50% 24%, rgba(16, 185, 129, 0.22) 0%, rgba(16, 185, 129, 0) 56%),
                linear-gradient(180deg, rgba(13, 35, 76, 0.90) 0%, rgba(7, 20, 48, 0.95) 100%);
            border: 1px solid rgba(59, 130, 246, 0.32);
            box-shadow:
                0 24px 60px rgba(1, 6, 20, 0.75),
                inset 0 1px 0 rgba(147, 197, 253, 0.18);
            backdrop-filter: blur(14px);
            -webkit-backdrop-filter: blur(14px);
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 0.9rem;
        }
        .tv-state-card--error {
            background:
                radial-gradient(circle at 50% 24%, rgba(239, 68, 68, 0.18) 0%, rgba(239, 68, 68, 0) 56%),
                linear-gradient(180deg, rgba(13, 35, 76, 0.90) 0%, rgba(7, 20, 48, 0.95) 100%);
        }
        .tv-state-icon {
            width: 68px;
            height: 68px;
            border-radius: 50%;
            display: inline-flex;
            align-items: center;
            justify-content: center;
        }
        .tv-state-icon--ok {
            width: 148px;
            height: 84px;
            border-radius: 0;
            background: none;
            border: 0;
            box-shadow: none;
            filter: drop-shadow(0 0 18px rgba(52, 211, 153, 0.45));
        }
        .tv-state-icon--error {
            background: rgba(239, 68, 68, 0.16);
            border: 1px solid rgba(239, 68, 68, 0.42);
            color: #F87171;
            box-shadow: 0 0 28px rgba(239, 68, 68, 0.2);
        }
        .tv-check-path {
            stroke-dasharray: 48;
            stroke-dashoffset: 48;
            animation: tv-check-draw 0.55s ease forwards 0.12s;
        }
        @keyframes tv-check-draw {
            to {
                stroke-dashoffset: 0;
            }
        }
        .tv-state-title {
            margin: 0.2rem 0 0;
            font-size: 1.55rem;
            font-weight: 700;
            letter-spacing: -0.02em;
            color: #FFFFFF;
            line-height: 1.2;
        }
        .tv-state-msg {
            margin: 0;
            font-size: 0.95rem;
            line-height: 1.5;
            color: #B0C4DE;
            max-width: 310px;
        }
        .tv-btn--close-tab {
            width: 100%;
            max-width: 240px;
            min-height: 50px;
            margin-top: 0.65rem;
            padding: 0 1.5rem;
            border-radius: 9999px;
            background: linear-gradient(180deg, #1E90FF 0%, #0D63E6 54%, #0845B4 100%);
            border: 1px solid rgba(96, 185, 255, 0.6);
            box-shadow:
                0 10px 26px rgba(10, 78, 204, 0.55),
                inset 0 1px 1px rgba(255, 255, 255, 0.35);
            color: #FFFFFF;
            font-size: 0.98rem;
            font-weight: 600;
            gap: 0.6rem;
        }
        .tv-btn--close-tab:hover:not(:disabled) {
            filter: brightness(1.07);
        }

        .tv-hidden {
            display: none !important;
        }

        /* Landscape Desk Layout */
        @media (orientation: landscape) {
            .tv-main {
                flex-direction: row;
                align-items: stretch;
                gap: 0.7rem;
            }
            .tv-stage {
                flex: 1 1 auto;
                min-width: 0;
                height: 100%;
            }
            .tv-dock {
                width: clamp(256px, 35vw, 336px);
                flex: 0 0 auto;
                justify-content: space-between;
                padding: 0.68rem;
            }
            .tv-telemetry-grid {
                grid-template-columns: 1fr;
                gap: 8px;
            }
            .tv-tile {
                flex-direction: row;
                align-items: center;
                justify-content: space-between;
                padding: 0.44rem 0.62rem;
            }
            .tv-controls {
                grid-template-columns: 1fr;
                grid-auto-rows: 50px;
                gap: 10px;
            }
        }
        @media (orientation: landscape) and (max-height: 460px) {
            .tv-app {
                gap: 0.42rem;
                padding:
                    max(0.35rem, env(safe-area-inset-top))
                    max(0.55rem, env(safe-area-inset-right))
                    max(0.35rem, env(safe-area-inset-bottom))
                    max(0.55rem, env(safe-area-inset-left));
            }
            .tv-topbar {
                padding: 0.45rem 0.75rem;
            }
            .tv-brand-logo {
                width: 30px;
                height: 30px;
            }
            .tv-dock {
                gap: 0.4rem;
                padding: 0.55rem;
            }
            .tv-status-bar {
                padding: 0.42rem 0.6rem;
                font-size: 0.74rem;
            }
            .tv-telemetry-grid {
                gap: 6px;
            }
            .tv-tile {
                padding: 0.34rem 0.54rem;
            }
            .tv-controls {
                gap: 8px;
            }
        }
        @media (prefers-reduced-motion: reduce) {
            .tv-pill--live .tv-led,
            .tv-check-path {
                animation: none;
            }
            .tv-check-path {
                stroke-dashoffset: 0;
            }
            .tv-corner,
            .tv-btn {
                transition: none;
            }
        }
        @media (forced-colors: active) {
            .tv-topbar,
            .tv-viewfinder,
            .tv-dock,
            .tv-tile,
            .tv-pill,
            .tv-status-bar,
            .tv-btn,
            .tv-state-card {
                border: 1px solid ButtonBorder;
            }
        }
    </style>
</head>
<body>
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
        <path d="M0 310 C130 278 255 152 400 120" fill="none" stroke="url(#tv-top-wave-stroke)" stroke-width="10" stroke-opacity="0.25"/>
        <path d="M0 310 C130 278 255 152 400 120" fill="none" stroke="url(#tv-top-wave-stroke)" stroke-width="2.5"/>
        <path d="M0 770 C135 735 240 595 400 610 L400 860 L0 860 Z" fill="url(#tv-bottom-wave-fill)"/>
        <path d="M0 770 C135 735 240 595 400 610" fill="none" stroke="url(#tv-bottom-wave-stroke)" stroke-width="12" stroke-opacity="0.28"/>
        <path d="M0 770 C135 735 240 595 400 610" fill="none" stroke="url(#tv-bottom-wave-stroke)" stroke-width="3"/>
    </svg>
</div>
<div class="tv-app">
    <header class="tv-topbar">
        <div class="tv-brand">
            <span class="tv-brand-logo" aria-hidden="true">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M12 3L4 6.5v5.3c0 4.6 3.4 8.7 8 9.7 4.6-1 8-5.1 8-9.7V6.5L12 3z"/>
                    <circle cx="12" cy="11.5" r="2.8"/>
                    <circle cx="12" cy="11.5" r="0.9" fill="currentColor" stroke="none"/>
                </svg>
            </span>
            <div class="tv-brand-text">
                <h1 class="tv-title">TriView</h1>
                <?php if ($quizname !== '') : ?>
                    <p class="tv-subtitle"><?php echo $quizname; ?></p>
                <?php endif; ?>
            </div>
        </div>
        <?php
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
            '<path class="tv-check-path" d="M61.5 42.5l8.5 8.5 17-17" stroke="#34D399" stroke-width="4.5" stroke-linecap="round" stroke-linejoin="round"/>' .
            '<path d="M30 29L21 25M27 42L16 42M30 55L21 59" stroke="#34D399" stroke-width="3" stroke-linecap="round" stroke-opacity="0.85"/>' .
            '<path d="M118 29L127 25M121 42L132 42M118 55L127 59" stroke="#34D399" stroke-width="3" stroke-linecap="round" stroke-opacity="0.85"/>' .
            '</svg>';
        $closetabbutton =
            '<button type="button" id="tv-close-tab-btn" class="tv-btn tv-btn--close-tab tv-js-close-tab">' .
            '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' .
            '<path d="M3 8h16"/>' .
            '<path d="M11 18H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v5"/>' .
            '<path d="M15 15l4.5 4.5M19.5 15L15 19.5"/>' .
            '</svg>' .
            '<span>' . s(get_string('mobile_close_tab', 'quizaccess_triview')) . '</span>' .
            '</button>';
        ?>
        <span id="tv-live-badge" class="tv-pill <?php echo $initialpillclass; ?>">
            <span class="tv-pill-check" aria-hidden="true">
                <svg width="18" height="18" viewBox="0 0 18 18" fill="none">
                    <circle cx="9" cy="9" r="9" fill="#34D399"/>
                    <path d="M5.5 9.2l2.2 2.2 4.8-4.8" stroke="#042F2E" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
            </span>
            <span class="tv-led" aria-hidden="true"></span>
            <span id="tv-badge-text"><?php echo s(get_string($initialbadgestr, 'quizaccess_triview')); ?></span>
        </span>
    </header>

    <?php if ($stateerror !== '') : ?>
        <main class="tv-state-wrap">
            <section class="tv-state-card tv-state-card--error" role="alert">
                <span class="tv-state-icon tv-state-icon--error" aria-hidden="true">
                    <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
                        <path d="M9.5 9.5l5 5M14.5 9.5l-5 5"/>
                    </svg>
                </span>
                <h2 class="tv-state-title"><?php echo s(get_string('mobile_error_title', 'quizaccess_triview')); ?></h2>
                <p class="tv-state-msg"><?php echo s($stateerror); ?></p>
            </section>
        </main>
    <?php elseif ($isfinished) : ?>
        <main class="tv-state-wrap">
            <section class="tv-state-card">
                <span class="tv-state-icon tv-state-icon--ok" aria-hidden="true">
                    <?php echo $completediconsvg; ?>
                </span>
                <h2 class="tv-state-title"><?php echo s(get_string('mobile_finished_title', 'quizaccess_triview')); ?></h2>
                <p class="tv-state-msg"><?php echo s(get_string('mobile_finished_message', 'quizaccess_triview')); ?></p>
                <?php echo $closetabbutton; ?>
            </section>
        </main>
    <?php else : ?>
        <main id="tv-active-view" class="tv-main">
            <div class="tv-stage">
                <div id="tv-viewfinder" class="tv-viewfinder">
                    <video id="tv-video" autoplay playsinline muted></video>
                    <span class="tv-corner tv-corner--tl" aria-hidden="true"></span>
                    <span class="tv-corner tv-corner--tr" aria-hidden="true"></span>
                    <span class="tv-corner tv-corner--bl" aria-hidden="true"></span>
                    <span class="tv-corner tv-corner--br" aria-hidden="true"></span>

                    <div class="tv-framing-chip">
                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M4 8V6a2 2 0 0 1 2-2h2M16 4h2a2 2 0 0 1 2 2v2M20 16v2a2 2 0 0 1-2 2h-2M8 20H6a2 2 0 0 1-2-2v-2"/>
                            <circle cx="12" cy="12" r="3"/>
                        </svg>
                        <span><?php echo s(get_string('mobile_framing_guide', 'quizaccess_triview')); ?></span>
                    </div>

                    <div id="tv-init-overlay" class="tv-init-overlay">
                        <span class="tv-init-icon" aria-hidden="true">
                            <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M23 7l-7 5 7 5V7z"/>
                                <rect x="1" y="5" width="15" height="14" rx="3" ry="3"/>
                            </svg>
                        </span>
                        <p class="tv-init-copy"><?php echo s(get_string('mobile_instructions', 'quizaccess_triview')); ?></p>
                        <button type="button" id="tv-test-btn" class="tv-btn tv-btn--primary">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/>
                                <circle cx="12" cy="13" r="4"/>
                            </svg>
                            <span><?php echo s(get_string('mobile_activate_pair', 'quizaccess_triview')); ?></span>
                        </button>
                    </div>
                </div>
            </div>

            <aside class="tv-dock">
                <div id="tv-status-banner" class="tv-status-bar tv-status-bar--info" role="status" aria-live="polite">
                    <span id="tv-status-icon" class="tv-status-icon" aria-hidden="true">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="12" cy="12" r="10"/>
                            <line x1="12" y1="16" x2="12" y2="12"/>
                            <line x1="12" y1="8" x2="12.01" y2="8"/>
                        </svg>
                    </span>
                    <span id="tv-status-text" class="tv-status-text"><?php echo s(get_string('mobile_pairing_step', 'quizaccess_triview')); ?></span>
                </div>

                <div class="tv-telemetry-grid">
                    <div id="tv-telemetry-heartbeat" class="tv-tile">
                        <span class="tv-tile-head">
                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/>
                            </svg>
                            <span><?php echo s(get_string('mobile_heartbeat_label', 'quizaccess_triview')); ?></span>
                        </span>
                        <span id="tv-heartbeat-status" class="tv-tile-val"><?php echo s(get_string('preflight_status_pending', 'quizaccess_triview')); ?></span>
                    </div>

                    <div id="tv-telemetry-capture" class="tv-tile">
                        <span class="tv-tile-head">
                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <circle cx="12" cy="12" r="9"/>
                                <circle cx="12" cy="12" r="3"/>
                            </svg>
                            <span><?php echo s(get_string('mobile_last_capture', 'quizaccess_triview')); ?></span>
                        </span>
                        <span class="tv-tile-val"><span id="tv-last-capture">—</span> · <span id="tv-capture-count">0</span></span>
                    </div>

                    <div id="tv-telemetry-wakelock" class="tv-tile">
                        <span class="tv-tile-head">
                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <circle cx="12" cy="12" r="4"/>
                                <path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"/>
                            </svg>
                            <span><?php echo s(get_string('mobile_wakelock_label', 'quizaccess_triview')); ?></span>
                        </span>
                        <span id="tv-wakelock-status" class="tv-tile-val"><?php echo s(get_string('preflight_status_pending', 'quizaccess_triview')); ?></span>
                    </div>
                </div>

                <div class="tv-controls">
                    <button type="button" id="tv-switch-btn" class="tv-btn tv-btn--dock tv-btn--switch">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M11 19H4a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2h5"/>
                            <path d="M13 5h7a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2h-5"/>
                            <circle cx="12" cy="12" r="3"/>
                            <path d="M18 22l-3-3 3-3M6 2l3 3-3 3"/>
                        </svg>
                        <span class="tv-btn-label"><?php echo s(get_string('mobile_camera_switch', 'quizaccess_triview')); ?></span>
                    </button>

                    <button type="button" id="tv-dim-btn" class="tv-btn tv-btn--dock tv-btn--dim">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/>
                        </svg>
                        <span class="tv-btn-label"><?php echo s(get_string('mobile_dim_button', 'quizaccess_triview')); ?></span>
                    </button>
                </div>
            </aside>
        </main>

        <main id="tv-finished-view" class="tv-state-wrap tv-hidden">
            <section id="tv-finished-card" class="tv-state-card">
                <span id="tv-finished-icon" class="tv-state-icon tv-state-icon--ok" aria-hidden="true">
                    <?php echo $completediconsvg; ?>
                </span>
                <h2 id="tv-finished-title" class="tv-state-title"></h2>
                <p id="tv-finished-msg" class="tv-state-msg"></p>
                <?php echo $closetabbutton; ?>
            </section>
        </main>

        <button type="button" id="tv-dim-overlay" class="tv-dim-overlay tv-hidden">
            <span class="tv-dim-icon" aria-hidden="true">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M12 3L4 6.5v5.3c0 4.6 3.4 8.7 8 9.7 4.6-1 8-5.1 8-9.7V6.5L12 3z"/>
                    <circle cx="12" cy="11.5" r="2.3"/>
                </svg>
            </span>
            <span class="tv-dim-text"><?php echo s(get_string('mobile_dim_active_hint', 'quizaccess_triview')); ?></span>
            <span class="tv-dim-meta">
                <span class="tv-led" style="background: var(--tv-emerald);" aria-hidden="true"></span>
                <span><?php echo s(get_string('mobile_last_capture', 'quizaccess_triview')); ?>: <span id="tv-dim-count">0</span></span>
            </span>
        </button>

        <canvas id="tv-canvas" width="640" height="480" hidden></canvas>

        <script>
        (function() {
            "use strict";

            var CFG = <?php echo json_encode($jsconfig, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>;
            var HEARTBEAT_MS = 4000;
            var TARGET_W = 640;
            var TARGET_H = 480;

            var video = document.getElementById("tv-video");
            var canvas = document.getElementById("tv-canvas");
            var ctx = canvas.getContext("2d");
            var viewfinder = document.getElementById("tv-viewfinder");
            var initOverlay = document.getElementById("tv-init-overlay");
            var switchBtn = document.getElementById("tv-switch-btn");
            var dimBtn = document.getElementById("tv-dim-btn");
            var dimOverlay = document.getElementById("tv-dim-overlay");
            var dimCountEl = document.getElementById("tv-dim-count");
            var testBtn = document.getElementById("tv-test-btn");
            var liveBadge = document.getElementById("tv-live-badge");
            var badgeText = document.getElementById("tv-badge-text");
            var statusBanner = document.getElementById("tv-status-banner");
            var statusIcon = document.getElementById("tv-status-icon");
            var statusText = document.getElementById("tv-status-text");
            var wakeLockTile = document.getElementById("tv-telemetry-wakelock");
            var wakeLockStatus = document.getElementById("tv-wakelock-status");
            var heartbeatTile = document.getElementById("tv-telemetry-heartbeat");
            var heartbeatStatus = document.getElementById("tv-heartbeat-status");
            var captureTile = document.getElementById("tv-telemetry-capture");
            var lastCaptureEl = document.getElementById("tv-last-capture");
            var captureCountEl = document.getElementById("tv-capture-count");
            var activeView = document.getElementById("tv-active-view");
            var finishedView = document.getElementById("tv-finished-view");
            var finishedCard = document.getElementById("tv-finished-card");
            var finishedIcon = document.getElementById("tv-finished-icon");
            var finishedTitle = document.getElementById("tv-finished-title");
            var finishedMsg = document.getElementById("tv-finished-msg");

            var stream = null;
            var wakeLock = null;
            var facingMode = "environment";
            var isPaired = Boolean(CFG.initialPaired);
            var sessionStatus = CFG.initialStatus || "preflight";
            var shotIntervalSec = Math.max(10, Number(CFG.shotInterval) || 30);
            var captureCount = 0;
            var flashTimer = null;
            var heartbeatTimer = null;
            var captureTimer = null;
            var muteRecoveryTimer = null;
            var isDisconnectedState = false;
            var terminated = false;

            var BANNER_ICONS = {
                info: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>',
                ok: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M9 12.2l2.1 2.1L15.5 9.8"/></svg>',
                error: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>'
            };

            function setBanner(kind, text) {
                statusBanner.className = "tv-status-bar tv-status-bar--" + kind;
                if (statusIcon) {
                    statusIcon.innerHTML = BANNER_ICONS[kind] || BANNER_ICONS.info;
                }
                var message = String(text || "");
                if (kind === "ok") {
                    var parts = message.match(/^(\S+)([\s\S]*)$/);
                    if (parts) {
                        var lead = document.createElement("strong");
                        lead.className = "tv-status-lead";
                        lead.textContent = parts[1];
                        statusText.textContent = "";
                        statusText.appendChild(lead);
                        if (parts[2]) {
                            statusText.appendChild(document.createTextNode(parts[2]));
                        }
                        return;
                    }
                }
                statusText.textContent = message;
            }

            function setBadge(kind, text) {
                liveBadge.className = "tv-pill tv-pill--" + kind;
                badgeText.textContent = text;
            }

            function setTileState(tile, state) {
                if (!tile) {
                    return;
                }
                tile.classList.remove("is-ok", "is-warn", "is-error");
                if (state) {
                    tile.classList.add("is-" + state);
                }
            }

            function syncInitOverlay() {
                if (!initOverlay) {
                    return;
                }
                if (isPaired && stream && (sessionStatus === "active" || sessionStatus === "paused" || sessionStatus === "preflight")) {
                    initOverlay.classList.add("tv-hidden");
                    return;
                }
                initOverlay.classList.remove("tv-hidden");
                if (stream) {
                    initOverlay.classList.add("is-stream-ready");
                } else {
                    initOverlay.classList.remove("is-stream-ready");
                }
            }

            function flashCaptureSuccess() {
                captureCount++;
                var nowStr = new Date().toLocaleTimeString([], {hour: "2-digit", minute: "2-digit", second: "2-digit"});
                lastCaptureEl.textContent = nowStr;
                captureCountEl.textContent = String(captureCount);
                if (dimCountEl) {
                    dimCountEl.textContent = String(captureCount);
                }
                setTileState(captureTile, "ok");
                if (viewfinder) {
                    viewfinder.classList.add("is-capture-flash");
                    if (flashTimer !== null) {
                        window.clearTimeout(flashTimer);
                    }
                    flashTimer = window.setTimeout(function() {
                        flashTimer = null;
                        viewfinder.classList.remove("is-capture-flash");
                    }, 650);
                }
            }

            function updateWakeLockText(state) {
                if (state === "active") {
                    wakeLockStatus.textContent = CFG.strings.wakelockShortActive;
                    wakeLockStatus.title = CFG.strings.wakelockActive;
                    setTileState(wakeLockTile, "ok");
                } else if (state === "unsupported") {
                    wakeLockStatus.textContent = CFG.strings.wakelockShortManual;
                    wakeLockStatus.title = CFG.strings.wakelockUnsupported;
                    setTileState(wakeLockTile, "warn");
                } else {
                    wakeLockStatus.textContent = CFG.strings.wakelockShortInactive;
                    wakeLockStatus.title = CFG.strings.wakelockInactive;
                    setTileState(wakeLockTile, "warn");
                }
            }

            function requestWakeLock() {
                if (!("wakeLock" in navigator) || !navigator.wakeLock || typeof navigator.wakeLock.request !== "function") {
                    updateWakeLockText("unsupported");
                    return Promise.resolve();
                }
                return navigator.wakeLock.request("screen").then(function(sentinel) {
                    wakeLock = sentinel;
                    updateWakeLockText("active");
                    wakeLock.addEventListener("release", function() {
                        wakeLock = null;
                        if (!terminated) {
                            updateWakeLockText("inactive");
                        }
                    });
                }).catch(function() {
                    updateWakeLockText("inactive");
                });
            }

            function isCameraActive() {
                if (!stream || typeof stream.getVideoTracks !== "function") {
                    return false;
                }
                var tracks = stream.getVideoTracks();
                if (!tracks || !tracks.length) {
                    return false;
                }
                var track = tracks[0];
                return track.readyState === "live" && !track.muted && track.enabled !== false;
            }

            function clearMuteRecoveryTimer() {
                if (muteRecoveryTimer !== null) {
                    window.clearTimeout(muteRecoveryTimer);
                    muteRecoveryTimer = null;
                }
            }

            function sendDisconnect() {
                if (terminated || !isPaired || isDisconnectedState || !CFG.token) {
                    return;
                }
                isDisconnectedState = true;
                clearMuteRecoveryTimer();

                if (navigator && typeof navigator.sendBeacon === "function") {
                    var beaconPayload = new Blob(
                        [JSON.stringify({t: CFG.token, action: "disconnect"})],
                        {type: "application/json"}
                    );
                    if (navigator.sendBeacon(CFG.apiUrl, beaconPayload)) {
                        return;
                    }
                }

                if (typeof window.fetch === "function") {
                    var fd = new FormData();
                    fd.append("t", CFG.token);
                    fd.append("action", "disconnect");
                    window.fetch(CFG.apiUrl, {
                        method: "POST",
                        body: fd,
                        credentials: "omit",
                        cache: "no-store",
                        keepalive: true
                    }).catch(function() {});
                }
            }

            function stopCamera() {
                clearMuteRecoveryTimer();
                var oldStream = stream;
                stream = null;
                if (oldStream) {
                    oldStream.getTracks().forEach(function(track) {
                        try {
                            track.stop();
                        } catch (e) {}
                    });
                }
                if (video) {
                    video.srcObject = null;
                }
                syncInitOverlay();
            }

            function terminateSession(isCompleted) {
                if (terminated) {
                    return;
                }
                terminated = true;
                clearMuteRecoveryTimer();
                if (heartbeatTimer !== null) {
                    window.clearInterval(heartbeatTimer);
                    heartbeatTimer = null;
                }
                if (captureTimer !== null) {
                    window.clearTimeout(captureTimer);
                    captureTimer = null;
                }
                if (dimOverlay) {
                    dimOverlay.classList.add("tv-hidden");
                }
                stopCamera();
                if (wakeLock && typeof wakeLock.release === "function") {
                    wakeLock.release().catch(function() {});
                }
                activeView.classList.add("tv-hidden");
                finishedView.classList.remove("tv-hidden");
                if (isCompleted) {
                    setBadge("completed", CFG.strings.finishedTitle);
                    if (finishedCard) {
                        finishedCard.classList.remove("tv-state-card--error");
                    }
                    if (finishedIcon) {
                        finishedIcon.className = "tv-state-icon tv-state-icon--ok";
                        finishedIcon.innerHTML =
                            '<svg width="148" height="84" viewBox="0 0 148 84" fill="none" xmlns="http://www.w3.org/2000/svg">' +
                            '<circle cx="74" cy="42" r="30" fill="rgba(6, 58, 50, 0.65)" stroke="#34D399" stroke-width="4"/>' +
                            '<path class="tv-check-path" d="M61.5 42.5l8.5 8.5 17-17" stroke="#34D399" stroke-width="4.5" stroke-linecap="round" stroke-linejoin="round"/>' +
                            '<path d="M30 29L21 25M27 42L16 42M30 55L21 59" stroke="#34D399" stroke-width="3" stroke-linecap="round" stroke-opacity="0.85"/>' +
                            '<path d="M118 29L127 25M121 42L132 42M118 55L127 59" stroke="#34D399" stroke-width="3" stroke-linecap="round" stroke-opacity="0.85"/>' +
                            '</svg>';
                    }
                    finishedTitle.textContent = CFG.strings.finishedTitle;
                    finishedMsg.textContent = CFG.strings.finishedMessage;
                } else {
                    setBadge("error", CFG.strings.errorTitle);
                    if (finishedCard) {
                        finishedCard.classList.add("tv-state-card--error");
                    }
                    if (finishedIcon) {
                        finishedIcon.className = "tv-state-icon tv-state-icon--error";
                        finishedIcon.innerHTML =
                            '<svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' +
                            '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>' +
                            '<path d="M9.5 9.5l5 5M14.5 9.5l-5 5"/>' +
                            '</svg>';
                    }
                    finishedTitle.textContent = CFG.strings.errorTitle;
                    finishedMsg.textContent = CFG.strings.errorExpired;
                }
            }

            function startCamera() {
                if (!navigator.mediaDevices || typeof navigator.mediaDevices.getUserMedia !== "function") {
                    setBanner("error", CFG.strings.errorCamera);
                    return Promise.reject(new Error("getUserMedia unavailable"));
                }
                stopCamera();
                return navigator.mediaDevices.getUserMedia({
                    video: {
                        facingMode: {ideal: facingMode},
                        width: {ideal: TARGET_W},
                        height: {ideal: TARGET_H}
                    },
                    audio: false
                }).then(function(mediaStream) {
                    if (terminated) {
                        mediaStream.getTracks().forEach(function(t) {
                            try {
                                t.stop();
                            } catch (e) {}
                        });
                        return null;
                    }
                    stream = mediaStream;
                    video.srcObject = stream;
                    if (switchBtn) {
                        var activeMode = facingMode === "environment" ? CFG.strings.cameraRear : CFG.strings.cameraFront;
                        switchBtn.title = CFG.strings.switchCamera + " (" + activeMode + ")";
                    }
                    syncInitOverlay();

                    var tracks = typeof mediaStream.getVideoTracks === "function" ? mediaStream.getVideoTracks() : [];
                    if (tracks && tracks.length) {
                        var track = tracks[0];
                        track.addEventListener("ended", function() {
                            if (terminated || stream !== mediaStream) {
                                return;
                            }
                            stopCamera();
                            setBadge("error", CFG.strings.pausedBadge);
                            setBanner("error", CFG.strings.errorCamera);
                            heartbeatStatus.textContent = CFG.strings.heartbeatLost;
                            setTileState(heartbeatTile, "error");
                            sendDisconnect();
                        });
                        track.addEventListener("mute", function() {
                            if (terminated || stream !== mediaStream) {
                                return;
                            }
                            setBadge("error", CFG.strings.pausedBadge);
                            heartbeatStatus.textContent = CFG.strings.heartbeatLost;
                            setTileState(heartbeatTile, "error");
                            sendDisconnect();
                        });
                        track.addEventListener("unmute", function() {
                            if (terminated || stream !== mediaStream) {
                                return;
                            }
                            clearMuteRecoveryTimer();
                            if (isPaired && isCameraActive() && document.visibilityState !== "hidden") {
                                isDisconnectedState = false;
                                sendHeartbeat();
                            }
                        });
                    }

                    return video.play().catch(function() {}).then(function() {
                        if (!terminated && isCameraActive()) {
                            startHeartbeatLoop();
                        }
                    });
                }).catch(function(err) {
                    setBanner("error", CFG.strings.errorCamera);
                    syncInitOverlay();
                    if (isPaired && !terminated) {
                        sendDisconnect();
                    }
                    throw err;
                });
            }

            function captureWebPBlob() {
                return new Promise(function(resolve, reject) {
                    var vw = video.videoWidth || TARGET_W;
                    var vh = video.videoHeight || TARGET_H;
                    if (!stream || vw === 0 || vh === 0) {
                        reject(new Error("Camera not ready"));
                        return;
                    }
                    ctx.fillStyle = "#000000";
                    ctx.fillRect(0, 0, TARGET_W, TARGET_H);
                    var scale = Math.min(TARGET_W / vw, TARGET_H / vh);
                    var dw = Math.round(vw * scale);
                    var dh = Math.round(vh * scale);
                    var dx = Math.floor((TARGET_W - dw) / 2);
                    var dy = Math.floor((TARGET_H - dh) / 2);
                    ctx.drawImage(video, dx, dy, dw, dh);

                    canvas.toBlob(function(blob) {
                        if (blob && blob.type === "image/webp") {
                            resolve(blob);
                            return;
                        }
                        canvas.toBlob(function(jpegBlob) {
                            if (!jpegBlob || jpegBlob.type !== "image/jpeg") {
                                reject(new Error("WebP and JPEG encoding unsupported"));
                                return;
                            }
                            resolve(jpegBlob);
                        }, "image/jpeg", 0.65);
                    }, "image/webp", 0.6);
                });
            }

            function postAction(action, blob) {
                var fd = new FormData();
                fd.append("t", CFG.token);
                fd.append("action", action);
                fd.append("cameraactive", isCameraActive() ? "1" : "0");
                if (blob) {
                    var ext = blob.type === "image/jpeg" ? "jpg" : "webp";
                    fd.append("image", blob, "capture." + ext);
                }
                return fetch(CFG.apiUrl, {
                    method: "POST",
                    body: fd,
                    credentials: "omit",
                    cache: "no-store"
                }).then(function(response) {
                    return response.json().then(function(data) {
                        if (data && data.expired) {
                            terminateSession(data.status === "finished");
                            return data;
                        }
                        if (!response.ok || !data.ok) {
                            throw new Error((data && data.message) || CFG.strings.errorUpload);
                        }
                        return data;
                    });
                });
            }

            function postJsonHeartbeat() {
                return fetch(CFG.apiUrl, {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/json"
                    },
                    body: JSON.stringify({
                        t: CFG.token,
                        action: "heartbeat",
                        cameraactive: 1
                    }),
                    credentials: "omit",
                    cache: "no-store"
                }).then(function(response) {
                    return response.json().then(function(data) {
                        if (data && data.expired) {
                            terminateSession(data.status === "finished");
                            return data;
                        }
                        if (!response.ok || !data.ok) {
                            throw new Error((data && data.message) || CFG.strings.heartbeatLost);
                        }
                        return data;
                    });
                });
            }

            function updateSessionUI(data) {
                if (data.status) {
                    sessionStatus = data.status;
                }
                if (data.shotinterval) {
                    shotIntervalSec = Math.max(10, Number(data.shotinterval));
                }
                if (sessionStatus === "finished") {
                    terminateSession(true);
                    return;
                }
                if (sessionStatus === "expired") {
                    terminateSession(false);
                    return;
                }
                if (sessionStatus === "active") {
                    setBadge("live", CFG.strings.activeBadge);
                    setBanner("ok", CFG.strings.monitoringActive);
                    syncInitOverlay();
                    scheduleNextCapture();
                } else if (sessionStatus === "paused") {
                    setBadge("error", CFG.strings.pausedBadge);
                    setBanner("ok", CFG.strings.monitoringActive);
                    syncInitOverlay();
                    scheduleNextCapture();
                } else if (isPaired) {
                    setBadge("pending", CFG.strings.pendingBadge);
                    setBanner("ok", CFG.strings.connectedWaiting);
                    syncInitOverlay();
                }
            }

            function runCapture() {
                if (terminated || !isPaired || (sessionStatus !== "active" && sessionStatus !== "paused")) {
                    return;
                }
                if (document.visibilityState === "hidden" || !isCameraActive()) {
                    scheduleNextCapture();
                    return;
                }
                isDisconnectedState = false;
                captureWebPBlob().then(function(blob) {
                    return postAction("capture", blob);
                }).then(function(data) {
                    if (!terminated && data && data.ok) {
                        flashCaptureSuccess();
                        heartbeatStatus.textContent = CFG.strings.heartbeatOk;
                        setTileState(heartbeatTile, "ok");
                        updateSessionUI(data);
                    }
                }).catch(function() {
                    if (!terminated) {
                        setBadge("error", CFG.strings.pausedBadge);
                        heartbeatStatus.textContent = CFG.strings.heartbeatLost;
                        setTileState(heartbeatTile, "error");
                    }
                }).finally(function() {
                    if (!terminated && (sessionStatus === "active" || sessionStatus === "paused")) {
                        scheduleNextCapture();
                    }
                });
            }

            function scheduleNextCapture() {
                if (terminated || captureTimer !== null) {
                    return;
                }
                var jitterFactor = 0.7 + (Math.random() * 0.6);
                var delayMs = Math.round(shotIntervalSec * 1000 * jitterFactor);
                captureTimer = window.setTimeout(function() {
                    captureTimer = null;
                    runCapture();
                }, delayMs);
            }

            function sendHeartbeat() {
                if (terminated || document.visibilityState === "hidden" || !isCameraActive()) {
                    return;
                }
                isDisconnectedState = false;
                postJsonHeartbeat().then(function(data) {
                    if (!terminated && data && data.ok) {
                        if (data.mobilepaired) {
                            isPaired = true;
                        }
                        heartbeatStatus.textContent = CFG.strings.heartbeatOk;
                        setTileState(heartbeatTile, "ok");
                        updateSessionUI(data);
                    }
                }).catch(function() {
                    if (!terminated) {
                        setBadge("error", CFG.strings.pausedBadge);
                        heartbeatStatus.textContent = CFG.strings.heartbeatLost;
                        setTileState(heartbeatTile, "error");
                    }
                });
            }

            function startHeartbeatLoop() {
                if (heartbeatTimer !== null) {
                    return;
                }
                heartbeatTimer = window.setInterval(sendHeartbeat, HEARTBEAT_MS);
            }

            if (switchBtn) {
                switchBtn.addEventListener("click", function() {
                    facingMode = facingMode === "environment" ? "user" : "environment";
                    startCamera().then(function() {
                        if (!terminated && isCameraActive()) {
                            sendHeartbeat();
                        }
                    }).catch(function() {});
                });
            }

            if (dimBtn && dimOverlay) {
                dimBtn.addEventListener("click", function() {
                    if (!terminated) {
                        dimOverlay.classList.remove("tv-hidden");
                        dimOverlay.focus();
                        requestWakeLock();
                    }
                });
                dimOverlay.addEventListener("click", function() {
                    dimOverlay.classList.add("tv-hidden");
                    dimBtn.focus();
                    if (!terminated) {
                        requestWakeLock();
                    }
                });
            }

            testBtn.addEventListener("click", function() {
                testBtn.disabled = true;
                setBadge("pending", CFG.strings.connecting);
                setBanner("info", CFG.strings.connecting);
                requestWakeLock();
                var camPromise = stream ? Promise.resolve() : startCamera();
                camPromise.then(function() {
                    return new Promise(function(resolve) {
                        if (video.readyState >= 2 && video.videoWidth > 0) {
                            resolve();
                        } else {
                            video.addEventListener("loadeddata", function onData() {
                                video.removeEventListener("loadeddata", onData);
                                resolve();
                            });
                            window.setTimeout(resolve, 600);
                        }
                    });
                }).then(function() {
                    return captureWebPBlob();
                }).then(function(blob) {
                    isDisconnectedState = false;
                    return postAction("pair_test", blob);
                }).then(function(data) {
                    if (!terminated && data && data.ok) {
                        isPaired = true;
                        isDisconnectedState = false;
                        flashCaptureSuccess();
                        heartbeatStatus.textContent = CFG.strings.heartbeatOk;
                        setTileState(heartbeatTile, "ok");
                        startHeartbeatLoop();
                        updateSessionUI(data);
                    }
                }).catch(function(err) {
                    if (!terminated) {
                        setBadge("error", CFG.strings.pausedBadge);
                        setBanner("error", (err && err.message) ? err.message : CFG.strings.errorUpload);
                    }
                }).finally(function() {
                    testBtn.disabled = false;
                });
            });

            window.addEventListener("pagehide", sendDisconnect);
            window.addEventListener("beforeunload", sendDisconnect);

            document.addEventListener("visibilitychange", function() {
                if (terminated) {
                    return;
                }
                if (document.visibilityState === "hidden") {
                    sendDisconnect();
                    return;
                }
                if (document.visibilityState === "visible") {
                    requestWakeLock();
                    if (!isPaired && !stream) {
                        return;
                    }
                    isDisconnectedState = false;
                    if (isCameraActive()) {
                        sendHeartbeat();
                        return;
                    }
                    var tracks = (stream && typeof stream.getVideoTracks === "function") ? stream.getVideoTracks() : [];
                    if (tracks && tracks.length && tracks[0].readyState === "live" && tracks[0].muted) {
                        clearMuteRecoveryTimer();
                        muteRecoveryTimer = window.setTimeout(function() {
                            muteRecoveryTimer = null;
                            if (terminated || document.visibilityState !== "visible") {
                                return;
                            }
                            if (isCameraActive()) {
                                sendHeartbeat();
                            } else {
                                startCamera().then(function() {
                                    if (!terminated && isCameraActive()) {
                                        sendHeartbeat();
                                    }
                                }).catch(function() {});
                            }
                        }, 600);
                    } else {
                        startCamera().then(function() {
                            if (!terminated && isCameraActive()) {
                                sendHeartbeat();
                            }
                        }).catch(function() {});
                    }
                }
            });

            document.addEventListener("click", function() {
                if (!wakeLock && !terminated) {
                    requestWakeLock();
                }
            });

            startCamera().then(function() {
                startHeartbeatLoop();
                if (!terminated && isCameraActive() && document.visibilityState !== "hidden") {
                    sendHeartbeat();
                }
                if (isPaired) {
                    if (sessionStatus === "active") {
                        setBadge("live", CFG.strings.activeBadge);
                        setBanner("ok", CFG.strings.monitoringActive);
                        syncInitOverlay();
                        scheduleNextCapture();
                    } else if (sessionStatus === "paused") {
                        setBadge("error", CFG.strings.pausedBadge);
                        setBanner("ok", CFG.strings.monitoringActive);
                        syncInitOverlay();
                        scheduleNextCapture();
                    }
                }
            }).catch(function() {
                // Keep camera activation overlay visible if browser permission requires user gesture.
            });
            requestWakeLock();
        })();
        </script>
    <?php endif; ?>
</div>
<script>
(function() {
    "use strict";
    var closeButtons = document.querySelectorAll(".tv-js-close-tab");
    closeButtons.forEach(function(btn) {
        btn.addEventListener("click", function() {
            window.close();
            window.setTimeout(function() {
                if (!window.closed) {
                    window.location.replace("about:blank");
                }
            }, 150);
        });
    });
})();
</script>
</body>
</html>
