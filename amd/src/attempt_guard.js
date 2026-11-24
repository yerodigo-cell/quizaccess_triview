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
 * @module      quizaccess_triview/attempt_guard
 * @copyright   2026 EduPlugins Studio
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import * as AjaxNs from 'core/ajax';
import * as TemplatesNs from 'core/templates';

const Ajax = (typeof AjaxNs.call === 'function') ? AjaxNs : (AjaxNs.default || AjaxNs);
const Templates = (typeof TemplatesNs.render === 'function') ? TemplatesNs : (TemplatesNs.default || TemplatesNs);

let guardInitialized = false;

const SIDECAM_POLL_ACTIVE_MS = 6000;
const SIDECAM_POLL_RECOVERY_MS = 3500;
const PC_PRESENCE_POLL_MS = 30000;
const SIDECAM_TOLERANCE_SEC = 28;
const SIDECAM_QR_TIMEOUT_MS = 20000;
const SIDECAM_POLL_TIMEOUT_MS = 15000;
const UPLOAD_TIMEOUT_MS = 25000;
const SIDECAM_QR_RETRY_COOLDOWN_MS = 15000;
const WEBP_QUALITY = 0.6;
const JPEG_FALLBACK_QUALITY = 0.65;
const MAX_UPLOAD_BYTES = 490 * 1024;
const MAX_AUDIO_UPLOAD_BYTES = 500 * 1024;
const WEBCAM_MAX_W = 640;
const WEBCAM_MAX_H = 480;
const SCREEN_MAX_DIM = 1280;
const VIDEO_READY_TIMEOUT_MS = 6000;
const AUDIO_SAMPLE_MS = 200;
const AUDIO_SUSTAINED_MS = 1000;
const AUDIO_DECAY_MS = 100;
const AUDIO_PARTIAL_MIN_MS = 2000;
const AUDIO_CLIP_DURATION_MS = 10000;
const AUDIO_COOLDOWN_MS = 20000;
const AUDIO_FLUSH_WAIT_MS = 850;
const AUDIO_KEEPALIVE_MAX_BYTES = 60 * 1024;
const AUDIO_FFT_SIZE = 1024;
const AUDIO_BITS_PER_SECOND = 24000;
const EXAM_MEDIA_GRACE_MS = 1500;
const FOCUS_BLUR_CONFIRM_MS = 600;
const FOCUS_PICKER_GRACE_MS = 1500;
const FOCUS_CAPTURE_DELAY_MS = 450;
const FOCUS_CAPTURE_COOLDOWN_MS = 8000;
const SPLIT_SCREEN_CHECK_MS = 450;
const MOBILE_KEYBOARD_GRACE_MS = 1200;
const CLIPBOARD_TOAST_MS = 3000;
const CLIPBOARD_COOLDOWN_MS = 20000;
const CLIPBOARD_MINOR_THRESHOLD = 3;
const CLIPBOARD_DEDUPE_MS = 180;
const SCREENSHOT_DEDUPE_MS = 400;
const MODIFIER_VEIL_RELEASE_MS = 160;
const MODIFIER_PROMPT_DELAY_MS = 350;
const PRIVACY_VEIL_MIN_LOCK_MS = 350;
const WATERMARK_REFRESH_MS = 60000;
const TRANSLATE_DEBOUNCE_MS = 400;
const TRANSLATE_COOLDOWN_MS = 30000;
const TRANSLATE_RECHECK_MS = 2000;
const TRANSLATE_EXTENSION_NODE_SELECTOR = [
    '#goog-gt-tt',
    '.goog-te-banner-frame',
    'deepl-inline-translate',
    '.immersive-translate-target-wrapper',
].join(', ');
const TRANSLATE_SUBTREE_ATTR_SELECTOR = [
    '#region-main [_msttexthash]',
    '#region-main [_mstmutation]',
    '#region-main [data-immersive-translate-walked]',
    '#responseform [_msttexthash]',
    '#responseform [_mstmutation]',
    '#responseform [data-immersive-translate-walked]',
    '.que [_msttexthash]',
    '.que [_mstmutation]',
    '.que [data-immersive-translate-walked]',
].join(', ');
const TRANSLATE_EDITOR_EXCLUSION_SELECTOR = [
    '#quizaccess-triview-guard-root',
    '.tox-tinymce',
    '.tox-edit-area',
    '.tox-dialog',
    '.editor_atto',
    '.editor_atto_content',
    '[contenteditable="true"]',
    '[contenteditable=""]',
    'textarea',
    'input',
].join(', ');
const WRITING_FIELD_SELECTOR = [
    'textarea',
    'input[type="text"]',
    'input:not([type])',
    '[contenteditable="true"]',
    '[contenteditable=""]',
    '.editor_atto_content',
].join(', ');
const MOODLE_DND_SELECTOR = [
    '.que.ddwtos',
    '.que.ddimageortext',
    '.que.ddmarker',
    '.que.ordering',
    '.ddarea',
    '.drags',
    '.dropzone',
    '[class*="ddwtos"]',
    '[class*="ddimageortext"]',
    '[class*="ddmarker"]',
].join(', ');
const EDITABLE_FIELD_SELECTOR = [
    'input:not([type="file"]):not([type="checkbox"]):not([type="radio"])' +
        ':not([type="button"]):not([type="submit"]):not([type="hidden"])',
    'textarea',
    '[contenteditable="true"]',
    '[contenteditable=""]',
    '.editor_atto_content',
    '.tox-edit-area',
].join(', ');
const AUDIO_THRESHOLDS = {
    low: 0.045,
    medium: 0.020,
    high: 0.010,
};

/**
 * Detects whether the current browser is running on iPadOS (including desktop-mode Safari with keyboard/trackpad).
 *
 * @return {boolean}
 */
const isIPadOSDevice = () => {
    if (typeof navigator === 'undefined') {
        return false;
    }
    const ua = String(navigator.userAgent || '');
    return /\biPad\b/i.test(ua) || (/Macintosh/i.test(ua) && Number(navigator.maxTouchPoints) > 1);
};

/**
 * Detects third-party browsers (Chrome, Edge, Firefox) or embedded WebViews on iPadOS/iOS where WebRTC is restricted.
 *
 * @return {boolean}
 */
const isNonSafariOnAppleTouch = () => {
    if (typeof navigator === 'undefined') {
        return false;
    }
    const ua = String(navigator.userAgent || '');
    const isAppleTouch = /iPhone|iPod/i.test(ua) || isIPadOSDevice();
    if (!isAppleTouch) {
        return false;
    }
    if (/CriOS|EdgiOS|FxiOS|OPiOS|GSA\/|DuckDuckGo/i.test(ua)) {
        return true;
    }
    return /AppleWebKit/i.test(ua) && !/Safari\//i.test(ua);
};

/**
 * Detects whether the current browser is running on a mobile phone or tablet device.
 *
 * @return {boolean}
 */
const isMobileOrTabletDevice = () => {
    if (typeof navigator === 'undefined') {
        return false;
    }
    if (isIPadOSDevice()) {
        return true;
    }
    if (navigator.userAgentData && navigator.userAgentData.mobile) {
        return true;
    }
    const ua = String(navigator.userAgent || '');
    if (/Android|webOS|iPhone|iPad|iPod|BlackBerry|IEMobile|Opera Mini|Mobile|Tablet|Silk|Kindle/i.test(ua)) {
        return true;
    }
    return Boolean(
        Number(navigator.maxTouchPoints) > 1 &&
        typeof window.matchMedia === 'function' &&
        window.matchMedia('(pointer: coarse)').matches &&
        !window.matchMedia('(any-pointer: fine)').matches
    );
};

/**
 * Resolves the most helpful microphone error message for the current browser/device during an attempt.
 *
 * @param {Object} strings Localized guard string map.
 * @return {string}
 */
const resolveGuardAudioError = (strings) => {
    if (isNonSafariOnAppleTouch()) {
        return strings.audioIpadSafari || strings.lockMessageAudio || 'Microphone access denied.';
    }
    if (isIPadOSDevice()) {
        return strings.audioIpadDenied || strings.lockMessageAudio || 'Microphone access denied.';
    }
    return strings.lockMessageAudio || 'Microphone access denied.';
};

/**
 * Resolves the most helpful screen-share failure message for the current browser/device during an attempt.
 *
 * @param {Object} strings Localized guard string map.
 * @param {string} fallbackMsg Default message for standard browsers.
 * @return {string}
 */
const resolveGuardScreenError = (strings, fallbackMsg) => {
    if (isIPadOSDevice() || isNonSafariOnAppleTouch()) {
        return strings.screenIpadSafari || fallbackMsg;
    }
    return fallbackMsg;
};

/**
 * Stops all tracks of a MediaStream safely.
 *
 * @param {MediaStream|null} stream Stream to stop.
 */
const stopStream = (stream) => {
    if (!stream) {
        return;
    }
    stream.getTracks().forEach((track) => {
        try {
            track.stop();
        } catch (err) {
            // Ignore already stopped tracks.
        }
    });
};

/**
 * Releases and removes a hidden video element safely.
 *
 * @param {HTMLVideoElement|null} video Video element to clean up.
 */
const disposeVideo = (video) => {
    if (!video) {
        return;
    }
    try {
        video.pause();
    } catch (err) {
        // Ignore pause errors on detached media elements.
    }
    try {
        video.srcObject = null;
    } catch (err) {
        // Ignore cleanup errors.
    }
    if (video.parentNode) {
        video.parentNode.removeChild(video);
    }
};

/**
 * Returns or creates a hidden offscreen DOM host for decoding active MediaStreams.
 *
 * @return {HTMLElement} Hidden container element.
 */
const ensureHiddenVideoContainer = () => {
    let host = document.getElementById('quizaccess-triview-video-host');
    if (host) {
        return host;
    }
    host = document.createElement('div');
    host.id = 'quizaccess-triview-video-host';
    host.className = 'quizaccess-triview-hidden-video-host';
    host.setAttribute('aria-hidden', 'true');
    document.body.appendChild(host);
    return host;
};

/**
 * Computes next randomized capture delay (+-30% around base interval).
 *
 * @param {number} intervalSec Base interval in seconds.
 * @return {number} Milliseconds until next capture.
 */
const jitterDelayMs = (intervalSec) => {
    const baseMs = Math.max(10, Number(intervalSec) || 30) * 1000;
    const factor = 0.7 + (Math.random() * 0.6);
    return Math.round(baseMs * factor);
};

/**
 * Computes randomized initial capture delay to stagger concurrent uploads at attempt start.
 *
 * @param {string} sourceType Capture source ('screen' or 'webcam').
 * @return {number} Milliseconds until initial capture.
 */
const computeInitialCaptureDelayMs = (sourceType) => (
    sourceType === 'screen'
        ? 4500 + Math.round(Math.random() * 5500)
        : 2000 + Math.round(Math.random() * 4000)
);

/**
 * Computes jittered delay until the next side-camera status poll.
 *
 * @param {boolean} isHealthy Whether the side camera is currently paired and healthy.
 * @return {number} Delay in milliseconds.
 */
const computeSidecamPollDelayMs = (isHealthy) => {
    const baseMs = isHealthy ? SIDECAM_POLL_ACTIVE_MS : SIDECAM_POLL_RECOVERY_MS;
    return Math.round(baseMs * (0.85 + (Math.random() * 0.3)));
};

/**
 * Waits until a playing video element reports non-zero frame dimensions.
 *
 * @param {HTMLVideoElement} video Video element bound to a stream.
 * @param {MediaStream} stream Active media stream.
 * @param {number} timeoutMs Maximum wait time in milliseconds.
 * @return {Promise<HTMLVideoElement>}
 */
const waitForVideoDimensions = (video, stream, timeoutMs) => {
    return new Promise((resolve, reject) => {
        const startedAt = Date.now();
        let settled = false;
        let rafId = null;
        let pollId = null;

        const cleanup = () => {
            video.removeEventListener('loadedmetadata', checkReady);
            video.removeEventListener('loadeddata', checkReady);
            video.removeEventListener('canplay', checkReady);
            video.removeEventListener('playing', checkReady);
            video.removeEventListener('resize', checkReady);
            if (rafId !== null && typeof window.cancelAnimationFrame === 'function') {
                window.cancelAnimationFrame(rafId);
                rafId = null;
            }
            if (pollId !== null) {
                window.clearInterval(pollId);
                pollId = null;
            }
        };

        const checkReady = () => {
            if (settled) {
                return;
            }
            const tracks = stream ? stream.getVideoTracks() : [];
            if (stream && (!tracks.length || tracks[0].readyState === 'ended')) {
                settled = true;
                cleanup();
                reject(new Error('MediaStream video track ended before frame became ready'));
                return;
            }
            if (video.videoWidth > 0 && video.videoHeight > 0 && video.readyState >= 2) {
                settled = true;
                cleanup();
                resolve(video);
                return;
            }
            if (Date.now() - startedAt >= timeoutMs) {
                settled = true;
                cleanup();
                if (video.videoWidth > 0 && video.videoHeight > 0) {
                    resolve(video);
                } else {
                    reject(new Error('Timed out waiting for video.videoWidth > 0'));
                }
            }
        };

        video.addEventListener('loadedmetadata', checkReady);
        video.addEventListener('loadeddata', checkReady);
        video.addEventListener('canplay', checkReady);
        video.addEventListener('playing', checkReady);
        video.addEventListener('resize', checkReady);
        pollId = window.setInterval(checkReady, 80);

        if (typeof window.requestAnimationFrame === 'function') {
            const tick = () => {
                checkReady();
                if (!settled) {
                    rafId = window.requestAnimationFrame(tick);
                }
            };
            rafId = window.requestAnimationFrame(tick);
        }

        checkReady();
    });
};

/**
 * Creates a hidden <video muted playsinline> element, plays it, and waits until videoWidth > 0.
 *
 * @param {MediaStream} stream Live media stream.
 * @param {string} sourceType Either 'webcam' or 'screen'.
 * @return {Promise<HTMLVideoElement>}
 */
const bindStreamToVideo = async(stream, sourceType) => {
    const container = ensureHiddenVideoContainer();
    const video = document.createElement('video');
    video.muted = true;
    video.playsInline = true;
    video.autoplay = true;
    video.setAttribute('muted', '');
    video.setAttribute('playsinline', '');
    video.dataset.triviewSource = sourceType;
    container.appendChild(video);
    video.srcObject = stream;

    try {
        if (typeof video.play === 'function') {
            await video.play();
        }
    } catch (err) {
        window.console.warn(`[quizaccess_triview] video.play() warning for ${sourceType}:`, err);
    }

    try {
        await waitForVideoDimensions(video, stream, VIDEO_READY_TIMEOUT_MS);
        return video;
    } catch (err) {
        disposeVideo(video);
        throw err;
    }
};

/**
 * Encodes a canvas into a WebP Blob, falling back automatically to JPEG on browsers like Safari.
 *
 * @param {HTMLCanvasElement} canvas Source canvas.
 * @param {number} webpQuality WebP quality between 0 and 1.
 * @param {number} jpegQuality JPEG fallback quality between 0 and 1.
 * @return {Promise<Blob>}
 */
const encodeCanvasToWebPBlob = (canvas, webpQuality, jpegQuality = JPEG_FALLBACK_QUALITY) => {
    return new Promise((resolve, reject) => {
        canvas.toBlob((blob) => {
            if (blob && blob.type === 'image/webp') {
                resolve(blob);
                return;
            }
            canvas.toBlob((jpegBlob) => {
                if (!jpegBlob || jpegBlob.type !== 'image/jpeg') {
                    reject(new Error('WebP and JPEG encoding unsupported or empty'));
                    return;
                }
                resolve(jpegBlob);
            }, 'image/jpeg', jpegQuality);
        }, 'image/webp', webpQuality);
    });
};

/**
 * Converts a WebP or JPEG Blob into a base64 Data URI string.
 *
 * @param {Blob} blob Image blob (WebP or JPEG).
 * @return {Promise<string>}
 */
const blobToDataUri = (blob) => {
    return new Promise((resolve, reject) => {
        const reader = new window.FileReader();
        reader.onloadend = () => {
            if (
                typeof reader.result === 'string' &&
                (reader.result.indexOf('data:image/webp;base64,') === 0 ||
                 reader.result.indexOf('data:image/jpeg;base64,') === 0)
            ) {
                resolve(reader.result);
            } else {
                reject(new Error('Failed to encode WebP or JPEG data URI'));
            }
        };
        reader.onerror = () => reject(new Error('FileReader error'));
        reader.readAsDataURL(blob);
    });
};

/**
 * Captures a ready video frame to WebP data URI within target size bounds.
 *
 * @param {HTMLVideoElement} video Active video element.
 * @param {string} sourceType Either 'webcam' or 'screen'.
 * @return {Promise<string>} WebP base64 data URI.
 */
const captureFrameAsWebP = async(video, sourceType) => {
    if (!video) {
        throw new Error('Missing video element');
    }
    if (video.paused && !video.ended && typeof video.play === 'function') {
        try {
            await video.play();
        } catch (err) {
            window.console.warn(`[quizaccess_triview] capture resume play() warning for ${sourceType}:`, err);
        }
    }
    if ((video.videoWidth || 0) <= 0 || (video.videoHeight || 0) <= 0) {
        await waitForVideoDimensions(video, video.srcObject, 1500);
    }

    const vw = video.videoWidth || 0;
    const vh = video.videoHeight || 0;
    if (vw <= 0 || vh <= 0) {
        throw new Error('Video frame not ready');
    }

    let targetW = vw;
    let targetH = vh;
    if (sourceType === 'screen') {
        const maxDim = Math.max(vw, vh);
        if (maxDim > SCREEN_MAX_DIM) {
            const scale = SCREEN_MAX_DIM / maxDim;
            targetW = Math.round(vw * scale);
            targetH = Math.round(vh * scale);
        }
    } else {
        const scale = Math.min(1, WEBCAM_MAX_W / vw, WEBCAM_MAX_H / vh);
        targetW = Math.round(vw * scale);
        targetH = Math.round(vh * scale);
    }

    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, targetW);
    canvas.height = Math.max(1, targetH);
    const ctx = canvas.getContext('2d');
    if (!ctx) {
        throw new Error('Canvas 2D context unavailable');
    }
    ctx.drawImage(video, 0, 0, canvas.width, canvas.height);

    let blob = await encodeCanvasToWebPBlob(canvas, WEBP_QUALITY, JPEG_FALLBACK_QUALITY);
    if (blob.size > MAX_UPLOAD_BYTES) {
        blob = await encodeCanvasToWebPBlob(canvas, 0.45, 0.45);
    }
    if (blob.size > MAX_UPLOAD_BYTES) {
        blob = await encodeCanvasToWebPBlob(canvas, 0.3, 0.3);
    }

    return blobToDataUri(blob);
};

/**
 * Selects the first supported MediaRecorder audio MIME type candidate.
 *
 * @return {{mime: string, baseMime: string, ext: string}|null} Selected audio format or null if unsupported.
 */
const selectAudioMimeCandidate = () => {
    if (typeof window.MediaRecorder !== 'function') {
        return null;
    }
    const candidates = [
        {mime: 'audio/webm;codecs=opus', baseMime: 'audio/webm', ext: 'webm'},
        {mime: 'audio/webm', baseMime: 'audio/webm', ext: 'webm'},
        {mime: 'audio/mp4', baseMime: 'audio/mp4', ext: 'm4a'},
        {mime: 'audio/ogg;codecs=opus', baseMime: 'audio/ogg', ext: 'ogg'},
        {mime: 'audio/ogg', baseMime: 'audio/ogg', ext: 'ogg'},
    ];
    for (let i = 0; i < candidates.length; i++) {
        if (
            typeof window.MediaRecorder.isTypeSupported !== 'function' ||
            window.MediaRecorder.isTypeSupported(candidates[i].mime)
        ) {
            return candidates[i];
        }
    }
    return null;
};

/**
 * Computes root-mean-square audio amplitude from an AnalyserNode.
 *
 * @param {AnalyserNode} analyser Active Web Audio AnalyserNode.
 * @param {Float32Array|null} floatBuf Reusable float time-domain buffer.
 * @param {Uint8Array|null} byteBuf Reusable byte time-domain buffer fallback.
 * @return {number} RMS amplitude between 0 and 1.
 */
const computeAnalyserRms = (analyser, floatBuf, byteBuf) => {
    if (typeof analyser.getFloatTimeDomainData === 'function' && floatBuf) {
        analyser.getFloatTimeDomainData(floatBuf);
        let sumSq = 0;
        for (let i = 0; i < floatBuf.length; i++) {
            const sample = floatBuf[i];
            sumSq += sample * sample;
        }
        return Math.sqrt(sumSq / floatBuf.length);
    }
    if (typeof analyser.getByteTimeDomainData === 'function' && byteBuf) {
        analyser.getByteTimeDomainData(byteBuf);
        let sumSq = 0;
        for (let i = 0; i < byteBuf.length; i++) {
            const sample = (byteBuf[i] - 128) / 128;
            sumSq += sample * sample;
        }
        return Math.sqrt(sumSq / byteBuf.length);
    }
    return 0;
};

/**
 * Converts a recorded audio Blob into a base64 Data URI string.
 *
 * @param {Blob} blob Audio clip blob.
 * @param {string} fallbackMime Base MIME type (audio/webm, audio/mp4, or audio/ogg).
 * @return {Promise<string>}
 */
const blobToAudioDataUri = (blob, fallbackMime) => {
    return new Promise((resolve, reject) => {
        const reader = new window.FileReader();
        reader.onloadend = () => {
            if (typeof reader.result !== 'string') {
                reject(new Error('Failed to encode audio data URI'));
                return;
            }
            const markerIdx = reader.result.indexOf('base64,');
            if (reader.result.indexOf('data:audio/') === 0 && markerIdx !== -1) {
                resolve(reader.result);
            } else if (markerIdx !== -1) {
                const payload = reader.result.slice(markerIdx + 7);
                resolve(`data:${fallbackMime};base64,${payload}`);
            } else {
                reject(new Error('Failed to encode audio data URI'));
            }
        };
        reader.onerror = () => reject(new Error('FileReader error'));
        reader.readAsDataURL(blob);
    });
};

const SPA_EXECUTABLE_SCRIPT_TYPES = new Set([
    '',
    'text/javascript',
    'application/javascript',
    'text/ecmascript',
    'application/ecmascript',
]);
const SPA_REGEX_PREFIX_CHARS = new Set([
    '', '(', ',', '=', ':', '[', '!', '&', '|', '?', '{', '}', ';', '~', '^', '+', '-', '*', '%', '<', '>',
]);
const SPA_REGEX_PREFIX_WORDS = new Set([
    'return', 'throw', 'case', 'in', 'of', 'typeof', 'void', 'delete', 'new', 'else', 'do', 'yield', 'await',
]);
const SPA_ALLOWED_AMD_PREFIXES = [
    'editor_tiny/',
    'tiny_',
    'editor_',
    'atto_',
    'qtype_',
    'qbehaviour_',
    'core_question/',
    'media_',
    'filter_',
    'core_h5p/',
    'core_files/',
    'repository_',
    'core_form/',
];
const SPA_ALLOWED_AMD_EXACT = new Set([
    'core/checkbox-toggleall',
    'core/inplace_editable',
    'core/chart_output',
]);
const SPA_FORBIDDEN_AMD_EXACT = new Set([
    'quizaccess_triview',
    'core/first',
    'core/prefetch',
    'core/log',
    'core/page_global',
    'core/utility',
    'core/storage_validation',
    'core/network',
    'core/notification',
    'core/drawer',
    'core/drawer_events',
    'core/moremenu',
    'core/usermenu',
    'core/menu_navigation',
    'core/comboboxsearch',
    'core/sticky-footer',
    'core/toast',
    'core/togglesensitive',
    'core/pending',
    'core_form/changechecker',
    'core_form/submit',
    'mod_quiz/submission_confirmation',
]);
const SPA_FORBIDDEN_AMD_PREFIXES = [
    'quizaccess_triview/',
    'quizaccess_',
    'core/session/',
    'core/popover_region',
    'theme_',
    'block_',
    'core_user/',
    'core_message/',
    'core_search/',
    'core_course/',
    'core_courseformat/',
    'core_navigation/',
    'core_calendar/',
    'core_grades/',
    'core_analytics/',
    'core_admin/',
    'core_availability/',
    'core_block/',
    'message_popup/',
    'tool_',
    'report_',
];
const SPA_ALLOWED_YUI_PREFIXES = [
    'moodle-editor_',
    'moodle-atto_',
    'form_filemanager',
    'core_filepicker',
    'core_dndupload',
    'moodle-qtype_',
    'qtype_',
    'moodle-filter_',
    'moodle-media_',
];
const SPA_EXTERNAL_WIDGET_PATH_MARKERS = [
    '/question/type/',
    '/question/behaviour/',
    '/lib/editor/',
    '/filter/',
    '/media/player/',
];
const FORBIDDEN_OBJECT_KEYS = new Set(['__proto__', 'constructor', 'prototype']);

/**
 * Validates that a URL is same-origin HTTP(S) and optionally matches a Moodle path under wwwroot.
 *
 * @param {string} rawUrl Candidate URL or relative path.
 * @param {string} expectedPathSuffix Optional Moodle path suffix (prefix match if ending in '/').
 * @return {boolean}
 */
const isSafeSameOriginUrl = (rawUrl, expectedPathSuffix = '') => {
    if (!rawUrl || typeof rawUrl !== 'string') {
        return false;
    }
    let parsed = null;
    try {
        parsed = new window.URL(rawUrl, window.location.href);
    } catch (err) {
        return false;
    }
    if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') {
        return false;
    }
    if (parsed.origin !== window.location.origin) {
        return false;
    }
    if (!expectedPathSuffix) {
        return true;
    }
    let basePath = '';
    const wwwroot = (window.M && window.M.cfg && window.M.cfg.wwwroot) ? String(window.M.cfg.wwwroot) : '';
    if (wwwroot) {
        try {
            const baseParsed = new window.URL(wwwroot, window.location.href);
            basePath = baseParsed.pathname.replace(/\/+$/, '');
        } catch (err) {
            basePath = '';
        }
    }
    const expectedPath = `${basePath}${expectedPathSuffix}`;
    if (expectedPathSuffix.endsWith('/')) {
        return parsed.pathname.indexOf(expectedPath) === 0;
    }
    return parsed.pathname === expectedPath;
};

/**
 * Strips Moodle CDATA comment wrappers from an inline script body.
 *
 * @param {string} rawCode Raw script text content.
 * @return {string} Cleaned script text.
 */
const stripScriptCdata = (rawCode) => {
    return String(rawCode || '')
        .replace(/^\s*\/\/<!\[CDATA\[\s*/i, '')
        .replace(/\s*\/\/\]\]>\s*$/i, '')
        .trim();
};

/**
 * Checks whether a <script> element has an executable JavaScript MIME type.
 *
 * @param {HTMLScriptElement|null} scriptEl Script element to test.
 * @return {boolean}
 */
const isExecutableScriptElement = (scriptEl) => {
    if (!scriptEl) {
        return false;
    }
    const scriptType = String(scriptEl.getAttribute('type') || '').trim().toLowerCase().split(';')[0].trim();
    return SPA_EXECUTABLE_SCRIPT_TYPES.has(scriptType);
};

/**
 * Reads an active CSP script nonce from the current document if present.
 *
 * @return {string} Nonce string or empty string.
 */
const getDocumentScriptNonce = () => {
    const existing = document.querySelector('script[nonce]');
    if (!existing) {
        return '';
    }
    return existing.nonce || existing.getAttribute('nonce') || '';
};

/**
 * Executes a sanitized inline JavaScript snippet via an ephemeral DOM <script> element.
 *
 * @param {string} code JavaScript source to execute.
 */
const executeInlineScriptSafely = (code) => {
    if (!code) {
        return;
    }
    const host = document.body || document.head || document.documentElement;
    if (!host) {
        return;
    }
    const scriptEl = document.createElement('script');
    const nonce = getDocumentScriptNonce();
    if (nonce) {
        scriptEl.nonce = nonce;
    }
    scriptEl.textContent = code;
    try {
        host.appendChild(scriptEl);
    } finally {
        if (scriptEl.parentNode) {
            scriptEl.parentNode.removeChild(scriptEl);
        }
    }
};

/**
 * Checks whether a character is part of a JavaScript identifier.
 *
 * @param {string} ch Single character.
 * @return {boolean}
 */
const isJsIdentChar = (ch) => /[a-zA-Z0-9_$]/.test(ch || '');

/**
 * Skips a quoted string literal starting at startIndex.
 *
 * @param {string} code Source string.
 * @param {number} startIndex Index of opening quote (' or ").
 * @return {number} Index immediately after closing quote.
 */
const skipQuotedString = (code, startIndex) => {
    const quote = code[startIndex];
    let i = startIndex + 1;
    while (i < code.length) {
        const ch = code[i];
        if (ch === '\\') {
            i += 2;
            continue;
        }
        if (ch === quote) {
            return i + 1;
        }
        i++;
    }
    return code.length;
};

/**
 * Skips a JS regex literal starting at startIndex.
 *
 * @param {string} code Source string.
 * @param {number} startIndex Index of opening '/'.
 * @return {number} Index immediately after regex flags, or startIndex + 1 if unterminated.
 */
const skipRegexLiteral = (code, startIndex) => {
    let i = startIndex + 1;
    let inCharClass = false;
    while (i < code.length) {
        const ch = code[i];
        if (ch === '\n' || ch === '\r') {
            return startIndex + 1;
        }
        if (ch === '\\') {
            i += 2;
            continue;
        }
        if (ch === '[') {
            inCharClass = true;
        } else if (ch === ']') {
            inCharClass = false;
        } else if (ch === '/' && !inCharClass) {
            i++;
            while (i < code.length && /[a-z]/i.test(code[i])) {
                i++;
            }
            return i;
        }
        i++;
    }
    return startIndex + 1;
};

/**
 * Advances past whitespace and JS line/block comments.
 *
 * @param {string} code Source string.
 * @param {number} startIndex Starting offset.
 * @return {number} First non-whitespace/non-comment offset.
 */
const skipWhitespaceAndComments = (code, startIndex) => {
    let i = startIndex;
    while (i < code.length) {
        const ch = code[i];
        if (/\s/.test(ch)) {
            i++;
            continue;
        }
        if (ch === '/' && code[i + 1] === '/') {
            const nl = code.indexOf('\n', i + 2);
            i = nl === -1 ? code.length : nl + 1;
            continue;
        }
        if (ch === '/' && code[i + 1] === '*') {
            const end = code.indexOf('*/', i + 2);
            i = end === -1 ? code.length : end + 2;
            continue;
        }
        break;
    }
    return i;
};

/**
 * Skips a JS template literal starting at startIndex, including nested ${...} expressions.
 *
 * @param {string} code Source string.
 * @param {number} startIndex Index of opening backtick.
 * @return {number} Index immediately after closing backtick.
 */
const skipTemplateLiteral = (code, startIndex) => {
    let i = startIndex + 1;
    while (i < code.length) {
        const ch = code[i];
        if (ch === '\\') {
            i += 2;
            continue;
        }
        if (ch === '`') {
            return i + 1;
        }
        if (ch === '$' && code[i + 1] === '{') {
            const closeBrace = findMatchingDelimiter(code, i + 1, '{', '}');
            i = closeBrace === -1 ? code.length : closeBrace + 1;
            continue;
        }
        i++;
    }
    return code.length;
};

/**
 * Advances past whitespace, comments, quotes, template literals, or regex literals during JS lexical scanning.
 *
 * @param {string} code Source string.
 * @param {number} i Current offset.
 * @param {string} prevSigChar Previous non-trivia character.
 * @param {string} prevWord Previous identifier token.
 * @return {{nextIndex: number, prevSigChar: string, prevWord: string}|null} Next scanner state or null.
 */
