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
 * @module      quizaccess_triview/preflight
 * @copyright   2026 EduPlugins Studio
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';

const POLL_INTERVAL_MS = 3500;
const PAIRED_POLL_INTERVAL_MS = 8000;
const PREFLIGHT_CREATE_TIMEOUT_MS = 20000;
const PREFLIGHT_POLL_TIMEOUT_MS = 15000;
const PREFLIGHT_QR_CACHE_PREFIX = 'quizaccess_triview_pf_qr_';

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
 * Stops all media tracks in a MediaStream safely.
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
            // Ignore tracks that are already stopped.
        }
    });
};

/**
 * Checks whether an element is currently visible in layout.
 *
 * @param {HTMLElement} el Element to test.
 * @return {boolean}
 */
const isElementVisible = (el) => {
    if (!el || !el.isConnected) {
        return false;
    }
    return el.offsetParent !== null || el.getClientRects().length > 0;
};

/**
 * Computes root-mean-square input amplitude from a Web Audio AnalyserNode.
 *
 * @param {AnalyserNode} analyser Web Audio analyser node.
 * @param {Float32Array|null} floatBuf Reusable float sample buffer.
 * @param {Uint8Array|null} byteBuf Reusable byte sample buffer fallback.
 * @return {number} Normalized RMS amplitude between 0 and 1.
 */
const computeAnalyserRms = (analyser, floatBuf, byteBuf) => {
    if (typeof analyser.getFloatTimeDomainData === 'function' && floatBuf) {
        analyser.getFloatTimeDomainData(floatBuf);
        let sumSq = 0;
        for (let i = 0; i < floatBuf.length; i++) {
            const v = floatBuf[i];
            sumSq += v * v;
        }
        return Math.sqrt(sumSq / floatBuf.length);
    }
    if (typeof analyser.getByteTimeDomainData === 'function' && byteBuf) {
        analyser.getByteTimeDomainData(byteBuf);
        let sumSq = 0;
        for (let i = 0; i < byteBuf.length; i++) {
            const v = (byteBuf[i] - 128) / 128;
            sumSq += v * v;
        }
        return Math.sqrt(sumSq / byteBuf.length);
    }
    return 0;
};

const PREFLIGHT_STRING_DEFAULTS = {
    pending: ['strPending', 'Pending'],
    ok: ['strOk', 'Verified'],
    consentOk: ['strConsentOk', 'Consent accepted'],
    webcamOk: ['strWebcamOk', 'Front webcam active'],
    webcamDenied: ['strWebcamDenied', 'Front webcam access denied'],
    audioOk: ['strAudioOk', 'Microphone active and ready'],
    audioDenied: ['strAudioDenied', 'Microphone access was denied or no microphone was found.'],
    audioIpadDenied: [
        'strAudioIpadDenied',
        'Microphone access was blocked on your iPad. Open this quiz directly in Safari and allow Microphone in Settings.',
    ],
    audioIpadSafari: [
        'strAudioIpadSafari',
        'Microphone verification is restricted in this iPad/iPhone app or browser. Open this quiz directly in Safari.',
    ],
    audioMuted: ['strAudioMuted', 'Your microphone appears to be muted. Unmute it and test again.'],
    audioUnsupported: ['strAudioUnsupported', 'Your browser does not support microphone monitoring.'],
    screenDeferred: [
        'strScreenDeferred',
        'Screen sharing supported — you will select your entire monitor when the exam opens.',
    ],
    screenMobileFallback: [
        'strScreenMobileFallback',
        'Authorized mobile contingency — screen capture exempted; webcam, audio, and side camera remain required.',
    ],
    screenIpadSafari: [
        'strScreenIpadSafari',
        'Screen sharing could not be started on this iPad. Open this quiz in Safari (iPadOS 17+) and check Screen Time settings.',
    ],
    screenUnsupported: ['strScreenUnsupported', 'Your browser does not support screen sharing (getDisplayMedia).'],
    mobileWaiting: ['strMobileWaiting', 'Waiting for mobile side camera...'],
    mobilePaired: ['strMobilePaired', 'Mobile side camera connected and active'],
    mobileLost: ['strMobileLost', 'Mobile heartbeat timed out'],
    sessionExpired: ['strSessionExpired', 'Session expired. Please refresh QR.'],
    progressCount: ['strProgressCount', '{done} / {total} verified'],
    progressReady: ['strProgressReady', '{done} / {total} Ready'],
    allReady: ['strAllReady', 'All required monitoring channels are verified.'],
    incomplete: ['strIncomplete', 'Complete all required checks to continue.'],
};

/**
 * Extracts localized UI strings from the preflight root dataset with safe defaults.
 *
 * @param {HTMLElement} root Preflight container element.
 * @returns {Object} Resolved string map.
 */
const buildPreflightStrings = (root) => {
    const strings = {};
    Object.keys(PREFLIGHT_STRING_DEFAULTS).forEach((key) => {
        const [dataKey, fallback] = PREFLIGHT_STRING_DEFAULTS[key];
        strings[key] = root.dataset[dataKey] || fallback;
    });
    return strings;
};

/**
 * Resolves the most helpful microphone error message for the current browser/device.
 *
 * @param {Object} strings Localized preflight string map.
 * @param {boolean} isUnsupported Whether getUserMedia itself is missing.
 * @return {string}
 */
