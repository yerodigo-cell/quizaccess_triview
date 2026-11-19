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

const SIDECAM_POLL_MS = 2000;
const SIDECAM_TOLERANCE_SEC = 16;
const FIRST_CAPTURE_DELAY_MS = 1500;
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
 * Detects whether the current browser is running on a mobile phone or tablet device.
 *
 * @return {boolean}
 */
const isMobileOrTabletDevice = () => {
    if (typeof navigator === 'undefined') {
        return false;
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

/**
 * Extracts and executes safe question/editor AMD calls emitted by Moodle's js_call_amd().
 *
 * Uses balanced parenthesis scanning over JSON parameters without eval().
 *
 * @param {Document} parsedDoc Parsed HTML document from SPA navigation response.
 */
const runParsedQuestionAmdCalls = (parsedDoc) => {
    if (!parsedDoc || typeof window.require !== 'function') {
        return;
    }
    const skipPrefixes = [
        'quizaccess_triview/',
        'core/first',
        'core/prefetch',
        'core/log',
        'core/page_global',
        'core/utility',
        'core/session/',
        'core_user/',
        'mod_quiz/submission_confirmation',
    ];
    const scripts = Array.from(parsedDoc.querySelectorAll('script:not([src])'));
    const markerRe = /require\(\s*\[\s*'([^']+)'\s*\]\s*,\s*function\s*\(\s*amd\s*\)\s*\{\s*amd\.([a-zA-Z0-9_]+)\s*\(/g;

    scripts.forEach((scriptEl) => {
        const code = scriptEl.textContent || '';
        if (!code || code.indexOf('require(') === -1) {
            return;
        }
        markerRe.lastIndex = 0;
        let match;
        while ((match = markerRe.exec(code)) !== null) {
            const modName = match[1];
            const funcName = match[2];
            if (skipPrefixes.some((p) => modName.indexOf(p) === 0)) {
                continue;
            }
            const argsStart = markerRe.lastIndex;
            let depth = 1;
            let inStr = false;
            let escaped = false;
            let quoteChar = '';
            let i = argsStart;
            for (; i < code.length && depth > 0; i++) {
                const ch = code[i];
                if (inStr) {
                    if (escaped) {
                        escaped = false;
                    } else if (ch === '\\') {
                        escaped = true;
                    } else if (ch === quoteChar) {
                        inStr = false;
                    }
                } else if (ch === '"' || ch === '\'') {
                    inStr = true;
                    quoteChar = ch;
                } else if (ch === '(') {
                    depth++;
                } else if (ch === ')') {
                    depth--;
                }
            }
            if (depth !== 0) {
                continue;
            }
            const argsText = code.slice(argsStart, i - 1).trim();
            let parsedArgs = [];
            if (argsText !== '') {
                try {
                    parsedArgs = JSON.parse(`[${argsText}]`);
                } catch (err) {
                    window.console.warn(`[quizaccess_triview] Skipping unparseable AMD args for ${modName}.${funcName}:`, err);
                    continue;
                }
            }
            try {
                window.require([modName], (amd) => {
                    if (amd && typeof amd[funcName] === 'function') {
                        amd[funcName](...parsedArgs);
                    }
                });
            } catch (err) {
                window.console.warn(`[quizaccess_triview] Failed to initialize ${modName}.${funcName}:`, err);
            }
        }
    });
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
    const reqFocus = config.reqfocus !== undefined ? Boolean(config.reqfocus) : true;
    const reqClipboard = config.reqclipboard !== undefined ? Boolean(config.reqclipboard) : true;
    const canUseMobileFallback = Boolean(config.canusemobilefallback);
    const isMobileDevice = isMobileOrTabletDevice();
    const hasDisplayMedia = Boolean(
        navigator.mediaDevices && typeof navigator.mediaDevices.getDisplayMedia === 'function'
    );
    const initialFallbackMobile = canUseMobileFallback && (
        Boolean(config.isfallbackmobile) ||
        (reqScreen && isMobileDevice && !hasDisplayMedia)
    );
    const reqScreenEffective = reqScreen && !initialFallbackMobile;
    const audioSensitivity = Object.prototype.hasOwnProperty.call(AUDIO_THRESHOLDS, config.audiosensitivity)
        ? config.audiosensitivity
        : 'medium';
    const strings = config.strings || {};
    const initialSidecamOk = !reqSidecam || Boolean(config.sidecampaired);

    let initialLockReason = '';
    if (reqScreenEffective) {
        initialLockReason = strings.screenPrompt || 'Please share your entire monitor to begin answering the exam.';
    } else if (!initialSidecamOk) {
        initialLockReason = strings.lockMessageHeartbeat || 'Mobile side camera heartbeat timed out.';
    }

    return {
        cmid: Number(config.cmid) || 0,
        attemptid: Number(config.attemptid) || 0,
        sessionid: Number(config.sessionid) || 0,
        reqWebcam,
        reqScreen,
        reqSidecam,
        reqAudio,
        reqFocus,
        reqClipboard,
        canUseMobileFallback,
        isMobileDevice,
        initialFallbackMobile,
        reqScreenEffective,
        audioSensitivity,
        strictMonitor: Boolean(config.strictmonitor),
        shotInterval: Math.max(10, Number(config.shotinterval) || 30),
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
    } catch (err) {
        initialCamMinimized = false;
        initialFocusCount = 0;
        initialClipboardCount = 0;
    }
    return {initialCamMinimized, initialFocusCount, initialClipboardCount};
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
    closeexit: ['closeExit', 'Exit to quiz page'],
    sidecamtitle: ['sidecamTitle', 'Reconnect your mobile side camera'],
    sidecamhint: ['sidecamHint', 'If you closed the tab on your phone, scan this QR code to reconnect.'],
    sidecamqrloading: ['sidecamQrLoading', 'Generating reconnection QR code...'],
    sidecamrefreshqr: ['sidecamRefreshQr', 'Show / Regenerate QR code'],
    clipboardtoast: ['clipboardToast', 'Copy, paste, right-click, and printing are disabled by TriView Proctor.'],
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
 * Initializes live proctoring guard on mod-quiz-attempt.
 *
 * @param {Object} config Server-provided configuration object.
 */
export const init = (config) => {
    if (window.__triviewAttemptGuardInitialized) {
        return;
    }
    window.__triviewAttemptGuardInitialized = true;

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
        canUseMobileFallback,
        isMobileDevice,
        initialFallbackMobile,
        audioSensitivity,
        strictMonitor,
        shotInterval,
        strings,
        initialSidecamOk,
    } = cfg;
    let reqScreenEffective = cfg.reqScreenEffective;

    if (cmid <= 0 || sessionid <= 0) {
        window.console.error('[quizaccess_triview] Invalid guard configuration (missing cmid or sessionid):', config);
        return;
    }

    const {initialCamMinimized, initialFocusCount, initialClipboardCount} = loadGuardSessionCounters(sessionid);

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
        internalDragActive: false,
        mediaPickerCount: 0,
        mediaPickerGraceUntil: 0,
        leavingAttempt: false,
        teardownFocusGuard: null,
        teardownSplitScreenGuard: null,
        teardownClipboardGuard: null,
        teardownExamMediaGuard: null,
        refreshClipboardIframes: null,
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
        sidecamQrLoaded: false,
        sidecamQrLoading: false,
        camPreviewMinimized: initialCamMinimized,
        destroyed: false,
    };

    window.__triviewStreams = {
        webcamStream: null,
        screenStream: null,
        audioStream: null,
    };

    if (reqScreenEffective) {
        document.body.classList.add('quizaccess-triview-locked');
    } else {
        document.body.classList.remove('quizaccess-triview-locked');
    }

    // Immediate lightweight shield while Mustache template renders asynchronously so questions never flash.
    let preLockShield = null;
    if (reqScreenEffective) {
        preLockShield = document.createElement('div');
        preLockShield.id = 'quizaccess-triview-prelock';
        preLockShield.className = 'quizaccess-triview-lock-overlay';
        const card = document.createElement('div');
        card.className = 'quizaccess-triview-lock-card';
        const heading = document.createElement('h2');
        heading.className = 'quizaccess-triview-lock-title';
        heading.textContent = strings.screenTitle || strings.lockTitle || 'Entire screen sharing required';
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
        if (state[initKey] !== null) {
            window.clearTimeout(state[initKey]);
            state[initKey] = null;
        }
        if (state[loopKey] !== null) {
            window.clearTimeout(state[loopKey]);
            state[loopKey] = null;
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
        return Promise.resolve(Ajax.call([{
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
        }])[0]).catch((err) => {
            window.console.error('[quizaccess_triview] quizaccess_triview_log_incident failed:', err);
        });
    };

    const uploadCapture = (sourceType, videoEl, incidentFlag = 0, notes = '') => {
        if (state.destroyed || !videoEl) {
            return Promise.resolve(null);
        }
        return captureFrameAsWebP(videoEl, sourceType).then((dataUri) => Ajax.call([{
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
        }])[0]).catch((err) => {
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

    const acquireMediaPicker = () => {
        state.mediaPickerCount += 1;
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

    const isFocusGuardArmed = () => (
        reqFocus &&
        !state.destroyed &&
        !state.leavingAttempt &&
        state.mediaPickerCount === 0 &&
        Date.now() >= state.mediaPickerGraceUntil &&
        (!reqWebcam || state.webcamInitialized) &&
        (!reqScreenEffective || state.screenInitialized)
    );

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
            el.closest('#responseform, .que, #region-main, .tox-tinymce, .tox-dialog, .editor_atto, .h5p-iframe-wrapper')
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

    const setupFocusGuard = () => {
        if (!reqFocus || typeof state.teardownFocusGuard === 'function') {
            return;
        }

        const onVisibilityChange = () => {
            if (document.hidden) {
                if (state.focusBlurTimer !== null) {
                    window.clearTimeout(state.focusBlurTimer);
                    state.focusBlurTimer = null;
                }
                if (isFocusGuardArmed() && !state.focusAlertOpen && !state.focusCurrentlyAway) {
                    triggerFocusLoss('tab_hidden');
                }
            } else {
                state.focusCurrentlyAway = false;
            }
        };

        const onWindowBlur = () => {
            if (!isFocusGuardArmed() || state.focusAlertOpen || state.focusCurrentlyAway) {
                return;
            }
            if (!document.hidden && isExamEmbeddedIframe(document.activeElement)) {
                if (state.focusBlurTimer !== null) {
                    window.clearTimeout(state.focusBlurTimer);
                    state.focusBlurTimer = null;
                }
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
                if (!document.hidden && isExamEmbeddedIframe(document.activeElement)) {
                    return;
                }
                if (document.hidden || !document.hasFocus()) {
                    triggerFocusLoss(document.hidden ? 'tab_hidden' : 'window_blur');
                }
            }, FOCUS_BLUR_CONFIRM_MS);
        };

        const onWindowFocus = () => {
            if (state.focusBlurTimer !== null) {
                window.clearTimeout(state.focusBlurTimer);
                state.focusBlurTimer = null;
            }
            state.focusCurrentlyAway = false;
        };

        document.addEventListener('visibilitychange', onVisibilityChange);
        window.addEventListener('blur', onWindowBlur);
        window.addEventListener('focus', onWindowFocus);
        setupMobileSplitScreenGuard();

        state.teardownFocusGuard = () => {
            document.removeEventListener('visibilitychange', onVisibilityChange);
            window.removeEventListener('blur', onWindowBlur);
            window.removeEventListener('focus', onWindowFocus);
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

    const showClipboardToast = () => {
        if (state.destroyed || state.leavingAttempt) {
            return;
        }
        const toast = ensureClipboardToastEl();
        if (!toast) {
            return;
        }
        const msg = strings.clipboardToast || 'Copy, paste, right-click, and printing are disabled by TriView Proctor.';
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

    const handleClipboardBlocked = (actionKind) => {
        if (!reqClipboard || state.destroyed || state.leavingAttempt) {
            return;
        }
        const now = Date.now();
        if (state.clipboardLastKind === actionKind && (now - state.clipboardLastAt) < CLIPBOARD_DEDUPE_MS) {
            return;
        }
        state.clipboardLastKind = actionKind;
        state.clipboardLastAt = now;

        state.clipboardTotalCount += 1;
        try {
            window.sessionStorage.setItem(
                `quizaccess_triview_clip_cnt_${sessionid}`,
                String(state.clipboardTotalCount)
            );
        } catch (err) {
            // Ignore storage quota or private mode errors.
        }

        showClipboardToast();

        const isImmediate = (actionKind === 'paste' || actionKind === 'drop');
        if (!isImmediate) {
            state.clipboardMinorCount += 1;
        }
        const shouldLog = isImmediate || state.clipboardMinorCount >= CLIPBOARD_MINOR_THRESHOLD;
        if (!shouldLog || now < state.clipboardCooldownUntil) {
            return;
        }

        state.clipboardCooldownUntil = now + CLIPBOARD_COOLDOWN_MS;
        state.clipboardMinorCount = 0;

        const noteMap = {
            copy: strings.clipboardNoteCopy || 'Blocked copy attempt (total blocked actions: {count}).',
            cut: strings.clipboardNoteCut || 'Blocked cut attempt (total blocked actions: {count}).',
            paste: strings.clipboardNotePaste || 'Blocked paste attempt (total blocked actions: {count}).',
            contextmenu: strings.clipboardNoteContextmenu || 'Blocked right-click context menu (total blocked actions: {count}).',
            print: strings.clipboardNotePrint || 'Blocked print/save page shortcut (total blocked actions: {count}).',
            shortcut: strings.clipboardNoteShortcut || 'Blocked restricted browser shortcut (total blocked actions: {count}).',
            drop: strings.clipboardNoteDrop ||
                'Blocked external text or file drop into answer field (total blocked actions: {count}).',
        };
        const template = noteMap[actionKind] || noteMap.shortcut;
        const humanNote = template.replace('{count}', String(state.clipboardTotalCount));
        logIncident('clipboard', 'clipboard_blocked', true, humanNote);
    };

    const setupClipboardGuard = () => {
        if (!reqClipboard || typeof state.teardownClipboardGuard === 'function') {
            return;
        }

        document.body.classList.add('quizaccess-triview-noprint', 'quizaccess-triview-noclipboard');

        const registeredDocs = new Map();
        const boundIframes = new WeakSet();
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

        const bindClipboardListenersToDoc = (targetDoc, isEditorIframe) => {
            if (!targetDoc || state.destroyed) {
                return;
            }
            const existing = registeredDocs.get(targetDoc);
            if (existing) {
                if (existing.body === targetDoc.body) {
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
            const onKeyDown = (e) => {
                const key = String(e.key || '').toLowerCase();
                if (e.metaKey || (e.ctrlKey && !e.altKey)) {
                    if (key === 'v') {
                        e.preventDefault();
                        e.stopPropagation();
                        handleClipboardBlocked('paste');
                        return;
                    }
                    if (key === 'c') {
                        e.preventDefault();
                        e.stopPropagation();
                        handleClipboardBlocked('copy');
                        return;
                    }
                    if (key === 'x') {
                        e.preventDefault();
                        e.stopPropagation();
                        handleClipboardBlocked('cut');
                        return;
                    }
                    if (key === 'p') {
                        e.preventDefault();
                        e.stopPropagation();
                        handleClipboardBlocked('print');
                        return;
                    }
                    if (key === 's' || key === 'u') {
                        e.preventDefault();
                        e.stopPropagation();
                        handleClipboardBlocked('shortcut');
                        return;
                    }
                }
                if (e.shiftKey && !e.ctrlKey && !e.metaKey && (e.key === 'Insert' || e.code === 'Insert')) {
                    e.preventDefault();
                    e.stopPropagation();
                    handleClipboardBlocked('paste');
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

            targetDoc.addEventListener('copy', onCopy, true);
            targetDoc.addEventListener('cut', onCut, true);
            targetDoc.addEventListener('paste', onPaste, true);
            targetDoc.addEventListener('contextmenu', onContextMenu, true);
            targetDoc.addEventListener('keydown', onKeyDown, true);
            targetDoc.addEventListener('dragstart', onDragStart, true);
            targetDoc.addEventListener('dragend', onDragEnd, true);
            targetDoc.addEventListener('drop', onDrop, true);

            const teardown = () => {
                targetDoc.removeEventListener('copy', onCopy, true);
                targetDoc.removeEventListener('cut', onCut, true);
                targetDoc.removeEventListener('paste', onPaste, true);
                targetDoc.removeEventListener('contextmenu', onContextMenu, true);
                targetDoc.removeEventListener('keydown', onKeyDown, true);
                targetDoc.removeEventListener('dragstart', onDragStart, true);
                targetDoc.removeEventListener('dragend', onDragEnd, true);
                targetDoc.removeEventListener('drop', onDrop, true);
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

        const scheduleDeferredIframeScan = () => {
            const timerId = window.setTimeout(() => {
                pendingScanTimers.delete(timerId);
                if (!state.destroyed) {
                    attachToIframes(document);
                }
            }, 250);
            pendingScanTimers.add(timerId);
        };

        bindClipboardListenersToDoc(document, false);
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
                    scheduleDeferredIframeScan();
                }
            });
            domObserver.observe(document.body, {
                childList: true,
                subtree: true,
            });
        }

        state.refreshClipboardIframes = (rootNode) => {
            attachToIframes(rootNode || document);
            scheduleDeferredIframeScan();
        };

        state.teardownClipboardGuard = () => {
            document.removeEventListener('focusin', onFocusIn, true);
            window.removeEventListener('blur', onWindowBlurForIframe);
            if (domObserver) {
                domObserver.disconnect();
                domObserver = null;
            }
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
            document.body.classList.remove('quizaccess-triview-noprint', 'quizaccess-triview-noclipboard');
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
            if (showSidecamBox && !state.sidecamQrLoaded && !state.sidecamQrLoading) {
                refreshMobileQr(false);
            }
        }
    };

    const syncOverlayLockTitle = (isInitialScreenPrompt, isFocusOnlyAlert) => {
        if (lockTitleEl) {
            if (isInitialScreenPrompt) {
                lockTitleEl.textContent = strings.screenTitle || strings.lockTitle || 'Entire screen sharing required';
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
            } else if (isFocusOnlyAlert) {
                lockSubtitleEl.textContent = strings.focusAlertSubtitle || 'Tab or window switch detected';
                lockSubtitleEl.classList.remove('quizaccess-triview-hidden');
            } else {
                lockSubtitleEl.textContent = strings.lockSubtitle || 'Monitoring source interrupted';
                lockSubtitleEl.classList.remove('quizaccess-triview-hidden');
            }
        }
    };

    const syncOverlayLockDetails = (isFocusAlert, isFocusOnlyAlert) => {
        if (lockMsgEl) {
            let msgText = '';
            if (isFocusOnlyAlert) {
                msgText = state.focusLockMessage || strings.focusAlertMessage || '';
            } else {
                const fallbackMsg = state.focusAlertOpen ? state.focusLockMessage : '';
                msgText = state.lockReason || fallbackMsg || strings.screenPrompt || '';
            }
            lockMsgEl.textContent = msgText;
        }
        if (focusBoxEl && focusCountEl) {
            if (isFocusAlert) {
                focusCountEl.textContent = (strings.focusAlertCount || 'Exits detected in this attempt: {count}')
                    .replace('{count}', String(state.focusLossCount));
                focusBoxEl.classList.remove('quizaccess-triview-hidden');
            } else {
                focusCountEl.textContent = '';
                focusBoxEl.classList.add('quizaccess-triview-hidden');
            }
        }
        if (focusAckBtn) {
            focusAckBtn.classList.toggle('quizaccess-triview-hidden', !isFocusAlert);
        }
    };

    syncOverlayUI = () => {
        const sourcesOk = state.webcamOk && state.screenOk && state.sidecamOk && state.audioOk;
        const allOk = sourcesOk && !state.focusAlertOpen;
        document.body.classList.toggle('quizaccess-triview-locked', !allOk);

        updateHudMicUI(0, AUDIO_THRESHOLDS[audioSensitivity] || AUDIO_THRESHOLDS.medium);
        syncHudWebcamUI();

        if (!overlayEl) {
            return;
        }

        syncOverlayChannelBadges();
        syncOverlayActionControls(allOk);

        if (allOk) {
            if (focusBoxEl && focusCountEl) {
                focusCountEl.textContent = '';
                focusBoxEl.classList.add('quizaccess-triview-hidden');
            }
            if (focusAckBtn) {
                focusAckBtn.classList.add('quizaccess-triview-hidden');
            }
            overlayEl.classList.add('quizaccess-triview-hidden');
            return;
        }

        const isInitialScreenPrompt = (
            !state.screenInitialized &&
            reqScreenEffective &&
            !state.screenOk &&
            !state.incidentOpen.screen
        );
        const isFocusAlert = Boolean(state.focusAlertOpen && !isInitialScreenPrompt);
        const isFocusOnlyAlert = Boolean(isFocusAlert && sourcesOk);

        syncOverlayLockTitle(isInitialScreenPrompt, isFocusOnlyAlert);
        syncOverlayLockDetails(isFocusAlert, isFocusOnlyAlert);
        overlayEl.classList.remove('quizaccess-triview-hidden');
    };

    const refreshMobileQr = (force = false) => {
        if (!reqSidecam || state.destroyed || state.sidecamQrLoading) {
            return Promise.resolve();
        }
        if (!force && state.sidecamQrLoaded) {
            return Promise.resolve();
        }
        state.sidecamQrLoading = true;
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

        return Promise.resolve(Ajax.call([{
            methodname: 'quizaccess_triview_refresh_mobile_qr',
            args: {
                cmid,
                sessionid,
            },
        }])[0]).then((res) => {
            if (state.destroyed) {
                return res;
            }
            state.sidecamQrLoaded = true;
            if (sidecamQrEl) {
                if (res.qrsvg) {
                    sidecamQrEl.innerHTML = res.qrsvg;
                } else if (res.qrdatauri) {
                    const img = document.createElement('img');
                    img.src = res.qrdatauri;
                    img.alt = strings.sidecamQrAlt || 'QR code to reconnect mobile side camera';
                    img.className = 'quizaccess-triview-qr-svg';
                    sidecamQrEl.innerHTML = '';
                    sidecamQrEl.appendChild(img);
                }
            }
            return res;
        }).catch((err) => {
            window.console.error('[quizaccess_triview] quizaccess_triview_refresh_mobile_qr failed:', err);
            if (sidecamFeedbackEl) {
                sidecamFeedbackEl.textContent = (err && err.message) ||
                    strings.sidecamQrError || 'Could not generate reconnection QR code. Please try again.';
                sidecamFeedbackEl.classList.remove('quizaccess-triview-hidden');
                sidecamFeedbackEl.classList.add('is-error');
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
        }, FIRST_CAPTURE_DELAY_MS);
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
        if (sourceType === 'sidecam') {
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
            return strings.lockMessageAudio || '';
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
            cleanupSourceMedia('webcam');
            triggerInterruption('webcam', 'webcam_stopped', strings.lockMessageWebcam || 'Webcam ended.');
        });
        track.addEventListener('mute', () => {
            if (state.destroyed || state.webcamStream !== stream) {
                return;
            }
            if (state.webcamInitialized) {
                triggerInterruption('webcam', 'webcam_stopped', strings.lockMessageWebcam || 'Webcam muted.');
            }
        });
        track.addEventListener('unmute', () => {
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
            triggerInterruption('screen', 'screen_stopped', strings.lockMessageScreen || 'Screen share unavailable.');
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
            if (strictMonitor && settings.displaySurface !== 'monitor') {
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
                cleanupSourceMedia('screen');
                triggerInterruption('screen', 'screen_stopped', strings.lockMessageScreen || 'Screen sharing stopped.');
            });
            track.addEventListener('mute', () => {
                if (state.destroyed || state.screenStream !== stream) {
                    return;
                }
                if (state.screenInitialized) {
                    triggerInterruption('screen', 'screen_stopped', strings.lockMessageScreen || 'Screen sharing muted.');
                }
            });
            track.addEventListener('unmute', () => {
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
                    state.lockReason = strings.screenPrompt || strings.lockMessageScreen || '';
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

    const pollSidecam = () => {
        if (!reqSidecam || state.destroyed || state.sidecamPollInFlight) {
            return;
        }
        state.sidecamPollInFlight = true;
        Promise.resolve(Ajax.call([{
            methodname: 'quizaccess_triview_get_session_status',
            args: {
                cmid,
                sessionid,
            },
        }])[0]).then((res) => {
            if (state.destroyed) {
                return res;
            }
            const healthy = !res.expired &&
                Boolean(res.mobilepaired) &&
                Boolean(res.heartbeatfresh) &&
                Number(res.secondsago) >= 0 &&
                Number(res.secondsago) <= SIDECAM_TOLERANCE_SEC;

            if (healthy) {
                resolveInterruption('sidecam');
            } else {
                triggerInterruption(
                    'sidecam',
                    'heartbeat_lost',
                    strings.lockMessageHeartbeat || 'Mobile side camera heartbeat timed out.'
                );
            }
            return res;
        }).catch((err) => {
            window.console.error('[quizaccess_triview] guard get_session_status failed:', err);
        }).finally(() => {
            state.sidecamPollInFlight = false;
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
                    `&info=quizaccess_triview_upload_capture`;
                return window.fetch(url, {
                    method: 'POST',
                    credentials: 'same-origin',
                    keepalive: true,
                    headers: {'Content-Type': 'application/json'},
                    body,
                }).catch(() => Ajax.call([{
                    methodname: 'quizaccess_triview_upload_capture',
                    args: payload,
                }])[0]);
            }
        }
        return Promise.resolve(Ajax.call([{
            methodname: 'quizaccess_triview_upload_capture',
            args: payload,
        }])[0]);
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
            cleanupSourceMedia('audio', false);
            triggerInterruption('audio', 'audio_stopped', strings.lockMessageAudio || 'Microphone ended.');
        });
        track.addEventListener('mute', () => {
            if (state.destroyed || state.audioStream !== stream) {
                return;
            }
            if (state.audioInitialized) {
                triggerInterruption('audio', 'audio_stopped', strings.lockMessageAudio || 'Microphone muted.');
            }
        });
        track.addEventListener('unmute', () => {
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
            state.audioMuteCheckTimer = window.setTimeout(() => {
                state.audioMuteCheckTimer = null;
                if (state.destroyed || state.audioStream !== stream) {
                    return;
                }
                if (track.muted || track.readyState !== 'live') {
                    triggerInterruption('audio', 'audio_stopped', strings.lockMessageAudio || 'Microphone muted.');
                } else {
                    resolveInterruption('audio');
                }
            }, 400);
        } else {
            resolveInterruption('audio');
        }
        return Promise.resolve(stream);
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
            triggerInterruption('audio', 'audio_stopped', strings.lockMessageAudio || 'Microphone unavailable.');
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
            triggerInterruption('webcam', 'webcam_stopped', strings.lockMessageWebcam || 'Webcam access denied.');
            triggerInterruption('audio', 'audio_stopped', strings.lockMessageAudio || 'Microphone access denied.');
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
            triggerInterruption('audio', 'audio_stopped', strings.lockMessageAudio || 'Microphone unavailable.');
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
            triggerInterruption('audio', 'audio_stopped', strings.lockMessageAudio || 'Microphone access denied.');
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
        const editorApi = window.tinymce || window.tinyMCE;
        if (editorApi && typeof editorApi.get === 'function') {
            form.querySelectorAll('textarea').forEach((ta) => {
                if (!ta.id) {
                    return;
                }
                try {
                    const inst = editorApi.get(ta.id);
                    if (inst && typeof inst.remove === 'function') {
                        inst.remove();
                    }
                } catch (err) {
                    // Ignore TinyMCE cleanup errors.
                }
            });
        }
    };

    const syncEditorsBeforeSubmit = () => {
        const editorApi = window.tinyMCE || window.tinymce;
        if (editorApi && typeof editorApi.triggerSave === 'function') {
            try {
                editorApi.triggerSave();
            } catch (err) {
                // Ignore editor save warnings.
            }
        }
    };

    const executeFormInlineScripts = (form) => {
        if (!form) {
            return;
        }
        const inlineScripts = Array.from(form.querySelectorAll('script'));
        inlineScripts.forEach((oldScript) => {
            const replacement = document.createElement('script');
            Array.from(oldScript.attributes).forEach((attr) => {
                replacement.setAttribute(attr.name, attr.value);
            });
            replacement.textContent = oldScript.textContent || '';
            if (oldScript.parentNode) {
                oldScript.parentNode.replaceChild(replacement, oldScript);
            }
        });
    };

    const rebindMoodleQuestionHooks = (form) => {
        if (!form) {
            return;
        }
        delete form.dataset.formSubmitted;
        form.setAttribute('autocomplete', 'off');
        form.querySelectorAll('.questionflagsavebutton').forEach((btn) => btn.remove());

        if (window.M && window.M.mod_quiz && window.M.mod_quiz.autosave) {
            const autosave = window.M.mod_quiz.autosave;
            try {
                if (autosave.delay_timer) {
                    window.clearTimeout(autosave.delay_timer);
                    // eslint-disable-next-line camelcase
                    autosave.delay_timer = null;
                }
                autosave.dirty = false;
                if (typeof autosave.save_hidden_field_values === 'function') {
                    autosave.save_hidden_field_values();
                }
            } catch (err) {
                // Ignore autosave sync warnings.
            }
        }

        if (typeof window.require === 'function') {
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
        }

        if (window.MathJax) {
            try {
                if (typeof window.MathJax.typesetPromise === 'function') {
                    window.MathJax.typesetPromise([form]).catch(() => null);
                } else if (window.MathJax.Hub && typeof window.MathJax.Hub.Queue === 'function') {
                    window.MathJax.Hub.Queue(['Typeset', window.MathJax.Hub, form]);
                }
            } catch (err) {
                // Ignore MathJax warnings.
            }
        }
    };

    const swapAttemptFromHtml = (html, targetUrl, pushHistory) => {
        const parsedDoc = new window.DOMParser().parseFromString(html, 'text/html');
        const newForm = parsedDoc.querySelector('#responseform');
        const currentForm = document.getElementById('responseform');
        if (!newForm || !currentForm) {
            return false;
        }

        cleanupEditorsInsideForm(currentForm);
        markFormClean(currentForm);

        const nextAction = newForm.getAttribute('action');
        if (nextAction) {
            currentForm.setAttribute('action', nextAction);
        }
        currentForm.innerHTML = newForm.innerHTML;

        const currentNav = document.getElementById('mod_quiz_navblock');
        const newNav = parsedDoc.getElementById('mod_quiz_navblock');
        if (currentNav && newNav) {
            currentNav.innerHTML = newNav.innerHTML;
        }

        if (parsedDoc.title) {
            document.title = parsedDoc.title;
        }
        if (pushHistory && window.history && typeof window.history.pushState === 'function') {
            window.history.pushState({triviewSpaPage: true}, document.title, targetUrl);
        }

        executeFormInlineScripts(currentForm);
        rebindMoodleQuestionHooks(currentForm);
        runParsedQuestionAmdCalls(parsedDoc);
        if (typeof state.refreshClipboardIframes === 'function') {
            state.refreshClipboardIframes(currentForm);
        }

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
        state.leavingAttempt = true;
        markFormClean(form);
        flushAudioClipIfReady(AUDIO_PARTIAL_MIN_MS, false).catch(() => null).finally(() => {
            window.location.href = targetUrl;
        });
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
            window.clearInterval(state.sidecamTimer);
            state.sidecamTimer = null;
        }
        cleanupSourceMedia('webcam');
        cleanupSourceMedia('screen');
        cleanupSourceMedia('audio', true);
        const host = document.getElementById('quizaccess-triview-video-host');
        if (host && host.parentNode) {
            host.parentNode.removeChild(host);
        }
        markFormClean(document.getElementById('responseform'));
        const M = window.M || {};
        window.location.href = ((M.cfg && M.cfg.wwwroot) || '') + '/mod/quiz/view.php?id=' + cmid;
    };

    const fallbackNativeSubmit = (form, submitter) => {
        state.leavingAttempt = true;
        state.spaNavigating = false;
        if (!form) {
            return;
        }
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
        syncEditorsBeforeSubmit();

        const formData = new window.FormData(form);
        if (submitter && submitter.name) {
            formData.set(submitter.name, submitter.value || '1');
        }

        const submitButtons = Array.from(form.querySelectorAll('input[type="submit"], button[type="submit"]'));
        submitButtons.forEach((btn) => {
            btn.disabled = true;
        });

        const actionUrl = form.getAttribute('action') || window.location.href;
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
            if (finalUrl.indexOf('mod/quiz/attempt.php') === -1) {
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
        });
    };

    const performSpaGet = (targetUrl) => {
        const spaUnsupported = typeof window.fetch !== 'function' || typeof window.DOMParser !== 'function';
        if (state.spaNavigating || state.destroyed || spaUnsupported) {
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
            if (finalUrl.indexOf('mod/quiz/attempt.php') === -1) {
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
            const href = link.getAttribute('href') || '';
            if (href.indexOf('attempt.php') === -1) {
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

    const bindOverlayDomAndEvents = (rootEl, restoreToastVisible) => {
        overlayEl = rootEl.querySelector('[data-role="lock-overlay"]');
        lockTitleEl = rootEl.querySelector('[data-role="lock-title"]');
        lockSubtitleEl = rootEl.querySelector('[data-role="lock-subtitle"]');
        lockMsgEl = rootEl.querySelector('[data-role="lock-message"]');
        focusBoxEl = rootEl.querySelector('[data-role="lock-focus-box"]');
        focusCountEl = rootEl.querySelector('[data-role="lock-focus-count"]');
        focusAckBtn = rootEl.querySelector('[data-role="lock-focus-ack-btn"]');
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
    };

    const startMonitoringChannels = () => {
        syncOverlayUI();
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
            state.sidecamTimer = window.setInterval(pollSidecam, SIDECAM_POLL_MS);
        }
    };

    setupClipboardGuard();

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
        if (preLockShield && preLockShield.parentNode) {
            preLockShield.parentNode.removeChild(preLockShield);
            preLockShield = null;
        }
        document.body.classList.remove('quizaccess-triview-locked');
    });

    window.addEventListener('pagehide', () => {
        state.destroyed = true;
        if (typeof state.teardownSpa === 'function') {
            state.teardownSpa();
        }
        if (typeof state.teardownFocusGuard === 'function') {
            state.teardownFocusGuard();
        }
        if (typeof state.teardownClipboardGuard === 'function') {
            state.teardownClipboardGuard();
        }
        if (typeof state.teardownExamMediaGuard === 'function') {
            state.teardownExamMediaGuard();
        }
        if (state.sidecamTimer !== null) {
            window.clearInterval(state.sidecamTimer);
            state.sidecamTimer = null;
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