const skipJsTriviaOrLiteral = (code, i, prevSigChar, prevWord) => {
    const ch = code[i];
    if (/\s/.test(ch)) {
        return {nextIndex: i + 1, prevSigChar, prevWord};
    }
    if (ch === '\'' || ch === '"') {
        return {nextIndex: skipQuotedString(code, i), prevSigChar: ch, prevWord: ''};
    }
    if (ch === '`') {
        return {nextIndex: skipTemplateLiteral(code, i), prevSigChar: '`', prevWord: ''};
    }
    if (ch === '/' && code[i + 1] === '/') {
        const nl = code.indexOf('\n', i + 2);
        return {nextIndex: nl === -1 ? code.length : nl + 1, prevSigChar, prevWord};
    }
    if (ch === '/' && code[i + 1] === '*') {
        const end = code.indexOf('*/', i + 2);
        return {nextIndex: end === -1 ? code.length : end + 2, prevSigChar, prevWord};
    }
    if (ch === '/' && (SPA_REGEX_PREFIX_CHARS.has(prevSigChar) || SPA_REGEX_PREFIX_WORDS.has(prevWord))) {
        return {nextIndex: skipRegexLiteral(code, i), prevSigChar: '/', prevWord: ''};
    }
    return null;
};

/**
 * Reads a contiguous JS identifier starting at offset i.
 *
 * @param {string} code Source string.
 * @param {number} i Starting offset.
 * @return {{word: string, endIndex: number}} Identifier slice and end offset.
 */
const readJsIdent = (code, i) => {
    let j = i + 1;
    while (j < code.length && isJsIdentChar(code[j])) {
        j++;
    }
    return {word: code.slice(i, j), endIndex: j};
};

/**
 * Finds the matching closing delimiter for openChar at openIndex while respecting strings, comments, and regexes.
 *
 * @param {string} code Source string.
 * @param {number} openIndex Index of opening delimiter.
 * @param {string} openChar Opening delimiter character.
 * @param {string} closeChar Closing delimiter character.
 * @return {number} Index of matching closeChar, or -1 if unbalanced.
 */
function findMatchingDelimiter(code, openIndex, openChar, closeChar) {
    if (openIndex < 0 || code[openIndex] !== openChar) {
        return -1;
    }
    let depth = 1;
    let i = openIndex + 1;
    let prevSigChar = openChar;
    let prevWord = '';

    while (i < code.length && depth > 0) {
        const trivia = skipJsTriviaOrLiteral(code, i, prevSigChar, prevWord);
        if (trivia) {
            i = trivia.nextIndex;
            prevSigChar = trivia.prevSigChar;
            prevWord = trivia.prevWord;
            continue;
        }
        const ch = code[i];
        if (isJsIdentChar(ch)) {
            const ident = readJsIdent(code, i);
            prevWord = ident.word;
            prevSigChar = code[ident.endIndex - 1];
            i = ident.endIndex;
            continue;
        }
        if (ch === openChar) {
            depth++;
        } else if (ch === closeChar) {
            depth--;
            if (depth === 0) {
                return i;
            }
        }
        prevSigChar = ch;
        prevWord = '';
        i++;
    }
    return -1;
}

/**
 * Unescapes a single- or double-quoted JS string literal body.
 *
 * @param {string} raw Raw characters between quotes.
 * @return {string} Decoded string value.
 */