const resolvePreflightAudioError = (strings, isUnsupported) => {
    if (isNonSafariOnAppleTouch()) {
        return strings.audioIpadSafari || strings.audioDenied;
    }
    if (isIPadOSDevice()) {
        return isUnsupported
            ? (strings.audioIpadSafari || strings.audioUnsupported)
            : (strings.audioIpadDenied || strings.audioDenied);
    }
    return isUnsupported ? strings.audioUnsupported : strings.audioDenied;
};

/**
 * Resolves the most helpful screen-sharing error message for the current browser/device.
 *
 * @param {Object} strings Localized preflight string map.
 * @return {string}
 */
const resolvePreflightScreenError = (strings) => {
    if (isIPadOSDevice() || isNonSafariOnAppleTouch()) {
        return strings.screenIpadSafari || strings.screenUnsupported;
    }
    return strings.screenUnsupported;
};

/**
 * Resolves the preflight container root element from config or DOM fallbacks.
 *
 * @param {Object} config Server-provided configuration object.
 * @returns {HTMLElement|null} Root container element.
 */
const resolvePreflightRoot = (config) => (
    document.getElementById(config.rootId) ||
    document.getElementById('quizaccess-triview-preflight') ||
    document.querySelector('.quizaccess-triview-preflight')
);

/**
 * Reads a cached preflight QR SVG markup from sessionStorage for non-destructive restoration.
 *
 * @param {number} sid TriView session ID.
 * @return {string} Cached SVG markup or empty string.
 */
const getCachedPreflightQr = (sid) => {
    if (!sid || sid <= 0) {
        return '';
    }
    try {
        return String(window.sessionStorage.getItem(`${PREFLIGHT_QR_CACHE_PREFIX}${sid}`) || '');
    } catch (err) {
        return '';
    }
};

/**
 * Stores generated preflight QR SVG markup in sessionStorage for reuse without token rotation.
 *
 * @param {number} sid TriView session ID.
 * @param {string} svg Inline SVG markup.
 */
const setCachedPreflightQr = (sid, svg) => {
    if (!sid || sid <= 0 || !svg) {
        return;
    }
    try {
        window.sessionStorage.setItem(`${PREFLIGHT_QR_CACHE_PREFIX}${sid}`, String(svg));
    } catch (err) {
        // Ignore storage quota or private mode errors.
    }
};

/**
 * Removes any cached preflight QR SVG markup for the given session ID.
 *
 * @param {number} sid TriView session ID.
 */
const clearCachedPreflightQr = (sid) => {
    if (!sid || sid <= 0) {
        return;
    }
    try {
        window.sessionStorage.removeItem(`${PREFLIGHT_QR_CACHE_PREFIX}${sid}`);
    } catch (err) {
        // Ignore storage quota or private mode errors.
    }
};

/**
 * Parses numeric and boolean preflight configuration flags with dataset fallbacks.
 *
 * @param {Object} config Server-provided configuration object.
 * @param {HTMLElement} root Preflight container element.
 * @returns {Object} Normalized configuration flags.
 */
const parsePreflightConfig = (config, root) => {
    const canUseMobileFallback = Boolean(config.canusemobilefallback) || root.dataset.canusemobilefallback === '1';
    return {
        cmid: Number(config.cmid) || Number(root.dataset.cmid) || 0,
        attemptid: Number(config.attemptid) || Number(root.dataset.attemptid) || 0,
        sessionId: Number(config.sessionid) || Number(root.dataset.sessionid) || 0,
        reqWebcam: Boolean(config.reqwebcam),
        reqScreen: Boolean(config.reqscreen),
        reqSidecam: Boolean(config.reqsidecam),
        reqAudio: Boolean(config.reqaudio),
        canUseMobileFallback,
        isFallbackMobile: Boolean(config.isfallbackmobile) && canUseMobileFallback,
        mobilePaired: Boolean(config.mobilepaired),
    };
};

/**
 * Initializes the TriView preflight interactive workflow.
 *
 * @param {Object} config Server-provided configuration object.
 */
export const init = (config) => {
    const root = resolvePreflightRoot(config);
    if (!root || root.dataset.triviewInitialized === '1') {
        return;
    }
    root.dataset.triviewInitialized = '1';
    if (root.id !== 'quizaccess-triview-preflight' && !document.getElementById('quizaccess-triview-preflight')) {
        root.id = 'quizaccess-triview-preflight';
    }

    const parsed = parsePreflightConfig(config, root);
    const {cmid, attemptid, reqWebcam, reqScreen, reqSidecam, reqAudio, canUseMobileFallback} = parsed;
    const isMobileDevice = isMobileOrTabletDevice();
    const strings = buildPreflightStrings(root);

    const q = (role) => root.querySelector(`[data-role="${role}"]`);

    const consentCheckbox = q('consent-checkbox');
    const webcamBtn = q('webcam-btn');
    const audioBtn = q('audio-btn');
    const audioMeterWrap = q('audio-meter-wrap');
    const audioMeterTrack = q('audio-meter-track');
    const audioMeterBar = q('audio-meter-bar');
    const refreshQrBtn = q('refresh-qr-btn');
    const qrContainer = q('qr-container');
    const progressPill = q('progress-pill');
    const progressText = q('progress-text');
    const progressTrack = q('progress-track');
    const progressFill = q('progress-fill');
    const readyBanner = q('ready-banner');
    const readyBannerText = q('ready-banner-text');

    let sessionId = parsed.sessionId;
    let consentOk = Boolean(consentCheckbox && consentCheckbox.checked);
    let webcamOk = !reqWebcam;
    let screenOk = !reqScreen;
    let mobileOk = !reqSidecam || parsed.mobilePaired;
    let audioOk = !reqAudio;
    let isFallbackMobile = parsed.isFallbackMobile;
    let syncCount = 0;
    let createQueue = Promise.resolve();
    let modalOpened = false;
    let webcamStream = null;
    let audioStream = null;
    let audioContext = null;
    let audioSource = null;
    let audioAnalyser = null;
    let audioGain = null;
    let audioMeterTimer = null;
    let audioMuteTimer = null;
    let pollTimer = null;
    let pollInFlight = false;
    let formSubmitted = false;
    let leaveSignalSent = false;

    const getForm = () => root.closest('form');

    const applyDialogueLayoutClasses = () => {
        const cls = 'triview-preflight-dialogue';
        const targets = [
            root.closest('.moodle-dialogue'),
            root.closest('.modal-dialog'),
            root.closest('.modal'),
            root.closest('.fitem'),
        ];
        const form = getForm();
        if (form) {
            form.querySelectorAll('.fitem').forEach((item) => {
                if (item.contains(root) || item.id === 'fitem_id_triview_status' || item.id === 'fgroup_id_buttonar') {
                    targets.push(item);
                }
            });
        }
        targets.forEach((el) => {
            if (el) {
                el.classList.add(cls);
            }
        });
    };

    const getSubmitButton = (form) => {
        if (!form) {
            return null;
        }
        return form.querySelector(
            'input[type="submit"][name="submitbutton"], button[type="submit"][name="submitbutton"], ' +
            '#id_submitbutton, input[type="submit"]:not([name="cancel"]), button[type="submit"]:not([name="cancel"])'
        );
    };

    const syncHiddenFields = () => {
        const form = getForm();
        if (!form) {
            return;
        }
        const sessionInput = form.querySelector('input[name="triview_sessionid"]');
        if (sessionInput) {
            sessionInput.value = String(sessionId);
        }
        const consentInput = form.querySelector('input[name="triview_consent_ok"]');
        if (consentInput) {
            consentInput.value = consentOk ? '1' : '0';
        }
        const fallbackInput = form.querySelector('input[name="triview_isfallbackmobile"]');
        if (fallbackInput) {
            fallbackInput.value = isFallbackMobile ? '1' : '0';
        }
    };

    const formatLeadText = (container, text, separatorRegex) => {
        if (!container) {
            return;
        }
        const raw = String(text || '');
        const match = raw.match(separatorRegex);
        if (!match) {
            container.textContent = raw;
            return;
        }
        const strongEl = document.createElement('strong');
        strongEl.textContent = match[1];
        container.textContent = '';
        container.appendChild(strongEl);
        if (match[2]) {
            container.appendChild(document.createTextNode(match[2]));
        }
    };

    const setStepState = (stepName, state, badgeText, feedbackText) => {
        const stepEl = q(`step-${stepName}`);
        const badgeEl = q(`${stepName}-badge`);
        const feedbackEl = q(`${stepName}-feedback`);

        if (stepEl) {
            stepEl.classList.remove('is-ok', 'is-error');
            if (state === 'ok') {
                stepEl.classList.add('is-ok');
            } else if (state === 'error') {
                stepEl.classList.add('is-error');
            }
        }

        if (badgeEl) {
            badgeEl.classList.remove(
                'quizaccess-triview-badge--pending',
                'quizaccess-triview-badge--ok',
                'quizaccess-triview-badge--error'
            );
            if (state === 'ok') {
                badgeEl.classList.add('quizaccess-triview-badge--ok');
            } else if (state === 'error') {
                badgeEl.classList.add('quizaccess-triview-badge--error');
            } else {
                badgeEl.classList.add('quizaccess-triview-badge--pending');
            }
            if (badgeText) {
                badgeEl.textContent = badgeText;
            }
        }

        if (feedbackEl) {
            feedbackEl.classList.remove('is-ok', 'is-error', 'is-pending', 'quizaccess-triview-hidden');
            if (!feedbackText) {
                feedbackEl.textContent = '';
                feedbackEl.classList.add('quizaccess-triview-hidden');
            } else {
                if (stepName === 'screen') {
                    formatLeadText(feedbackEl, feedbackText, /^([^\u2014-]+?)(\s*[\u2014-]\s*[\s\S]*)$/);
                } else {
                    feedbackEl.textContent = feedbackText;
                }
                if (state === 'ok') {
                    feedbackEl.classList.add('is-ok');
                } else if (state === 'error') {
                    feedbackEl.classList.add('is-error');
                } else {
                    feedbackEl.classList.add('is-pending');
                }
            }
        }
    };

    const showVideo = (kind, stream) => {
        const wrap = q(`${kind}-preview-wrap`);
        const video = q(`${kind}-preview`);
        if (video) {
            video.srcObject = stream;
            if (typeof video.play === 'function') {
                video.play().catch(() => null);
            }
        }
        if (wrap) {
            wrap.classList.remove('quizaccess-triview-hidden');
        }
    };

    const hideVideo = (kind) => {
        const wrap = q(`${kind}-preview-wrap`);
        const video = q(`${kind}-preview`);
        if (video) {
            video.srcObject = null;
        }
        if (wrap) {
            wrap.classList.add('quizaccess-triview-hidden');
        }
    };

    const checkScreenCapability = () => {
        if (!reqScreen) {
            screenOk = true;
            return;
        }
        const supported = Boolean(
            navigator.mediaDevices && typeof navigator.mediaDevices.getDisplayMedia === 'function'
        );
        if (supported && !isFallbackMobile) {
            screenOk = true;
            setStepState('screen', 'ok', strings.ok, strings.screenDeferred);
        } else if (canUseMobileFallback && (isMobileDevice || isFallbackMobile)) {
            isFallbackMobile = true;
            screenOk = true;
            setStepState('screen', 'ok', strings.ok, strings.screenMobileFallback);
        } else {
            screenOk = false;
            setStepState('screen', 'error', strings.pending, resolvePreflightScreenError(strings));
        }
    };

    const isPreflightOpen = () => {
        if (!isElementVisible(root)) {
            return false;
        }
        const dialogue = root.closest('.moodle-dialogue');
        if (dialogue) {
            return !dialogue.classList.contains('moodle-dialogue-hidden') &&
                dialogue.getAttribute('aria-hidden') !== 'true';
        }
        const modal = root.closest('.modal');
        if (modal) {
            return modal.classList.contains('show') || modal.getAttribute('aria-hidden') !== 'true';
        }
        // On quiz view.php, wait until Moodle moves the form into a dialogue/modal or the user clicks start.
        if (document.body && document.body.id === 'page-mod-quiz-view') {
            return modalOpened;
        }
        if (document.querySelector('.quizstartbuttondiv')) {
            return modalOpened;
        }
        return true;
    };

    const clearAudioMuteTimer = () => {
        if (audioMuteTimer !== null) {
            window.clearTimeout(audioMuteTimer);
            audioMuteTimer = null;
        }
    };

    const stopAudioMeter = () => {
        clearAudioMuteTimer();
        if (audioMeterTimer !== null) {
            window.clearInterval(audioMeterTimer);
            audioMeterTimer = null;
        }
        if (audioSource) {
            try {
                audioSource.disconnect();
            } catch (err) {
                // Ignore disconnected node errors.
            }
            audioSource = null;
        }
        if (audioGain) {
            try {
                audioGain.disconnect();
            } catch (err) {
                // Ignore disconnected node errors.
            }
            audioGain = null;
        }
        audioAnalyser = null;
        if (audioContext && typeof audioContext.close === 'function') {
            audioContext.close().catch(() => null);
        }
        audioContext = null;
        if (audioMeterBar) {
            audioMeterBar.style.width = '0%';
        }
        if (audioMeterTrack) {
            audioMeterTrack.setAttribute('aria-valuenow', '0');
        }
        if (audioMeterWrap) {
            audioMeterWrap.classList.add('quizaccess-triview-hidden');
        }
    };

    const startAudioMeter = (stream) => {
        stopAudioMeter();
        if (audioMeterWrap) {
            audioMeterWrap.classList.remove('quizaccess-triview-hidden');
        }
        const AudioCtx = window.AudioContext || window.webkitAudioContext;
        if (!AudioCtx) {
            return;
        }
        try {
            audioContext = new AudioCtx();
            if (audioContext.state === 'suspended' && typeof audioContext.resume === 'function') {
                audioContext.resume().catch(() => null);
            }
            audioSource = audioContext.createMediaStreamSource(stream);
            audioAnalyser = audioContext.createAnalyser();
            audioAnalyser.fftSize = 1024;
            audioGain = typeof audioContext.createGain === 'function' ? audioContext.createGain() : null;
            audioSource.connect(audioAnalyser);
            if (audioGain && audioContext.destination) {
                audioGain.gain.value = 0;
                audioAnalyser.connect(audioGain);
                audioGain.connect(audioContext.destination);
            }

            const floatBuf = typeof audioAnalyser.getFloatTimeDomainData === 'function'
                ? new window.Float32Array(audioAnalyser.fftSize)
                : null;
            const byteBuf = floatBuf ? null : new window.Uint8Array(audioAnalyser.fftSize);

            audioMeterTimer = window.setInterval(() => {
                if (!audioAnalyser || !audioMeterBar) {
                    return;
                }
                const rms = computeAnalyserRms(audioAnalyser, floatBuf, byteBuf);
                const pct = Math.min(100, Math.max(0, Math.round(Math.pow(Math.min(1, rms / 0.22), 0.55) * 100)));
                audioMeterBar.style.width = `${pct}%`;
                if (audioMeterTrack) {
                    audioMeterTrack.setAttribute('aria-valuenow', String(pct));
                }
            }, 80);
        } catch (err) {
            window.console.warn('[quizaccess_triview] AudioContext meter warning:', err);
        }
    };

    const isAllReady = () => (
        sessionId > 0 &&
        syncCount === 0 &&
        consentOk &&
        webcamOk &&
        screenOk &&
        mobileOk &&
        audioOk
    );

    const updateHeaderProgress = (ready) => {
        const checks = [consentOk];
        if (reqWebcam) {
            checks.push(webcamOk);
        }
        if (reqScreen) {
            checks.push(screenOk);
        }
        if (reqSidecam) {
            checks.push(mobileOk);
        }
        if (reqAudio) {
            checks.push(audioOk);
        }

        const total = checks.length;
        const done = checks.filter(Boolean).length;
        const pct = total > 0 ? Math.round((done / total) * 100) : 0;
        const isComplete = ready && done === total;

        if (progressFill) {
            progressFill.style.width = `${pct}%`;
            progressFill.classList.toggle('is-complete', isComplete);
        }
        if (progressTrack) {
            progressTrack.setAttribute('aria-valuenow', String(pct));
        }
        if (progressPill) {
            progressPill.classList.toggle('is-complete', isComplete);
        }
        if (progressText) {
            const tpl = isComplete ? strings.progressReady : strings.progressCount;
            progressText.textContent = tpl.replace('{done}', String(done)).replace('{total}', String(total));
        }
    };

    const updateReadiness = () => {
        syncHiddenFields();
        const ready = isAllReady();

        const form = getForm();
        const submitBtn = getSubmitButton(form);
        if (submitBtn) {
            submitBtn.disabled = !ready;
        }

        updateHeaderProgress(ready);

        if (readyBanner) {
            readyBanner.classList.remove('quizaccess-triview-banner--ok', 'quizaccess-triview-banner--pending');
            const bannerTarget = readyBannerText || readyBanner;
            if (ready) {
                readyBanner.classList.add('quizaccess-triview-banner--ok');
                bannerTarget.textContent = strings.allReady;
            } else {
                readyBanner.classList.add('quizaccess-triview-banner--pending');
                bannerTarget.textContent = strings.incomplete;
            }
        }
    };

    const sendPreflightLeave = (immediate) => {
        if (!reqSidecam || sessionId <= 0 || (leaveSignalSent && !immediate)) {
            return;
        }
        const M = window.M || {};
        if (!M.cfg || !M.cfg.wwwroot || !M.cfg.sesskey) {
            return;
        }
        leaveSignalSent = true;
        const url = `${M.cfg.wwwroot}/lib/ajax/service.php` +
            `?sesskey=${encodeURIComponent(M.cfg.sesskey)}` +
            `&info=quizaccess_triview_leave_attempt&nosessionupdate=true`;
        const body = JSON.stringify([{
            index: 0,
            methodname: 'quizaccess_triview_leave_attempt',
            args: {
                cmid: Number(cmid),
                sessionid: Number(sessionId),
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

    const createOrSyncSession = (consentValue, forceRefresh, revokeExisting = false) => {
        leaveSignalSent = false;
        syncCount++;
        updateReadiness();

        const runRequest = () => {
            const args = {
                cmid: Number(cmid),
                attemptid: Number(attemptid),
                consentaccepted: Boolean(consentValue),
                forcerefresh: Boolean(forceRefresh),
                sessionid: Number(sessionId),
                isfallbackmobile: Boolean(isFallbackMobile),
            };
            if (revokeExisting) {
                args.revokeexisting = true;
            }

            // Wrap jQuery.Deferred returned by core/ajax into a native ES6 Promise before chaining .finally().
            return Promise.resolve(Ajax.call(
                [{
                    methodname: 'quizaccess_triview_create_session',
                    args,
                }],
                true,
                true,
                true,
                PREFLIGHT_CREATE_TIMEOUT_MS
            )[0]).then((res) => {
                sessionId = Number(res.sessionid) || sessionId;
                root.dataset.sessionid = String(sessionId);
                if (canUseMobileFallback && res.isfallbackmobile) {
                    isFallbackMobile = true;
                }
                if (syncCount <= 1) {
                    consentOk = Boolean(res.consentaccepted);
                    if (consentCheckbox) {
                        consentCheckbox.checked = consentOk;
                    }
                    if (consentOk) {
                        setStepState('consent', 'ok', strings.ok, strings.consentOk);
                    } else {
                        setStepState('consent', 'pending', strings.pending, '');
                    }
                }
                if (reqSidecam) {
                    if (res.qrsvg) {
                        setCachedPreflightQr(sessionId, res.qrsvg);
                        if (qrContainer && (forceRefresh || !qrContainer.querySelector('svg'))) {
                            qrContainer.innerHTML = res.qrsvg;
                        }
                    }
                    mobileOk = Boolean(res.mobilepaired) && Boolean(res.heartbeatfresh);
                    if (mobileOk) {
                        setStepState('mobile', 'ok', strings.ok, strings.mobilePaired);
                    } else {
                        setStepState('mobile', 'pending', strings.pending, strings.mobileWaiting);
                    }
                }
                return res;
            });
        };

        createQueue = createQueue.catch(() => null).then(runRequest).catch((err) => {
            window.console.error('[quizaccess_triview] quizaccess_triview_create_session failed:', err);
            const msg = (err && err.message) ? err.message : strings.sessionExpired;
            setStepState('consent', 'error', strings.pending, msg);
        }).finally(() => {
            syncCount = Math.max(0, syncCount - 1);
            updateReadiness();
        });

        return createQueue;
    };

    const stopPolling = () => {
        if (pollTimer !== null) {
            window.clearTimeout(pollTimer);
            pollTimer = null;
        }
    };

    let pollMobileStatus = null;

    const scheduleNextPoll = () => {
        stopPolling();
        if (!reqSidecam || !isPreflightOpen()) {
            return;
        }
        const baseMs = mobileOk ? PAIRED_POLL_INTERVAL_MS : POLL_INTERVAL_MS;
        const jitterMs = Math.round((Math.random() - 0.5) * 800);
        pollTimer = window.setTimeout(() => {
            pollTimer = null;
            if (typeof pollMobileStatus === 'function') {
                pollMobileStatus();
            }
        }, Math.max(1500, baseMs + jitterMs));
    };

    pollMobileStatus = () => {
        if (!isPreflightOpen()) {
            stopPolling();
            return;
        }
        if (!reqSidecam || sessionId <= 0 || pollInFlight) {
            return;
        }
        leaveSignalSent = false;
        pollInFlight = true;

        // Wrap jQuery.Deferred returned by core/ajax into a native ES6 Promise before chaining .finally().
        Promise.resolve(Ajax.call(
            [{
                methodname: 'quizaccess_triview_get_session_status',
                args: {
                    cmid: Number(cmid),
                    sessionid: Number(sessionId),
                },
            }],
            true,
            true,
            true,
            PREFLIGHT_POLL_TIMEOUT_MS
        )[0]).then((res) => {
            if (res.expired) {
                mobileOk = false;
                setStepState('mobile', 'error', strings.pending, strings.sessionExpired);
                updateReadiness();
                return res;
            }
            const paired = Boolean(res.mobilepaired);
            const fresh = Boolean(res.heartbeatfresh);
            mobileOk = paired && fresh;

            if (mobileOk) {
                setStepState('mobile', 'ok', strings.ok, strings.mobilePaired);
            } else if (paired && !fresh) {
                setStepState('mobile', 'error', strings.pending, strings.mobileLost);
            } else {
                setStepState('mobile', 'pending', strings.pending, strings.mobileWaiting);
            }
            updateReadiness();
            return res;
        }).catch((err) => {
            window.console.error('[quizaccess_triview] quizaccess_triview_get_session_status failed:', err);
        }).finally(() => {
            pollInFlight = false;
            if (isPreflightOpen()) {
                scheduleNextPoll();
            }
        });
    };

    const startPolling = () => {
        if (!reqSidecam || !isPreflightOpen() || pollTimer !== null || pollInFlight) {
            return;
        }
        scheduleNextPoll();
    };

    if (consentCheckbox) {
        consentCheckbox.addEventListener('change', () => {
            consentOk = consentCheckbox.checked;
            if (consentOk) {
                setStepState('consent', 'ok', strings.ok, strings.consentOk);
            } else {
                setStepState('consent', 'pending', strings.pending, '');
            }
            createOrSyncSession(consentOk, false).then((res) => {
                if (reqSidecam && !mobileOk && isPreflightOpen()) {
                    startPolling();
                    pollMobileStatus();
                }
                return res;
            }).catch(() => null);
        });
    }

    const bindWebcamStream = (stream, track) => {
        track.addEventListener('ended', () => {
            if (webcamStream !== stream) {
                return;
            }
            webcamStream = null;
            webcamOk = false;
            hideVideo('webcam');
            setStepState('webcam', 'error', strings.pending, strings.webcamDenied);
            updateReadiness();
        });
        webcamStream = stream;
        webcamOk = true;
        showVideo('webcam', webcamStream);
        setStepState('webcam', 'ok', strings.ok, strings.webcamOk);
    };

    const scheduleAudioMuteCheck = (stream, track) => {
        clearAudioMuteTimer();
        audioMuteTimer = window.setTimeout(() => {
            audioMuteTimer = null;
            if (!audioStream || audioStream !== stream) {
                return;
            }
            if (track.muted || track.readyState !== 'live') {
                audioOk = false;
                setStepState('audio', 'error', strings.pending, strings.audioMuted);
            } else {
                audioOk = true;
                setStepState('audio', 'ok', strings.ok, strings.audioOk);
            }
            updateReadiness();
        }, 500);
    };

    const bindAudioStream = (stream, track) => {
        track.addEventListener('ended', () => {
            if (audioStream !== stream) {
                return;
            }
            clearAudioMuteTimer();
            audioStream = null;
            audioOk = false;
            stopAudioMeter();
            setStepState('audio', 'error', strings.pending, resolvePreflightAudioError(strings, false));
            updateReadiness();
        });
        track.addEventListener('mute', () => {
            if (!audioStream || audioStream !== stream) {
                return;
            }
            scheduleAudioMuteCheck(stream, track);
        });
        track.addEventListener('unmute', () => {
            clearAudioMuteTimer();
            if (!audioStream || audioStream !== stream || track.readyState !== 'live') {
                return;
            }
            audioOk = true;
            setStepState('audio', 'ok', strings.ok, strings.audioOk);
            updateReadiness();
        });
        audioStream = stream;
        if (track.muted) {
            audioOk = false;
            setStepState('audio', 'pending', strings.pending, '');
            scheduleAudioMuteCheck(stream, track);
        } else {
            audioOk = true;
            setStepState('audio', 'ok', strings.ok, strings.audioOk);
        }
        startAudioMeter(audioStream);
    };

    const isTrackLive = (stream, kind) => {
        if (!stream) {
            return false;
        }
        const tracks = kind === 'video' ? stream.getVideoTracks() : stream.getAudioTracks();
        return tracks.length > 0 && tracks[0].readyState === 'live';
    };

    const tryVideoOnlyFallback = async() => {
        let fallbackStream = null;
        try {
            fallbackStream = await navigator.mediaDevices.getUserMedia({
                video: {
                    facingMode: 'user',
                    width: {ideal: 640},
                    height: {ideal: 480},
                },
                audio: false,
            });
            const videoTrack = fallbackStream.getVideoTracks()[0];
            if (!videoTrack) {
                stopStream(fallbackStream);
                throw new Error('No fallback video track');
            }
            bindWebcamStream(fallbackStream, videoTrack);
        } catch (videoErr) {
            stopStream(fallbackStream);
            webcamStream = null;
            webcamOk = false;
            hideVideo('webcam');
            setStepState('webcam', 'error', strings.pending, strings.webcamDenied);
        }
        audioStream = null;
        audioOk = false;
        setStepState('audio', 'error', strings.pending, resolvePreflightAudioError(strings, false));
    };

    const acquireCombinedMobileMedia = async() => {
        if (isTrackLive(webcamStream, 'video') && isTrackLive(audioStream, 'audio') && webcamOk && audioOk) {
            showVideo('webcam', webcamStream);
            startAudioMeter(audioStream);
            updateReadiness();
            return;
        }
        if (!navigator.mediaDevices || typeof navigator.mediaDevices.getUserMedia !== 'function') {
            webcamOk = false;
            audioOk = false;
            stopAudioMeter();
            setStepState('webcam', 'error', strings.pending, strings.webcamDenied);
            setStepState('audio', 'error', strings.pending, resolvePreflightAudioError(strings, true));
            updateReadiness();
            return;
        }
        try {
            stopAudioMeter();
            stopStream(audioStream);
            stopStream(webcamStream);
            audioStream = null;
            webcamStream = null;
            const combined = await navigator.mediaDevices.getUserMedia({
                video: {
                    facingMode: 'user',
                    width: {ideal: 640},
                    height: {ideal: 480},
                },
                audio: {
                    echoCancellation: true,
                    autoGainControl: true,
                },
            });
            const videoTrack = combined.getVideoTracks()[0];
            const audioTrack = combined.getAudioTracks()[0];
            if (!videoTrack || !audioTrack) {
                stopStream(combined);
                throw new Error('Missing video or audio track');
            }
            const videoOnlyStream = new window.MediaStream([videoTrack]);
            const audioOnlyStream = new window.MediaStream([audioTrack]);
            bindWebcamStream(videoOnlyStream, videoTrack);
            bindAudioStream(audioOnlyStream, audioTrack);
        } catch (err) {
            window.console.error('[quizaccess_triview] combined mobile media access failed:', err);
            stopAudioMeter();
            stopStream(audioStream);
            stopStream(webcamStream);
            audioStream = null;
            webcamStream = null;
            await tryVideoOnlyFallback();
        }
        updateReadiness();
        if (reqSidecam && !mobileOk && isPreflightOpen()) {
            startPolling();
            pollMobileStatus();
        }
    };

    if (webcamBtn && reqWebcam) {
        webcamBtn.addEventListener('click', async() => {
            if (isMobileDevice && reqAudio) {
                await acquireCombinedMobileMedia();
                return;
            }
            if (!navigator.mediaDevices || typeof navigator.mediaDevices.getUserMedia !== 'function') {
                webcamOk = false;
                setStepState('webcam', 'error', strings.pending, strings.webcamDenied);
                updateReadiness();
                return;
            }
            try {
                stopStream(webcamStream);
                const stream = await navigator.mediaDevices.getUserMedia({
                    video: {
                        facingMode: 'user',
                        width: {ideal: 640},
                        height: {ideal: 480},
                    },
                    audio: false,
                });
                const track = stream.getVideoTracks()[0];
                if (!track) {
                    stopStream(stream);
                    throw new Error('No video track');
                }
                bindWebcamStream(stream, track);
            } catch (err) {
                window.console.error('[quizaccess_triview] webcam access failed:', err);
                stopStream(webcamStream);
                webcamStream = null;
                webcamOk = false;
                hideVideo('webcam');
                setStepState('webcam', 'error', strings.pending, strings.webcamDenied);
            }
            updateReadiness();
            if (reqSidecam && !mobileOk && isPreflightOpen()) {
                startPolling();
                pollMobileStatus();
            }
        });
    }

    if (audioBtn && reqAudio) {
        audioBtn.addEventListener('click', async() => {
            if (isMobileDevice && reqWebcam) {
                await acquireCombinedMobileMedia();
                return;
            }
            if (!navigator.mediaDevices || typeof navigator.mediaDevices.getUserMedia !== 'function') {
                audioOk = false;
                stopAudioMeter();
                setStepState('audio', 'error', strings.pending, resolvePreflightAudioError(strings, true));
                updateReadiness();
                return;
            }
            try {
                stopAudioMeter();
                stopStream(audioStream);
                const stream = await navigator.mediaDevices.getUserMedia({
                    audio: {
                        echoCancellation: true,
                        autoGainControl: true,
                    },
                    video: false,
                });
                const track = stream.getAudioTracks()[0];
                if (!track) {
                    stopStream(stream);
                    throw new Error('No audio track');
                }
                bindAudioStream(stream, track);
            } catch (err) {
                window.console.error('[quizaccess_triview] microphone access failed:', err);
                stopAudioMeter();
                stopStream(audioStream);
                audioStream = null;
                audioOk = false;
                setStepState('audio', 'error', strings.pending, resolvePreflightAudioError(strings, false));
            }
            updateReadiness();
            if (reqSidecam && !mobileOk && isPreflightOpen()) {
                startPolling();
                pollMobileStatus();
            }
        });
    }

    if (refreshQrBtn && reqSidecam) {
        refreshQrBtn.addEventListener('click', () => {
            refreshQrBtn.disabled = true;
            mobileOk = false;
            clearCachedPreflightQr(sessionId);
            setStepState('mobile', 'pending', strings.pending, strings.mobileWaiting);
            createOrSyncSession(consentOk, true, true).catch(() => null).finally(() => {
                refreshQrBtn.disabled = false;
            });
        });
    }

    // Enforce client-side readiness guard on form submit (excluding Moodle cancel action).
    const form = getForm();
    if (form) {
        form.addEventListener('submit', (e) => {
            if (e.submitter && e.submitter.name === 'cancel') {
                sendPreflightLeave(true);
                return;
            }
            updateReadiness();
            if (!isAllReady()) {
                e.preventDefault();
                e.stopPropagation();
            } else {
                formSubmitted = true;
                clearCachedPreflightQr(sessionId);
            }
        });
    }

    const checkOpenAndSync = () => {
        applyDialogueLayoutClasses();
        if (!isPreflightOpen()) {
            stopPolling();
            return;
        }
        updateReadiness();
        if (reqSidecam) {
            if (sessionId > 0 && qrContainer && qrContainer.querySelector('svg')) {
                setCachedPreflightQr(sessionId, qrContainer.innerHTML);
            }
            if (syncCount > 0) {
                startPolling();
                return;
            }
            if (sessionId <= 0) {
                createOrSyncSession(consentOk, false, false).then((res) => {
                    if (reqSidecam && isPreflightOpen()) {
                        startPolling();
                    }
                    return res;
                }).catch(() => null);
            } else if (!mobileOk && qrContainer && !qrContainer.querySelector('svg')) {
                const cachedSvg = getCachedPreflightQr(sessionId);
                if (cachedSvg) {
                    qrContainer.innerHTML = cachedSvg;
                    pollMobileStatus();
                } else {
                    createOrSyncSession(consentOk, true, false).then((res) => {
                        if (reqSidecam && isPreflightOpen()) {
                            startPolling();
                        }
                        return res;
                    }).catch(() => null);
                }
            } else {
                pollMobileStatus();
            }
        } else if (isFallbackMobile && sessionId <= 0 && syncCount === 0) {
            createOrSyncSession(consentOk, false, false);
        }
    };

    const onDocumentClick = (e) => {
        if (!root.isConnected || !e.target) {
            return;
        }
        if (e.target.closest('.quizstartbuttondiv')) {
            modalOpened = true;
            applyDialogueLayoutClasses();
            window.setTimeout(() => {
                applyDialogueLayoutClasses();
                checkOpenAndSync();
            }, 50);
        } else if (e.target.closest(
            '#id_cancel, .mod_quiz_preflight_popup .closebutton, .modal .btn-close, .modal [data-dismiss="modal"], ' +
            '.modal [data-bs-dismiss="modal"]'
        )) {
            modalOpened = false;
            stopPolling();
            sendPreflightLeave(true);
        }
    };
    const bootstrapPreflight = () => {
        document.addEventListener('click', onDocumentClick);

        // Trigger session creation and polling only once the preflight form is actually opened/visible.
        if (typeof window.IntersectionObserver === 'function') {
            const observer = new window.IntersectionObserver((entries) => {
                entries.forEach((entry) => {
                    if (entry.isIntersecting) {
                        checkOpenAndSync();
                    } else if (!isPreflightOpen()) {
                        stopPolling();
                    }
                });
            });
            observer.observe(root);
        }

        window.addEventListener('pagehide', () => {
            document.removeEventListener('click', onDocumentClick);
            stopPolling();
            if (!formSubmitted) {
                sendPreflightLeave(false);
            }
            stopAudioMeter();
            stopStream(audioStream);
            stopStream(webcamStream);
        });

        const audioPrivacySpan = root.querySelector('.quizaccess-triview-audio-privacy span');
        if (audioPrivacySpan) {
            formatLeadText(audioPrivacySpan, audioPrivacySpan.textContent, /^([^:]+:)([\s\S]*)$/);
        }
        if (consentOk) {
            setStepState('consent', 'ok', strings.ok, strings.consentOk);
        }
        applyDialogueLayoutClasses();
        checkScreenCapability();
        updateReadiness();
        if (reqSidecam || isFallbackMobile) {
            checkOpenAndSync();
        }
    };

    bootstrapPreflight();
};