const decodeJsStringBody = (raw) => {
    return raw.replace(/\\(['"\\/bfnrt])/g, (full, esc) => {
        if (esc === 'b') {
            return '\b';
        }
        if (esc === 'f') {
            return '\f';
        }
        if (esc === 'n') {
            return '\n';
        }
        if (esc === 'r') {
            return '\r';
        }
        if (esc === 't') {
            return '\t';
        }
        return esc;
    });
};

/**
 * Extracts quoted string literals from a slice of JS source (e.g. an AMD dependency array).
 *
 * @param {string} code Source string.
 * @param {number} startIndex Inclusive start index.
 * @param {number} endIndex Exclusive end index.
 * @param {boolean} stopAtNonString Whether to stop when encountering a non-string argument (e.g. function in Y.use).
 * @return {string[]} Extracted string literals.
 */
const extractStringLiteralsFromRange = (code, startIndex, endIndex, stopAtNonString = false) => {
    const result = [];
    let i = startIndex;
    while (i < endIndex) {
        i = skipWhitespaceAndComments(code, i);
        if (i >= endIndex) {
            break;
        }
        const ch = code[i];
        if (ch === ',') {
            i++;
            continue;
        }
        if (ch === '\'' || ch === '"') {
            const afterQuote = skipQuotedString(code, i);
            if (afterQuote <= endIndex && afterQuote >= i + 2) {
                result.push(decodeJsStringBody(code.slice(i + 1, afterQuote - 1)));
            }
            i = afterQuote;
            continue;
        }
        if (stopAtNonString) {
            break;
        }
        i++;
    }
    return result;
};

const SPA_JS_PENDING_TAIL_RE = new RegExp(
    '(?:^|[\\s;{}])(M\\.util\\.js_pending\\(\\s*' +
    '(?:\'[^\'\\\\]*(?:\\\\.[^\'\\\\]*)*\'|"[^"\\\\]*(?:\\\\.[^"\\\\]*)*")' +
    '\\s*\\))\\s*;?\\s*$'
);

/**
 * Finds an immediately preceding M.util.js_pending('...') call before a require() statement.
 *
 * @param {string} code Source string.
 * @param {number} stmtStartIndex Offset of the require() keyword.
 * @return {string} Matching M.util.js_pending(...) statement or empty string.
 */
const extractPrecedingJsPending = (code, stmtStartIndex) => {
    const prefix = code.slice(0, stmtStartIndex);
    const match = prefix.match(SPA_JS_PENDING_TAIL_RE);
    return match ? `${match[1]};` : '';
};

/**
 * Checks whether an extracted AMD require() call is safe and relevant for question/editor initialization.
 *
 * Strictly blocks quizaccess_triview/attempt_guard, global shell modules, and M.cfg overrides.
 *
 * @param {string[]} deps AMD dependency names.
 * @param {string} callSnippet Full require(...) source text.
 * @return {boolean}
 */
const shouldRunSpaAmdCall = (deps, callSnippet) => {
    if (!deps.length) {
        return false;
    }
    if (/quizaccess_triview/i.test(callSnippet)) {
        return false;
    }
    if (/(?:^|[^\w$.])(?:var|let|const)\s+M\s*=|\bM\.cfg\s*=|\bYUI_config\s*=/.test(callSnippet)) {
        return false;
    }
    for (let i = 0; i < deps.length; i++) {
        const dep = deps[i];
        if (SPA_FORBIDDEN_AMD_EXACT.has(dep) || SPA_FORBIDDEN_AMD_PREFIXES.some((prefix) => dep.indexOf(prefix) === 0)) {
            return false;
        }
    }
    return deps.some((dep) => (
        SPA_ALLOWED_AMD_EXACT.has(dep) ||
        SPA_ALLOWED_AMD_PREFIXES.some((prefix) => dep.indexOf(prefix) === 0)
    ));
};

/**
 * Extracts the inner callback body from a require(['core/first'], function() { ... }) wrapper.
 *
 * @param {string} code Source string.
 * @param {number} closeBracketIdx Closing bracket index of ['core/first'].
 * @param {number} closeParenIdx Closing parenthesis index of require(...).
 * @return {string|null} Inner callback body or null if not found.
 */
const extractCoreFirstBody = (code, closeBracketIdx, closeParenIdx) => {
    const bodyOpenIdx = code.indexOf('{', closeBracketIdx + 1);
    if (bodyOpenIdx === -1 || bodyOpenIdx >= closeParenIdx) {
        return null;
    }
    const bodyCloseIdx = findMatchingDelimiter(code, bodyOpenIdx, '{', '}');
    if (bodyCloseIdx === -1 || bodyCloseIdx >= closeParenIdx) {
        return null;
    }
    return code.slice(bodyOpenIdx + 1, bodyCloseIdx);
};

/**
 * Inspects a potential require(...) call at offset i and records safe AMD snippets.
 *
 * @param {string} code Source string.
 * @param {number} i Start offset of the 'require' identifier.
 * @param {number} identEnd End offset of the 'require' identifier.
 * @param {boolean} isWindowRequire Whether preceded by window.
 * @param {Array<{deps: string[], code: string}>} out Accumulator array.
 * @param {Function} onInnerBody Callback used to recurse into core/first wrapper bodies.
 * @return {number} Offset right after closing ')' or -1 if not a valid require(...) call.
 */
const consumeRequireCallAt = (code, i, identEnd, isWindowRequire, out, onInnerBody) => {
    const openParenIdx = skipWhitespaceAndComments(code, identEnd);
    if (openParenIdx >= code.length || code[openParenIdx] !== '(') {
        return -1;
    }
    const closeParenIdx = findMatchingDelimiter(code, openParenIdx, '(', ')');
    if (closeParenIdx === -1) {
        return -1;
    }
    const argStart = skipWhitespaceAndComments(code, openParenIdx + 1);
    if (argStart >= closeParenIdx || code[argStart] !== '[') {
        return -1;
    }
    const closeBracketIdx = findMatchingDelimiter(code, argStart, '[', ']');
    if (closeBracketIdx === -1 || closeBracketIdx >= closeParenIdx) {
        return -1;
    }
    const deps = extractStringLiteralsFromRange(code, argStart + 1, closeBracketIdx, false);
    if (deps.length === 1 && deps[0] === 'core/first') {
        const innerBody = extractCoreFirstBody(code, closeBracketIdx, closeParenIdx);
        if (innerBody !== null) {
            onInnerBody(innerBody, out);
        }
        return closeParenIdx + 1;
    }
    const callStartIdx = isWindowRequire ? code.lastIndexOf('window', i) : i;
    const callSnippet = code.slice(callStartIdx, closeParenIdx + 1);
    if (shouldRunSpaAmdCall(deps, callSnippet)) {
        const pendingStmt = extractPrecedingJsPending(code, callStartIdx);
        out.push({
            deps,
            code: pendingStmt ? `${pendingStmt}\n${callSnippet};` : `${callSnippet};`,
        });
    }
    return closeParenIdx + 1;
};

/**
 * Scans JS source for safe question/editor AMD require() blocks, unwrapping core/first automatically.
 *
 * @param {string} code Inline script source text.
 * @param {Array<{deps: string[], code: string}>} out Accumulator array.
 */
const extractSafeAmdSnippets = (code, out) => {
    let i = 0;
    let prevSigChar = '';
    let prevWord = '';

    while (i < code.length) {
        const trivia = skipJsTriviaOrLiteral(code, i, prevSigChar, prevWord);
        if (trivia) {
            i = trivia.nextIndex;
            prevSigChar = trivia.prevSigChar;
            prevWord = trivia.prevWord;
            continue;
        }
        const ch = code[i];
        if (isJsIdentChar(ch)) {
            const ident = readJsIdent(code, i);
            const isWindowRequire = (
                ident.word === 'require' &&
                prevSigChar === '.' &&
                /(?:^|[^\w$.])window\s*\.\s*$/.test(code.slice(Math.max(0, i - 16), i))
            );
            const canBeRequire = ident.word === 'require' && (prevSigChar !== '.' || isWindowRequire);
            const nextPos = canBeRequire
                ? consumeRequireCallAt(code, i, ident.endIndex, isWindowRequire, out, extractSafeAmdSnippets)
                : -1;
            if (nextPos !== -1) {
                i = nextPos;
                prevSigChar = ')';
                prevWord = '';
                continue;
            }
            prevWord = ident.word;
            prevSigChar = code[ident.endIndex - 1];
            i = ident.endIndex;
            continue;
        }
        prevSigChar = ch;
        prevWord = '';
        i++;
    }
};

/**
 * Inspects a potential Y.use(...) call at offset i and records safe YUI snippets.
 *
 * @param {string} code Source string.
 * @param {number} i Start offset of the 'Y' identifier.
 * @param {number} identEnd End offset of the 'Y' identifier.
 * @param {string[]} out Accumulator array of safe Y.use(...) statements.
 * @return {number} Offset right after closing ')' or -1 if not a valid Y.use(...) call.
 */
const consumeYuiUseCallAt = (code, i, identEnd, out) => {
    if (code.slice(identEnd, identEnd + 4) !== '.use') {
        return -1;
    }
    const openParenIdx = skipWhitespaceAndComments(code, identEnd + 4);
    if (openParenIdx >= code.length || code[openParenIdx] !== '(') {
        return -1;
    }
    const closeParenIdx = findMatchingDelimiter(code, openParenIdx, '(', ')');
    if (closeParenIdx === -1) {
        return -1;
    }
    const mods = extractStringLiteralsFromRange(code, openParenIdx + 1, closeParenIdx, true);
    const snippet = code.slice(i, closeParenIdx + 1);
    const blocked = /quizaccess_triview|\bM\.cfg\s*=|moodle-mod_quiz/i.test(snippet) ||
        mods.some((mod) => mod.indexOf('moodle-mod_quiz') === 0);
    const allowed = !blocked && mods.some((mod) => (
        SPA_ALLOWED_YUI_PREFIXES.some((prefix) => mod.indexOf(prefix) === 0)
    ));
    if (allowed) {
        out.push(`${snippet};`);
    }
    return closeParenIdx + 1;
};

/**
 * Scans Moodle footer JS for safe Y.use() calls belonging to editors, filemanagers, or legacy qtypes.
 *
 * @param {string} code Inline script source text.
 * @param {string[]} out Accumulator array of safe Y.use(...) statements.
 */
const extractSafeYuiSnippets = (code, out) => {
    if (code.indexOf('Y.use') === -1) {
        return;
    }
    let i = 0;
    let prevSigChar = '';
    let prevWord = '';

    while (i < code.length) {
        const trivia = skipJsTriviaOrLiteral(code, i, prevSigChar, prevWord);
        if (trivia) {
            i = trivia.nextIndex;
            prevSigChar = trivia.prevSigChar;
            prevWord = trivia.prevWord;
            continue;
        }
        const ch = code[i];
        if (isJsIdentChar(ch)) {
            const ident = readJsIdent(code, i);
            const nextPos = (ident.word === 'Y' && prevSigChar !== '.')
                ? consumeYuiUseCallAt(code, i, ident.endIndex, out)
                : -1;
            if (nextPos !== -1) {
                i = nextPos;
                prevSigChar = ')';
                prevWord = '';
                continue;
            }
            prevWord = ident.word;
            prevSigChar = code[ident.endIndex - 1];
            i = ident.endIndex;
            continue;
        }
        prevSigChar = ch;
        prevWord = '';
        i++;
    }
};

/**
 * Synchronizes missing <link rel="stylesheet"> tags from the incoming document <head>.
 *
 * Ensures styles needed by qtype_* or editor_tiny on later quiz pages are loaded cleanly.
 *
 * @param {Document} parsedDoc Parsed HTML document from SPA navigation response.
 * @param {string} baseUrl Target URL for resolving relative hrefs.
 */
const syncStylesheetsFromParsedDoc = (parsedDoc, baseUrl) => {
    if (!parsedDoc || !document.head) {
        return;
    }
    const existingHrefs = new Set();
    document.querySelectorAll('link[rel="stylesheet"][href]').forEach((linkEl) => {
        const rawHref = linkEl.getAttribute('href');
        if (!rawHref) {
            return;
        }
        try {
            existingHrefs.add(new window.URL(rawHref, window.location.href).href);
        } catch (err) {
            existingHrefs.add(rawHref);
        }
    });

    parsedDoc.querySelectorAll('link[rel="stylesheet"][href]').forEach((incomingLink) => {
        const rawHref = incomingLink.getAttribute('href');
        if (!rawHref) {
            return;
        }
        let resolvedUrl = null;
        try {
            resolvedUrl = new window.URL(rawHref, baseUrl || window.location.href);
        } catch (err) {
            return;
        }
        if (
            (resolvedUrl.protocol !== 'http:' && resolvedUrl.protocol !== 'https:') ||
            resolvedUrl.origin !== window.location.origin
        ) {
            return;
        }
        if (existingHrefs.has(resolvedUrl.href)) {
            return;
        }
        existingHrefs.add(resolvedUrl.href);
        const newLink = document.createElement('link');
        newLink.rel = 'stylesheet';
        newLink.href = resolvedUrl.href;
        ['type', 'media', 'crossorigin', 'integrity'].forEach((attr) => {
            const val = incomingLink.getAttribute(attr);
            if (val) {
                newLink.setAttribute(attr, val);
            }
        });
        document.head.appendChild(newLink);
    });
};

/**
 * Loads any missing external question/editor/media <script src> assets from the incoming document.
 *
 * @param {Document} parsedDoc Parsed HTML document from SPA navigation response.
 * @param {string} baseUrl Target URL for resolving relative script URLs.
 * @return {Promise<void>|null} Promise waiting for added scripts, or null if none were missing.
 */
const syncExternalWidgetScriptsFromParsedDoc = (parsedDoc, baseUrl) => {
    if (!parsedDoc || !document.head) {
        return null;
    }
    const existingSrcs = new Set();
    document.querySelectorAll('script[src]').forEach((scriptEl) => {
        const rawSrc = scriptEl.getAttribute('src');
        if (!rawSrc) {
            return;
        }
        try {
            existingSrcs.add(new window.URL(rawSrc, window.location.href).href);
        } catch (err) {
            existingSrcs.add(rawSrc);
        }
    });

    const nonce = getDocumentScriptNonce();
    const loadPromises = [];

    parsedDoc.querySelectorAll('script[src]').forEach((incomingScript) => {
        const rawSrc = incomingScript.getAttribute('src');
        if (!rawSrc || !isExecutableScriptElement(incomingScript)) {
            return;
        }
        let resolvedUrl = null;
        try {
            resolvedUrl = new window.URL(rawSrc, baseUrl || window.location.href);
        } catch (err) {
            return;
        }
        if (resolvedUrl.origin !== window.location.origin) {
            return;
        }
        if (existingSrcs.has(resolvedUrl.href)) {
            return;
        }
        const path = resolvedUrl.pathname || '';
        if (/quizaccess_triview|require(?:\.min)?\.js|yui_combo/i.test(path)) {
            return;
        }
        const isWidgetScript = SPA_EXTERNAL_WIDGET_PATH_MARKERS.some((marker) => path.indexOf(marker) !== -1);
        if (!isWidgetScript) {
            return;
        }
        existingSrcs.add(resolvedUrl.href);
        const scriptEl = document.createElement('script');
        scriptEl.src = resolvedUrl.href;
        scriptEl.async = false;
        if (nonce) {
            scriptEl.nonce = nonce;
        }
        loadPromises.push(new Promise((resolve) => {
            const done = () => resolve();
            scriptEl.addEventListener('load', done, {once: true});
            scriptEl.addEventListener('error', done, {once: true});
        }));
        document.head.appendChild(scriptEl);
    });

    if (!loadPromises.length) {
        return null;
    }
    return Promise.race([
        Promise.all(loadPromises),
        new Promise((resolve) => window.setTimeout(resolve, 2500)),
    ]);
};

/**
 * Safely merges incoming M.str language strings and M.yui.add_module() definitions without touching M.cfg.
 *
 * @param {Document} parsedDoc Parsed HTML document from SPA navigation response.
 */
const mergeParsedMoodleStringsAndYuiModules = (parsedDoc) => {
    if (!parsedDoc || !window.M) {
        return;
    }
    const scripts = Array.from(parsedDoc.querySelectorAll('script:not([src])'));
    scripts.forEach((scriptEl) => {
        if (!isExecutableScriptElement(scriptEl)) {
            return;
        }
        if (typeof scriptEl.closest === 'function' && scriptEl.closest('#responseform')) {
            return;
        }
        const clean = stripScriptCdata(scriptEl.textContent || '');
        if (!clean) {
            return;
        }
        const strMatch = clean.match(/^M\.str\s*=\s*(\{[\s\S]*\})\s*;?$/);
        if (strMatch) {
            try {
                const parsedStr = JSON.parse(strMatch[1]);
                if (parsedStr && typeof parsedStr === 'object') {
                    window.M.str = window.M.str || {};
                    Object.keys(parsedStr).forEach((component) => {
                        if (FORBIDDEN_OBJECT_KEYS.has(component)) {
                            return;
                        }
                        const compStrings = parsedStr[component];
                        if (!compStrings || typeof compStrings !== 'object') {
                            return;
                        }
                        if (
                            !Object.prototype.hasOwnProperty.call(window.M.str, component) ||
                            !window.M.str[component] ||
                            typeof window.M.str[component] !== 'object'
                        ) {
                            window.M.str[component] = {};
                        }
                        Object.keys(compStrings).forEach((key) => {
                            if (FORBIDDEN_OBJECT_KEYS.has(key)) {
                                return;
                            }
                            if (!Object.prototype.hasOwnProperty.call(window.M.str[component], key)) {
                                window.M.str[component][key] = compStrings[key];
                            }
                        });
                    });
                }
            } catch (err) {
                // Ignore non-JSON M.str blocks safely.
            }
            return;
        }
        const yuiModMatch = clean.match(/^M\.yui\.add_module\(\s*(\{[\s\S]*\})\s*\)\s*;?$/);
        if (yuiModMatch && window.M.yui && typeof window.M.yui.add_module === 'function') {
            try {
                const parsedModules = JSON.parse(yuiModMatch[1]);
                if (parsedModules && typeof parsedModules === 'object') {
                    const safeModules = {};
                    Object.keys(parsedModules).forEach((modKey) => {
                        if (!FORBIDDEN_OBJECT_KEYS.has(modKey)) {
                            safeModules[modKey] = parsedModules[modKey];
                        }
                    });
                    window.M.yui.add_module(safeModules);
                }
            } catch (err) {
                // Ignore non-JSON M.yui.add_module blocks safely.
            }
        }
    });
};

/**
 * Executes whitelisted AMD and YUI widget initialization snippets safely.
 *
 * @param {Array<{deps: string[], code: string}>} amdSnippets Extracted safe AMD blocks.
 * @param {string[]} yuiSnippets Extracted safe YUI blocks.
 */
const runWhitelistedWidgetSnippets = (amdSnippets, yuiSnippets) => {
    if (amdSnippets.length && typeof window.require === 'function') {
        amdSnippets.forEach((entry) => {
            const wrapped = `(function(){\ntry {\n${entry.code}\n} catch (err) {\n` +
                'if (window.console && window.console.warn) {\n' +
                'window.console.warn("[quizaccess_triview] SPA AMD widget init error:", err);\n' +
                '}\n}\n})();';
            try {
                executeInlineScriptSafely(wrapped);
            } catch (err) {
                window.console.warn('[quizaccess_triview] Failed to run SPA AMD block:', err);
            }
        });
    }

    if (yuiSnippets.length) {
        yuiSnippets.forEach((snippet) => {
            const wrapped = '(function(){\n' +
                'if (typeof window.Y === "undefined" || !window.Y || typeof window.Y.use !== "function") { return; }\n' +
                'var Y = window.Y;\n' +
                `try {\n${snippet}\n} catch (err) {\n` +
                'if (window.console && window.console.warn) {\n' +
                'window.console.warn("[quizaccess_triview] SPA YUI widget init error:", err);\n' +
                '}\n}\n})();';
            try {
                executeInlineScriptSafely(wrapped);
            } catch (err) {
                window.console.warn('[quizaccess_triview] Failed to run SPA YUI block:', err);
            }
        });
    }
};

/**
 * Extracts and safely executes question, editor_tiny, Atto, filemanager, and media init scripts from parsedDoc.
 *
 * Strictly excludes quizaccess_triview/attempt_guard and never overwrites global M.cfg or RequireJS config.
 *
 * @param {Document} parsedDoc Parsed HTML document from SPA navigation response.
 * @param {string} baseUrl Target URL for resolving relative asset URLs.
 * @param {Function|null} onAfterInit Optional callback invoked after inline widget scripts run.
 */
const runParsedQuestionAndEditorScripts = (parsedDoc, baseUrl, onAfterInit = null) => {
    if (!parsedDoc) {
        return;
    }

    mergeParsedMoodleStringsAndYuiModules(parsedDoc);

    const amdSnippets = [];
    const yuiSnippets = [];
    const scripts = Array.from(parsedDoc.querySelectorAll('script:not([src])'));

    scripts.forEach((scriptEl) => {
        if (!isExecutableScriptElement(scriptEl)) {
            return;
        }
        if (typeof scriptEl.closest === 'function' && scriptEl.closest('#responseform')) {
            return;
        }
        const clean = stripScriptCdata(scriptEl.textContent || '');
        if (!clean) {
            return;
        }
        // Never re-execute global Moodle bootstrap, M.cfg, YUI_config, or RequireJS base configuration scripts.
        if (
            /^\s*var\s+M\s*=\s*\{\s*\}/.test(clean) ||
            /^\s*var\s+require\s*=\s*\{/.test(clean) ||
            /(?:^|[\s;])M\.cfg\s*=/.test(clean) ||
            /(?:^|[\s;])YUI_config\s*=/.test(clean) ||
            /^M\.str\s*=/.test(clean) ||
            /^M\.yui\.add_module\s*\(/.test(clean)
        ) {
            return;
        }
        if (clean.indexOf('require') !== -1) {
            extractSafeAmdSnippets(clean, amdSnippets);
        }
        if (clean.indexOf('Y.use') !== -1) {
            extractSafeYuiSnippets(clean, yuiSnippets);
        }
    });

    const executeExtractedWidgets = () => {
        runWhitelistedWidgetSnippets(amdSnippets, yuiSnippets);
        if (typeof onAfterInit === 'function') {
            onAfterInit();
        }
    };

    const externalScriptsWait = syncExternalWidgetScriptsFromParsedDoc(parsedDoc, baseUrl);
    if (externalScriptsWait) {
        externalScriptsWait.then(executeExtractedWidgets).catch(executeExtractedWidgets);
    } else {
        executeExtractedWidgets();
    }
};

/**
 * Safely calls play() on a video element while swallowing autoplay rejections.
 *
 * @param {HTMLVideoElement|null} videoEl Video element to play.
 */
const safePlayVideo = (videoEl) => {
    if (videoEl && typeof videoEl.play === 'function') {
        videoEl.play().catch(() => null);
    }
};

/**
 * Ensures <meta name="google" content="notranslate"> is present in the target document <head>.
 *
 * @param {Document|null} targetDoc Document whose <head> should receive the meta directive.
 */
const ensureNotranslateMeta = (targetDoc) => {
    if (!targetDoc || !targetDoc.head) {
        return;
    }
    const existing = targetDoc.querySelectorAll('meta[name="google" i]');
    for (let i = 0; i < existing.length; i++) {
        const content = String(existing[i].getAttribute('content') || '').toLowerCase();
        if (content.indexOf('notranslate') !== -1) {
            return;
        }
    }
    const meta = targetDoc.createElement('meta');
    meta.setAttribute('name', 'google');
    meta.setAttribute('content', 'notranslate');
    targetDoc.head.appendChild(meta);
};

/**
 * Applies W3C translate="no" and the standard notranslate class to an element if missing.
 *
 * @param {Element|null} el Target DOM element.
 */
const markElementNoTranslate = (el) => {
    if (!el || el.nodeType !== 1) {
        return;
    }
    if (el.getAttribute('translate') !== 'no') {
        el.setAttribute('translate', 'no');
    }
    if (el.classList && !el.classList.contains('notranslate')) {
        el.classList.add('notranslate');
    }
};

/**
 * Hardens a student writing control against inline translation, spellcheck, and autocorrection.
 *
 * @param {Element|null} el Input, textarea, contenteditable region, or editor iframe/body.
 */
const applyNoTranslateToWritingField = (el) => {
    if (!el || el.nodeType !== 1) {
        return;
    }
    markElementNoTranslate(el);
    if (el.spellcheck !== false) {
        el.spellcheck = false;
    }
    if (el.getAttribute('spellcheck') !== 'false') {
        el.setAttribute('spellcheck', 'false');
    }
    if (el.getAttribute('autocorrect') !== 'off') {
        el.setAttribute('autocorrect', 'off');
    }
    if (el.getAttribute('autocapitalize') !== 'off') {
        el.setAttribute('autocapitalize', 'off');
    }
};

/**
 * Checks whether an element belongs to an editable student answer area or TriView overlay.
 *
 * @param {Element|null} el Candidate element.
 * @return {boolean}
 */
const isExcludedFromTranslationDetection = (el) => {
    if (!el || el.nodeType !== 1 || typeof el.closest !== 'function') {
        return false;
    }
    return Boolean(el.closest(TRANSLATE_EDITOR_EXCLUSION_SELECTOR));
};

/**
 * Checks whether a <font> element carries translation-extension markers rather than legacy authoring HTML.
 *
 * @param {Element|null} fontEl Candidate <font> element.
 * @return {boolean}
 */
const isTranslatorInjectedFont = (fontEl) => {
    if (!fontEl || fontEl.nodeType !== 1) {
        return false;
    }
    if (fontEl.classList && fontEl.classList.contains('goog-text-highlight')) {
        return true;
    }
    if (fontEl.hasAttribute('_msttexthash') || fontEl.hasAttribute('_mstmutation')) {
        return true;
    }
    return Boolean(
        fontEl.style &&
        fontEl.style.verticalAlign === 'inherit' &&
        !fontEl.hasAttribute('color') &&
        !fontEl.hasAttribute('face') &&
        !fontEl.hasAttribute('size')
    );
};

/**
 * Inspects documentElement and body for active translation classes or attributes.
 *
 * @return {{signal: string, detail: string}|null} Detected translation info or null if clean.
 */
const detectRootTranslationArtifacts = () => {
    const roots = [document.documentElement, document.body];
    for (let i = 0; i < roots.length; i++) {
        const root = roots[i];
        if (!root) {
            continue;
        }
        if (root.classList && (root.classList.contains('translated-ltr') || root.classList.contains('translated-rtl'))) {
            return {signal: 'root_class', detail: 'Google Translate'};
        }
        if (root.hasAttribute('_msttexthash') || root.hasAttribute('_mstmutation')) {
            return {signal: 'root_ms', detail: 'Microsoft Edge Translate'};
        }
        if (root.hasAttribute('data-immersive-translate-walked')) {
            return {signal: 'root_immersive', detail: 'Immersive Translate'};
        }
    }
    return null;
};

/**
 * Inspects the DOM for injected browser translation extension nodes outside TriView's guard overlay.
 *
 * @return {{signal: string, detail: string}|null} Detected translation info or null if clean.
 */
const detectExtensionTranslationNodes = () => {
    const extNodes = document.querySelectorAll(TRANSLATE_EXTENSION_NODE_SELECTOR);
    for (let i = 0; i < extNodes.length; i++) {
        const node = extNodes[i];
        if (typeof node.closest === 'function' && node.closest('#quizaccess-triview-guard-root')) {
            continue;
        }
        const tag = node.tagName ? node.tagName.toUpperCase() : '';
        if (tag === 'DEEPL-INLINE-TRANSLATE') {
            return {signal: 'ext_deepl', detail: 'DeepL Translate'};
        }
        if (node.classList && node.classList.contains('immersive-translate-target-wrapper')) {
            return {signal: 'ext_immersive', detail: 'Immersive Translate'};
        }
        return {signal: 'ext_google', detail: 'Google Translate'};
    }
    return null;
};

/**
 * Inspects the live DOM for active browser or extension translation artifacts.
 *
 * @param {WeakSet} preexistingQtextFonts Baseline non-translator <font> nodes inside .que .qtext.
 * @return {{signal: string, detail: string}|null} Detected translation info or null if clean.
 */
const detectActiveTranslationInDom = (preexistingQtextFonts) => {
    const rootMatch = detectRootTranslationArtifacts();
    if (rootMatch) {
        return rootMatch;
    }

    const extMatch = detectExtensionTranslationNodes();
    if (extMatch) {
        return extMatch;
    }

    const attrNodes = document.querySelectorAll(TRANSLATE_SUBTREE_ATTR_SELECTOR);
    for (let i = 0; i < attrNodes.length; i++) {
        const node = attrNodes[i];
        if (isExcludedFromTranslationDetection(node)) {
            continue;
        }
        if (node.hasAttribute('data-immersive-translate-walked')) {
            return {signal: 'subtree_immersive', detail: 'Immersive Translate'};
        }
        return {signal: 'subtree_ms', detail: 'Microsoft Edge Translate'};
    }

    const qtextFonts = document.querySelectorAll('.que .qtext font');
    for (let i = 0; i < qtextFonts.length; i++) {
        const fontEl = qtextFonts[i];
        if (isExcludedFromTranslationDetection(fontEl)) {
            continue;
        }
        if (isTranslatorInjectedFont(fontEl) || !preexistingQtextFonts.has(fontEl)) {
            return {signal: 'qtext_font', detail: 'DOM <font> injection'};
        }
    }

    return null;
};

/**
 * Determines whether the current session runs under mobile fallback mode without screen capture.
 *
 * @param {Object} config Raw configuration passed from PHP.
 * @param {boolean} reqScreen Whether screen sharing is configured for the quiz.
 * @param {boolean} canUseMobileFallback Whether the user/quiz allows mobile contingency.
 * @param {boolean} isMobileDevice Whether the current device is mobile or tablet.
 * @return {boolean}
 */
const resolveInitialMobileFallback = (config, reqScreen, canUseMobileFallback, isMobileDevice) => {
    const hasDisplayMedia = Boolean(
        navigator.mediaDevices && typeof navigator.mediaDevices.getDisplayMedia === 'function'
    );
    return canUseMobileFallback && (
        Boolean(config.isfallbackmobile) ||
        (reqScreen && isMobileDevice && !hasDisplayMedia)
    );
};

/**
 * Resolves the initial lock overlay message based on required monitoring sources.
 *
 * @param {boolean} reqScreenEffective Whether full screen share is actively required.
 * @param {boolean} initialSidecamOk Whether the mobile sidecam is already verified.
 * @param {Object} strings Localized UI strings map.
 * @return {string}
 */
const resolveInitialLockReason = (reqScreenEffective, initialSidecamOk, strings) => {
    if (reqScreenEffective) {
        return strings.screenPrompt || 'Please share your entire monitor to begin answering the exam.';
    }
    if (!initialSidecamOk) {
        return strings.lockMessageHeartbeat || 'Mobile side camera heartbeat timed out.';
    }
    return '';
};

const CLIPBOARD_NOTE_DEFAULTS = {
    copy: {
        key: 'clipboardNoteCopy',
        fallback: 'Blocked copy attempt (total blocked actions: {count}).',
    },
    cut: {
        key: 'clipboardNoteCut',
        fallback: 'Blocked cut attempt (total blocked actions: {count}).',
    },
    paste: {
        key: 'clipboardNotePaste',
        fallback: 'Blocked paste attempt (total blocked actions: {count}).',
    },
    contextmenu: {
        key: 'clipboardNoteContextmenu',
        fallback: 'Blocked right-click context menu (total blocked actions: {count}).',
    },
    print: {
        key: 'clipboardNotePrint',
        fallback: 'Blocked print/save page shortcut (total blocked actions: {count}).',
    },
    screenshot: {
        key: 'clipboardNoteScreenshot',
        fallback: 'Blocked screenshot shortcut attempt (total blocked actions: {count}).',
    },
    shortcut: {
        key: 'clipboardNoteShortcut',
        fallback: 'Blocked restricted browser shortcut (total blocked actions: {count}).',
    },
    drop: {
        key: 'clipboardNoteDrop',
        fallback: 'Blocked external text or file drop into answer field (total blocked actions: {count}).',
    },
};

const IMMEDIATE_CLIPBOARD_ACTIONS = ['paste', 'drop', 'screenshot'];
const CLIPBOARD_SHORTCUT_ACTIONS = {v: 'paste', c: 'copy', x: 'cut', p: 'print', s: 'shortcut', u: 'shortcut'};
const MAC_SCREENSHOT_KEYS = ['3', '4', '5'];
const MAC_SCREENSHOT_CODES = ['Digit3', 'Digit4', 'Digit5'];

/**
 * Parses a boolean flag that defaults to true when omitted.
 *
 * @param {*} value Raw configuration value.
 * @returns {boolean} Parsed boolean value.
 */
const parseBoolDefaultTrue = (value) => (value !== undefined ? Boolean(value) : true);

/**
 * Normalizes dynamic watermark identity metadata from configuration.
 *
 * @param {*} rawWatermark Raw watermark object from config.
 * @param {number} fallbackAttemptId Attempt ID fallback.
 * @returns {Object} Normalized watermark fields.
 */
const parseWatermarkConfig = (rawWatermark, fallbackAttemptId) => {
    const src = (rawWatermark && typeof rawWatermark === 'object') ? rawWatermark : {};
    return {
        fullname: String(src.fullname || '').trim(),
        username: String(src.username || '').trim(),
        userid: Number(src.userid) || 0,
        attemptid: Number(src.attemptid) || fallbackAttemptId,
    };
};

/**
 * Formats an audit note for a blocked clipboard or screenshot action.
 *
 * @param {string} actionKind Action category identifier.
 * @param {number} totalCount Total blocked actions recorded in this session.
 * @param {Object} strings Localized UI strings map.
 * @returns {string} Formatted audit note.
 */
const formatClipboardBlockedNote = (actionKind, totalCount, strings) => {
    const entry = Object.prototype.hasOwnProperty.call(CLIPBOARD_NOTE_DEFAULTS, actionKind)
        ? CLIPBOARD_NOTE_DEFAULTS[actionKind]
        : CLIPBOARD_NOTE_DEFAULTS.shortcut;
    const template = strings[entry.key] || entry.fallback;
    return template.replace('{count}', String(totalCount));
};

/**
 * Persists the blocked clipboard counter to sessionStorage safely.
 *
 * @param {number} sessionid TriView session ID.
 * @param {number} count Updated blocked action count.
 */
const persistClipboardCount = (sessionid, count) => {
    try {
        window.sessionStorage.setItem(`quizaccess_triview_clip_cnt_${sessionid}`, String(count));
    } catch (err) {
        // Ignore storage quota or private mode errors.
    }
};

/**
 * Checks whether a keyboard event represents the PrintScreen key.
 *
 * @param {KeyboardEvent} e Keyboard event.
 * @returns {boolean} True when PrintScreen was pressed or released.
 */
const isPrintScreenKey = (e) => (
    e.key === 'PrintScreen' || String(e.code || '') === 'PrintScreen' || e.keyCode === 44
);

/**
 * Checks whether a modifier keydown combination matches an OS or browser screenshot shortcut.
 *
 * @param {KeyboardEvent} e Keyboard event.
 * @param {string} key Lowercase event key.
 * @param {string} code Event physical key code.
 * @returns {boolean} True if the shortcut corresponds to a screenshot capture combo.
 */
const isScreenshotShortcut = (e, key, code) => {
    if (!e.shiftKey) {
        return false;
    }
    if (key === 's' || code === 'KeyS') {
        return true;
    }
    return Boolean(
        e.metaKey &&
        (MAC_SCREENSHOT_KEYS.includes(key) || MAC_SCREENSHOT_CODES.includes(code))
    );
};

/**
 * Checks whether a keyboard event is the Shift+Insert paste shortcut.
 *
 * @param {KeyboardEvent} e Keyboard event.
 * @param {string} code Event physical key code.
 * @returns {boolean} True when Shift+Insert without Ctrl/Meta is pressed.
 */
const isShiftInsertPaste = (e, code) => Boolean(
    e.shiftKey && !e.ctrlKey && !e.metaKey && (e.key === 'Insert' || code === 'Insert')
);

/**
 * Strips TriView's own dynamic state classes from a classList string so external class changes remain detectable.
 *
 * @param {string} rawClass Raw element className value.
 * @returns {string} Space-joined non-TriView class names.
 */
const normalizeNonTriviewClasses = (rawClass) => String(rawClass || '')
    .trim()
    .split(/\s+/)
    .filter((cls) => cls && !cls.startsWith('quizaccess-triview-'))
    .join(' ');

/**
 * Checks whether a MutationRecord reflects only TriView toggling its own CSS state classes on document.body.
 *
 * @param {MutationRecord} mutation Observed DOM attribute mutation.
 * @returns {boolean} True when only quizaccess-triview-* classes changed on document.body.
 */
const isTriviewOnlyBodyClassMutation = (mutation) => {
    if (!mutation || mutation.type !== 'attributes' || mutation.attributeName !== 'class') {
        return false;
    }
    if (!document.body || mutation.target !== document.body) {
        return false;
    }
    return normalizeNonTriviewClasses(mutation.oldValue) === normalizeNonTriviewClasses(document.body.className);
};

/**
 * Normalizes server-provided attempt guard configuration flags and defaults.
 *
 * @param {Object} config Raw configuration passed from PHP.
 * @returns {Object} Normalized configuration object.
 */
const parseGuardConfig = (config) => {
    const reqWebcam = Boolean(config.reqwebcam);
    const reqScreen = Boolean(config.reqscreen);
    const reqSidecam = Boolean(config.reqsidecam);
    const reqAudio = Boolean(config.reqaudio);
    const reqFocus = parseBoolDefaultTrue(config.reqfocus);
    const reqClipboard = parseBoolDefaultTrue(config.reqclipboard);
    const reqAntiScreenshot = parseBoolDefaultTrue(config.reqantiscreenshot);
    const reqWatermark = parseBoolDefaultTrue(config.reqwatermark);
    const reqNoTranslate = parseBoolDefaultTrue(config.reqnotranslate);
    const canUseMobileFallback = Boolean(config.canusemobilefallback);
    const isMobileDevice = isMobileOrTabletDevice();
    const initialFallbackMobile = resolveInitialMobileFallback(
        config, reqScreen, canUseMobileFallback, isMobileDevice
    );
    const reqScreenEffective = reqScreen && !initialFallbackMobile;
    const audioSensitivity = Object.prototype.hasOwnProperty.call(AUDIO_THRESHOLDS, config.audiosensitivity)
        ? config.audiosensitivity
        : 'medium';
    const strings = config.strings || {};
    const attemptid = Number(config.attemptid) || 0;
    const watermark = parseWatermarkConfig(config.watermark, attemptid);
    const initialSidecamOk = !reqSidecam || Boolean(config.sidecampaired);
    const initialLockReason = resolveInitialLockReason(reqScreenEffective, initialSidecamOk, strings);

    return {
        cmid: Number(config.cmid) || 0,
        attemptid,
        sessionid: Number(config.sessionid) || 0,
        reqWebcam,
        reqScreen,
        reqSidecam,
        reqAudio,
        reqFocus,
        reqClipboard,
        reqAntiScreenshot,
        reqWatermark,
        reqNoTranslate,
        canUseMobileFallback,
        isMobileDevice,
        initialFallbackMobile,
        reqScreenEffective,
        audioSensitivity,
        strictMonitor: Boolean(config.strictmonitor),
        shotInterval: Math.max(10, Number(config.shotinterval) || 30),
        watermark,
        strings,
        initialSidecamOk,
        initialLockReason,
    };
};

/**
 * Loads persisted per-session UI state and alert counters from sessionStorage.
 *
 * @param {number} sessionid TriView session ID.
 * @returns {Object} Stored counters and minimized camera preference.
 */
const loadGuardSessionCounters = (sessionid) => {
    let initialCamMinimized = false;
    let initialFocusCount = 0;
    let initialClipboardCount = 0;
    let initialTranslateCount = 0;
    let initialTranslateCooldownUntil = 0;
    try {
        const storedCamMin = window.sessionStorage.getItem(`quizaccess_triview_cam_min_${sessionid}`);
        if (storedCamMin !== null) {
            initialCamMinimized = storedCamMin === '1';
        } else {
            initialCamMinimized = Boolean(
                (typeof window.matchMedia === 'function' && window.matchMedia('(max-width: 640px)').matches) ||
                (window.innerWidth > 0 && window.innerWidth <= 640)
            );
        }
        const storedFocus = Number(window.sessionStorage.getItem(`quizaccess_triview_focus_cnt_${sessionid}`) || 0);
        if (Number.isFinite(storedFocus) && storedFocus > 0) {
            initialFocusCount = Math.floor(storedFocus);
        }
        const storedClipboard = Number(window.sessionStorage.getItem(`quizaccess_triview_clip_cnt_${sessionid}`) || 0);
        if (Number.isFinite(storedClipboard) && storedClipboard > 0) {
            initialClipboardCount = Math.floor(storedClipboard);
        }
        const storedTranslate = Number(window.sessionStorage.getItem(`quizaccess_triview_tr_cnt_${sessionid}`) || 0);
        if (Number.isFinite(storedTranslate) && storedTranslate > 0) {
            initialTranslateCount = Math.floor(storedTranslate);
        }
        const storedTrCooldown = Number(window.sessionStorage.getItem(`quizaccess_triview_tr_cd_${sessionid}`) || 0);
        if (Number.isFinite(storedTrCooldown) && storedTrCooldown > Date.now()) {
            initialTranslateCooldownUntil = Math.floor(storedTrCooldown);
        }
    } catch (err) {
        initialCamMinimized = false;
        initialFocusCount = 0;
        initialClipboardCount = 0;
        initialTranslateCount = 0;
        initialTranslateCooldownUntil = 0;
    }
    return {
        initialCamMinimized,
        initialFocusCount,
        initialClipboardCount,
        initialTranslateCount,
        initialTranslateCooldownUntil,
    };
};

const LOCK_OVERLAY_STRING_DEFAULTS = {
    hudtitle: ['hudTitle', 'TriView Active'],
    hudcamlive: ['hudCamLive', 'LIVE'],
    hudcamhide: ['hudCamHide', 'Minimize camera preview'],
    hudcamshow: ['hudCamShow', 'Show camera preview'],
    hudcamtoggle: ['hudCamToggle', 'Camera preview'],
    hudmiclabel: ['hudMicLabel', 'Mic'],
    statusok: ['statusOk', 'Active'],
    statuspending: ['statusPending', 'Pending'],
    locksubtitle: ['lockSubtitle', 'Monitoring source interrupted'],
    lockstatusheading: ['lockStatusHeading', 'Monitoring status'],
    webcamlabel: ['webcamLabel', 'Front webcam'],
    screenlabel: ['screenLabel', 'Entire screen'],
    sidecamlabel: ['sidecamLabel', 'Mobile side camera'],
    audiolabel: ['audioLabel', 'Audio clips'],
    actionscreen: ['actionScreen', 'Share entire screen to start / continue'],
    actionwebcam: ['actionWebcam', 'Reactivate front webcam'],
    actionaudio: ['actionAudio', 'Reactivate microphone'],
    actionexit: ['actionExit', 'Back to quiz'],
    actionfocusack: ['focusAckBtn', 'Understood, return to exam'],
    actiontranslatereload: ['translateReloadBtn', 'Reload in original language'],
    closeexit: ['closeExit', 'Exit to quiz page'],
    sidecamtitle: ['sidecamTitle', 'Reconnect your mobile side camera'],
    sidecamhint: ['sidecamHint', 'If you closed the tab on your phone, scan this QR code to reconnect.'],
    sidecamqrloading: ['sidecamQrLoading', 'Generating reconnection QR code...'],
    sidecamrefreshqr: ['sidecamRefreshQr', 'Show / Regenerate QR code'],
    clipboardtoast: ['clipboardToast', 'Copy, paste, right-click, and printing are disabled by TriView Proctor.'],
};

/**
 * Renders a generated QR SVG or data URI image into the lock overlay QR container.
 *
 * @param {HTMLElement|null} container Target QR container element.
 * @param {string} qrsvg Inline SVG markup.
 * @param {string} qrdatauri Fallback SVG data URI.
 * @param {string} altText Accessible alternative text.
 * @returns {boolean} True if QR markup was rendered.
 */
const renderQrIntoContainer = (container, qrsvg, qrdatauri, altText) => {
    if (!container) {
        return false;
    }
    if (qrsvg) {
        container.innerHTML = qrsvg;
        return true;
    }
    if (qrdatauri) {
        const img = document.createElement('img');
        img.src = qrdatauri;
        img.alt = altText;
        img.className = 'quizaccess-triview-qr-svg';
        container.innerHTML = '';
        container.appendChild(img);
        return true;
    }
    return false;
};

/**
 * Builds the Mustache template context for quizaccess_triview/lock_overlay.
 *
 * @param {Object} cfg Normalized guard configuration.
 * @param {Object} state Mutable guard state.
 * @returns {Object} Template context object.
 */
const buildLockOverlayContext = (cfg, state) => {
    const strings = cfg.strings;
    const context = {};
    Object.keys(LOCK_OVERLAY_STRING_DEFAULTS).forEach((tplKey) => {
        const [strKey, fallback] = LOCK_OVERLAY_STRING_DEFAULTS[tplKey];
        context[tplKey] = strings[strKey] || fallback;
    });
    context.showinitially = cfg.reqScreenEffective || !cfg.initialSidecamOk;
    context.locktitle = cfg.reqScreenEffective
        ? (strings.screenTitle || strings.lockTitle || 'Entire screen sharing required')
        : (strings.lockTitle || 'Exam Paused');
    context.lockmessage = state.lockReason || '';
    context.reqwebcam = cfg.reqWebcam;
    context.reqscreen = cfg.reqScreenEffective;
    context.reqsidecam = cfg.reqSidecam;
    context.reqaudio = cfg.reqAudio;
    return context;
};

/**
 * Builds a HiDPI transparent diagonal PNG tile carrying student identity and live timestamp.
 *
 * @param {{fullname: string, username: string, userid: number, attemptid: number}} watermark Student watermark info.
 * @param {Date} nowDate Current timestamp to embed in the tile.
 * @return {string} PNG data URI, or empty string if canvas is unavailable.
 */
const buildWatermarkTileDataUrl = (watermark, nowDate) => {
    try {
        const canvas = document.createElement('canvas');
        if (!canvas || typeof canvas.getContext !== 'function') {
            return '';
        }
        const tileW = 360;
        const tileH = 210;
        const dpr = Math.min(2, Math.max(1, Number(window.devicePixelRatio) || 1));
        canvas.width = tileW * dpr;
        canvas.height = tileH * dpr;
        const ctx = canvas.getContext('2d');
        if (!ctx) {
            return '';
        }

        const pad2 = (n) => String(n).padStart(2, '0');
        const d = nowDate instanceof Date ? nowDate : new Date();
        const ts = `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())} ` +
            `${pad2(d.getHours())}:${pad2(d.getMinutes())}`;
        const identity = [watermark.fullname, watermark.username].filter(Boolean).join(' \u00b7 ').slice(0, 48);
        const line1 = identity || 'TriView Proctor';
        const metaParts = [
            watermark.userid > 0 ? `UID ${watermark.userid}` : '',
            watermark.attemptid > 0 ? `#${watermark.attemptid}` : '',
            ts,
        ].filter(Boolean);
        const line2 = metaParts.join(' \u00b7 ');

        ctx.scale(dpr, dpr);
        ctx.translate(tileW / 2, tileH / 2);
        ctx.rotate((-26 * Math.PI) / 180);
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.strokeStyle = 'rgba(255, 255, 255, 0.14)';
        ctx.fillStyle = 'rgba(100, 116, 139, 0.13)';
        ctx.lineJoin = 'round';

        ctx.font = '600 13px -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif';
        ctx.lineWidth = 2;
        ctx.strokeText(line1, 0, -10);
        ctx.fillText(line1, 0, -10);

        if (line2) {
            ctx.font = '500 11px -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif';
            ctx.lineWidth = 1.75;
            ctx.strokeText(line2, 0, 10);
            ctx.fillText(line2, 0, 10);
        }

        return canvas.toDataURL('image/png');
    } catch (err) {
        return '';
    }
};

/**
 * Initializes live proctoring guard on mod-quiz-attempt.
 *
 * @param {Object} config Server-provided configuration object.
 */
export const init = (config) => {
    if (guardInitialized) {
        return;
    }
    guardInitialized = true;

    const cfg = parseGuardConfig(config);
    const {
        cmid,
        attemptid,
        sessionid,
        reqWebcam,
        reqSidecam,
        reqAudio,
        reqFocus,
        reqClipboard,
        reqAntiScreenshot,
        reqWatermark,
        reqNoTranslate,
        canUseMobileFallback,
        isMobileDevice,
        initialFallbackMobile,
        audioSensitivity,
        strictMonitor,
        shotInterval,
        watermark,
        strings,
        initialSidecamOk,
    } = cfg;
    let reqScreenEffective = cfg.reqScreenEffective;

    if (cmid <= 0 || sessionid <= 0) {
        window.console.error('[quizaccess_triview] Invalid guard configuration (missing cmid or sessionid):', config);
        return;
    }

    const {
        initialCamMinimized,
        initialFocusCount,
        initialClipboardCount,
        initialTranslateCount,
        initialTranslateCooldownUntil,
    } = loadGuardSessionCounters(sessionid);

    const state = {
        webcamOk: !reqWebcam,
        screenOk: !reqScreenEffective,
        sidecamOk: initialSidecamOk,
        audioOk: !reqAudio,
        isFallbackMobile: initialFallbackMobile,
        fallbackLogged: Boolean(config.isfallbackmobile),
        combinedMediaPromise: null,
        screenInitialized: !reqScreenEffective,
        webcamInitialized: false,
        audioInitialized: false,
        incidentOpen: {
            webcam: false,
            screen: false,
            sidecam: false,
            audio: false,
        },
        focusAlertOpen: false,
        focusCurrentlyAway: false,
        focusLossCount: initialFocusCount,
        focusLostAt: 0,
        focusLockMessage: '',
        focusBlurTimer: null,
        focusCaptureTimer: null,
        focusCaptureCooldownUntil: 0,
        splitScreenTimer: null,
        lastEditableBlurAt: 0,
        clipboardMinorCount: 0,
        clipboardTotalCount: initialClipboardCount,
        clipboardCooldownUntil: 0,
        clipboardLastAt: 0,
        clipboardLastKind: '',
        clipboardToastTimer: null,
        clipboardToastHideTimer: null,
        modifierVeilReleaseTimer: null,
        modifierPromptTimer: null,
        modifierSawCompanionKey: false,
        privacyVeilLocked: false,
        privacyVeilMinUntil: 0,
        translateAlertOpen: false,
        translateDetectedDetail: '',
        translateCount: initialTranslateCount,
        translateCooldownUntil: initialTranslateCooldownUntil,
        translateIncidentLogged: false,
        translateDebounceTimer: null,
        translateRecheckTimer: null,
        internalDragActive: false,
        mediaPickerCount: 0,
        mediaPickerGraceUntil: 0,
        leavingAttempt: false,
        teardownFocusGuard: null,
        teardownSplitScreenGuard: null,
        teardownClipboardGuard: null,
        teardownWatermarkGuard: null,
        teardownTranslateGuard: null,
        teardownExamMediaGuard: null,
        bindFocusIframe: null,
        refreshFocusIframes: null,
        refreshClipboardIframes: null,
        refreshNoTranslate: null,
        scheduleTranslationCheck: null,
        evaluateTranslationNow: null,
        examMediaPlaying: false,
        examMediaGraceUntil: 0,
        lockReason: cfg.initialLockReason,
        webcamStream: null,
        webcamVideo: null,
        screenStream: null,
        screenVideo: null,
        audioStream: null,
        audioContext: null,
        audioSourceNode: null,
        audioGainNode: null,
        audioAnalyser: null,
        audioMonitorTimer: null,
        audioRecorder: null,
        audioRecordTimer: null,
        audioMuteCheckTimer: null,
        webcamMuteCheckTimer: null,
        screenMuteCheckTimer: null,
        audioGestureHandler: null,
        audioRecording: false,
        audioRecordingStartedAt: 0,
        audioAbortPending: false,
        audioForceUploadOnDestroy: false,
        audioUploadKeepalive: false,
        audioUploadPromise: null,
        audioSustainedMs: 0,
        audioCooldownUntil: 0,
        spaNavigating: false,
        spaBypassSubmit: false,
        webcamInitTimer: null,
        screenInitTimer: null,
        webcamTimer: null,
        screenTimer: null,
        sidecamTimer: null,
        sidecamPollInFlight: false,
        presenceTimer: null,
        presencePollInFlight: false,
        sidecamInitialized: initialSidecamOk,
        sidecamQrLoaded: false,
        sidecamQrLoading: false,
        sidecamQrHtml: '',
        sidecamQrDataUri: '',
        sidecamQrError: '',
        sidecamQrNextAutoRetryAt: 0,
        leaveSignalSent: false,
        camPreviewMinimized: initialCamMinimized,
        destroyed: false,
    };

    window.__triviewStreams = {
        webcamStream: null,
        screenStream: null,
        audioStream: null,
    };

    const showInitialLock = reqScreenEffective || !initialSidecamOk;
    if (showInitialLock) {
        document.body.classList.add('quizaccess-triview-locked');
    } else {
        document.body.classList.remove('quizaccess-triview-locked');
    }

    // Immediate lightweight shield while Mustache template renders asynchronously so questions never flash.
    let preLockShield = null;
    if (showInitialLock) {
        preLockShield = document.createElement('div');
        preLockShield.id = 'quizaccess-triview-prelock';
        preLockShield.className = 'quizaccess-triview-lock-overlay';
        const card = document.createElement('div');
        card.className = 'quizaccess-triview-lock-card';
        const heading = document.createElement('h2');
        heading.className = 'quizaccess-triview-lock-title';
        heading.textContent = reqScreenEffective
            ? (strings.screenTitle || strings.lockTitle || 'Entire screen sharing required')
            : (strings.lockTitle || 'Exam Paused');
        const msg = document.createElement('p');
        msg.className = 'quizaccess-triview-lock-message';
        msg.textContent = state.lockReason;
        card.appendChild(heading);
        card.appendChild(msg);
        preLockShield.appendChild(card);
        document.body.appendChild(preLockShield);
    }

    let overlayRoot = null;
    let overlayEl = null;
    let lockTitleEl = null;
    let lockSubtitleEl = null;
    let lockMsgEl = null;
    let focusBoxEl = null;
    let focusCountEl = null;
    let focusAckBtn = null;
    let translateBoxEl = null;
    let translateDetailEl = null;
    let translateReloadBtn = null;
    let screenBtn = null;
    let webcamBtn = null;
    let audioBtn = null;
    let sidecamBoxEl = null;
    let sidecamQrEl = null;
    let sidecamRefreshBtn = null;
    let sidecamFeedbackEl = null;
    let hudDot = null;
    let hudState = null;
    let hudCamCard = null;
    let hudCamVideo = null;
    let hudCamToggleBtn = null;
    let hudMicEl = null;
    let hudMicDot = null;
    let hudMicLabel = null;
    let hudMicBars = [];
    let clipboardToastEl = null;
    let clipboardToastTextEl = null;
    let veilPromptEl = null;

    const resumeAudioContext = () => {
        const ctx = state.audioContext;
        if (ctx && ctx.state === 'suspended' && typeof ctx.resume === 'function') {
            ctx.resume().catch(() => null);
        }
    };

    const unbindAudioGestureResume = () => {
        if (!state.audioGestureHandler) {
            return;
        }
        ['pointerdown', 'keydown', 'click', 'touchstart'].forEach((evt) => {
            document.removeEventListener(evt, state.audioGestureHandler, true);
        });
        state.audioGestureHandler = null;
    };

    const bindAudioGestureResume = (ctx) => {
        unbindAudioGestureResume();
        if (!ctx) {
            return;
        }
        if (ctx.state === 'suspended' && typeof ctx.resume === 'function') {
            ctx.resume().catch(() => null);
        }
        state.audioGestureHandler = () => {
            if (state.destroyed || state.audioContext !== ctx) {
                unbindAudioGestureResume();
                return;
            }
            if (ctx.state === 'suspended' && typeof ctx.resume === 'function') {
                ctx.resume().catch(() => null);
            }
        };
        ['pointerdown', 'keydown', 'click', 'touchstart'].forEach((evt) => {
            document.addEventListener(evt, state.audioGestureHandler, {capture: true, passive: true});
        });
    };

    const clearSourceTimers = (sourceType) => {
        if (sourceType === 'audio') {
            if (state.audioMonitorTimer !== null) {
                window.clearInterval(state.audioMonitorTimer);
                state.audioMonitorTimer = null;
            }
            if (state.audioRecordTimer !== null) {
                window.clearTimeout(state.audioRecordTimer);
                state.audioRecordTimer = null;
            }
            if (state.audioMuteCheckTimer !== null) {
                window.clearTimeout(state.audioMuteCheckTimer);
                state.audioMuteCheckTimer = null;
            }
            return;
        }
        const initKey = sourceType === 'screen' ? 'screenInitTimer' : 'webcamInitTimer';
        const loopKey = sourceType === 'screen' ? 'screenTimer' : 'webcamTimer';
        const muteKey = sourceType === 'screen' ? 'screenMuteCheckTimer' : 'webcamMuteCheckTimer';
        if (state[initKey] !== null) {
            window.clearTimeout(state[initKey]);
            state[initKey] = null;
        }
        if (state[loopKey] !== null) {
            window.clearTimeout(state[loopKey]);
            state[loopKey] = null;
        }
        if (state[muteKey] !== null) {
            window.clearTimeout(state[muteKey]);
            state[muteKey] = null;
        }
    };

    const cleanupSourceMedia = (sourceType, abortRecording = true) => {
        clearSourceTimers(sourceType);
        if (sourceType === 'screen') {
            disposeVideo(state.screenVideo);
            state.screenVideo = null;
            stopStream(state.screenStream);
            state.screenStream = null;
            if (window.__triviewStreams) {
                window.__triviewStreams.screenStream = null;
            }
        } else if (sourceType === 'webcam') {
            if (hudCamVideo) {
                try {
                    hudCamVideo.pause();
                } catch (err) {
                    // Ignore pause errors on preview video.
                }
                try {
                    hudCamVideo.srcObject = null;
                } catch (err) {
                    // Ignore cleanup errors on preview video.
                }
            }
            disposeVideo(state.webcamVideo);
            state.webcamVideo = null;
            stopStream(state.webcamStream);
            state.webcamStream = null;
            if (window.__triviewStreams) {
                window.__triviewStreams.webcamStream = null;
            }
        } else if (sourceType === 'audio') {
            unbindAudioGestureResume();
            if (state.audioRecorder && state.audioRecorder.state === 'recording') {
                state.audioAbortPending = Boolean(abortRecording);
                try {
                    state.audioRecorder.stop();
                } catch (err) {
                    // Ignore already-stopped recorder.
                }
            }
            if (state.audioSourceNode) {
                try {
                    state.audioSourceNode.disconnect();
                } catch (err) {
                    // Ignore disconnected node errors.
                }
                state.audioSourceNode = null;
            }
            if (state.audioGainNode) {
                try {
                    state.audioGainNode.disconnect();
                } catch (err) {
                    // Ignore disconnected node errors.
                }
                state.audioGainNode = null;
            }
            state.audioAnalyser = null;
            if (state.audioContext && typeof state.audioContext.close === 'function') {
                state.audioContext.close().catch(() => null);
            }
            state.audioContext = null;
            stopStream(state.audioStream);
            state.audioStream = null;
            if (window.__triviewStreams) {
                window.__triviewStreams.audioStream = null;
            }
            state.audioRecording = false;
            state.audioRecordingStartedAt = 0;
            state.audioSustainedMs = 0;
        }
    };

    const logIncident = (sourceType, eventType, isIncident, notes = '') => {
        if (state.destroyed) {
            return Promise.resolve();
        }
        return Promise.resolve(Ajax.call(
            [{
                methodname: 'quizaccess_triview_log_incident',
                args: {
                    cmid,
                    sessionid,
                    sourcetype: sourceType,
                    eventtype: eventType,
                    notes,
                    incidentflag: Boolean(isIncident),
                    attemptid,
                },
            }],
            true,
            true,
            true,
            UPLOAD_TIMEOUT_MS
        )[0]).catch((err) => {
            window.console.error('[quizaccess_triview] quizaccess_triview_log_incident failed:', err);
        });
    };

    const uploadCapture = (sourceType, videoEl, incidentFlag = 0, notes = '') => {
        if (state.destroyed || !videoEl) {
            return Promise.resolve(null);
        }
        return captureFrameAsWebP(videoEl, sourceType).then((dataUri) => Ajax.call(
            [{
                methodname: 'quizaccess_triview_upload_capture',
                args: {
                    cmid,
                    sessionid,
                    sourcetype: sourceType,
                    imagedata: dataUri,
                    attemptid,
                    incidentflag: incidentFlag ? 1 : 0,
                    notes: notes || '',
                },
            }],
            true,
            true,
            true,
            UPLOAD_TIMEOUT_MS
        )[0]).catch((err) => {
            window.console.error(`[quizaccess_triview] upload_capture (${sourceType}) failed:`, err);
            if (incidentFlag) {
                throw err;
            }
            return null;
        });
    };

    const setChannelBadge = (channel, ok, isPending = false) => {
        if (!overlayRoot) {
            return;
        }
        const badge = overlayRoot.querySelector(`[data-role="channel-badge-${channel}"]`);
        if (!badge) {
            return;
        }
        badge.classList.remove(
            'quizaccess-triview-badge--ok',
            'quizaccess-triview-badge--error',
            'quizaccess-triview-badge--pending'
        );
        if (ok) {
            badge.classList.add('quizaccess-triview-badge--ok');
            badge.textContent = strings.statusOk || 'Active';
        } else if (isPending) {
            badge.classList.add('quizaccess-triview-badge--pending');
            badge.textContent = strings.statusPending || 'Pending';
        } else {
            badge.classList.add('quizaccess-triview-badge--error');
            badge.textContent = strings.statusPaused || 'Interrupted';
        }
    };

    const updateHudMicUI = (rms = 0, threshold = 0.02) => {
        const audioPending = reqAudio && !state.audioOk && !state.audioInitialized && !state.incidentOpen.audio;
        if (hudMicDot) {
            hudMicDot.classList.remove('is-pending', 'is-paused');
            if (!state.audioOk) {
                hudMicDot.classList.add(audioPending ? 'is-pending' : 'is-paused');
            }
        }
        if (hudMicEl) {
            hudMicEl.classList.toggle('is-recording', Boolean(state.audioRecording));
            hudMicEl.classList.toggle('is-voice', !state.audioRecording && state.audioOk && rms >= threshold);
        }
        if (hudMicLabel) {
            hudMicLabel.textContent = state.audioRecording
                ? (strings.hudMicRecording || 'Recording clip...')
                : (strings.hudMicLabel || 'Mic');
        }
        if (hudMicBars.length) {
            const norm = state.audioOk ? Math.min(1, Math.max(0, rms / Math.max(0.005, threshold * 2.2))) : 0;
            const heights = state.audioRecording
                ? [7, 11, 8]
                : [
                    Math.round(3 + (norm * 6)),
                    Math.round(3 + (norm * 9)),
                    Math.round(3 + (norm * 7)),
                ];
            hudMicBars.forEach((bar, idx) => {
                if (bar) {
                    bar.style.height = `${heights[idx] || 3}px`;
                }
            });
        }
    };

    const syncHudWebcamUI = () => {
        if (!reqWebcam) {
            return;
        }
        const webcamPending = !state.webcamOk && !state.webcamInitialized && !state.incidentOpen.webcam;
        if (hudCamCard) {
            hudCamCard.classList.toggle('is-pending', webcamPending);
            hudCamCard.classList.toggle('is-paused', !state.webcamOk && !webcamPending);
            hudCamCard.classList.toggle('is-minimized', Boolean(state.camPreviewMinimized));
        }
        if (hudCamToggleBtn) {
            hudCamToggleBtn.setAttribute('aria-expanded', state.camPreviewMinimized ? 'false' : 'true');
            hudCamToggleBtn.title = state.camPreviewMinimized
                ? (strings.hudCamShow || 'Show camera preview')
                : (strings.hudCamHide || 'Minimize camera preview');
        }
        if (
            !state.camPreviewMinimized &&
            hudCamVideo &&
            hudCamVideo.srcObject &&
            hudCamVideo.paused &&
            !hudCamVideo.ended
        ) {
            safePlayVideo(hudCamVideo);
        }
    };

    const setFocusPrivacyBlur = (active) => {
        if (!document.body) {
            return;
        }
        document.body.classList.toggle('quizaccess-triview-focus-blurred', Boolean(active));
    };

    const acquireMediaPicker = () => {
        state.mediaPickerCount += 1;
        setFocusPrivacyBlur(false);
        if (state.focusBlurTimer !== null) {
            window.clearTimeout(state.focusBlurTimer);
            state.focusBlurTimer = null;
        }
    };

    const releaseMediaPicker = () => {
        state.mediaPickerCount = Math.max(0, state.mediaPickerCount - 1);
        state.mediaPickerGraceUntil = Date.now() + FOCUS_PICKER_GRACE_MS;
        if (state.focusBlurTimer !== null) {
            window.clearTimeout(state.focusBlurTimer);
            state.focusBlurTimer = null;
        }
    };

    const isFocusMonitoringReady = () => (
        !state.destroyed &&
        !state.leavingAttempt &&
        state.mediaPickerCount === 0 &&
        Date.now() >= state.mediaPickerGraceUntil &&
        (!reqWebcam || state.webcamInitialized) &&
        (!reqScreenEffective || state.screenInitialized)
    );

    const isFocusGuardArmed = () => reqFocus && isFocusMonitoringReady();

    const isInstantBlurArmed = () => reqAntiScreenshot && isFocusMonitoringReady();

    let syncOverlayUI = null;

    const triggerFocusLoss = (reasonType) => {
        if (!isFocusGuardArmed() || state.focusCurrentlyAway) {
            return;
        }
        state.focusCurrentlyAway = true;
        state.focusAlertOpen = true;
        state.focusLostAt = state.focusLostAt || Date.now();
        state.focusLossCount += 1;
        try {
            window.sessionStorage.setItem(
                `quizaccess_triview_focus_cnt_${sessionid}`,
                String(state.focusLossCount)
            );
        } catch (err) {
            // Ignore storage quota or private mode errors.
        }
        state.focusLockMessage = strings.focusAlertMessage || (
            'You left the exam window or switched browser tabs. ' +
            'Leaving the exam environment has been recorded as an integrity alert.'
        );

        let noteTemplate = strings.focusIncidentNoteBlur ||
            'Exam window lost focus or student clicked outside the exam (exit #{count}).';
        if (reasonType === 'tab_hidden') {
            noteTemplate = strings.focusIncidentNoteTab ||
                'Student switched browser tab or minimized the exam window (exit #{count}).';
        } else if (reasonType === 'split_screen') {
            noteTemplate = strings.focusIncidentNoteSplitScreen ||
                'Window size reduced abnormally (possible split-screen or floating window, exit #{count}).';
        }
        const humanNote = noteTemplate.replace('{count}', String(state.focusLossCount));
        const captureNote = `focus_lost: ${humanNote}`;

        if (typeof syncOverlayUI === 'function') {
            syncOverlayUI();
        }

        if (reqScreenEffective && state.screenOk && state.screenVideo && Date.now() >= state.focusCaptureCooldownUntil) {
            state.focusCaptureCooldownUntil = Date.now() + FOCUS_CAPTURE_COOLDOWN_MS;
            if (state.focusCaptureTimer !== null) {
                window.clearTimeout(state.focusCaptureTimer);
            }
            state.focusCaptureTimer = window.setTimeout(() => {
                state.focusCaptureTimer = null;
                if (state.destroyed || state.leavingAttempt) {
                    return;
                }
                if (reqScreenEffective && state.screenOk && state.screenVideo) {
                    uploadCapture('screen', state.screenVideo, 1, captureNote).then((res) => {
                        if (!res || !res.captureid) {
                            return logIncident('focus', 'focus_lost', true, humanNote);
                        }
                        return null;
                    }).catch(() => {
                        logIncident('focus', 'focus_lost', true, humanNote);
                    });
                } else {
                    logIncident('focus', 'focus_lost', true, humanNote);
                }
            }, FOCUS_CAPTURE_DELAY_MS);
        } else {
            logIncident('focus', 'focus_lost', true, humanNote);
        }
    };

    const acknowledgeFocusAlert = () => {
        if (!state.focusAlertOpen || state.destroyed) {
            return;
        }
        const elapsedSec = state.focusLostAt > 0
            ? Math.max(1, Math.round((Date.now() - state.focusLostAt) / 1000))
            : 1;
        state.focusAlertOpen = false;
        state.focusCurrentlyAway = false;
        state.focusLostAt = 0;
        setFocusPrivacyBlur(false);

        const restoredTemplate = strings.focusRestoredNote ||
            'Student returned to exam window after {seconds} s (total exits: {count}).';
        const restoredNote = restoredTemplate
            .replace('{seconds}', String(elapsedSec))
            .replace('{count}', String(state.focusLossCount));

        logIncident('focus', 'focus_restored', false, restoredNote);
        if (typeof syncOverlayUI === 'function') {
            syncOverlayUI();
        }
    };

    const isExamEmbeddedIframe = (el) => {
        if (!el || el.tagName !== 'IFRAME') {
            return false;
        }
        if (
            (el.classList && (el.classList.contains('tox-edit-area__iframe') || el.classList.contains('h5p-iframe'))) ||
            (el.id && el.id.endsWith('_ifr'))
        ) {
            return true;
        }
        return Boolean(
            typeof el.closest === 'function' &&
            el.closest(
                '#responseform, .que, .qtype_essay, #region-main, .tox-tinymce, .tox-dialog, .editor_atto, .h5p-iframe-wrapper'
            )
        );
    };

    const isEditableElement = (el) => {
        if (!el || el.nodeType !== 1) {
            return false;
        }
        if (isExamEmbeddedIframe(el)) {
            return true;
        }
        if (el.tagName === 'SELECT') {
            return true;
        }
        return Boolean(
            (typeof el.matches === 'function' && el.matches(EDITABLE_FIELD_SELECTOR)) ||
            (typeof el.closest === 'function' && el.closest(EDITABLE_FIELD_SELECTOR))
        );
    };

    const setupMobileSplitScreenGuard = () => {
        if (!reqFocus || !state.isFallbackMobile || typeof state.teardownSplitScreenGuard === 'function') {
            return;
        }

        const baselines = {
            portrait: {width: 0, height: 0},
            landscape: {width: 0, height: 0},
        };

        const getExpectedScreenDims = () => {
            const scr = window.screen;
            if (!scr || !(scr.availWidth > 0) || !(scr.availHeight > 0)) {
                return {width: 0, height: 0};
            }
            const availW = Number(scr.availWidth);
            const availH = Number(scr.availHeight);
            const orientType = scr.orientation && typeof scr.orientation.type === 'string'
                ? scr.orientation.type
                : '';
            if (orientType.indexOf('landscape') === 0) {
                return {width: Math.max(availW, availH), height: Math.min(availW, availH)};
            }
            if (orientType.indexOf('portrait') === 0) {
                return {width: Math.min(availW, availH), height: Math.max(availW, availH)};
            }
            const curW = window.innerWidth || 0;
            const curH = window.innerHeight || 0;
            if (curW >= curH) {
                return {width: Math.max(availW, availH), height: Math.min(availW, availH)};
            }
            return {width: Math.min(availW, availH), height: Math.max(availW, availH)};
        };

        const isVirtualKeyboardLikelyOpen = () => (
            isEditableElement(document.activeElement) ||
            (Date.now() - state.lastEditableBlurAt) < MOBILE_KEYBOARD_GRACE_MS
        );

        const isViewportSplitReduced = (curW, curH, expected, baseline, keyboardOpen) => {
            const widthReducedVsScreen = expected.width > 0 && curW < (expected.width * 0.78);
            const heightReducedVsScreen = expected.height > 0 && curH < (expected.height * 0.62);
            const widthReducedVsBaseline = baseline.width > 0 && curW < (baseline.width * 0.78);
            const heightReducedVsBaseline = baseline.height > 0 && curH < (baseline.height * 0.72);

            if (!widthReducedVsScreen && !heightReducedVsScreen && !keyboardOpen) {
                baseline.width = Math.max(baseline.width, curW);
                baseline.height = Math.max(baseline.height, curH);
            }
            if (widthReducedVsScreen || widthReducedVsBaseline) {
                return true;
            }
            return !keyboardOpen && (heightReducedVsScreen || heightReducedVsBaseline);
        };

        const evaluateSplitScreen = () => {
            if (state.destroyed || state.leavingAttempt || !state.isFallbackMobile || document.hidden) {
                return;
            }
            const curW = window.innerWidth || 0;
            const curH = window.innerHeight || 0;
            if (curW <= 0 || curH <= 0) {
                return;
            }
            const orientationKey = curW >= curH ? 'landscape' : 'portrait';
            const expected = getExpectedScreenDims();
            const baseline = baselines[orientationKey];
            const keyboardOpen = isVirtualKeyboardLikelyOpen();
            const splitReduced = isViewportSplitReduced(curW, curH, expected, baseline, keyboardOpen);

            if (!isFocusGuardArmed() || state.focusAlertOpen || state.focusCurrentlyAway) {
                return;
            }
            if (splitReduced) {
                triggerFocusLoss('split_screen');
            }
        };

        const scheduleSplitScreenCheck = () => {
            if (state.destroyed || !state.isFallbackMobile) {
                return;
            }
            if (state.splitScreenTimer !== null) {
                window.clearTimeout(state.splitScreenTimer);
            }
            state.splitScreenTimer = window.setTimeout(() => {
                state.splitScreenTimer = null;
                evaluateSplitScreen();
            }, SPLIT_SCREEN_CHECK_MS);
        };

        const onEditableFocusOut = (e) => {
            if (e && isEditableElement(e.target)) {
                state.lastEditableBlurAt = Date.now();
            }
        };

        // Record initial baseline if viewport starts in normal non-split state.
        evaluateSplitScreen();
        const initialCheckTimer = window.setTimeout(evaluateSplitScreen, 1500);

        window.addEventListener('resize', scheduleSplitScreenCheck);
        document.addEventListener('focusout', onEditableFocusOut, true);
        if (window.visualViewport && typeof window.visualViewport.addEventListener === 'function') {
            window.visualViewport.addEventListener('resize', scheduleSplitScreenCheck);
        }

        state.teardownSplitScreenGuard = () => {
            window.clearTimeout(initialCheckTimer);
            if (state.splitScreenTimer !== null) {
                window.clearTimeout(state.splitScreenTimer);
                state.splitScreenTimer = null;
            }
            window.removeEventListener('resize', scheduleSplitScreenCheck);
            document.removeEventListener('focusout', onEditableFocusOut, true);
            if (window.visualViewport && typeof window.visualViewport.removeEventListener === 'function') {
                window.visualViewport.removeEventListener('resize', scheduleSplitScreenCheck);
            }
        };
    };

    const createFocusIframeBinder = (onIframeBlur, onIframeFocus) => {
        const boundIframeWindows = new Map();
        const boundIframeLoads = new Map();
        const hookedTinyApis = new WeakSet();
        const hookedTinyEditors = new WeakSet();
        const tinyApiTeardowns = [];
        const pendingScanTimers = new Set();
        let domObserver = null;

        const detachIframeWindowListeners = (win) => {
            if (!win || typeof win.removeEventListener !== 'function') {
                return;
            }
            try {
                win.removeEventListener('blur', onIframeBlur);
                win.removeEventListener('focus', onIframeFocus);
            } catch (err) {
                // Ignore detached or cross-origin iframe window teardown errors.
            }
        };

        const pruneStaleIframes = () => {
            boundIframeWindows.forEach((entry, iframeKey) => {
                if (!iframeKey || !iframeKey.isConnected) {
                    detachIframeWindowListeners(entry ? entry.win : null);
                    boundIframeWindows.delete(iframeKey);
                }
            });
            boundIframeLoads.forEach((teardownLoad, iframeKey) => {
                if (!iframeKey || !iframeKey.isConnected) {
                    teardownLoad();
                    boundIframeLoads.delete(iframeKey);
                }
            });
        };

        const bindIframeWindowBlur = (iframe, forceRebind = false) => {
            if (!iframe || state.destroyed || !isExamEmbeddedIframe(iframe)) {
                return;
            }
            let frameWin = null;
            let frameDoc = null;
            try {
                frameWin = iframe.contentWindow;
                frameDoc = iframe.contentDocument;
            } catch (err) {
                // Ignore cross-origin iframes safely.
                return;
            }
            if (!frameWin || !frameDoc || typeof frameWin.addEventListener !== 'function') {
                return;
            }
            const prev = boundIframeWindows.get(iframe);
            if (prev && prev.win === frameWin && prev.doc === frameDoc && !forceRebind) {
                return;
            }
            if (prev) {
                detachIframeWindowListeners(prev.win);
                boundIframeWindows.delete(iframe);
            }
            try {
                frameWin.addEventListener('blur', onIframeBlur);
                frameWin.addEventListener('focus', onIframeFocus);
                boundIframeWindows.set(iframe, {win: frameWin, doc: frameDoc});
            } catch (err) {
                // Ignore cross-origin or torn-down iframe window listener errors.
            }
        };

        const bindIframe = (iframe, forceRebind = false) => {
            if (!iframe || state.destroyed || !isExamEmbeddedIframe(iframe)) {
                return;
            }
            if (iframe.dataset.triviewFocusBound !== '1') {
                iframe.dataset.triviewFocusBound = '1';
                const onLoad = () => {
                    bindIframeWindowBlur(iframe, true);
                };
                iframe.addEventListener('load', onLoad);
                boundIframeLoads.set(iframe, () => {
                    iframe.removeEventListener('load', onLoad);
                    delete iframe.dataset.triviewFocusBound;
                });
            }
            bindIframeWindowBlur(iframe, forceRebind);
        };

        const scanRoot = (rootNode = document) => {
            if (state.destroyed || !rootNode) {
                return;
            }
            pruneStaleIframes();
            if (rootNode.tagName === 'IFRAME') {
                bindIframe(rootNode, false);
                return;
            }
            if (typeof rootNode.querySelectorAll !== 'function') {
                return;
            }
            rootNode.querySelectorAll('iframe').forEach((iframe) => {
                bindIframe(iframe, false);
            });
        };

        const bindTinyEditor = (editor) => {
            if (!editor || editor.removed || state.destroyed || hookedTinyEditors.has(editor)) {
                return;
            }
            hookedTinyEditors.add(editor);

            const attachEditorIframe = (forceRebind) => {
                if (state.destroyed || editor.removed) {
                    return;
                }
                if (editor.iframeElement) {
                    bindIframe(editor.iframeElement, forceRebind);
                }
            };

            attachEditorIframe(false);
            if (typeof editor.on === 'function') {
                editor.on('init', () => {
                    attachEditorIframe(true);
                });
                editor.on('PostRender', () => {
                    attachEditorIframe(false);
                });
                editor.on('focus', () => {
                    attachEditorIframe(false);
                });
            }
        };

        const hookTinyMce = () => {
            if (state.destroyed) {
                return;
            }
            const editorApi = window.tinyMCE || window.tinymce;
            if (!editorApi) {
                return;
            }
            if (!hookedTinyApis.has(editorApi)) {
                hookedTinyApis.add(editorApi);
                if (typeof editorApi.on === 'function') {
                    const onAddEditor = (evt) => {
                        if (evt && evt.editor) {
                            bindTinyEditor(evt.editor);
                        }
                    };
                    editorApi.on('AddEditor', onAddEditor);
                    tinyApiTeardowns.push(() => {
                        if (typeof editorApi.off === 'function') {
                            try {
                                editorApi.off('AddEditor', onAddEditor);
                            } catch (err) {
                                // Ignore TinyMCE off() cleanup warnings.
                            }
                        }
                    });
                }
            }
            if (typeof editorApi.get === 'function') {
                try {
                    const editors = editorApi.get();
                    if (Array.isArray(editors)) {
                        editors.forEach((ed) => {
                            bindTinyEditor(ed);
                        });
                    }
                } catch (err) {
                    // Ignore TinyMCE editor enumeration warnings.
                }
            }
        };

        const scheduleDeferredScan = (delayMs = 250) => {
            const timerId = window.setTimeout(() => {
                pendingScanTimers.delete(timerId);
                if (!state.destroyed) {
                    hookTinyMce();
                    scanRoot(document);
                }
            }, delayMs);
            pendingScanTimers.add(timerId);
        };

        const handleAddedNode = (node) => {
            if (!node || node.nodeType !== 1) {
                return false;
            }
            if (node.tagName === 'IFRAME') {
                bindIframe(node, false);
                return true;
            }
            if (typeof node.querySelector === 'function' && node.querySelector('iframe')) {
                scanRoot(node);
                return true;
            }
            return Boolean(
                (node.classList && node.classList.contains('tox-tinymce')) ||
                (typeof node.closest === 'function' && node.closest('.tox-tinymce, .qtype_essay'))
            );
        };

        const onFocusIn = (e) => {
            if (e && e.target && e.target.tagName === 'IFRAME') {
                bindIframe(e.target, false);
            }
        };

        hookTinyMce();
        scanRoot(document);
        document.addEventListener('focusin', onFocusIn, true);
        scheduleDeferredScan(250);
        scheduleDeferredScan(800);

        if (typeof window.MutationObserver === 'function' && document.body) {
            domObserver = new window.MutationObserver((mutations) => {
                if (state.destroyed) {
                    return;
                }
                let foundIframeOrEditor = false;
                for (let i = 0; i < mutations.length; i++) {
                    const added = mutations[i].addedNodes;
                    for (let j = 0; j < added.length; j++) {
                        if (handleAddedNode(added[j])) {
                            foundIframeOrEditor = true;
                        }
                    }
                }
                if (foundIframeOrEditor) {
                    hookTinyMce();
                    scheduleDeferredScan(250);
                }
            });
            domObserver.observe(document.body, {
                childList: true,
                subtree: true,
            });
        }

        const refresh = (rootNode) => {
            hookTinyMce();
            scanRoot(rootNode || document);
            scheduleDeferredScan(250);
            scheduleDeferredScan(800);
            scheduleDeferredScan(1800);
        };

        const teardown = () => {
            document.removeEventListener('focusin', onFocusIn, true);
            if (domObserver) {
                domObserver.disconnect();
                domObserver = null;
            }
            tinyApiTeardowns.forEach((fn) => fn());
            tinyApiTeardowns.length = 0;
            pendingScanTimers.forEach((timerId) => window.clearTimeout(timerId));
            pendingScanTimers.clear();
            boundIframeWindows.forEach((entry) => {
                detachIframeWindowListeners(entry ? entry.win : null);
            });
            boundIframeWindows.clear();
            boundIframeLoads.forEach((teardownLoad) => teardownLoad());
            boundIframeLoads.clear();
        };

        return {
            bindIframe,
            refresh,
            teardown,
        };
    };

    const setupFocusGuard = () => {
        if ((!reqFocus && !reqAntiScreenshot) || typeof state.teardownFocusGuard === 'function') {
            return;
        }

        const hasExamWindowFocus = () => (
            typeof document.hasFocus === 'function' ? Boolean(document.hasFocus()) : true
        );

        const applyInstantFocusBlur = () => {
            if (!isInstantBlurArmed() || state.focusAlertOpen) {
                return;
            }
            const windowHasFocus = hasExamWindowFocus();
            if (!document.hidden && isExamEmbeddedIframe(document.activeElement) && windowHasFocus) {
                return;
            }
            if (document.hidden || !windowHasFocus || !isExamEmbeddedIframe(document.activeElement)) {
                setFocusPrivacyBlur(true);
            }
        };

        const scheduleFocusBlurCheck = () => {
            if (!isFocusGuardArmed() || state.focusAlertOpen || state.focusCurrentlyAway) {
                return;
            }
            if (state.focusBlurTimer !== null) {
                window.clearTimeout(state.focusBlurTimer);
            }
            state.focusBlurTimer = window.setTimeout(() => {
                state.focusBlurTimer = null;
                if (!isFocusGuardArmed() || state.focusAlertOpen || state.focusCurrentlyAway) {
                    return;
                }
                const windowHasFocus = hasExamWindowFocus();
                if (!document.hidden && isExamEmbeddedIframe(document.activeElement) && windowHasFocus) {
                    return;
                }
                if (document.hidden || !windowHasFocus) {
                    triggerFocusLoss(document.hidden ? 'tab_hidden' : 'window_blur');
                }
            }, FOCUS_BLUR_CONFIRM_MS);
        };

        const onVisibilityChange = () => {
            if (document.hidden) {
                applyInstantFocusBlur();
                if (state.focusBlurTimer !== null) {
                    window.clearTimeout(state.focusBlurTimer);
                    state.focusBlurTimer = null;
                }
                if (isFocusGuardArmed() && !state.focusAlertOpen && !state.focusCurrentlyAway) {
                    triggerFocusLoss('tab_hidden');
                }
            } else {
                state.focusCurrentlyAway = false;
                if (!state.focusAlertOpen && hasExamWindowFocus()) {
                    setFocusPrivacyBlur(false);
                }
            }
        };

        const onWindowFocus = () => {
            if (state.focusBlurTimer !== null) {
                window.clearTimeout(state.focusBlurTimer);
                state.focusBlurTimer = null;
            }
            state.focusCurrentlyAway = false;
            if (!state.focusAlertOpen) {
                setFocusPrivacyBlur(false);
            }
        };

        const onIframeBlur = () => {
            applyInstantFocusBlur();
            scheduleFocusBlurCheck();
        };

        const onPointerRestore = () => {
            if (!state.focusAlertOpen && hasExamWindowFocus()) {
                setFocusPrivacyBlur(false);
            }
        };

        const iframeFocusBinder = createFocusIframeBinder(onIframeBlur, onWindowFocus);
        state.bindFocusIframe = iframeFocusBinder.bindIframe;
        state.refreshFocusIframes = iframeFocusBinder.refresh;

        const onWindowBlur = () => {
            const activeEl = document.activeElement;
            if (isExamEmbeddedIframe(activeEl)) {
                iframeFocusBinder.bindIframe(activeEl, false);
            }
            applyInstantFocusBlur();
            scheduleFocusBlurCheck();
        };

        document.addEventListener('visibilitychange', onVisibilityChange);
        document.addEventListener('pointerdown', onPointerRestore, true);
        window.addEventListener('blur', onWindowBlur);
        window.addEventListener('focus', onWindowFocus);
        setupMobileSplitScreenGuard();

        state.teardownFocusGuard = () => {
            document.removeEventListener('visibilitychange', onVisibilityChange);
            document.removeEventListener('pointerdown', onPointerRestore, true);
            window.removeEventListener('blur', onWindowBlur);
            window.removeEventListener('focus', onWindowFocus);
            iframeFocusBinder.teardown();
            state.bindFocusIframe = null;
            state.refreshFocusIframes = null;
            setFocusPrivacyBlur(false);
            if (typeof state.teardownSplitScreenGuard === 'function') {
                state.teardownSplitScreenGuard();
                state.teardownSplitScreenGuard = null;
            }
            if (state.focusBlurTimer !== null) {
                window.clearTimeout(state.focusBlurTimer);
                state.focusBlurTimer = null;
            }
            if (state.focusCaptureTimer !== null) {
                window.clearTimeout(state.focusCaptureTimer);
                state.focusCaptureTimer = null;
            }
        };
    };

    const ensureClipboardToastEl = () => {
        if (clipboardToastEl && document.body && document.body.contains(clipboardToastEl)) {
            return clipboardToastEl;
        }
        const existing = document.getElementById('quizaccess-triview-clipboard-toast');
        if (existing) {
            clipboardToastEl = existing;
            clipboardToastTextEl = existing.querySelector('[data-role="clipboard-toast-text"]');
            return clipboardToastEl;
        }
        if (!document.body) {
            return null;
        }
        const toast = document.createElement('div');
        toast.id = 'quizaccess-triview-clipboard-toast';
        toast.className = 'quizaccess-triview-toast quizaccess-triview-hidden';
        toast.setAttribute('data-role', 'clipboard-toast');
        toast.setAttribute('role', 'status');
        toast.setAttribute('aria-live', 'polite');
        toast.setAttribute('aria-atomic', 'true');

        const textSpan = document.createElement('span');
        textSpan.className = 'quizaccess-triview-toast-text';
        textSpan.setAttribute('data-role', 'clipboard-toast-text');
        toast.appendChild(textSpan);

        document.body.appendChild(toast);
        clipboardToastEl = toast;
        clipboardToastTextEl = textSpan;
        return clipboardToastEl;
    };

    const showClipboardToast = (customMessage = '') => {
        if (state.destroyed || state.leavingAttempt) {
            return;
        }
        const toast = ensureClipboardToastEl();
        if (!toast) {
            return;
        }
        const defaultMsg = strings.clipboardToast ||
            'Copy, paste, right-click, and printing are disabled by TriView Proctor.';
        const msg = customMessage || defaultMsg;
        const textNode = clipboardToastTextEl || toast.querySelector('[data-role="clipboard-toast-text"]');
        if (textNode) {
            textNode.textContent = msg;
        }
        if (state.clipboardToastTimer !== null) {
            window.clearTimeout(state.clipboardToastTimer);
            state.clipboardToastTimer = null;
        }
        if (state.clipboardToastHideTimer !== null) {
            window.clearTimeout(state.clipboardToastHideTimer);
            state.clipboardToastHideTimer = null;
        }
        toast.classList.remove('quizaccess-triview-hidden');
        void toast.offsetWidth;
        toast.classList.add('is-visible');

        state.clipboardToastTimer = window.setTimeout(() => {
            state.clipboardToastTimer = null;
            toast.classList.remove('is-visible');
            state.clipboardToastHideTimer = window.setTimeout(() => {
                state.clipboardToastHideTimer = null;
                toast.classList.add('quizaccess-triview-hidden');
            }, 220);
        }, CLIPBOARD_TOAST_MS);
    };

    const ensureVeilPromptEl = () => {
        if (veilPromptEl && document.body && document.body.contains(veilPromptEl)) {
            return veilPromptEl;
        }
        const existing = document.getElementById('quizaccess-triview-veil-prompt');
        if (existing) {
            veilPromptEl = existing;
            return veilPromptEl;
        }
        if (!document.body) {
            return null;
        }
        const promptEl = document.createElement('div');
        promptEl.id = 'quizaccess-triview-veil-prompt';
        promptEl.className = 'quizaccess-triview-veil-prompt quizaccess-triview-hidden';
        promptEl.setAttribute('data-role', 'privacy-veil-prompt');
        promptEl.setAttribute('role', 'status');
        promptEl.setAttribute('aria-live', 'polite');
        promptEl.textContent = strings.privacyVeilHint ||
            'Protected view — click the exam or press any key to continue';
        const onPromptInteract = (e) => {
            if (!e.metaKey && !e.ctrlKey && !e.altKey) {
                dismissPrivacyVeil(true);
            }
        };
        promptEl.addEventListener('pointerdown', onPromptInteract);
        promptEl.addEventListener('click', onPromptInteract);
        document.body.appendChild(promptEl);
        veilPromptEl = promptEl;
        return veilPromptEl;
    };

    const showVeilPrompt = () => {
        if (state.modifierPromptTimer !== null) {
            window.clearTimeout(state.modifierPromptTimer);
            state.modifierPromptTimer = null;
        }
        if (state.destroyed || state.leavingAttempt) {
            return;
        }
        const promptEl = ensureVeilPromptEl();
        if (promptEl) {
            promptEl.classList.remove('quizaccess-triview-hidden');
        }
    };

    const hideVeilPrompt = () => {
        if (state.modifierPromptTimer !== null) {
            window.clearTimeout(state.modifierPromptTimer);
            state.modifierPromptTimer = null;
        }
        if (veilPromptEl) {
            veilPromptEl.classList.add('quizaccess-triview-hidden');
        }
    };

    const dismissPrivacyVeil = (force = false) => {
        if (!force && Date.now() < state.privacyVeilMinUntil) {
            return;
        }
        if (state.modifierVeilReleaseTimer !== null) {
            window.clearTimeout(state.modifierVeilReleaseTimer);
            state.modifierVeilReleaseTimer = null;
        }
        if (state.modifierPromptTimer !== null) {
            window.clearTimeout(state.modifierPromptTimer);
            state.modifierPromptTimer = null;
        }
        state.privacyVeilLocked = false;
        state.modifierSawCompanionKey = false;
        state.privacyVeilMinUntil = 0;
        if (document.body) {
            document.body.classList.remove(
                'quizaccess-triview-modifier-veil',
                'quizaccess-triview-screenshot-veil'
            );
        }
        hideVeilPrompt();
    };

    const scheduleModifierVeilRelease = () => {
        if (state.privacyVeilLocked) {
            return;
        }
        hideVeilPrompt();
        if (state.modifierVeilReleaseTimer !== null) {
            window.clearTimeout(state.modifierVeilReleaseTimer);
        }
        state.modifierVeilReleaseTimer = window.setTimeout(() => {
            state.modifierVeilReleaseTimer = null;
            if (state.privacyVeilLocked) {
                return;
            }
            state.modifierSawCompanionKey = false;
            if (document.body) {
                document.body.classList.remove('quizaccess-triview-modifier-veil');
            }
        }, MODIFIER_VEIL_RELEASE_MS);
    };

    const lockPrivacyVeil = (isScreenshot = false) => {
        if (!document.body || state.destroyed || state.leavingAttempt) {
            return;
        }
        state.privacyVeilLocked = true;
        if (state.modifierVeilReleaseTimer !== null) {
            window.clearTimeout(state.modifierVeilReleaseTimer);
            state.modifierVeilReleaseTimer = null;
        }
        if (isScreenshot) {
            state.privacyVeilMinUntil = Date.now() + PRIVACY_VEIL_MIN_LOCK_MS;
            document.body.classList.add('quizaccess-triview-screenshot-veil');
        } else {
            document.body.classList.add('quizaccess-triview-modifier-veil');
        }
        showVeilPrompt();
    };

    const activateModifierVeil = (isFreshModifierDown = false) => {
        if (!document.body || state.destroyed || state.leavingAttempt) {
            return;
        }
        if (state.modifierVeilReleaseTimer !== null) {
            window.clearTimeout(state.modifierVeilReleaseTimer);
            state.modifierVeilReleaseTimer = null;
        }
        if (isFreshModifierDown && !state.privacyVeilLocked) {
            state.modifierSawCompanionKey = false;
        }
        document.body.classList.add('quizaccess-triview-modifier-veil');
        if (!state.privacyVeilLocked && state.modifierPromptTimer === null) {
            state.modifierPromptTimer = window.setTimeout(() => {
                state.modifierPromptTimer = null;
                if (
                    document.body &&
                    document.body.classList.contains('quizaccess-triview-modifier-veil') &&
                    !state.modifierSawCompanionKey
                ) {
                    lockPrivacyVeil(false);
                }
            }, MODIFIER_PROMPT_DELAY_MS);
        }
    };

    const triggerScreenshotVeil = () => {
        lockPrivacyVeil(true);
    };

    const handleClipboardBlocked = (actionKind) => {
        const isAllowed = actionKind === 'screenshot' ? reqAntiScreenshot : reqClipboard;
        if (!isAllowed || state.destroyed || state.leavingAttempt) {
            return;
        }
        const now = Date.now();
        const dedupeMs = actionKind === 'screenshot' ? SCREENSHOT_DEDUPE_MS : CLIPBOARD_DEDUPE_MS;
        if (state.clipboardLastKind === actionKind && (now - state.clipboardLastAt) < dedupeMs) {
            return;
        }
        state.clipboardLastKind = actionKind;
        state.clipboardLastAt = now;

        state.clipboardTotalCount += 1;
        persistClipboardCount(sessionid, state.clipboardTotalCount);

        if (actionKind === 'screenshot') {
            showClipboardToast(
                strings.screenshotToast || 'Screenshot shortcuts are monitored and logged by TriView Proctor.'
            );
        } else {
            showClipboardToast();
        }

        const isImmediate = IMMEDIATE_CLIPBOARD_ACTIONS.includes(actionKind);
        if (!isImmediate) {
            state.clipboardMinorCount += 1;
        }
        const shouldLog = isImmediate || state.clipboardMinorCount >= CLIPBOARD_MINOR_THRESHOLD;
        if (!shouldLog || now < state.clipboardCooldownUntil) {
            return;
        }

        state.clipboardCooldownUntil = now + CLIPBOARD_COOLDOWN_MS;
        state.clipboardMinorCount = 0;

        const humanNote = formatClipboardBlockedNote(actionKind, state.clipboardTotalCount, strings);
        logIncident('clipboard', 'clipboard_blocked', true, humanNote);
    };

    const setupClipboardGuard = () => {
        if ((!reqClipboard && !reqAntiScreenshot) || typeof state.teardownClipboardGuard === 'function') {
            return;
        }

        if (reqClipboard) {
            document.body.classList.add('quizaccess-triview-noprint', 'quizaccess-triview-noclipboard');
        }

        const registeredDocs = new Map();
        const boundIframes = new WeakSet();
        const hookedTinyApis = new WeakSet();
        const hookedTinyEditors = new WeakSet();
        const tinyApiTeardowns = [];
        const pendingScanTimers = new Set();
        let domObserver = null;

        const pruneStaleDocs = () => {
            registeredDocs.forEach((entry, docKey) => {
                if (!docKey || !docKey.defaultView) {
                    if (typeof entry.teardown === 'function') {
                        entry.teardown();
                    }
                    registeredDocs.delete(docKey);
                }
            });
        };

        const bindClipboardListenersToDoc = (targetDoc, isEditorIframe, forceRebind = false) => {
            if (!targetDoc || state.destroyed) {
                return;
            }
            const existing = registeredDocs.get(targetDoc);
            if (existing) {
                if (!forceRebind && existing.body === targetDoc.body) {
                    return;
                }
                if (typeof existing.teardown === 'function') {
                    existing.teardown();
                }
                registeredDocs.delete(targetDoc);
            }

            const onCopy = (e) => {
                e.preventDefault();
                e.stopPropagation();
                handleClipboardBlocked('copy');
            };
            const onCut = (e) => {
                e.preventDefault();
                e.stopPropagation();
                handleClipboardBlocked('cut');
            };
            const onPaste = (e) => {
                e.preventDefault();
                e.stopPropagation();
                handleClipboardBlocked('paste');
            };
            const onContextMenu = (e) => {
                e.preventDefault();
                e.stopPropagation();
                handleClipboardBlocked('contextmenu');
            };
            const isProtectedModifierKey = (e) => {
                const k = String(e.key || '');
                const c = String(e.code || '');
                return (
                    k === 'Meta' || k === 'Control' || k === 'Alt' || k === 'AltGraph' || k === 'OS' ||
                    c === 'MetaLeft' || c === 'MetaRight' ||
                    c === 'ControlLeft' || c === 'ControlRight' ||
                    c === 'AltLeft' || c === 'AltRight'
                );
            };
            const isAnyModifierKey = (e) => {
                if (isProtectedModifierKey(e)) {
                    return true;
                }
                const k = String(e.key || '');
                const c = String(e.code || '');
                return (
                    k === 'Shift' || k === 'CapsLock' ||
                    c === 'ShiftLeft' || c === 'ShiftRight' || c === 'CapsLock'
                );
            };
            const triggerScreenshotBlocked = (e) => {
                e.preventDefault();
                e.stopPropagation();
                triggerScreenshotVeil();
                if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
                    navigator.clipboard.writeText('').catch(() => null);
                }
                handleClipboardBlocked('screenshot');
            };
            const updateVeilForKeyDown = (e) => {
                if (!reqAntiScreenshot) {
                    return;
                }
                if (isProtectedModifierKey(e)) {
                    activateModifierVeil(!e.repeat);
                    return;
                }
                if (e.metaKey || e.ctrlKey || e.altKey) {
                    activateModifierVeil(false);
                    if (!isAnyModifierKey(e)) {
                        state.modifierSawCompanionKey = true;
                        if (Date.now() >= state.privacyVeilMinUntil) {
                            state.privacyVeilLocked = false;
                            hideVeilPrompt();
                        }
                    }
                    return;
                }
                if (!isAnyModifierKey(e)) {
                    dismissPrivacyVeil(false);
                }
            };
            const handleModifierClipboardKey = (e, key) => {
                if (!reqClipboard) {
                    return false;
                }
                if (!e.shiftKey && key === 'a') {
                    const rawTarget = e.target;
                    const targetEl = (rawTarget && rawTarget.nodeType === 3) ? rawTarget.parentElement : rawTarget;
                    if (!isEditorIframe && !isEditableElement(targetEl)) {
                        e.preventDefault();
                        e.stopPropagation();
                        handleClipboardBlocked('shortcut');
                        return true;
                    }
                    return false;
                }
                const action = Object.prototype.hasOwnProperty.call(CLIPBOARD_SHORTCUT_ACTIONS, key)
                    ? CLIPBOARD_SHORTCUT_ACTIONS[key]
                    : null;
                if (action) {
                    e.preventDefault();
                    e.stopPropagation();
                    handleClipboardBlocked(action);
                    return true;
                }
                return false;
            };
            const onKeyDown = (e) => {
                const key = String(e.key || '').toLowerCase();
                const code = String(e.code || '');
                if (reqAntiScreenshot && isPrintScreenKey(e)) {
                    triggerScreenshotBlocked(e);
                    return;
                }
                updateVeilForKeyDown(e);
                if (e.metaKey || (e.ctrlKey && !e.altKey)) {
                    if (reqAntiScreenshot && isScreenshotShortcut(e, key, code)) {
                        triggerScreenshotBlocked(e);
                        return;
                    }
                    if (handleModifierClipboardKey(e, key)) {
                        return;
                    }
                }
                if (reqClipboard && isShiftInsertPaste(e, code)) {
                    e.preventDefault();
                    e.stopPropagation();
                    handleClipboardBlocked('paste');
                }
            };
            const onKeyUp = (e) => {
                if (isPrintScreenKey(e)) {
                    triggerScreenshotBlocked(e);
                    return;
                }
                if (isProtectedModifierKey(e) && !e.metaKey && !e.ctrlKey && !e.altKey) {
                    if (state.privacyVeilLocked) {
                        return;
                    }
                    if (state.modifierSawCompanionKey) {
                        scheduleModifierVeilRelease();
                    } else {
                        lockPrivacyVeil(false);
                    }
                }
            };
            const onPointerDown = (e) => {
                if (!e.metaKey && !e.ctrlKey && !e.altKey) {
                    dismissPrivacyVeil(false);
                }
            };
            const onDragStart = () => {
                state.internalDragActive = true;
            };
            const onDragEnd = () => {
                state.internalDragActive = false;
            };
            const onDrop = (e) => {
                const rawTarget = e.target;
                const targetEl = (rawTarget && rawTarget.nodeType === 3) ? rawTarget.parentElement : rawTarget;
                const isInteractiveDnd = Boolean(
                    !isEditorIframe &&
                    targetEl &&
                    typeof targetEl.closest === 'function' &&
                    targetEl.closest(MOODLE_DND_SELECTOR)
                );
                if (isInteractiveDnd) {
                    state.internalDragActive = false;
                    return;
                }
                const isEditableTarget = Boolean(
                    isEditorIframe ||
                    (targetEl && typeof targetEl.closest === 'function' && targetEl.closest(EDITABLE_FIELD_SELECTOR))
                );
                if (isEditableTarget && !state.internalDragActive) {
                    const dt = e.dataTransfer;
                    const hasFiles = Boolean(dt && dt.files && dt.files.length > 0);
                    const dtTypes = dt && dt.types ? Array.from(dt.types) : [];
                    const hasExternalPayload = hasFiles || dtTypes.some((type) => (
                        type === 'text/plain' ||
                        type === 'text/html' ||
                        type === 'text/uri-list' ||
                        type === 'Files'
                    ));
                    if (hasExternalPayload) {
                        e.preventDefault();
                        e.stopPropagation();
                        handleClipboardBlocked('drop');
                    }
                }
                state.internalDragActive = false;
            };

            if (reqClipboard) {
                targetDoc.addEventListener('copy', onCopy, true);
                targetDoc.addEventListener('cut', onCut, true);
                targetDoc.addEventListener('paste', onPaste, true);
                targetDoc.addEventListener('contextmenu', onContextMenu, true);
                targetDoc.addEventListener('dragstart', onDragStart, true);
                targetDoc.addEventListener('dragend', onDragEnd, true);
                targetDoc.addEventListener('drop', onDrop, true);
            }
            targetDoc.addEventListener('keydown', onKeyDown, true);
            if (reqAntiScreenshot) {
                targetDoc.addEventListener('keyup', onKeyUp, true);
                targetDoc.addEventListener('pointerdown', onPointerDown, true);
            }

            const teardown = () => {
                if (reqClipboard) {
                    targetDoc.removeEventListener('copy', onCopy, true);
                    targetDoc.removeEventListener('cut', onCut, true);
                    targetDoc.removeEventListener('paste', onPaste, true);
                    targetDoc.removeEventListener('contextmenu', onContextMenu, true);
                    targetDoc.removeEventListener('dragstart', onDragStart, true);
                    targetDoc.removeEventListener('dragend', onDragEnd, true);
                    targetDoc.removeEventListener('drop', onDrop, true);
                }
                targetDoc.removeEventListener('keydown', onKeyDown, true);
                if (reqAntiScreenshot) {
                    targetDoc.removeEventListener('keyup', onKeyUp, true);
                    targetDoc.removeEventListener('pointerdown', onPointerDown, true);
                }
            };

            registeredDocs.set(targetDoc, {
                body: targetDoc.body || null,
                teardown,
            });
        };

        const isEditableIframe = (iframe, doc) => {
            if (!doc) {
                return false;
            }
            if (iframe.classList && iframe.classList.contains('tox-edit-area__iframe')) {
                return true;
            }
            if (iframe.id && iframe.id.endsWith('_ifr')) {
                return true;
            }
            if (typeof iframe.closest === 'function' && iframe.closest('.tox-tinymce, .editor_atto, .qtype_essay')) {
                return true;
            }
            if (doc.designMode === 'on') {
                return true;
            }
            return Boolean(
                doc.body &&
                (doc.body.isContentEditable || doc.body.getAttribute('contenteditable') === 'true')
            );
        };

        const inspectIframe = (iframe) => {
            if (!iframe || state.destroyed) {
                return;
            }
            if (typeof state.bindFocusIframe === 'function') {
                state.bindFocusIframe(iframe, false);
            }
            if (!boundIframes.has(iframe)) {
                boundIframes.add(iframe);
                iframe.addEventListener('load', () => {
                    inspectIframe(iframe);
                });
            }
            try {
                const frameDoc = iframe.contentDocument;
                if (frameDoc && isEditableIframe(iframe, frameDoc)) {
                    bindClipboardListenersToDoc(frameDoc, true);
                }
            } catch (err) {
                // Ignore cross-origin iframes safely.
            }
        };

        const attachToIframes = (rootNode = document) => {
            if (state.destroyed || !rootNode) {
                return;
            }
            pruneStaleDocs();
            if (rootNode.tagName === 'IFRAME') {
                inspectIframe(rootNode);
                return;
            }
            if (typeof rootNode.querySelectorAll !== 'function') {
                return;
            }
            rootNode.querySelectorAll('iframe').forEach((iframe) => {
                inspectIframe(iframe);
            });
        };

        const bindTinyEditorClipboard = (editor) => {
            if (!editor || editor.removed || state.destroyed || hookedTinyEditors.has(editor)) {
                return;
            }
            hookedTinyEditors.add(editor);

            const attachEditorDoc = (forceRebind) => {
                if (state.destroyed || editor.removed) {
                    return;
                }
                if (editor.iframeElement) {
                    inspectIframe(editor.iframeElement);
                }
                try {
                    const editorDoc = typeof editor.getDoc === 'function' ? editor.getDoc() : null;
                    if (editorDoc) {
                        bindClipboardListenersToDoc(editorDoc, true, forceRebind);
                    }
                } catch (err) {
                    // Ignore TinyMCE iframe doc access warnings.
                }
            };

            attachEditorDoc(false);
            if (typeof editor.on === 'function') {
                editor.on('init', () => {
                    attachEditorDoc(true);
                });
                editor.on('PostRender', () => {
                    attachEditorDoc(false);
                });
                editor.on('focus', () => {
                    attachEditorDoc(false);
                });
            }
        };

        const hookTinyMceClipboard = () => {
            if (state.destroyed) {
                return false;
            }
            const editorApi = window.tinyMCE || window.tinymce;
            if (!editorApi) {
                return false;
            }
            if (!hookedTinyApis.has(editorApi)) {
                hookedTinyApis.add(editorApi);
                if (typeof editorApi.on === 'function') {
                    const onAddEditor = (evt) => {
                        if (evt && evt.editor) {
                            bindTinyEditorClipboard(evt.editor);
                        }
                    };
                    editorApi.on('AddEditor', onAddEditor);
                    tinyApiTeardowns.push(() => {
                        if (typeof editorApi.off === 'function') {
                            try {
                                editorApi.off('AddEditor', onAddEditor);
                            } catch (err) {
                                // Ignore TinyMCE off() cleanup warnings.
                            }
                        }
                    });
                }
            }
            if (typeof editorApi.get === 'function') {
                try {
                    const editors = editorApi.get();
                    if (Array.isArray(editors)) {
                        editors.forEach((ed) => {
                            bindTinyEditorClipboard(ed);
                        });
                    }
                } catch (err) {
                    // Ignore TinyMCE editor enumeration warnings.
                }
            }
            return true;
        };

        const scheduleDeferredIframeScan = (delayMs = 250) => {
            const timerId = window.setTimeout(() => {
                pendingScanTimers.delete(timerId);
                if (!state.destroyed) {
                    hookTinyMceClipboard();
                    attachToIframes(document);
                }
            }, delayMs);
            pendingScanTimers.add(timerId);
        };

        bindClipboardListenersToDoc(document, false);
        hookTinyMceClipboard();
        attachToIframes(document);

        const onFocusIn = (e) => {
            if (e && e.target && e.target.tagName === 'IFRAME') {
                inspectIframe(e.target);
            }
        };
        const onWindowBlurForIframe = () => {
            const activeEl = document.activeElement;
            if (activeEl && activeEl.tagName === 'IFRAME') {
                inspectIframe(activeEl);
            }
        };
        document.addEventListener('focusin', onFocusIn, true);
        window.addEventListener('blur', onWindowBlurForIframe);

        if (typeof window.MutationObserver === 'function' && document.body) {
            domObserver = new window.MutationObserver((mutations) => {
                if (state.destroyed) {
                    return;
                }
                let foundIframeOrEditor = false;
                for (let i = 0; i < mutations.length; i++) {
                    const added = mutations[i].addedNodes;
                    for (let j = 0; j < added.length; j++) {
                        const node = added[j];
                        if (!node || node.nodeType !== 1) {
                            continue;
                        }
                        if (node.tagName === 'IFRAME') {
                            inspectIframe(node);
                            foundIframeOrEditor = true;
                        } else if (typeof node.querySelector === 'function' && node.querySelector('iframe')) {
                            attachToIframes(node);
                            foundIframeOrEditor = true;
                        } else if (
                            (node.classList && node.classList.contains('tox-tinymce')) ||
                            (typeof node.closest === 'function' && node.closest('.tox-tinymce, .qtype_essay'))
                        ) {
                            foundIframeOrEditor = true;
                        }
                    }
                }
                if (foundIframeOrEditor) {
                    hookTinyMceClipboard();
                    scheduleDeferredIframeScan(250);
                }
            });
            domObserver.observe(document.body, {
                childList: true,
                subtree: true,
            });
        }

        state.refreshClipboardIframes = (rootNode) => {
            hookTinyMceClipboard();
            attachToIframes(rootNode || document);
            scheduleDeferredIframeScan(250);
            scheduleDeferredIframeScan(800);
            scheduleDeferredIframeScan(1800);
        };

        state.teardownClipboardGuard = () => {
            document.removeEventListener('focusin', onFocusIn, true);
            window.removeEventListener('blur', onWindowBlurForIframe);
            if (domObserver) {
                domObserver.disconnect();
                domObserver = null;
            }
            tinyApiTeardowns.forEach((fn) => fn());
            tinyApiTeardowns.length = 0;
            pendingScanTimers.forEach((timerId) => window.clearTimeout(timerId));
            pendingScanTimers.clear();
            registeredDocs.forEach((entry) => {
                if (typeof entry.teardown === 'function') {
                    entry.teardown();
                }
            });
            registeredDocs.clear();
            if (state.clipboardToastTimer !== null) {
                window.clearTimeout(state.clipboardToastTimer);
                state.clipboardToastTimer = null;
            }
            if (state.clipboardToastHideTimer !== null) {
                window.clearTimeout(state.clipboardToastHideTimer);
                state.clipboardToastHideTimer = null;
            }
            dismissPrivacyVeil(true);
            if (veilPromptEl && veilPromptEl.parentNode) {
                veilPromptEl.parentNode.removeChild(veilPromptEl);
            }
            veilPromptEl = null;
            if (document.body) {
                document.body.classList.remove(
                    'quizaccess-triview-noprint',
                    'quizaccess-triview-noclipboard',
                    'quizaccess-triview-screenshot-veil',
                    'quizaccess-triview-modifier-veil'
                );
            }
        };
    };

    const setupWatermarkGuard = () => {
        if (!reqWatermark || typeof state.teardownWatermarkGuard === 'function' || !document.body) {
            return;
        }

        let currentDataUrl = buildWatermarkTileDataUrl(watermark, new Date());
        if (!currentDataUrl) {
            return;
        }

        let watermarkEl = null;
        let restoring = false;
        let bodyObserver = null;
        let attrObserver = null;
        let refreshTimer = null;

        const observeWatermarkEl = (el) => {
            if (!attrObserver || !el || state.destroyed) {
                return;
            }
            attrObserver.observe(el, {
                attributes: true,
                attributeFilter: ['style', 'class', 'hidden'],
            });
        };

        const applyWatermarkStyles = (el) => {
            if (!el || state.destroyed || restoring) {
                return;
            }
            restoring = true;
            if (attrObserver) {
                attrObserver.disconnect();
            }
            try {
                if (el.id !== 'quizaccess-triview-watermark') {
                    el.id = 'quizaccess-triview-watermark';
                }
                if (el.className !== 'quizaccess-triview-watermark') {
                    el.className = 'quizaccess-triview-watermark';
                }
                if (el.hasAttribute('hidden')) {
                    el.removeAttribute('hidden');
                }
                el.setAttribute('aria-hidden', 'true');
                el.style.position = 'fixed';
                el.style.inset = '0';
                el.style.zIndex = '10030';
                el.style.pointerEvents = 'none';
                el.style.display = 'block';
                el.style.visibility = 'visible';
                el.style.opacity = '1';
                el.style.backgroundRepeat = 'repeat';
                el.style.backgroundPosition = '0 0';
                el.style.backgroundSize = '360px 210px';
                if (currentDataUrl) {
                    el.style.backgroundImage = `url("${currentDataUrl}")`;
                }
            } finally {
                if (attrObserver) {
                    attrObserver.takeRecords();
                    observeWatermarkEl(el);
                }
                restoring = false;
            }
        };

        const bindAttrObserver = (el) => {
            if (attrObserver) {
                attrObserver.disconnect();
            }
            if (!el || typeof window.MutationObserver !== 'function') {
                return;
            }
            attrObserver = new window.MutationObserver(() => {
                if (!state.destroyed && !restoring) {
                    applyWatermarkStyles(el);
                }
            });
            observeWatermarkEl(el);
        };

        const ensureWatermarkEl = () => {
            if (state.destroyed || !document.body) {
                return;
            }
            let el = watermarkEl && watermarkEl.isConnected
                ? watermarkEl
                : document.getElementById('quizaccess-triview-watermark');
            if (!el) {
                el = document.createElement('div');
                el.id = 'quizaccess-triview-watermark';
            }
            if (!el.isConnected) {
                document.body.appendChild(el);
            }
            applyWatermarkStyles(el);
            if (watermarkEl !== el) {
                watermarkEl = el;
                bindAttrObserver(el);
            }
        };

        ensureWatermarkEl();

        if (typeof window.MutationObserver === 'function' && document.body) {
            bodyObserver = new window.MutationObserver(() => {
                if (!state.destroyed && !restoring && (!watermarkEl || !watermarkEl.isConnected)) {
                    ensureWatermarkEl();
                }
            });
            bodyObserver.observe(document.body, {childList: true});
        }

        refreshTimer = window.setInterval(() => {
            if (state.destroyed) {
                return;
            }
            const nextDataUrl = buildWatermarkTileDataUrl(watermark, new Date());
            if (nextDataUrl) {
                currentDataUrl = nextDataUrl;
            }
            ensureWatermarkEl();
        }, WATERMARK_REFRESH_MS);

        state.teardownWatermarkGuard = () => {
            if (refreshTimer !== null) {
                window.clearInterval(refreshTimer);
                refreshTimer = null;
            }
            if (bodyObserver) {
                bodyObserver.disconnect();
                bodyObserver = null;
            }
            if (attrObserver) {
                attrObserver.disconnect();
                attrObserver = null;
            }
            if (watermarkEl && watermarkEl.parentNode) {
                watermarkEl.parentNode.removeChild(watermarkEl);
            }
            watermarkEl = null;
            state.teardownWatermarkGuard = null;
        };
    };

    const reloadCleanFromTranslate = () => {
        if (state.destroyed) {
            return;
        }
        state.leavingAttempt = true;
        try {
            window.sessionStorage.setItem(`quizaccess_triview_tr_reload_${sessionid}`, '1');
        } catch (err) {
            // Ignore storage quota or private mode errors.
        }
        markFormClean(document.getElementById('responseform'));
        flushAudioClipIfReady(AUDIO_PARTIAL_MIN_MS, false).catch(() => null).finally(() => {
            window.location.reload();
        });
    };

    const setupNoTranslateGuard = () => {
        if (!reqNoTranslate || typeof state.teardownTranslateGuard === 'function') {
            return;
        }

        const preexistingQtextFonts = new WeakSet();
        const boundTranslateIframes = new WeakSet();
        const hookedTinyApis = new WeakSet();
        const hookedTinyEditors = new WeakSet();
        const tinyApiTeardowns = [];
        const pendingScanTimers = new Set();
        let applyingNoTranslate = false;
        let rootAttrObserver = null;
        let domTranslateObserver = null;

        const snapshotPreexistingQtextFonts = (rootNode = document) => {
            if (!rootNode || typeof rootNode.querySelectorAll !== 'function') {
                return;
            }
            rootNode.querySelectorAll('.que .qtext font').forEach((fontEl) => {
                if (!isExcludedFromTranslationDetection(fontEl) && !isTranslatorInjectedFont(fontEl)) {
                    preexistingQtextFonts.add(fontEl);
                }
            });
        };

        const isEditableTinyIframe = (iframe, doc) => {
            if (!doc) {
                return false;
            }
            if (iframe.classList && iframe.classList.contains('tox-edit-area__iframe')) {
                return true;
            }
            if (iframe.id && iframe.id.endsWith('_ifr')) {
                return true;
            }
            if (typeof iframe.closest === 'function' && iframe.closest('.tox-tinymce, .editor_atto, .qtype_essay')) {
                return true;
            }
            if (doc.designMode === 'on') {
                return true;
            }
            return Boolean(
                doc.body &&
                (doc.body.isContentEditable || doc.body.getAttribute('contenteditable') === 'true')
            );
        };

        const applyNoTranslateToIframe = (iframe) => {
            if (!iframe || state.destroyed) {
                return;
            }
            if (typeof state.bindFocusIframe === 'function') {
                state.bindFocusIframe(iframe, false);
            }
            applyNoTranslateToWritingField(iframe);
            if (!boundTranslateIframes.has(iframe)) {
                boundTranslateIframes.add(iframe);
                iframe.addEventListener('load', () => {
                    applyNoTranslateToIframe(iframe);
                });
            }
            try {
                const frameDoc = iframe.contentDocument;
                if (frameDoc && isEditableTinyIframe(iframe, frameDoc)) {
                    ensureNotranslateMeta(frameDoc);
                    markElementNoTranslate(frameDoc.documentElement);
                    applyNoTranslateToWritingField(frameDoc.body);
                }
            } catch (err) {
                // Ignore cross-origin iframes safely.
            }
        };

        const bindTinyEditorNoTranslate = (editor) => {
            if (!editor || editor.removed || state.destroyed || hookedTinyEditors.has(editor)) {
                return;
            }
            hookedTinyEditors.add(editor);

            const applyEditorDoc = () => {
                if (state.destroyed || editor.removed) {
                    return;
                }
                if (editor.iframeElement) {
                    applyNoTranslateToIframe(editor.iframeElement);
                }
                try {
                    const editorDoc = typeof editor.getDoc === 'function' ? editor.getDoc() : null;
                    if (editorDoc) {
                        ensureNotranslateMeta(editorDoc);
                        markElementNoTranslate(editorDoc.documentElement);
                        applyNoTranslateToWritingField(editorDoc.body);
                    }
                } catch (err) {
                    // Ignore TinyMCE iframe doc access warnings.
                }
            };

            applyEditorDoc();
            if (typeof editor.on === 'function') {
                editor.on('init', applyEditorDoc);
                editor.on('PostRender', applyEditorDoc);
                editor.on('focus', applyEditorDoc);
            }
        };

        const hookTinyMceNoTranslate = () => {
            if (state.destroyed) {
                return;
            }
            const editorApi = window.tinyMCE || window.tinymce;
            if (!editorApi) {
                return;
            }
            if (!hookedTinyApis.has(editorApi)) {
                hookedTinyApis.add(editorApi);
                if (typeof editorApi.on === 'function') {
                    const onAddEditor = (evt) => {
                        if (evt && evt.editor) {
                            bindTinyEditorNoTranslate(evt.editor);
                        }
                    };
                    editorApi.on('AddEditor', onAddEditor);
                    tinyApiTeardowns.push(() => {
                        if (typeof editorApi.off === 'function') {
                            try {
                                editorApi.off('AddEditor', onAddEditor);
                            } catch (err) {
                                // Ignore TinyMCE off() cleanup warnings.
                            }
                        }
                    });
                }
            }
            if (typeof editorApi.get === 'function') {
                try {
                    const editors = editorApi.get();
                    if (Array.isArray(editors)) {
                        editors.forEach((ed) => {
                            bindTinyEditorNoTranslate(ed);
                        });
                    }
                } catch (err) {
                    // Ignore TinyMCE editor enumeration warnings.
                }
            }
        };

        const applyNoTranslateLayer1 = (rootNode = document) => {
            if (state.destroyed || applyingNoTranslate) {
                return;
            }
            applyingNoTranslate = true;
            try {
                ensureNotranslateMeta(document);
                markElementNoTranslate(document.documentElement);
                markElementNoTranslate(document.body);
                markElementNoTranslate(document.getElementById('region-main'));
                markElementNoTranslate(document.getElementById('responseform'));

                const scope = (rootNode && typeof rootNode.querySelectorAll === 'function') ? rootNode : document;
                if (rootNode && rootNode.nodeType === 1 && typeof rootNode.matches === 'function') {
                    if (rootNode.matches('.que')) {
                        markElementNoTranslate(rootNode);
                    } else if (rootNode.matches(WRITING_FIELD_SELECTOR)) {
                        applyNoTranslateToWritingField(rootNode);
                    }
                }
                scope.querySelectorAll('.que').forEach((queEl) => {
                    markElementNoTranslate(queEl);
                });
                const fieldScope = (scope === document)
                    ? (document.getElementById('responseform') || document.getElementById('region-main') || document)
                    : scope;
                fieldScope.querySelectorAll(WRITING_FIELD_SELECTOR).forEach((fieldEl) => {
                    if (!fieldEl.closest || !fieldEl.closest('#quizaccess-triview-guard-root')) {
                        applyNoTranslateToWritingField(fieldEl);
                    }
                });
                hookTinyMceNoTranslate();
                fieldScope.querySelectorAll('iframe').forEach((iframe) => {
                    if (
                        (iframe.classList && iframe.classList.contains('tox-edit-area__iframe')) ||
                        (iframe.id && iframe.id.endsWith('_ifr')) ||
                        (typeof iframe.closest === 'function' &&
                            iframe.closest('#responseform, .que, .tox-tinymce, .editor_atto, .qtype_essay'))
                    ) {
                        applyNoTranslateToIframe(iframe);
                    }
                });
            } finally {
                if (rootAttrObserver) {
                    rootAttrObserver.takeRecords();
                }
                applyingNoTranslate = false;
            }
        };

        const stopTranslateRecheckTimer = () => {
            if (state.translateRecheckTimer !== null) {
                window.clearInterval(state.translateRecheckTimer);
                state.translateRecheckTimer = null;
            }
        };

        const evaluateTranslationState = () => {
            if (state.destroyed || state.leavingAttempt || state.spaNavigating) {
                return;
            }
            const detection = detectActiveTranslationInDom(preexistingQtextFonts);
            if (detection) {
                const wasOpen = state.translateAlertOpen;
                state.translateAlertOpen = true;
                state.translateDetectedDetail = detection.detail;
                if (!wasOpen) {
                    state.translateCount += 1;
                    try {
                        window.sessionStorage.setItem(
                            `quizaccess_triview_tr_cnt_${sessionid}`,
                            String(state.translateCount)
                        );
                    } catch (err) {
                        // Ignore storage quota or private mode errors.
                    }
                    const now = Date.now();
                    if (now >= state.translateCooldownUntil) {
                        state.translateCooldownUntil = now + TRANSLATE_COOLDOWN_MS;
                        try {
                            window.sessionStorage.setItem(
                                `quizaccess_triview_tr_cd_${sessionid}`,
                                String(state.translateCooldownUntil)
                            );
                        } catch (err) {
                            // Ignore storage quota or private mode errors.
                        }
                        state.translateIncidentLogged = true;
                        const noteTemplate = strings.translateIncidentNote ||
                            'Automatic page translation detected ({detail}, events: {count}).';
                        const humanNote = noteTemplate
                            .replace('{detail}', detection.detail)
                            .replace('{count}', String(state.translateCount));
                        logIncident('translate', 'translate_detected', true, humanNote);
                    }
                    if (state.translateRecheckTimer === null) {
                        state.translateRecheckTimer = window.setInterval(evaluateTranslationState, TRANSLATE_RECHECK_MS);
                    }
                }
                if (typeof syncOverlayUI === 'function') {
                    syncOverlayUI();
                }
                return;
            }

            if (state.translateAlertOpen) {
                state.translateAlertOpen = false;
                state.translateDetectedDetail = '';
                stopTranslateRecheckTimer();
                applyNoTranslateLayer1(document);
                if (state.translateIncidentLogged) {
                    state.translateIncidentLogged = false;
                    logIncident(
                        'translate',
                        'translate_restored',
                        false,
                        strings.translateRestoredNote ||
                            'Automatic translation disabled and original exam language restored.'
                    );
                }
                if (typeof syncOverlayUI === 'function') {
                    syncOverlayUI();
                }
                return;
            }

            let pendingCleanReload = false;
            try {
                if (window.sessionStorage.getItem(`quizaccess_triview_tr_reload_${sessionid}`) === '1') {
                    window.sessionStorage.removeItem(`quizaccess_triview_tr_reload_${sessionid}`);
                    pendingCleanReload = true;
                }
            } catch (err) {
                pendingCleanReload = false;
            }
            if (pendingCleanReload) {
                logIncident(
                    'translate',
                    'translate_restored',
                    false,
                    strings.translateRestoredNote ||
                        'Automatic translation disabled and original exam language restored.'
                );
            }
        };

        const scheduleTranslationCheck = () => {
            if (state.destroyed || state.leavingAttempt) {
                return;
            }
            if (state.translateDebounceTimer !== null) {
                window.clearTimeout(state.translateDebounceTimer);
            }
            state.translateDebounceTimer = window.setTimeout(() => {
                state.translateDebounceTimer = null;
                evaluateTranslationState();
            }, TRANSLATE_DEBOUNCE_MS);
        };

        const scheduleDeferredTranslateScan = (delayMs) => {
            const timerId = window.setTimeout(() => {
                pendingScanTimers.delete(timerId);
                if (!state.destroyed) {
                    applyNoTranslateLayer1(document);
                }
            }, delayMs);
            pendingScanTimers.add(timerId);
        };

        snapshotPreexistingQtextFonts(document);
        applyNoTranslateLayer1(document);

        if (typeof window.MutationObserver === 'function') {
            rootAttrObserver = new window.MutationObserver((mutations) => {
                if (applyingNoTranslate || state.destroyed || state.spaNavigating) {
                    return;
                }
                if (Array.isArray(mutations) && mutations.length && mutations.every(isTriviewOnlyBodyClassMutation)) {
                    return;
                }
                applyNoTranslateLayer1(document);
                scheduleTranslationCheck();
            });
            const rootAttrOptions = {
                attributes: true,
                attributeOldValue: true,
                attributeFilter: ['class', 'translate', '_msttexthash', '_mstmutation', 'data-immersive-translate-walked'],
            };
            if (document.documentElement) {
                rootAttrObserver.observe(document.documentElement, rootAttrOptions);
            }
            if (document.body) {
                rootAttrObserver.observe(document.body, rootAttrOptions);

                const isInsideGuardRoot = (node) => Boolean(
                    node &&
                    node.nodeType === 1 &&
                    typeof node.closest === 'function' &&
                    node.closest('#quizaccess-triview-guard-root')
                );

                const hasQuizFormOrEditorNode = (node) => Boolean(
                    node.tagName === 'IFRAME' ||
                    (typeof node.matches === 'function' &&
                        node.matches('.que, textarea, input, .tox-tinymce, .editor_atto')) ||
                    (typeof node.querySelector === 'function' &&
                        node.querySelector('iframe, .que, textarea, input, .tox-tinymce, .editor_atto'))
                );

                const inspectAddedMutationNodes = (addedNodes) => {
                    let shouldCheckTranslate = false;
                    let foundNewFormNodes = false;
                    if (!addedNodes || !addedNodes.length) {
                        return {shouldCheckTranslate, foundNewFormNodes};
                    }
                    for (let j = 0; j < addedNodes.length; j++) {
                        const node = addedNodes[j];
                        if (!node || node.nodeType !== 1 || isInsideGuardRoot(node)) {
                            continue;
                        }
                        shouldCheckTranslate = true;
                        if (hasQuizFormOrEditorNode(node)) {
                            foundNewFormNodes = true;
                        }
                    }
                    return {shouldCheckTranslate, foundNewFormNodes};
                };

                const analyzeTranslateMutation = (mutation) => {
                    if (isInsideGuardRoot(mutation.target)) {
                        return {shouldCheckTranslate: false, foundNewFormNodes: false};
                    }
                    if (mutation.type === 'attributes') {
                        const checkAttr = Boolean(
                            mutation.target &&
                            mutation.target.nodeType === 1 &&
                            !isExcludedFromTranslationDetection(mutation.target)
                        );
                        return {shouldCheckTranslate: checkAttr, foundNewFormNodes: false};
                    }
                    if (mutation.type !== 'childList') {
                        return {shouldCheckTranslate: false, foundNewFormNodes: false};
                    }
                    const addedInfo = inspectAddedMutationNodes(mutation.addedNodes);
                    const removedWhileAlert = Boolean(
                        state.translateAlertOpen &&
                        mutation.removedNodes &&
                        mutation.removedNodes.length
                    );
                    return {
                        shouldCheckTranslate: addedInfo.shouldCheckTranslate || removedWhileAlert,
                        foundNewFormNodes: addedInfo.foundNewFormNodes,
                    };
                };

                domTranslateObserver = new window.MutationObserver((mutations) => {
                    if (applyingNoTranslate || state.destroyed || state.spaNavigating) {
                        return;
                    }
                    let shouldCheckTranslate = false;
                    let foundNewFormNodes = false;

                    for (let i = 0; i < mutations.length; i++) {
                        const result = analyzeTranslateMutation(mutations[i]);
                        if (result.shouldCheckTranslate) {
                            shouldCheckTranslate = true;
                        }
                        if (result.foundNewFormNodes) {
                            foundNewFormNodes = true;
                        }
                    }

                    if (foundNewFormNodes) {
                        applyNoTranslateLayer1(document);
                        scheduleDeferredTranslateScan(250);
                    }
                    if (shouldCheckTranslate) {
                        scheduleTranslationCheck();
                    }
                });
                domTranslateObserver.observe(document.body, {
                    childList: true,
                    subtree: true,
                    attributes: true,
                    attributeFilter: ['_msttexthash', '_mstmutation', 'data-immersive-translate-walked'],
                });
            }
        }

        state.refreshNoTranslate = (rootNode) => {
            snapshotPreexistingQtextFonts(rootNode || document);
            applyNoTranslateLayer1(rootNode || document);
            scheduleDeferredTranslateScan(250);
            scheduleDeferredTranslateScan(800);
            scheduleDeferredTranslateScan(1800);
        };
        state.scheduleTranslationCheck = scheduleTranslationCheck;
        state.evaluateTranslationNow = evaluateTranslationState;

        state.teardownTranslateGuard = () => {
            if (rootAttrObserver) {
                rootAttrObserver.disconnect();
                rootAttrObserver = null;
            }
            if (domTranslateObserver) {
                domTranslateObserver.disconnect();
                domTranslateObserver = null;
            }
            if (state.translateDebounceTimer !== null) {
                window.clearTimeout(state.translateDebounceTimer);
                state.translateDebounceTimer = null;
            }
            stopTranslateRecheckTimer();
            tinyApiTeardowns.forEach((fn) => fn());
            tinyApiTeardowns.length = 0;
            pendingScanTimers.forEach((timerId) => window.clearTimeout(timerId));
            pendingScanTimers.clear();
            if (document.body) {
                document.body.classList.remove('quizaccess-triview-notranslate');
            }
        };
    };

    const syncOverlayChannelBadges = () => {
        const webcamPending = reqWebcam && !state.webcamOk && !state.webcamInitialized && !state.incidentOpen.webcam;
        const screenPending = reqScreenEffective && !state.screenOk && !state.screenInitialized && !state.incidentOpen.screen;
        const sidecamPending = reqSidecam && !state.sidecamOk && !state.incidentOpen.sidecam;
        const audioPending = reqAudio && !state.audioOk && !state.audioInitialized && !state.incidentOpen.audio;

        setChannelBadge('webcam', state.webcamOk, webcamPending);
        setChannelBadge('screen', state.screenOk, screenPending);
        setChannelBadge('sidecam', state.sidecamOk, sidecamPending);
        setChannelBadge('audio', state.audioOk, audioPending);
    };

    const canAutoRefreshSidecamQr = () => (
        !state.sidecamQrLoaded &&
        !state.sidecamQrLoading &&
        Date.now() >= state.sidecamQrNextAutoRetryAt
    );

    const syncOverlayActionControls = (allOk) => {
        if (hudDot) {
            hudDot.classList.toggle('is-paused', !allOk);
        }
        if (hudState) {
            hudState.textContent = allOk ? '' : (strings.statusPaused || 'Interrupted');
            hudState.classList.toggle('quizaccess-triview-hidden', allOk);
        }
        if (screenBtn) {
            screenBtn.classList.toggle('quizaccess-triview-hidden', !(reqScreenEffective && !state.screenOk));
        }
        if (webcamBtn) {
            webcamBtn.classList.toggle('quizaccess-triview-hidden', !(reqWebcam && !state.webcamOk));
        }
        if (audioBtn) {
            audioBtn.classList.toggle('quizaccess-triview-hidden', !(reqAudio && !state.audioOk));
        }
        if (sidecamBoxEl) {
            const showSidecamBox = Boolean(reqSidecam && !state.sidecamOk);
            sidecamBoxEl.classList.toggle('quizaccess-triview-hidden', !showSidecamBox);
            if (showSidecamBox && canAutoRefreshSidecamQr()) {
                refreshMobileQr(false);
            }
        }
    };

    const syncOverlayLockTitle = (isInitialScreenPrompt, isFocusOnlyAlert, isTranslateOnlyAlert) => {
        if (lockTitleEl) {
            if (isInitialScreenPrompt) {
                lockTitleEl.textContent = strings.screenTitle || strings.lockTitle || 'Entire screen sharing required';
            } else if (isTranslateOnlyAlert) {
                lockTitleEl.textContent = strings.translateAlertTitle || 'Automatic translation detected';
            } else if (isFocusOnlyAlert) {
                lockTitleEl.textContent = strings.focusAlertTitle || 'Attention — You left the exam window';
            } else {
                lockTitleEl.textContent = strings.lockTitle || 'Exam Paused';
            }
        }
        if (lockSubtitleEl) {
            if (isInitialScreenPrompt) {
                lockSubtitleEl.textContent = '';
                lockSubtitleEl.classList.add('quizaccess-triview-hidden');
            } else if (isTranslateOnlyAlert) {
                lockSubtitleEl.textContent = strings.translateAlertSubtitle ||
                    'Disable automatic browser or extension translation to continue';
                lockSubtitleEl.classList.remove('quizaccess-triview-hidden');
            } else if (isFocusOnlyAlert) {
                lockSubtitleEl.textContent = strings.focusAlertSubtitle || 'Tab or window switch detected';
                lockSubtitleEl.classList.remove('quizaccess-triview-hidden');
            } else {
                lockSubtitleEl.textContent = strings.lockSubtitle || 'Monitoring source interrupted';
                lockSubtitleEl.classList.remove('quizaccess-triview-hidden');
            }
        }
    };

    const resolveOverlayLockMessage = (isFocusAlert, isFocusOnlyAlert, isTranslateAlert, isTranslateOnlyAlert) => {
        if (isTranslateOnlyAlert) {
            return strings.translateAlertMessage || (
                'Automatic browser or extension translation is not permitted during this exam. ' +
                'Disable the translator for this site to continue.'
            );
        }
        if (isFocusOnlyAlert) {
            return state.focusLockMessage || strings.focusAlertMessage || '';
        }
        const translateFallback = isTranslateAlert ? (strings.translateAlertMessage || '') : '';
        const focusFallback = isFocusAlert ? state.focusLockMessage : '';
        return state.lockReason || translateFallback || focusFallback || strings.screenPrompt || '';
    };

    const syncOverlayFocusSection = (showFocusAlert) => {
        if (focusBoxEl && focusCountEl) {
            if (showFocusAlert) {
                focusCountEl.textContent = (strings.focusAlertCount || 'Exits detected in this attempt: {count}')
                    .replace('{count}', String(state.focusLossCount));
                focusBoxEl.classList.remove('quizaccess-triview-hidden');
            } else {
                focusCountEl.textContent = '';
                focusBoxEl.classList.add('quizaccess-triview-hidden');
            }
        }
        if (focusAckBtn) {
            focusAckBtn.classList.toggle('quizaccess-triview-hidden', !showFocusAlert);
        }
    };

    const syncOverlayTranslateSection = (showTranslateAlert) => {
        if (translateBoxEl && translateDetailEl) {
            if (showTranslateAlert) {
                const countText = (strings.translateAlertCount || 'Translation events detected in this attempt: {count}')
                    .replace('{count}', String(state.translateCount));
                translateDetailEl.textContent = state.translateDetectedDetail
                    ? `${countText} (${state.translateDetectedDetail})`
                    : countText;
                translateBoxEl.classList.remove('quizaccess-triview-hidden');
            } else {
                translateDetailEl.textContent = '';
                translateBoxEl.classList.add('quizaccess-triview-hidden');
            }
        }
        if (translateReloadBtn) {
            translateReloadBtn.classList.toggle('quizaccess-triview-hidden', !showTranslateAlert);
        }
    };

    const syncOverlayLockDetails = (isFocusAlert, isFocusOnlyAlert, isTranslateAlert, isTranslateOnlyAlert) => {
        if (lockMsgEl) {
            lockMsgEl.textContent = resolveOverlayLockMessage(
                isFocusAlert, isFocusOnlyAlert, isTranslateAlert, isTranslateOnlyAlert
            );
        }
        syncOverlayFocusSection(isFocusAlert);
        syncOverlayTranslateSection(isTranslateAlert);
    };

    syncOverlayUI = () => {
        const sourcesOk = state.webcamOk && state.screenOk && state.sidecamOk && state.audioOk;
        const allOk = sourcesOk && !state.focusAlertOpen && !state.translateAlertOpen;
        document.body.classList.toggle('quizaccess-triview-locked', !allOk);

        updateHudMicUI(0, AUDIO_THRESHOLDS[audioSensitivity] || AUDIO_THRESHOLDS.medium);
        syncHudWebcamUI();

        if (!overlayEl) {
            return;
        }

        syncOverlayChannelBadges();
        syncOverlayActionControls(allOk);

        if (allOk) {
            syncOverlayFocusSection(false);
            syncOverlayTranslateSection(false);
            overlayEl.classList.add('quizaccess-triview-hidden');
            return;
        }

        const isInitialScreenPrompt = (
            !state.screenInitialized &&
            reqScreenEffective &&
            !state.screenOk &&
            !state.incidentOpen.screen
        );
        const isTranslateAlert = Boolean(state.translateAlertOpen);
        const isTranslateOnlyAlert = Boolean(isTranslateAlert && sourcesOk && !isInitialScreenPrompt);
        const isFocusAlert = Boolean(state.focusAlertOpen && !isInitialScreenPrompt);
        const isFocusOnlyAlert = Boolean(isFocusAlert && sourcesOk && !isTranslateAlert);

        syncOverlayLockTitle(isInitialScreenPrompt, isFocusOnlyAlert, isTranslateOnlyAlert);
        syncOverlayLockDetails(isFocusAlert, isFocusOnlyAlert, isTranslateAlert, isTranslateOnlyAlert);
        overlayEl.classList.remove('quizaccess-triview-hidden');
    };

    const refreshMobileQr = (force = false) => {
        if (!reqSidecam || state.destroyed || state.sidecamQrLoading) {
            return Promise.resolve();
        }
        if (force) {
            state.sidecamQrNextAutoRetryAt = 0;
        }
        if (!force && (state.sidecamQrLoaded || Date.now() < state.sidecamQrNextAutoRetryAt)) {
            return Promise.resolve();
        }
        state.sidecamQrLoading = true;
        state.sidecamQrError = '';
        if (sidecamRefreshBtn) {
            sidecamRefreshBtn.disabled = true;
        }
        if (sidecamFeedbackEl) {
            sidecamFeedbackEl.textContent = '';
            sidecamFeedbackEl.classList.add('quizaccess-triview-hidden');
            sidecamFeedbackEl.classList.remove('is-error');
        }
        if (sidecamQrEl && !sidecamQrEl.querySelector('svg, img')) {
            const statusSpan = document.createElement('span');
            statusSpan.className = 'quizaccess-triview-lock-qr-status';
            statusSpan.textContent = strings.sidecamQrLoading || 'Generating reconnection QR code...';
            sidecamQrEl.innerHTML = '';
            sidecamQrEl.appendChild(statusSpan);
        }

        return Promise.resolve(Ajax.call(
            [{
                methodname: 'quizaccess_triview_refresh_mobile_qr',
                args: {
                    cmid,
                    sessionid,
                    revokeexisting: Boolean(force),
                },
            }],
            true,
            true,
            true,
            SIDECAM_QR_TIMEOUT_MS
        )[0]).then((res) => {
            if (state.destroyed) {
                return res;
            }
            state.sidecamQrHtml = res.qrsvg || '';
            state.sidecamQrDataUri = res.qrdatauri || '';
            state.sidecamQrError = '';
            state.sidecamQrLoaded = true;
            state.sidecamQrNextAutoRetryAt = 0;
            renderQrIntoContainer(
                sidecamQrEl,
                state.sidecamQrHtml,
                state.sidecamQrDataUri,
                strings.sidecamQrAlt || 'QR code to reconnect mobile side camera'
            );
            return res;
        }).catch((err) => {
            window.console.error('[quizaccess_triview] quizaccess_triview_refresh_mobile_qr failed:', err);
            const errMsg = (err && err.message) ||
                strings.sidecamQrError || 'Could not generate reconnection QR code. Please try again.';
            state.sidecamQrError = errMsg;
            if (!force) {
                state.sidecamQrNextAutoRetryAt = Date.now() + SIDECAM_QR_RETRY_COOLDOWN_MS;
            }
            if (sidecamFeedbackEl) {
                sidecamFeedbackEl.textContent = errMsg;
                sidecamFeedbackEl.classList.remove('quizaccess-triview-hidden');
                sidecamFeedbackEl.classList.add('is-error');
            }
            if (sidecamQrEl && !sidecamQrEl.querySelector('svg, img')) {
                sidecamQrEl.innerHTML = '';
            }
        }).finally(() => {
            state.sidecamQrLoading = false;
            if (sidecamRefreshBtn) {
                sidecamRefreshBtn.disabled = false;
            }
        });
    };

    const scheduleCaptureLoop = (sourceType) => {
        if (state.destroyed) {
            return;
        }
        const timerKey = sourceType === 'screen' ? 'screenTimer' : 'webcamTimer';
        if (state[timerKey] !== null) {
            window.clearTimeout(state[timerKey]);
        }
        state[timerKey] = window.setTimeout(() => {
            state[timerKey] = null;
            if (state.destroyed) {
                return;
            }
            const isOk = sourceType === 'screen' ? state.screenOk : state.webcamOk;
            const video = sourceType === 'screen' ? state.screenVideo : state.webcamVideo;
            const uploadPromise = (isOk && video) ? uploadCapture(sourceType, video) : Promise.resolve();
            uploadPromise.catch(() => null).finally(() => {
                if (!state.destroyed) {
                    scheduleCaptureLoop(sourceType);
                }
            });
        }, jitterDelayMs(shotInterval));
    };

    const startSourceCaptureCycle = (sourceType) => {
        if (state.destroyed) {
            return;
        }
        clearSourceTimers(sourceType);
        const initKey = sourceType === 'screen' ? 'screenInitTimer' : 'webcamInitTimer';
        state[initKey] = window.setTimeout(() => {
            state[initKey] = null;
            if (state.destroyed) {
                return;
            }
            const isOk = sourceType === 'screen' ? state.screenOk : state.webcamOk;
            const video = sourceType === 'screen' ? state.screenVideo : state.webcamVideo;
            const initialPromise = (isOk && video) ? uploadCapture(sourceType, video) : Promise.resolve();
            initialPromise.catch(() => null).finally(() => {
                if (!state.destroyed) {
                    scheduleCaptureLoop(sourceType);
                }
            });
        }, computeInitialCaptureDelayMs(sourceType));
    };

    const triggerInterruption = (sourceType, eventType, reasonMsg) => {
        if (sourceType === 'webcam') {
            state.webcamOk = false;
        } else if (sourceType === 'screen') {
            state.screenOk = false;
        } else if (sourceType === 'sidecam') {
            state.sidecamOk = false;
        } else if (sourceType === 'audio') {
            state.audioOk = false;
        }
        const wasOpen = Boolean(state.incidentOpen[sourceType]);
        state.incidentOpen[sourceType] = true;
        state.lockReason = reasonMsg;
        syncOverlayUI();

        if (!wasOpen) {
            logIncident(sourceType, eventType, true, reasonMsg);
        }
        if (sourceType === 'sidecam' && canAutoRefreshSidecamQr()) {
            refreshMobileQr(false);
        }
    };

    const computeRemainingLockReason = () => {
        if (!state.screenOk) {
            if (!state.screenInitialized && !state.incidentOpen.screen) {
                return strings.screenPrompt || strings.lockMessageScreen || '';
            }
            if (state.incidentOpen.screen && state.lockReason) {
                return state.lockReason;
            }
            return strings.lockMessageScreen || '';
        }
        if (!state.webcamOk) {
            return strings.lockMessageWebcam || '';
        }
        if (!state.audioOk) {
            return resolveGuardAudioError(strings);
        }
        if (!state.sidecamOk) {
            return strings.lockMessageHeartbeat || '';
        }
        return '';
    };

    const resolveInterruption = (sourceType) => {
        if (sourceType === 'webcam') {
            state.webcamOk = true;
        } else if (sourceType === 'screen') {
            state.screenOk = true;
        } else if (sourceType === 'audio') {
            state.audioOk = true;
        } else if (sourceType === 'sidecam') {
            state.sidecamOk = true;
            state.sidecamQrLoaded = false;
            state.sidecamQrHtml = '';
            state.sidecamQrDataUri = '';
            state.sidecamQrError = '';
            state.sidecamQrNextAutoRetryAt = 0;
            if (sidecamQrEl) {
                sidecamQrEl.innerHTML = '';
            }
            if (sidecamFeedbackEl) {
                sidecamFeedbackEl.textContent = '';
                sidecamFeedbackEl.classList.add('quizaccess-triview-hidden');
                sidecamFeedbackEl.classList.remove('is-error');
            }
        }
        if (state.incidentOpen[sourceType]) {
            state.incidentOpen[sourceType] = false;
            logIncident(sourceType, 'source_restored', false, '');
        }
        state.lockReason = computeRemainingLockReason();
        syncOverlayUI();
    };

    const clearSourceMuteTimer = (timerKey) => {
        if (state[timerKey] !== null) {
            window.clearTimeout(state[timerKey]);
            state[timerKey] = null;
        }
    };

    const scheduleTrackMuteInterruption = (opts) => {
        const {sourceType, timerKey, streamKey, stream, track, isReadyFn, eventType, message} = opts;
        clearSourceMuteTimer(timerKey);
        const delayMs = (state.mediaPickerCount > 0 || Date.now() < state.mediaPickerGraceUntil) ? 1500 : 600;
        state[timerKey] = window.setTimeout(() => {
            state[timerKey] = null;
            if (state.destroyed || state[streamKey] !== stream || !isReadyFn()) {
                return;
            }
            if (track.muted || track.readyState !== 'live') {
                triggerInterruption(sourceType, eventType, message);
            } else if (sourceType === 'audio') {
                resolveInterruption('audio');
            }
        }, delayMs);
    };

    const attachWebcamStream = (stream) => {
        if (state.destroyed) {
            stopStream(stream);
            return Promise.resolve(null);
        }
        state.webcamStream = stream;
        if (window.__triviewStreams) {
            window.__triviewStreams.webcamStream = stream;
        }
        const track = stream.getVideoTracks()[0];
        if (!track) {
            stopStream(stream);
            state.webcamStream = null;
            return Promise.reject(new Error('Missing webcam video track'));
        }
        track.addEventListener('ended', () => {
            if (state.destroyed || state.webcamStream !== stream) {
                return;
            }
            clearSourceMuteTimer('webcamMuteCheckTimer');
            cleanupSourceMedia('webcam');
            triggerInterruption('webcam', 'webcam_stopped', strings.lockMessageWebcam || 'Webcam ended.');
        });
        track.addEventListener('mute', () => {
            if (state.destroyed || state.webcamStream !== stream || !state.webcamInitialized) {
                return;
            }
            scheduleTrackMuteInterruption({
                sourceType: 'webcam',
                timerKey: 'webcamMuteCheckTimer',
                streamKey: 'webcamStream',
                stream,
                track,
                isReadyFn: () => state.webcamInitialized,
                eventType: 'webcam_stopped',
                message: strings.lockMessageWebcam || 'Webcam muted.',
            });
        });
        track.addEventListener('unmute', () => {
            clearSourceMuteTimer('webcamMuteCheckTimer');
            if (state.destroyed || state.webcamStream !== stream) {
                return;
            }
            if (track.readyState === 'live') {
                resolveInterruption('webcam');
            }
        });
        return bindStreamToVideo(stream, 'webcam').then((video) => {
            if (state.destroyed || state.webcamStream !== stream) {
                disposeVideo(video);
                return null;
            }
            state.webcamVideo = video;
            state.webcamInitialized = true;
            if (hudCamVideo) {
                hudCamVideo.srcObject = stream;
                safePlayVideo(hudCamVideo);
            }
            resolveInterruption('webcam');
            startSourceCaptureCycle('webcam');
            return video;
        }).catch((err) => {
            window.console.error('[quizaccess_triview] attempt webcam bind failed:', err);
            cleanupSourceMedia('webcam');
            triggerInterruption('webcam', 'webcam_stopped', strings.lockMessageWebcam || 'Webcam access denied.');
        });
    };

    let startCombinedMobileMedia = null;

    const startWebcam = () => {
        if (!reqWebcam || state.destroyed) {
            return Promise.resolve();
        }
        if (isMobileDevice && reqAudio && typeof startCombinedMobileMedia === 'function') {
            return startCombinedMobileMedia();
        }
        if (!navigator.mediaDevices || typeof navigator.mediaDevices.getUserMedia !== 'function') {
            triggerInterruption('webcam', 'webcam_stopped', strings.lockMessageWebcam || 'Webcam unavailable.');
            return Promise.resolve();
        }
        cleanupSourceMedia('webcam');
        acquireMediaPicker();
        return navigator.mediaDevices.getUserMedia({
            video: {
                facingMode: 'user',
                width: {ideal: WEBCAM_MAX_W},
                height: {ideal: WEBCAM_MAX_H},
            },
            audio: false,
        }).then((stream) => attachWebcamStream(stream)).catch((err) => {
            window.console.error('[quizaccess_triview] attempt webcam start failed:', err);
            cleanupSourceMedia('webcam');
            triggerInterruption('webcam', 'webcam_stopped', strings.lockMessageWebcam || 'Webcam access denied.');
        }).finally(() => {
            releaseMediaPicker();
        });
    };

    const activateMobileFallback = () => {
        state.isFallbackMobile = true;
        reqScreenEffective = false;
        state.screenInitialized = true;
        state.incidentOpen.screen = false;
        state.screenOk = true;
        cleanupSourceMedia('screen');
        if (overlayRoot) {
            const screenChannelRow = overlayRoot.querySelector('.quizaccess-triview-lock-channel[data-channel="screen"]');
            if (screenChannelRow) {
                screenChannelRow.classList.add('quizaccess-triview-hidden');
            }
        }
        if (screenBtn) {
            screenBtn.classList.add('quizaccess-triview-hidden');
        }
        setupSpaNavigation();
        setupMobileSplitScreenGuard();
        if (!state.fallbackLogged) {
            state.fallbackLogged = true;
            logIncident(
                'screen',
                'mobile_fallback_active',
                false,
                strings.mobileFallbackNote || 'Authorized mobile contingency active: screen capture exempted.'
            );
        }
        resolveInterruption('screen');
    };

    const startScreenShare = () => {
        if (!reqScreenEffective || state.destroyed) {
            return Promise.resolve();
        }
        if (!navigator.mediaDevices || typeof navigator.mediaDevices.getDisplayMedia !== 'function') {
            if (canUseMobileFallback && isMobileDevice) {
                activateMobileFallback();
                return Promise.resolve();
            }
            triggerInterruption(
                'screen',
                'screen_stopped',
                resolveGuardScreenError(strings, strings.lockMessageScreen || 'Screen share unavailable.')
            );
            return Promise.resolve();
        }
        cleanupSourceMedia('screen');
        if (screenBtn) {
            screenBtn.disabled = true;
        }
        acquireMediaPicker();
        // Must be called synchronously inside the click gesture so browsers grant transient user activation.
        return navigator.mediaDevices.getDisplayMedia({
            video: {
                displaySurface: 'monitor',
            },
            audio: false,
        }).then((stream) => {
            if (state.destroyed) {
                stopStream(stream);
                return null;
            }
            const track = stream.getVideoTracks()[0];
            if (!track) {
                stopStream(stream);
                throw new Error('Missing screen video track');
            }
            const settings = typeof track.getSettings === 'function' ? track.getSettings() : {};
            const displaySurface = typeof settings.displaySurface === 'string' ? settings.displaySurface : '';
            if (strictMonitor && displaySurface !== '' && displaySurface !== 'monitor') {
                stopStream(stream);
                triggerInterruption(
                    'screen',
                    'wrong_surface',
                    strings.noFullMonitor || strings.lockMessageScreen || 'Entire monitor share is required.'
                );
                return null;
            }
            state.screenStream = stream;
            if (window.__triviewStreams) {
                window.__triviewStreams.screenStream = stream;
            }
            track.addEventListener('ended', () => {
                if (state.destroyed || state.screenStream !== stream) {
                    return;
                }
                clearSourceMuteTimer('screenMuteCheckTimer');
                cleanupSourceMedia('screen');
                triggerInterruption('screen', 'screen_stopped', strings.lockMessageScreen || 'Screen sharing stopped.');
            });
            track.addEventListener('mute', () => {
                if (state.destroyed || state.screenStream !== stream || !state.screenInitialized) {
                    return;
                }
                scheduleTrackMuteInterruption({
                    sourceType: 'screen',
                    timerKey: 'screenMuteCheckTimer',
                    streamKey: 'screenStream',
                    stream,
                    track,
                    isReadyFn: () => state.screenInitialized,
                    eventType: 'screen_stopped',
                    message: strings.lockMessageScreen || 'Screen sharing muted.',
                });
            });
            track.addEventListener('unmute', () => {
                clearSourceMuteTimer('screenMuteCheckTimer');
                if (state.destroyed || state.screenStream !== stream) {
                    return;
                }
                if (track.readyState === 'live') {
                    resolveInterruption('screen');
                }
            });
            return bindStreamToVideo(stream, 'screen');
        }).then((video) => {
            if (!video) {
                return null;
            }
            if (state.destroyed || state.screenStream !== video.srcObject) {
                disposeVideo(video);
                return null;
            }
            state.screenVideo = video;
            state.screenInitialized = true;
            resolveInterruption('screen');
            startSourceCaptureCycle('screen');
            return video;
        }).catch((err) => {
            const isFallbackError = Boolean(
                err && (err.name === 'NotSupportedError' || err.name === 'InvalidStateError')
            );
            if (canUseMobileFallback && isMobileDevice && isFallbackError) {
                activateMobileFallback();
                return;
            }
            window.console.error('[quizaccess_triview] attempt screen share failed:', err);
            cleanupSourceMedia('screen');
            if (state.screenInitialized) {
                triggerInterruption('screen', 'screen_stopped', strings.lockMessageScreen || 'Screen share cancelled.');
            } else {
                state.screenOk = false;
                if (!state.incidentOpen.screen) {
                    state.lockReason = resolveGuardScreenError(
                        strings,
                        strings.screenDenied || strings.lockMessageScreen || strings.screenPrompt || ''
                    );
                }
                syncOverlayUI();
            }
        }).finally(() => {
            releaseMediaPicker();
            if (screenBtn) {
                screenBtn.disabled = false;
            }
        });
    };

    let pollSidecam = null;

    const scheduleNextSidecamPoll = () => {
        if (!reqSidecam || state.destroyed) {
            return;
        }
        if (state.sidecamTimer !== null) {
            window.clearTimeout(state.sidecamTimer);
        }
        state.sidecamTimer = window.setTimeout(() => {
            state.sidecamTimer = null;
            if (!state.destroyed && typeof pollSidecam === 'function') {
                pollSidecam();
            }
        }, computeSidecamPollDelayMs(state.sidecamOk));
    };

    pollSidecam = () => {
        if (!reqSidecam || state.destroyed || state.sidecamPollInFlight) {
            return;
        }
        state.sidecamPollInFlight = true;
        Promise.resolve(Ajax.call(
            [{
                methodname: 'quizaccess_triview_get_session_status',
                args: {
                    cmid,
                    sessionid,
                },
            }],
            true,
            true,
            true,
            SIDECAM_POLL_TIMEOUT_MS
        )[0]).then((res) => {
            if (state.destroyed) {
                return res;
            }
            const healthy = !res.expired &&
                Boolean(res.mobilepaired) &&
                Boolean(res.heartbeatfresh) &&
                Number(res.secondsago) >= 0 &&
                Number(res.secondsago) <= SIDECAM_TOLERANCE_SEC;

            if (healthy) {
                state.sidecamInitialized = true;
                resolveInterruption('sidecam');
            } else if (state.sidecamInitialized) {
                triggerInterruption(
                    'sidecam',
                    'heartbeat_lost',
                    strings.lockMessageHeartbeat || 'Mobile side camera heartbeat timed out.'
                );
            } else {
                state.sidecamOk = false;
                state.lockReason = state.lockReason ||
                    strings.lockMessageHeartbeat ||
                    'Mobile side camera heartbeat timed out.';
                syncOverlayUI();
            }
            return res;
        }).catch((err) => {
            window.console.error('[quizaccess_triview] guard get_session_status failed:', err);
        }).finally(() => {
            state.sidecamPollInFlight = false;
            if (!state.destroyed) {
                scheduleNextSidecamPoll();
            }
        });
    };

    const pingDesktopPresence = () => {
        if (reqSidecam || state.destroyed || state.presencePollInFlight) {
            return;
        }
        state.presencePollInFlight = true;
        Promise.resolve(Ajax.call(
            [{
                methodname: 'quizaccess_triview_get_session_status',
                args: {
                    cmid,
                    sessionid,
                },
            }],
            true,
            true,
            true,
            SIDECAM_POLL_TIMEOUT_MS
        )[0]).then((res) => {
            if (res && res.expired && state.presenceTimer !== null) {
                window.clearInterval(state.presenceTimer);
                state.presenceTimer = null;
            }
            return res;
        }).catch(() => null).finally(() => {
            state.presencePollInFlight = false;
        });
    };

    const getSensitivityLabel = () => {
        if (audioSensitivity === 'low') {
            return strings.sensitivityLow || 'Low';
        }
        if (audioSensitivity === 'high') {
            return strings.sensitivityHigh || 'High';
        }
        return strings.sensitivityMedium || 'Medium';
    };

    const sendAudioCapturePayload = (payload, useKeepalive) => {
        if (
            useKeepalive &&
            typeof window.fetch === 'function' &&
            window.M &&
            window.M.cfg &&
            window.M.cfg.wwwroot &&
            window.M.cfg.sesskey
        ) {
            const body = JSON.stringify([{
                index: 0,
                methodname: 'quizaccess_triview_upload_capture',
                args: payload,
            }]);
            if (body.length <= AUDIO_KEEPALIVE_MAX_BYTES) {
                const url = `${window.M.cfg.wwwroot}/lib/ajax/service.php` +
                    `?sesskey=${encodeURIComponent(window.M.cfg.sesskey)}` +
                    `&info=quizaccess_triview_upload_capture&nosessionupdate=true`;
                return window.fetch(url, {
                    method: 'POST',
                    credentials: 'same-origin',
                    keepalive: true,
                    headers: {'Content-Type': 'application/json'},
                    body,
                }).catch(() => Ajax.call(
                    [{
                        methodname: 'quizaccess_triview_upload_capture',
                        args: payload,
                    }],
                    true,
                    true,
                    true,
                    UPLOAD_TIMEOUT_MS
                )[0]);
            }
        }
        return Promise.resolve(Ajax.call(
            [{
                methodname: 'quizaccess_triview_upload_capture',
                args: payload,
            }],
            true,
            true,
            true,
            UPLOAD_TIMEOUT_MS
        )[0]);
    };

    const trackedExamMedia = new Set();

    const isTriviewInternalMedia = (el) => {
        if (!el) {
            return false;
        }
        if (el === state.webcamVideo || el === state.screenVideo || el === hudCamVideo) {
            return true;
        }
        if (el.dataset && el.dataset.triviewSource) {
            return true;
        }
        if (typeof el.getAttribute === 'function' && el.getAttribute('data-role') === 'hud-cam-video') {
            return true;
        }
        if (overlayRoot && typeof overlayRoot.contains === 'function' && overlayRoot.contains(el)) {
            return true;
        }
        return Boolean(
            typeof el.closest === 'function' &&
            el.closest(
                '#quizaccess-triview-video-host, .quizaccess-triview-hidden-video-host, ' +
                '.quizaccess-triview-root, [data-role="hud-cam-card"], [data-role="lock-overlay"]'
            )
        );
    };

    const isExamMediaElement = (el) => {
        if (!el || el.nodeType !== 1) {
            return false;
        }
        const tag = el.tagName ? el.tagName.toUpperCase() : '';
        if (tag !== 'AUDIO' && tag !== 'VIDEO') {
            return false;
        }
        if (isTriviewInternalMedia(el)) {
            return false;
        }
        const ownerDoc = el.ownerDocument || document;
        if (ownerDoc === document) {
            const hasExamContainer = Boolean(
                document.getElementById('region-main') || document.getElementById('responseform')
            );
            if (!hasExamContainer) {
                return true;
            }
            return Boolean(
                typeof el.closest === 'function' &&
                el.closest('#region-main, #responseform, .que')
            );
        }
        try {
            const frameEl = ownerDoc.defaultView ? ownerDoc.defaultView.frameElement : null;
            if (frameEl && typeof frameEl.closest === 'function') {
                return Boolean(frameEl.closest('#region-main, #responseform, .que'));
            }
        } catch (err) {
            // Ignore cross-origin frame access errors.
        }
        return false;
    };

    const checkAnyExamMediaActive = () => {
        let active = false;
        trackedExamMedia.forEach((el) => {
            if (!el || !el.isConnected || !isExamMediaElement(el)) {
                trackedExamMedia.delete(el);
                return;
            }
            if (!el.paused && !el.ended) {
                active = true;
            }
        });
        if (active) {
            return true;
        }
        const hasExamContainer = Boolean(
            document.getElementById('region-main') || document.getElementById('responseform')
        );
        const selector = hasExamContainer
            ? '#region-main audio, #region-main video, #responseform audio, #responseform video, .que audio, .que video'
            : 'audio, video';
        const mediaEls = document.querySelectorAll(selector);
        for (let i = 0; i < mediaEls.length; i++) {
            const el = mediaEls[i];
            if (isExamMediaElement(el) && !el.paused && !el.ended) {
                return true;
            }
        }
        const hasPlayingMediaInDoc = (frameDoc) => {
            if (!frameDoc || typeof frameDoc.querySelectorAll !== 'function') {
                return false;
            }
            const frameMedia = frameDoc.querySelectorAll('audio, video');
            for (let j = 0; j < frameMedia.length; j++) {
                const el = frameMedia[j];
                if (!isTriviewInternalMedia(el) && !el.paused && !el.ended) {
                    return true;
                }
            }
            return false;
        };
        const iframeScope = document.querySelectorAll('#responseform iframe, .que iframe');
        for (let i = 0; i < iframeScope.length; i++) {
            const iframe = iframeScope[i];
            try {
                if (hasPlayingMediaInDoc(iframe.contentDocument)) {
                    return true;
                }
            } catch (err) {
                // Ignore cross-origin iframes safely.
            }
        }
        return false;
    };

    const isExamMediaSuppressed = () => {
        const now = Date.now();
        if (checkAnyExamMediaActive()) {
            state.examMediaPlaying = true;
            state.examMediaGraceUntil = Math.max(state.examMediaGraceUntil, now + EXAM_MEDIA_GRACE_MS);
            return true;
        }
        state.examMediaPlaying = false;
        return now < state.examMediaGraceUntil;
    };

    const setupExamMediaGuard = () => {
        if (!reqAudio || typeof state.teardownExamMediaGuard === 'function') {
            return;
        }
        const onMediaStart = (e) => {
            const target = e ? e.target : null;
            if (!isExamMediaElement(target)) {
                return;
            }
            trackedExamMedia.add(target);
            state.examMediaPlaying = true;
            state.examMediaGraceUntil = Math.max(state.examMediaGraceUntil, Date.now() + EXAM_MEDIA_GRACE_MS);
            state.audioSustainedMs = 0;
        };
        const onMediaStop = (e) => {
            const target = e ? e.target : null;
            if (!isExamMediaElement(target)) {
                return;
            }
            trackedExamMedia.add(target);
            state.examMediaGraceUntil = Math.max(state.examMediaGraceUntil, Date.now() + EXAM_MEDIA_GRACE_MS);
            state.audioSustainedMs = 0;
            state.examMediaPlaying = checkAnyExamMediaActive();
        };
        document.addEventListener('play', onMediaStart, true);
        document.addEventListener('playing', onMediaStart, true);
        document.addEventListener('pause', onMediaStop, true);
        document.addEventListener('ended', onMediaStop, true);

        state.teardownExamMediaGuard = () => {
            document.removeEventListener('play', onMediaStart, true);
            document.removeEventListener('playing', onMediaStart, true);
            document.removeEventListener('pause', onMediaStop, true);
            document.removeEventListener('ended', onMediaStop, true);
            trackedExamMedia.clear();
            state.examMediaPlaying = false;
            state.examMediaGraceUntil = 0;
        };
    };

    const triggerAudioClipCapture = () => {
        if (
            state.destroyed ||
            state.audioRecording ||
            !state.audioOk ||
            !state.audioStream ||
            Date.now() < state.audioCooldownUntil
        ) {
            return;
        }
        if (isExamMediaSuppressed()) {
            state.audioSustainedMs = 0;
            return;
        }
        const candidate = selectAudioMimeCandidate();
        if (!candidate) {
            window.console.warn('[quizaccess_triview] MediaRecorder audio MIME unsupported in this browser.');
            state.audioCooldownUntil = Date.now() + AUDIO_COOLDOWN_MS;
            return;
        }
        const tracks = state.audioStream.getAudioTracks();
        if (!tracks.length || tracks[0].readyState !== 'live') {
            return;
        }

        let recorder = null;
        try {
            recorder = new window.MediaRecorder(state.audioStream, {
                mimeType: candidate.mime,
                audioBitsPerSecond: AUDIO_BITS_PER_SECOND,
            });
        } catch (err) {
            try {
                recorder = new window.MediaRecorder(state.audioStream, {
                    mimeType: candidate.mime,
                });
            } catch (err2) {
                window.console.warn('[quizaccess_triview] Audio MediaRecorder init failed:', err2);
                state.audioCooldownUntil = Date.now() + AUDIO_COOLDOWN_MS;
                return;
            }
        }

        state.audioRecording = true;
        state.audioRecordingStartedAt = Date.now();
        state.audioAbortPending = false;
        state.audioForceUploadOnDestroy = false;
        state.audioUploadKeepalive = false;
        state.audioRecorder = recorder;
        const chunks = [];
        let recorderErrored = false;
        let resolveUploadDone = null;
        state.audioUploadPromise = new Promise((resolve) => {
            resolveUploadDone = resolve;
        });

        const clearClipTimer = () => {
            if (state.audioRecordTimer !== null) {
                window.clearTimeout(state.audioRecordTimer);
                state.audioRecordTimer = null;
            }
        };

        recorder.ondataavailable = (ev) => {
            if (ev && ev.data && ev.data.size > 0) {
                chunks.push(ev.data);
            }
        };

        recorder.onerror = (ev) => {
            window.console.error('[quizaccess_triview] Audio MediaRecorder error:', ev);
            recorderErrored = true;
            clearClipTimer();
            state.audioRecording = false;
            state.audioRecordingStartedAt = 0;
            state.audioRecorder = null;
            state.audioCooldownUntil = Date.now() + AUDIO_COOLDOWN_MS;
            updateHudMicUI(0, AUDIO_THRESHOLDS[audioSensitivity] || AUDIO_THRESHOLDS.medium);
            if (resolveUploadDone) {
                resolveUploadDone();
                resolveUploadDone = null;
            }
        };

        recorder.onstop = () => {
            clearClipTimer();
            const allowDestroyedUpload = state.audioForceUploadOnDestroy;
            const useKeepalive = state.audioUploadKeepalive;
            const shouldAbort = (state.destroyed && !allowDestroyedUpload) || state.audioAbortPending || recorderErrored;
            state.audioAbortPending = false;
            state.audioForceUploadOnDestroy = false;
            state.audioUploadKeepalive = false;
            state.audioRecorder = null;
            state.audioRecording = false;
            state.audioRecordingStartedAt = 0;
            state.audioSustainedMs = 0;
            state.audioCooldownUntil = Date.now() + AUDIO_COOLDOWN_MS;
            updateHudMicUI(0, AUDIO_THRESHOLDS[audioSensitivity] || AUDIO_THRESHOLDS.medium);

            if (shouldAbort || !chunks.length) {
                if (state.destroyed && state.audioStream) {
                    stopStream(state.audioStream);
                    state.audioStream = null;
                }
                if (resolveUploadDone) {
                    resolveUploadDone();
                    resolveUploadDone = null;
                }
                return;
            }

            const blobType = recorder.mimeType || candidate.baseMime;
            const blob = new window.Blob(chunks, {type: blobType});
            if (!blob || blob.size <= 0 || blob.size > MAX_AUDIO_UPLOAD_BYTES) {
                window.console.warn(
                    '[quizaccess_triview] Audio clip empty or exceeded max upload size:',
                    blob ? blob.size : 0
                );
                if (state.destroyed && state.audioStream) {
                    stopStream(state.audioStream);
                    state.audioStream = null;
                }
                if (resolveUploadDone) {
                    resolveUploadDone();
                    resolveUploadDone = null;
                }
                return;
            }

            const noteTemplate = strings.audioIncidentNote ||
                'Sustained voice or ambient noise detected (10 s clip, sensitivity: {sensitivity}).';
            const note = noteTemplate.replace('{sensitivity}', getSensitivityLabel());

            blobToAudioDataUri(blob, candidate.baseMime).then((dataUri) => {
                if (state.destroyed && !allowDestroyedUpload) {
                    return null;
                }
                return sendAudioCapturePayload({
                    cmid,
                    sessionid,
                    sourcetype: 'audio',
                    imagedata: dataUri,
                    attemptid,
                    incidentflag: 1,
                    notes: note,
                }, useKeepalive);
            }).catch((err) => {
                window.console.error('[quizaccess_triview] upload_capture (audio) failed:', err);
            }).finally(() => {
                if (state.destroyed && state.audioStream) {
                    stopStream(state.audioStream);
                    state.audioStream = null;
                }
                if (resolveUploadDone) {
                    resolveUploadDone();
                    resolveUploadDone = null;
                }
            });
        };

        try {
            recorder.start();
        } catch (err) {
            window.console.error('[quizaccess_triview] Audio recorder.start() failed:', err);
            state.audioRecording = false;
            state.audioRecordingStartedAt = 0;
            state.audioRecorder = null;
            state.audioCooldownUntil = Date.now() + AUDIO_COOLDOWN_MS;
            if (resolveUploadDone) {
                resolveUploadDone();
                resolveUploadDone = null;
            }
            return;
        }

        updateHudMicUI(0, AUDIO_THRESHOLDS[audioSensitivity] || AUDIO_THRESHOLDS.medium);

        state.audioRecordTimer = window.setTimeout(() => {
            state.audioRecordTimer = null;
            if (recorder && recorder.state === 'recording') {
                try {
                    recorder.stop();
                } catch (err) {
                    // Ignore already-stopped recorder.
                }
            }
        }, AUDIO_CLIP_DURATION_MS);
    };

    const flushAudioClipIfReady = (minElapsedMs = AUDIO_PARTIAL_MIN_MS, useKeepalive = false) => {
        if (!state.audioRecording || !state.audioRecorder || state.audioRecorder.state !== 'recording') {
            return Promise.resolve();
        }
        const elapsed = Date.now() - state.audioRecordingStartedAt;
        if (elapsed < minElapsedMs) {
            state.audioAbortPending = true;
            try {
                state.audioRecorder.stop();
            } catch (err) {
                // Ignore already-stopped recorder.
            }
            return Promise.resolve();
        }

        state.audioAbortPending = false;
        state.audioForceUploadOnDestroy = true;
        state.audioUploadKeepalive = Boolean(useKeepalive);
        const uploadWait = state.audioUploadPromise || Promise.resolve();
        try {
            state.audioRecorder.stop();
        } catch (err) {
            return Promise.resolve();
        }
        if (useKeepalive) {
            return uploadWait;
        }
        return Promise.race([
            uploadWait,
            new Promise((resolve) => window.setTimeout(resolve, AUDIO_FLUSH_WAIT_MS)),
        ]);
    };

    const startAudioMonitor = (stream) => {
        const AudioCtx = window.AudioContext || window.webkitAudioContext;
        if (!AudioCtx) {
            window.console.warn('[quizaccess_triview] Web Audio API unavailable; audio level monitoring skipped.');
            return;
        }

        const ctx = new AudioCtx();
        state.audioContext = ctx;
        bindAudioGestureResume(ctx);

        const sourceNode = ctx.createMediaStreamSource(stream);
        const analyser = ctx.createAnalyser();
        analyser.fftSize = AUDIO_FFT_SIZE;
        const silentGain = typeof ctx.createGain === 'function' ? ctx.createGain() : null;

        // Connect source -> analyser -> zero-gain node -> destination so WebKit/Chromium keeps processing RMS.
        sourceNode.connect(analyser);
        if (silentGain && ctx.destination) {
            silentGain.gain.value = 0;
            analyser.connect(silentGain);
            silentGain.connect(ctx.destination);
        }

        state.audioSourceNode = sourceNode;
        state.audioGainNode = silentGain;
        state.audioAnalyser = analyser;
        state.audioSustainedMs = 0;

        const floatBuf = typeof analyser.getFloatTimeDomainData === 'function'
            ? new window.Float32Array(analyser.fftSize)
            : null;
        const byteBuf = floatBuf ? null : new window.Uint8Array(analyser.fftSize);
        const threshold = AUDIO_THRESHOLDS[audioSensitivity] || AUDIO_THRESHOLDS.medium;

        state.audioMonitorTimer = window.setInterval(() => {
            if (
                state.destroyed ||
                !state.audioOk ||
                !state.audioStream ||
                state.audioStream !== stream ||
                !state.audioAnalyser ||
                !state.audioContext
            ) {
                return;
            }
            if (state.audioContext.state !== 'running') {
                return;
            }

            if (isExamMediaSuppressed()) {
                state.audioSustainedMs = 0;
                updateHudMicUI(0, threshold);
                return;
            }

            const rms = computeAnalyserRms(state.audioAnalyser, floatBuf, byteBuf);
            updateHudMicUI(rms, threshold);

            if (state.audioRecording || Date.now() < state.audioCooldownUntil) {
                return;
            }

            // Leaky integrator: +200 ms on voice activity, -100 ms decay on pauses; triggers at 1000 ms.
            if (rms >= threshold) {
                state.audioSustainedMs += AUDIO_SAMPLE_MS;
                if (state.audioSustainedMs >= AUDIO_SUSTAINED_MS) {
                    state.audioSustainedMs = 0;
                    triggerAudioClipCapture();
                }
            } else {
                state.audioSustainedMs = Math.max(0, state.audioSustainedMs - AUDIO_DECAY_MS);
            }
        }, AUDIO_SAMPLE_MS);
    };

    const attachAudioStream = (stream) => {
        if (state.destroyed) {
            stopStream(stream);
            return Promise.resolve(null);
        }
        state.audioStream = stream;
        if (window.__triviewStreams) {
            window.__triviewStreams.audioStream = stream;
        }
        const track = stream.getAudioTracks()[0];
        if (!track) {
            stopStream(stream);
            state.audioStream = null;
            if (window.__triviewStreams) {
                window.__triviewStreams.audioStream = null;
            }
            return Promise.reject(new Error('Missing microphone audio track'));
        }
        track.addEventListener('ended', () => {
            if (state.destroyed || state.audioStream !== stream) {
                return;
            }
            clearSourceMuteTimer('audioMuteCheckTimer');
            cleanupSourceMedia('audio', false);
            triggerInterruption('audio', 'audio_stopped', resolveGuardAudioError(strings));
        });
        track.addEventListener('mute', () => {
            if (state.destroyed || state.audioStream !== stream || !state.audioInitialized) {
                return;
            }
            scheduleTrackMuteInterruption({
                sourceType: 'audio',
                timerKey: 'audioMuteCheckTimer',
                streamKey: 'audioStream',
                stream,
                track,
                isReadyFn: () => state.audioInitialized,
                eventType: 'audio_stopped',
                message: resolveGuardAudioError(strings),
            });
        });
        track.addEventListener('unmute', () => {
            clearSourceMuteTimer('audioMuteCheckTimer');
            if (state.destroyed || state.audioStream !== stream) {
                return;
            }
            if (track.readyState === 'live') {
                resolveInterruption('audio');
            }
        });

        startAudioMonitor(stream);
        state.audioInitialized = true;
        if (track.muted) {
            scheduleTrackMuteInterruption({
                sourceType: 'audio',
                timerKey: 'audioMuteCheckTimer',
                streamKey: 'audioStream',
                stream,
                track,
                isReadyFn: () => state.audioInitialized,
                eventType: 'audio_stopped',
                message: resolveGuardAudioError(strings),
            });
        } else {
            resolveInterruption('audio');
        }
        return Promise.resolve(stream);
    };

    const tryCombinedWebcamFallback = () => {
        return navigator.mediaDevices.getUserMedia({
            video: {
                facingMode: 'user',
                width: {ideal: WEBCAM_MAX_W},
                height: {ideal: WEBCAM_MAX_H},
            },
            audio: false,
        }).then((webcamStream) => {
            if (state.destroyed) {
                stopStream(webcamStream);
                return null;
            }
            return attachWebcamStream(webcamStream);
        }).catch(() => {
            cleanupSourceMedia('webcam');
            triggerInterruption('webcam', 'webcam_stopped', strings.lockMessageWebcam || 'Webcam access denied.');
            return null;
        }).finally(() => {
            cleanupSourceMedia('audio', true);
            triggerInterruption('audio', 'audio_stopped', resolveGuardAudioError(strings));
        });
    };

    startCombinedMobileMedia = () => {
        if (!reqWebcam || !reqAudio || state.destroyed) {
            return Promise.resolve();
        }
        if (state.combinedMediaPromise) {
            return state.combinedMediaPromise;
        }
        if (!navigator.mediaDevices || typeof navigator.mediaDevices.getUserMedia !== 'function') {
            triggerInterruption('webcam', 'webcam_stopped', strings.lockMessageWebcam || 'Webcam unavailable.');
            triggerInterruption('audio', 'audio_stopped', resolveGuardAudioError(strings));
            return Promise.resolve();
        }
        cleanupSourceMedia('webcam');
        cleanupSourceMedia('audio', true);
        if (webcamBtn) {
            webcamBtn.disabled = true;
        }
        if (audioBtn) {
            audioBtn.disabled = true;
        }
        acquireMediaPicker();
        state.combinedMediaPromise = navigator.mediaDevices.getUserMedia({
            video: {
                facingMode: 'user',
                width: {ideal: WEBCAM_MAX_W},
                height: {ideal: WEBCAM_MAX_H},
            },
            audio: {
                echoCancellation: true,
                autoGainControl: true,
            },
        }).then((combinedStream) => {
            if (state.destroyed) {
                stopStream(combinedStream);
                return null;
            }
            const videoTracks = combinedStream.getVideoTracks();
            const audioTracks = combinedStream.getAudioTracks();
            if (!videoTracks.length || !audioTracks.length) {
                stopStream(combinedStream);
                throw new Error('Missing video or audio track from combined mobile stream');
            }
            const webcamOnlyStream = new window.MediaStream([videoTracks[0]]);
            const audioOnlyStream = new window.MediaStream([audioTracks[0]]);
            return Promise.all([
                attachWebcamStream(webcamOnlyStream),
                attachAudioStream(audioOnlyStream),
            ]);
        }).catch((err) => {
            window.console.error('[quizaccess_triview] combined mobile media start failed:', err);
            cleanupSourceMedia('webcam');
            cleanupSourceMedia('audio', true);
            return tryCombinedWebcamFallback();
        }).finally(() => {
            state.combinedMediaPromise = null;
            releaseMediaPicker();
            if (webcamBtn) {
                webcamBtn.disabled = false;
            }
            if (audioBtn) {
                audioBtn.disabled = false;
            }
        });
        return state.combinedMediaPromise;
    };

    const startAudio = () => {
        if (!reqAudio || state.destroyed) {
            return Promise.resolve();
        }
        if (isMobileDevice && reqWebcam && typeof startCombinedMobileMedia === 'function') {
            return startCombinedMobileMedia();
        }
        if (!navigator.mediaDevices || typeof navigator.mediaDevices.getUserMedia !== 'function') {
            triggerInterruption('audio', 'audio_stopped', resolveGuardAudioError(strings));
            return Promise.resolve();
        }
        cleanupSourceMedia('audio', true);
        if (audioBtn) {
            audioBtn.disabled = true;
        }
        acquireMediaPicker();
        return navigator.mediaDevices.getUserMedia({
            audio: {
                echoCancellation: true,
                autoGainControl: true,
            },
            video: false,
        }).then((stream) => attachAudioStream(stream)).catch((err) => {
            window.console.error('[quizaccess_triview] attempt audio start failed:', err);
            cleanupSourceMedia('audio', true);
            triggerInterruption('audio', 'audio_stopped', resolveGuardAudioError(strings));
        }).finally(() => {
            releaseMediaPicker();
            if (audioBtn) {
                audioBtn.disabled = false;
            }
        });
    };

    const markFormClean = (form) => {
        if (!form) {
            return;
        }
        if (typeof window.require === 'function') {
            try {
                window.require(['core_form/changechecker'], (FormChangeChecker) => {
                    if (FormChangeChecker && typeof FormChangeChecker.markFormSubmitted === 'function') {
                        FormChangeChecker.markFormSubmitted(form);
                    }
                    if (FormChangeChecker && typeof FormChangeChecker.disableAllChecks === 'function') {
                        // Reset dirty tracking after swap via resetFormDirtyState; avoid disabling globally unless leaving.
                    }
                });
            } catch (err) {
                // Ignore changechecker errors.
            }
        }
    };

    const cleanupEditorsInsideForm = (form) => {
        if (!form) {
            return;
        }
        const editorApi = window.tinyMCE || window.tinymce;
        if (!editorApi) {
            return;
        }
        if (typeof editorApi.remove === 'function') {
            try {
                editorApi.remove('#responseform textarea');
            } catch (err) {
                // Ignore TinyMCE selector removal warnings.
            }
        }
        if (typeof editorApi.get === 'function') {
            form.querySelectorAll('textarea').forEach((ta) => {
                if (!ta.id) {
                    return;
                }
                try {
                    const inst = editorApi.get(ta.id);
                    if (inst && !inst.removed && typeof inst.remove === 'function') {
                        inst.remove();
                    }
                } catch (err) {
                    // Ignore TinyMCE per-textarea cleanup errors.
                }
            });
            try {
                const remaining = editorApi.get();
                if (Array.isArray(remaining)) {
                    remaining.forEach((inst) => {
                        if (!inst || inst.removed) {
                            return;
                        }
                        const elm = typeof inst.getElement === 'function' ? inst.getElement() : inst.targetElm;
                        if (!elm || !elm.isConnected || form.contains(elm)) {
                            try {
                                inst.remove();
                            } catch (err) {
                                // Ignore detached editor cleanup errors.
                            }
                        }
                    });
                }
            } catch (err) {
                // Ignore TinyMCE enumeration errors.
            }
        }
    };

    const syncEditorsBeforeSubmit = (form) => {
        const editorApi = window.tinyMCE || window.tinymce;
        if (editorApi && typeof editorApi.triggerSave === 'function') {
            try {
                editorApi.triggerSave();
            } catch (err) {
                // Ignore TinyMCE triggerSave warnings.
            }
        }
        if (editorApi && typeof editorApi.get === 'function') {
            try {
                const editors = editorApi.get();
                if (Array.isArray(editors)) {
                    editors.forEach((inst) => {
                        if (inst && !inst.removed && typeof inst.save === 'function') {
                            try {
                                inst.save();
                            } catch (err) {
                                // Ignore individual editor save warnings.
                            }
                        }
                    });
                }
            } catch (err) {
                // Ignore TinyMCE enumeration warnings.
            }
        }
        if (form) {
            if (typeof window.CustomEvent === 'function') {
                try {
                    form.dispatchEvent(new window.CustomEvent('form-submit-validation', {
                        bubbles: true,
                        cancelable: true,
                    }));
                } catch (err) {
                    // Ignore form-submit-validation dispatch errors.
                }
            }
            try {
                form.querySelectorAll('.editor_atto_content').forEach((editable) => {
                    if (typeof editable.dispatchEvent === 'function') {
                        editable.dispatchEvent(new window.Event('blur', {bubbles: true}));
                    }
                });
            } catch (err) {
                // Ignore Atto blur sync warnings.
            }
        }
    };

    const replaceContainerChildrenFromParsed = (targetEl, sourceEl) => {
        if (!targetEl || !sourceEl) {
            return;
        }
        if (typeof targetEl.replaceChildren === 'function' && typeof document.importNode === 'function') {
            const imported = Array.from(sourceEl.childNodes).map((node) => document.importNode(node, true));
            targetEl.replaceChildren(...imported);
        } else {
            targetEl.innerHTML = sourceEl.innerHTML;
        }
    };

    const executeFormInlineScripts = (form) => {
        if (!form) {
            return;
        }
        const amdSnippets = [];
        const yuiSnippets = [];
        const inlineScripts = Array.from(form.querySelectorAll('script'));
        inlineScripts.forEach((oldScript) => {
            const hasSrc = oldScript.hasAttribute('src');
            const executable = isExecutableScriptElement(oldScript);
            const clean = (!hasSrc && executable) ? stripScriptCdata(oldScript.textContent || '') : '';
            if (oldScript.parentNode) {
                oldScript.parentNode.removeChild(oldScript);
            }
            if (!clean) {
                return;
            }
            if (
                /quizaccess_triview|\bM\.cfg\s*=|^\s*var\s+M\s*=\s*\{|\bYUI_config\s*=|^M\.str\s*=|^M\.yui\.add_module\s*\(/i
                    .test(clean)
            ) {
                return;
            }
            if (clean.indexOf('require') !== -1) {
                extractSafeAmdSnippets(clean, amdSnippets);
            }
            if (clean.indexOf('Y.use') !== -1) {
                extractSafeYuiSnippets(clean, yuiSnippets);
            }
        });
        runWhitelistedWidgetSnippets(amdSnippets, yuiSnippets);
    };

    const rebindQuizAutosave = () => {
        if (!window.M || !window.M.mod_quiz || !window.M.mod_quiz.autosave) {
            return;
        }
        const autosave = window.M.mod_quiz.autosave;
        try {
            if (autosave.delay_timer) {
                window.clearTimeout(autosave.delay_timer);
                // eslint-disable-next-line camelcase
                autosave.delay_timer = null;
            }
            autosave.dirty = false;
            // eslint-disable-next-line camelcase
            autosave.hidden_field_values = {};
            if (typeof autosave.save_hidden_field_values === 'function') {
                autosave.save_hidden_field_values();
            }
            if (!autosave.editor_change_handler && typeof autosave.init_tinymce === 'function') {
                autosave.init_tinymce(autosave.TINYMCE_DETECTION_REPEATS || 10);
            }
        } catch (err) {
            // Ignore autosave sync warnings.
        }
    };

    const rebindQuestionFlags = () => {
        if (
            !window.Y ||
            typeof window.Y.all !== 'function' ||
            !window.M ||
            !window.M.core_question_flags ||
            !window.M.core_question_flags.flagattributes ||
            typeof window.M.core_question_flags.update_flag !== 'function'
        ) {
            return;
        }
        try {
            window.Y.all('#responseform div.questionflag.editable').each((flagdiv) => {
                const checkbox = flagdiv.one('input[type=checkbox]');
                if (!checkbox) {
                    return;
                }
                const input = window.Y.Node.create('<input type="hidden" class="questionflagvalue" />');
                input.set('id', checkbox.get('id'));
                input.set('name', checkbox.get('name'));
                input.set('value', checkbox.get('checked') ? 1 : 0);
                const ariaPressed = checkbox.get('checked') ? 'true' : 'false';
                const toggle = window.Y.Node.create(
                    `<a tabindex="0" class="aabtn" role="button" aria-pressed="${ariaPressed}">.</a>`
                );
                window.M.core_question_flags.update_flag(input, toggle);
                checkbox.remove();
                const label = flagdiv.one('label');
                if (label) {
                    label.remove();
                }
                flagdiv.append(input);
                flagdiv.append(toggle);
            });
        } catch (err) {
            // Ignore question flag rebind warnings.
        }
    };

    const rebindFormChangeChecker = (form) => {
        if (typeof window.require !== 'function') {
            return;
        }
        try {
            window.require(['core_form/changechecker'], (FormChangeChecker) => {
                if (FormChangeChecker && typeof FormChangeChecker.resetFormDirtyState === 'function') {
                    FormChangeChecker.resetFormDirtyState(form);
                }
                if (FormChangeChecker && typeof FormChangeChecker.watchFormById === 'function') {
                    FormChangeChecker.watchFormById('responseform');
                }
            });
        } catch (err) {
            // Ignore changechecker rebind warnings.
        }
    };

    const rebindMathJax = (form) => {
        if (!window.MathJax) {
            return;
        }
        try {
            if (typeof window.MathJax.typesetPromise === 'function') {
                window.MathJax.typesetPromise([form]).catch(() => null);
            } else if (window.MathJax.Hub && typeof window.MathJax.Hub.Queue === 'function') {
                window.MathJax.Hub.Queue(['Typeset', window.MathJax.Hub, form]);
            }
        } catch (err) {
            // Ignore MathJax warnings.
        }
    };

    const rebindMoodleQuestionHooks = (form) => {
        if (!form) {
            return;
        }
        delete form.dataset.formSubmitted;
        form.setAttribute('autocomplete', 'off');
        form.querySelectorAll('.questionflagsavebutton').forEach((btn) => btn.remove());

        rebindQuizAutosave();
        rebindQuestionFlags();
        rebindFormChangeChecker(form);
        rebindMathJax(form);
    };

    const swapAttemptFromHtml = (html, targetUrl, pushHistory) => {
        const parsedDoc = new window.DOMParser().parseFromString(html, 'text/html');
        const newForm = parsedDoc.querySelector('#responseform');
        const currentForm = document.getElementById('responseform');
        if (!newForm || !currentForm) {
            return false;
        }

        syncStylesheetsFromParsedDoc(parsedDoc, targetUrl);
        cleanupEditorsInsideForm(currentForm);
        markFormClean(currentForm);

        const nextAction = newForm.getAttribute('action');
        if (nextAction && isSafeSameOriginUrl(nextAction, '/mod/quiz/')) {
            currentForm.setAttribute('action', nextAction);
        }
        replaceContainerChildrenFromParsed(currentForm, newForm);

        const currentNav = document.getElementById('mod_quiz_navblock');
        const newNav = parsedDoc.getElementById('mod_quiz_navblock');
        if (currentNav && newNav) {
            replaceContainerChildrenFromParsed(currentNav, newNav);
        }

        if (typeof state.refreshNoTranslate === 'function') {
            state.refreshNoTranslate(currentForm);
        }
        if (typeof state.refreshFocusIframes === 'function') {
            state.refreshFocusIframes(currentForm);
        }

        if (parsedDoc.title) {
            document.title = parsedDoc.title;
        }
        if (pushHistory && window.history && typeof window.history.pushState === 'function') {
            window.history.pushState({triviewSpaPage: true}, document.title, targetUrl);
        }

        executeFormInlineScripts(currentForm);
        rebindMoodleQuestionHooks(currentForm);
        runParsedQuestionAndEditorScripts(parsedDoc, targetUrl, () => {
            if (typeof state.refreshFocusIframes === 'function') {
                state.refreshFocusIframes(currentForm);
            }
            if (typeof state.refreshClipboardIframes === 'function') {
                state.refreshClipboardIframes(currentForm);
            }
            if (typeof state.refreshNoTranslate === 'function') {
                state.refreshNoTranslate(currentForm);
            }
        });

        let scrolled = false;
        try {
            const parsedUrl = new window.URL(targetUrl, window.location.href);
            if (parsedUrl.hash && parsedUrl.hash.length > 1) {
                const targetNode = document.getElementById(parsedUrl.hash.slice(1));
                if (targetNode && typeof targetNode.scrollIntoView === 'function') {
                    targetNode.scrollIntoView({behavior: 'auto', block: 'start'});
                    scrolled = true;
                }
            }
        } catch (err) {
            // Ignore URL hash parse errors.
        }
        if (!scrolled && typeof window.scrollTo === 'function') {
            window.scrollTo(0, 0);
        }

        return true;
    };

    const navigateAwaySafely = (form, targetUrl) => {
        if (!isSafeSameOriginUrl(targetUrl, '')) {
            return;
        }
        state.leavingAttempt = true;
        markFormClean(form);
        flushAudioClipIfReady(AUDIO_PARTIAL_MIN_MS, false).catch(() => null).finally(() => {
            window.location.href = targetUrl;
        });
    };

    const sendLeaveSignal = (immediate) => {
        if (state.leaveSignalSent && !immediate) {
            return;
        }
        const M = window.M || {};
        if (!M.cfg || !M.cfg.wwwroot || !M.cfg.sesskey) {
            return;
        }
        state.leaveSignalSent = true;
        const url = `${M.cfg.wwwroot}/lib/ajax/service.php` +
            `?sesskey=${encodeURIComponent(M.cfg.sesskey)}` +
            `&info=quizaccess_triview_leave_attempt&nosessionupdate=true`;
        const body = JSON.stringify([{
            index: 0,
            methodname: 'quizaccess_triview_leave_attempt',
            args: {
                cmid,
                sessionid,
                immediate: Boolean(immediate),
            },
        }]);
        if (typeof navigator !== 'undefined' && typeof navigator.sendBeacon === 'function') {
            const blob = new window.Blob([body], {type: 'application/json'});
            if (navigator.sendBeacon(url, blob)) {
                return;
            }
        }
        if (typeof window.fetch === 'function') {
            window.fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                keepalive: true,
                headers: {'Content-Type': 'application/json'},
                body,
            }).catch(() => null);
        }
    };

    const exitAttemptPage = () => {
        state.leavingAttempt = true;
        state.destroyed = true;
        if (typeof state.teardownFocusGuard === 'function') {
            state.teardownFocusGuard();
        }
        if (typeof state.teardownClipboardGuard === 'function') {
            state.teardownClipboardGuard();
        }
        if (typeof state.teardownWatermarkGuard === 'function') {
            state.teardownWatermarkGuard();
        }
        if (typeof state.teardownTranslateGuard === 'function') {
            state.teardownTranslateGuard();
        }
        if (typeof state.teardownExamMediaGuard === 'function') {
            state.teardownExamMediaGuard();
        }
        if (state.focusBlurTimer !== null) {
            window.clearTimeout(state.focusBlurTimer);
            state.focusBlurTimer = null;
        }
        if (state.focusCaptureTimer !== null) {
            window.clearTimeout(state.focusCaptureTimer);
            state.focusCaptureTimer = null;
        }
        if (typeof state.teardownSpa === 'function') {
            state.teardownSpa();
        }
        if (state.sidecamTimer !== null) {
            window.clearTimeout(state.sidecamTimer);
            state.sidecamTimer = null;
        }
        if (state.presenceTimer !== null) {
            window.clearInterval(state.presenceTimer);
            state.presenceTimer = null;
        }
        cleanupSourceMedia('webcam');
        cleanupSourceMedia('screen');
        cleanupSourceMedia('audio', true);
        const host = document.getElementById('quizaccess-triview-video-host');
        if (host && host.parentNode) {
            host.parentNode.removeChild(host);
        }
        markFormClean(document.getElementById('responseform'));
        sendLeaveSignal(true);
        const M = window.M || {};
        window.location.href = ((M.cfg && M.cfg.wwwroot) || '') + '/mod/quiz/view.php?id=' + cmid;
    };

    const fallbackNativeSubmit = (form, submitter) => {
        state.leavingAttempt = true;
        state.spaNavigating = false;
        if (!form) {
            return;
        }
        syncEditorsBeforeSubmit(form);
        form.querySelectorAll('input[type="submit"], button[type="submit"]').forEach((btn) => {
            btn.disabled = false;
        });
        if (submitter && submitter.name && !form.querySelector(`input[type="hidden"][name="${submitter.name}"]`)) {
            const hidden = document.createElement('input');
            hidden.type = 'hidden';
            hidden.name = submitter.name;
            hidden.value = submitter.value || '1';
            form.appendChild(hidden);
        }
        markFormClean(form);
        state.spaBypassSubmit = true;
        flushAudioClipIfReady(AUDIO_PARTIAL_MIN_MS, false).catch(() => null).finally(() => {
            window.HTMLFormElement.prototype.submit.call(form);
        });
    };

    const performSpaFormSubmit = (form, submitter) => {
        if (!form || state.spaNavigating || state.destroyed) {
            return;
        }
        if (typeof window.fetch !== 'function' || typeof window.DOMParser !== 'function') {
            fallbackNativeSubmit(form, submitter);
            return;
        }

        state.spaNavigating = true;
        syncEditorsBeforeSubmit(form);

        const formData = new window.FormData(form);
        if (submitter && submitter.name) {
            formData.set(submitter.name, submitter.value || '1');
        }

        const submitButtons = Array.from(form.querySelectorAll('input[type="submit"], button[type="submit"]'));
        submitButtons.forEach((btn) => {
            btn.disabled = true;
        });

        const actionUrl = form.getAttribute('action') || window.location.href;
        if (!isSafeSameOriginUrl(actionUrl, '/mod/quiz/')) {
            fallbackNativeSubmit(form, submitter);
            return;
        }
        let finalUrl = window.location.href;
        window.fetch(actionUrl, {
            method: 'POST',
            body: formData,
            credentials: 'same-origin',
            redirect: 'follow',
        }).then((response) => {
            if (!response || !response.ok) {
                const statusText = response ? response.status : 'network error';
                throw new Error(`HTTP ${statusText}`);
            }
            finalUrl = response.url || window.location.href;
            if (!isSafeSameOriginUrl(finalUrl, '')) {
                throw new Error('Cross-origin SPA redirect rejected');
            }
            if (!isSafeSameOriginUrl(finalUrl, '/mod/quiz/attempt.php')) {
                navigateAwaySafely(form, finalUrl);
                return null;
            }
            return response.text();
        }).then((html) => {
            if (html !== null && !swapAttemptFromHtml(html, finalUrl, true)) {
                navigateAwaySafely(form, finalUrl);
            }
            return html;
        }).catch((err) => {
            window.console.warn('[quizaccess_triview] SPA attempt navigation fallback:', err);
            fallbackNativeSubmit(form, submitter);
        }).finally(() => {
            state.spaNavigating = false;
            const liveForm = document.getElementById('responseform');
            if (liveForm) {
                liveForm.querySelectorAll('input[type="submit"], button[type="submit"]').forEach((btn) => {
                    btn.disabled = false;
                });
            }
            if (typeof state.scheduleTranslationCheck === 'function') {
                state.scheduleTranslationCheck();
            }
        });
    };

    const performSpaGet = (targetUrl) => {
        const spaUnsupported = typeof window.fetch !== 'function' || typeof window.DOMParser !== 'function';
        if (state.spaNavigating || state.destroyed || spaUnsupported || !isSafeSameOriginUrl(targetUrl, '/mod/quiz/attempt.php')) {
            return;
        }
        state.spaNavigating = true;
        let finalUrl = targetUrl;
        window.fetch(targetUrl, {
            method: 'GET',
            credentials: 'same-origin',
            redirect: 'follow',
        }).then((response) => {
            if (!response || !response.ok) {
                const statusText = response ? response.status : 'network error';
                throw new Error(`HTTP ${statusText}`);
            }
            finalUrl = response.url || targetUrl;
            if (!isSafeSameOriginUrl(finalUrl, '')) {
                throw new Error('Cross-origin SPA redirect rejected');
            }
            if (!isSafeSameOriginUrl(finalUrl, '/mod/quiz/attempt.php')) {
                navigateAwaySafely(document.getElementById('responseform'), finalUrl);
                return null;
            }
            return response.text();
        }).then((html) => {
            if (html !== null && !swapAttemptFromHtml(html, finalUrl, false)) {
                navigateAwaySafely(document.getElementById('responseform'), finalUrl);
            }
            return html;
        }).catch(() => {
            navigateAwaySafely(document.getElementById('responseform'), targetUrl);
        }).finally(() => {
            state.spaNavigating = false;
            if (typeof state.scheduleTranslationCheck === 'function') {
                state.scheduleTranslationCheck();
            }
        });
    };

    const setupSpaNavigation = () => {
        if ((!reqScreenEffective && !state.isFallbackMobile) || state.spaInitialized) {
            return;
        }
        state.spaInitialized = true;

        const isFinishingAttemptSubmit = (form, action, submitter) => {
            const thisPageInput = form.querySelector('input[name="thispage"]');
            const nextPageInput = form.querySelector('input[name="nextpage"]');
            const thisPageVal = thisPageInput ? String(thisPageInput.value) : '';
            const nextPageVal = nextPageInput ? String(nextPageInput.value) : '';
            return (thisPageVal === '-1') ||
                (action.indexOf('summary.php') !== -1) ||
                (submitter && submitter.name === 'next' && nextPageVal === '-1') ||
                (submitter && submitter.name === 'finishattempt');
        };

        const onSubmitCapture = (e) => {
            const form = e.target;
            if (!form || form.id !== 'responseform' || state.spaBypassSubmit || state.destroyed) {
                return;
            }
            const action = form.getAttribute('action') || '';
            if (action.indexOf('processattempt.php') === -1 && action.indexOf('/mod/quiz/') === -1) {
                return;
            }

            const timeupInput = form.querySelector('input[name="timeup"]');
            if (timeupInput && String(timeupInput.value) === '1') {
                return;
            }

            const submitter = e.submitter || document.activeElement;
            if (isFinishingAttemptSubmit(form, action, submitter)) {
                syncEditorsBeforeSubmit(form);
                state.leavingAttempt = true;
                if (state.audioRecording && (Date.now() - state.audioRecordingStartedAt >= AUDIO_PARTIAL_MIN_MS)) {
                    e.preventDefault();
                    e.stopPropagation();
                    fallbackNativeSubmit(form, submitter);
                }
                return;
            }

            e.preventDefault();
            e.stopPropagation();
            if (typeof e.stopImmediatePropagation === 'function') {
                e.stopImmediatePropagation();
            }
            performSpaFormSubmit(form, submitter);
        };

        const onNavClickFallback = (e) => {
            if (e.defaultPrevented || state.destroyed || !e.target || typeof e.target.closest !== 'function') {
                return;
            }
            const summarySelector = 'a.endtestlink, #mod_quiz_navblock a[href*="summary.php"], a[href*="mod/quiz/summary.php"]';
            const summaryLink = e.target.closest(summarySelector);
            if (summaryLink) {
                state.leavingAttempt = true;
                return;
            }
            const link = e.target.closest('#mod_quiz_navblock a[href]');
            if (!link || link.classList.contains('thispage') || link.classList.contains('endtestlink')) {
                return;
            }
            if (!isSafeSameOriginUrl(link.href, '/mod/quiz/attempt.php')) {
                return;
            }
            e.preventDefault();
            const form = document.getElementById('responseform');
            if (!form) {
                performSpaGet(link.href);
                return;
            }
            try {
                const parsed = new window.URL(link.href, window.location.href);
                const targetPage = parsed.searchParams.get('page') || '0';
                const following = form.querySelector('input[name="thispage"]');
                if (following) {
                    following.value = targetPage;
                }
                if (parsed.hash) {
                    const curAction = form.getAttribute('action') || '';
                    const baseAction = curAction.split('#')[0];
                    form.setAttribute('action', baseAction + parsed.hash);
                }
                performSpaFormSubmit(form, null);
            } catch (err) {
                performSpaGet(link.href);
            }
        };

        const onPopState = () => {
            if (state.destroyed) {
                return;
            }
            if (window.location.href.indexOf('mod/quiz/attempt.php') !== -1) {
                performSpaGet(window.location.href);
            }
        };

        document.addEventListener('submit', onSubmitCapture, true);
        document.addEventListener('click', onNavClickFallback);
        window.addEventListener('popstate', onPopState);

        state.teardownSpa = () => {
            document.removeEventListener('submit', onSubmitCapture, true);
            document.removeEventListener('click', onNavClickFallback);
            window.removeEventListener('popstate', onPopState);
        };
    };

    const tplContext = buildLockOverlayContext(cfg, state);

    const syncBoundSidecamQrState = () => {
        if (state.sidecamQrHtml || state.sidecamQrDataUri) {
            renderQrIntoContainer(
                sidecamQrEl,
                state.sidecamQrHtml,
                state.sidecamQrDataUri,
                strings.sidecamQrAlt || 'QR code to reconnect mobile side camera'
            );
            return;
        }
        if (state.sidecamQrLoading) {
            if (sidecamRefreshBtn) {
                sidecamRefreshBtn.disabled = true;
            }
            return;
        }
        if (state.sidecamQrError) {
            if (sidecamFeedbackEl) {
                sidecamFeedbackEl.textContent = state.sidecamQrError;
                sidecamFeedbackEl.classList.remove('quizaccess-triview-hidden');
                sidecamFeedbackEl.classList.add('is-error');
            }
            if (sidecamQrEl && !sidecamQrEl.querySelector('svg, img')) {
                sidecamQrEl.innerHTML = '';
            }
        }
    };

    const bindOverlayDomAndEvents = (rootEl, restoreToastVisible) => {
        overlayEl = rootEl.querySelector('[data-role="lock-overlay"]');
        lockTitleEl = rootEl.querySelector('[data-role="lock-title"]');
        lockSubtitleEl = rootEl.querySelector('[data-role="lock-subtitle"]');
        lockMsgEl = rootEl.querySelector('[data-role="lock-message"]');
        focusBoxEl = rootEl.querySelector('[data-role="lock-focus-box"]');
        focusCountEl = rootEl.querySelector('[data-role="lock-focus-count"]');
        focusAckBtn = rootEl.querySelector('[data-role="lock-focus-ack-btn"]');
        translateBoxEl = rootEl.querySelector('[data-role="lock-translate-box"]');
        translateDetailEl = rootEl.querySelector('[data-role="lock-translate-detail"]');
        translateReloadBtn = rootEl.querySelector('[data-role="lock-translate-reload-btn"]');
        screenBtn = rootEl.querySelector('[data-role="lock-screen-btn"]');
        webcamBtn = rootEl.querySelector('[data-role="lock-webcam-btn"]');
        audioBtn = rootEl.querySelector('[data-role="lock-audio-btn"]');
        sidecamBoxEl = rootEl.querySelector('[data-role="lock-sidecam-box"]');
        sidecamQrEl = rootEl.querySelector('[data-role="lock-sidecam-qr"]');
        sidecamRefreshBtn = rootEl.querySelector('[data-role="lock-sidecam-refresh-btn"]');
        sidecamFeedbackEl = rootEl.querySelector('[data-role="lock-sidecam-feedback"]');
        hudDot = rootEl.querySelector('[data-role="hud-dot"]');
        hudState = rootEl.querySelector('[data-role="hud-state"]');
        hudCamCard = rootEl.querySelector('[data-role="hud-cam-card"]');
        hudCamVideo = rootEl.querySelector('[data-role="hud-cam-video"]');
        hudCamToggleBtn = rootEl.querySelector('[data-role="hud-cam-toggle"]');
        hudMicEl = rootEl.querySelector('[data-role="hud-mic"]');
        hudMicDot = rootEl.querySelector('[data-role="hud-mic-dot"]');
        hudMicLabel = rootEl.querySelector('[data-role="hud-mic-label"]');
        hudMicBars = [
            rootEl.querySelector('[data-role="hud-mic-bar-1"]'),
            rootEl.querySelector('[data-role="hud-mic-bar-2"]'),
            rootEl.querySelector('[data-role="hud-mic-bar-3"]'),
        ];
        clipboardToastEl = rootEl.querySelector('[data-role="clipboard-toast"]');
        clipboardToastTextEl = rootEl.querySelector('[data-role="clipboard-toast-text"]');
        if (restoreToastVisible && clipboardToastEl) {
            clipboardToastEl.classList.remove('quizaccess-triview-hidden');
            clipboardToastEl.classList.add('is-visible');
        }

        if (screenBtn) {
            screenBtn.addEventListener('click', () => {
                resumeAudioContext();
                startScreenShare();
            });
        }
        if (webcamBtn) {
            webcamBtn.addEventListener('click', () => {
                resumeAudioContext();
                startWebcam();
            });
        }
        if (audioBtn) {
            audioBtn.addEventListener('click', () => {
                resumeAudioContext();
                startAudio();
            });
        }
        if (focusAckBtn) {
            focusAckBtn.addEventListener('click', () => {
                resumeAudioContext();
                acknowledgeFocusAlert();
            });
        }
        if (translateReloadBtn) {
            translateReloadBtn.addEventListener('click', (e) => {
                e.preventDefault();
                reloadCleanFromTranslate();
            });
        }
        rootEl.querySelectorAll('[data-role="lock-exit-btn"]').forEach((btn) => {
            btn.addEventListener('click', (e) => {
                e.preventDefault();
                exitAttemptPage();
            });
        });
        if (sidecamRefreshBtn) {
            sidecamRefreshBtn.addEventListener('click', () => {
                refreshMobileQr(true);
            });
        }
        if (hudCamToggleBtn) {
            hudCamToggleBtn.addEventListener('click', () => {
                state.camPreviewMinimized = !state.camPreviewMinimized;
                try {
                    window.sessionStorage.setItem(
                        `quizaccess_triview_cam_min_${sessionid}`,
                        state.camPreviewMinimized ? '1' : '0'
                    );
                } catch (err) {
                    // Ignore storage quota or private mode errors.
                }
                syncHudWebcamUI();
            });
        }
        if (hudCamVideo && state.webcamStream) {
            hudCamVideo.srcObject = state.webcamStream;
            safePlayVideo(hudCamVideo);
        }
        syncBoundSidecamQrState();
    };

    const startMonitoringChannels = () => {
        syncOverlayUI();
        if (typeof state.evaluateTranslationNow === 'function') {
            state.evaluateTranslationNow();
        }
        setupSpaNavigation();
        setupFocusGuard();
        setupExamMediaGuard();
        if (state.isFallbackMobile && !state.fallbackLogged) {
            state.fallbackLogged = true;
            logIncident(
                'screen',
                'mobile_fallback_active',
                false,
                strings.mobileFallbackNote || 'Authorized mobile contingency active: screen capture exempted.'
            );
        }
        if (isMobileDevice && reqWebcam && reqAudio) {
            startCombinedMobileMedia();
        } else {
            startWebcam();
            startAudio();
        }
        if (reqSidecam) {
            pollSidecam();
        } else {
            state.presenceTimer = window.setInterval(pingDesktopPresence, PC_PRESENCE_POLL_MS);
        }
    };

    setupClipboardGuard();
    setupWatermarkGuard();
    setupNoTranslateGuard();

    if (reqSidecam && !initialSidecamOk) {
        refreshMobileQr(false);
    }

    // Wrap Templates.render jQuery.Deferred in Promise.resolve before chaining.
    Promise.resolve(Templates.render('quizaccess_triview/lock_overlay', tplContext)).then((html) => {
        if (preLockShield && preLockShield.parentNode) {
            preLockShield.parentNode.removeChild(preLockShield);
            preLockShield = null;
        }
        if (state.destroyed) {
            return null;
        }
        const wrapper = document.createElement('div');
        wrapper.innerHTML = html;
        overlayRoot = wrapper.firstElementChild;
        if (!overlayRoot) {
            return null;
        }
        const tempToast = document.getElementById('quizaccess-triview-clipboard-toast');
        let restoreToastVisible = false;
        if (tempToast) {
            restoreToastVisible = tempToast.classList.contains('is-visible') &&
                !tempToast.classList.contains('quizaccess-triview-hidden');
            if (tempToast.parentNode) {
                tempToast.parentNode.removeChild(tempToast);
            }
        }
        document.body.appendChild(overlayRoot);
        bindOverlayDomAndEvents(overlayRoot, restoreToastVisible);
        startMonitoringChannels();
        return overlayRoot;
    }).catch((err) => {
        window.console.error('[quizaccess_triview] failed to render lock_overlay template:', err);
        document.body.classList.add('quizaccess-triview-locked');
        if (!preLockShield || !preLockShield.isConnected) {
            preLockShield = document.createElement('div');
            preLockShield.id = 'quizaccess-triview-prelock';
            preLockShield.className = 'quizaccess-triview-lock-overlay';
            document.body.appendChild(preLockShield);
        }
        preLockShield.textContent = '';
        const card = document.createElement('div');
        card.className = 'quizaccess-triview-lock-card';
        const heading = document.createElement('h2');
        heading.className = 'quizaccess-triview-lock-title';
        heading.textContent = strings.guardInitErrorTitle || 'Proctoring initialization failed';
        const msg = document.createElement('p');
        msg.className = 'quizaccess-triview-lock-message';
        msg.textContent = strings.guardInitErrorMessage ||
            'Monitoring could not be initialized. Reload the page to continue or return to the quiz.';
        const actions = document.createElement('div');
        actions.className = 'quizaccess-triview-lock-actions';
        const reloadBtn = document.createElement('button');
        reloadBtn.type = 'button';
        reloadBtn.className = 'btn btn-primary';
        reloadBtn.textContent = strings.guardInitReloadBtn || 'Reload page';
        reloadBtn.addEventListener('click', () => {
            window.location.reload();
        });
        const exitBtn = document.createElement('button');
        exitBtn.type = 'button';
        exitBtn.className = 'btn btn-secondary quizaccess-triview-lock-exit-btn';
        exitBtn.textContent = strings.actionExit || 'Back to quiz';
        exitBtn.addEventListener('click', (e) => {
            e.preventDefault();
            exitAttemptPage();
        });
        actions.appendChild(reloadBtn);
        actions.appendChild(exitBtn);
        card.appendChild(heading);
        card.appendChild(msg);
        card.appendChild(actions);
        preLockShield.appendChild(card);
    });

    window.addEventListener('pagehide', () => {
        state.destroyed = true;
        sendLeaveSignal(false);
        if (typeof state.teardownSpa === 'function') {
            state.teardownSpa();
        }
        if (typeof state.teardownFocusGuard === 'function') {
            state.teardownFocusGuard();
        }
        if (typeof state.teardownClipboardGuard === 'function') {
            state.teardownClipboardGuard();
        }
        if (typeof state.teardownWatermarkGuard === 'function') {
            state.teardownWatermarkGuard();
        }
        if (typeof state.teardownTranslateGuard === 'function') {
            state.teardownTranslateGuard();
        }
        if (typeof state.teardownExamMediaGuard === 'function') {
            state.teardownExamMediaGuard();
        }
        if (state.sidecamTimer !== null) {
            window.clearTimeout(state.sidecamTimer);
            state.sidecamTimer = null;
        }
        if (state.presenceTimer !== null) {
            window.clearInterval(state.presenceTimer);
            state.presenceTimer = null;
        }
        let keepAudioStreamForUpload = false;
        if (state.audioRecording && (Date.now() - state.audioRecordingStartedAt >= AUDIO_PARTIAL_MIN_MS)) {
            keepAudioStreamForUpload = true;
            flushAudioClipIfReady(AUDIO_PARTIAL_MIN_MS, true);
        }
        cleanupSourceMedia('webcam');
        cleanupSourceMedia('screen');
        if (keepAudioStreamForUpload) {
            clearSourceTimers('audio');
            unbindAudioGestureResume();
            if (state.audioContext && typeof state.audioContext.close === 'function') {
                state.audioContext.close().catch(() => null);
            }
            state.audioContext = null;
        } else {
            cleanupSourceMedia('audio', true);
        }
        const host = document.getElementById('quizaccess-triview-video-host');
        if (host && host.parentNode) {
            host.parentNode.removeChild(host);
        }
    });
};
