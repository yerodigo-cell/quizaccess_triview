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
 * Standalone mobile pairing companion controller for TriView Proctor.
 *
 * @package     quizaccess_triview
 * @copyright   2026 EduPlugins Studio
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

(function() {
    "use strict";

    var configEl = document.getElementById("tv-mobile-config");
    if (!configEl) {
        return;
    }
    var CFG;
    try {
        CFG = JSON.parse(configEl.textContent || "{}");
    } catch (e) {
        return;
    }
    var TOKEN_STORAGE_KEY = "quizaccess_triview_mobile_tok";
    var TOKEN_R_STORAGE_KEY = "quizaccess_triview_mobile_tok_r";
    var HEARTBEAT_MS = 8000;
    var PREPAIR_HEARTBEAT_MS = 15000;
    var STANDBY_FAST_MS = 5000;
    var STANDBY_MED_MS = 10000;
    var STANDBY_SLOW_MS = 20000;
    var STANDBY_MAX_AUTO_MS = 600000;
    var INIT_TIMEOUT_MS = 15000;
    var HEARTBEAT_TIMEOUT_MS = 15000;
    var UPLOAD_TIMEOUT_MS = 25000;
    var MUTE_DISCONNECT_DEBOUNCE_MS = 2500;
    var LANDSCAPE_IDEAL_W = 1280;
    var LANDSCAPE_IDEAL_H = 720;
    var PORTRAIT_IDEAL_W = 640;
    var PORTRAIT_IDEAL_H = 480;
    var MAX_CAPTURE_EDGE = 960;
    var MAX_UPLOAD_BYTES = 190 * 1024;

    var subtitleEl = document.getElementById("tv-quiz-subtitle");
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
    var standbyView = document.getElementById("tv-standby-view");
    var standbyHintEl = document.getElementById("tv-standby-hint");
    var standbyReconnectBtn = document.getElementById("tv-standby-reconnect-btn");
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
    var heartbeatIntervalMs = HEARTBEAT_MS;
    var captureTimer = null;
    var muteRecoveryTimer = null;
    var cameraStartPromise = null;
    var isDisconnectedState = false;
    var isStandby = false;
    var resumingFromStandby = false;
    var heartbeatInFlight = false;
    var pairingInFlight = false;
    var initCompleted = !CFG.needsInit;
    var initPendingRetry = false;
    var standbyEnteredAt = 0;
    var standbyPaused = false;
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
            var beaconFd = new FormData();
            beaconFd.append("t", CFG.token);
            beaconFd.append("action", "disconnect");
            if (navigator.sendBeacon(CFG.apiUrl, beaconFd)) {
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

    function isValidToken(tok) {
        return /^[a-f0-9]{64}$/.test(String(tok || "").trim());
    }

    function extractHashToken() {
        var hash = String(window.location.hash || "");
        if (!hash) {
            return "";
        }
        var match = hash.match(/^#(?:.*&)?t=([a-f0-9]{64})(?:&|$)/);
        return match ? match[1] : "";
    }

    function extractQueryR() {
        try {
            var search = String(window.location.search || "");
            var match = search.match(/[?&]r=([a-f0-9]+)/i);
            return match ? match[1].toLowerCase() : "";
        } catch (e) {
            return "";
        }
    }

    function clearStoredToken() {
        try {
            window.sessionStorage.removeItem(TOKEN_STORAGE_KEY);
            window.sessionStorage.removeItem(TOKEN_R_STORAGE_KEY);
        } catch (e) {}
    }

    function setActiveToken(tok) {
        if (!isValidToken(tok)) {
            return;
        }
        CFG.token = String(tok).trim();
        try {
            window.sessionStorage.setItem(TOKEN_STORAGE_KEY, CFG.token);
            var currentR = extractQueryR();
            if (currentR) {
                window.sessionStorage.setItem(TOKEN_R_STORAGE_KEY, currentR);
            }
        } catch (e) {}
    }

    function clearTokenFromAddressBar() {
        if (!window.history || typeof window.history.replaceState !== "function") {
            return;
        }
        try {
            var url = new window.URL(window.location.href);
            var changed = false;
            if (url.searchParams.has("t")) {
                url.searchParams.delete("t");
                changed = true;
            }
            if (url.hash && url.hash.indexOf("t=") !== -1) {
                url.hash = "";
                changed = true;
            }
            if (changed) {
                window.history.replaceState(null, "", url.toString());
            }
        } catch (e) {}
    }

    function resolveInitialToken() {
        var hashTok = extractHashToken();
        if (isValidToken(hashTok)) {
            return hashTok;
        }
        var cfgTok = isValidToken(CFG.token) ? String(CFG.token).trim() : "";
        if (cfgTok) {
            return cfgTok;
        }
        try {
            var saved = window.sessionStorage.getItem(TOKEN_STORAGE_KEY);
            if (isValidToken(saved)) {
                var currentR = extractQueryR();
                var savedR = window.sessionStorage.getItem(TOKEN_R_STORAGE_KEY) || "";
                if (!currentR || currentR === savedR) {
                    return saved;
                }
            }
        } catch (e) {}
        return "";
    }

    var initialHashToken = extractHashToken();
    var openedFromQr = isValidToken(initialHashToken);
    var resolvedToken = resolveInitialToken();
    if (resolvedToken) {
        setActiveToken(resolvedToken);
    }

    window.addEventListener("hashchange", function() {
        var nextHashToken = extractHashToken();
        if (isValidToken(nextHashToken) && nextHashToken !== CFG.token) {
            setActiveToken(nextHashToken);
            window.location.reload();
        }
    });

    function terminateSession(isCompleted, customErrorMsg) {
        if (terminated) {
            return;
        }
        terminated = true;
        isStandby = false;
        standbyPaused = false;
        resumingFromStandby = false;
        clearStoredToken();
        clearMuteRecoveryTimer();
        clearHeartbeatTimer();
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
        if (standbyView) {
            standbyView.classList.add("tv-hidden");
        }
        activeView.classList.add("tv-hidden");
        finishedView.classList.remove("tv-hidden");
        document.body.classList.add("tv-state-page");
        window.scrollTo(0, 0);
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
            finishedMsg.textContent = customErrorMsg || CFG.strings.errorExpired;
        }
    }

    function isLandscapeViewport() {
        return window.innerWidth > window.innerHeight;
    }

    function getCameraVideoConstraints() {
        if (isLandscapeViewport()) {
            return {
                facingMode: {ideal: facingMode},
                width: {ideal: LANDSCAPE_IDEAL_W},
                height: {ideal: LANDSCAPE_IDEAL_H}
            };
        }
        return {
            facingMode: {ideal: facingMode},
            width: {ideal: PORTRAIT_IDEAL_W},
            height: {ideal: PORTRAIT_IDEAL_H}
        };
    }

    function startCamera(forceRestart) {
        if (!navigator.mediaDevices || typeof navigator.mediaDevices.getUserMedia !== "function") {
            setBanner("error", CFG.strings.errorCamera);
            return Promise.reject(new Error("getUserMedia unavailable"));
        }
        if (!forceRestart) {
            if (stream && isCameraActive()) {
                return Promise.resolve();
            }
            if (cameraStartPromise) {
                return cameraStartPromise;
            }
        }
        stopCamera();
        var pendingPromise = navigator.mediaDevices.getUserMedia({
            video: getCameraVideoConstraints(),
            audio: false
        }).then(function(mediaStream) {
            if (cameraStartPromise === pendingPromise) {
                cameraStartPromise = null;
            }
            if (terminated || isStandby || (cameraStartPromise && cameraStartPromise !== pendingPromise)) {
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
                    if (terminated || isStandby || stream !== mediaStream) {
                        return;
                    }
                    clearMuteRecoveryTimer();
                    muteRecoveryTimer = window.setTimeout(function() {
                        muteRecoveryTimer = null;
                        if (terminated || isStandby || stream !== mediaStream || isCameraActive()) {
                            return;
                        }
                        setBadge("error", CFG.strings.pausedBadge);
                        heartbeatStatus.textContent = CFG.strings.heartbeatLost;
                        setTileState(heartbeatTile, "error");
                        sendDisconnect();
                    }, MUTE_DISCONNECT_DEBOUNCE_MS);
                });
                track.addEventListener("unmute", function() {
                    if (terminated || stream !== mediaStream) {
                        return;
                    }
                    clearMuteRecoveryTimer();
                    if (initCompleted && isPaired && isCameraActive() && document.visibilityState !== "hidden") {
                        isDisconnectedState = false;
                        sendHeartbeat();
                    }
                });
            }

            return video.play().catch(function() {}).then(function() {
                if (!terminated && !isStandby && initCompleted && isPaired && isCameraActive()) {
                    startHeartbeatLoop(HEARTBEAT_MS);
                }
            });
        }).catch(function(err) {
            if (cameraStartPromise === pendingPromise) {
                cameraStartPromise = null;
            }
            if (!terminated && !isStandby && !testBtn.disabled) {
                setBanner("error", CFG.strings.errorCamera);
            }
            syncInitOverlay();
            if (isPaired && !terminated && !isStandby) {
                sendDisconnect();
            }
            throw err;
        });
        cameraStartPromise = pendingPromise;
        return pendingPromise;
    }

    function captureWebPBlob() {
        return new Promise(function(resolve, reject) {
            var vw = video.videoWidth || 0;
            var vh = video.videoHeight || 0;
            if (!stream || vw <= 0 || vh <= 0) {
                reject(new Error("Camera not ready"));
                return;
            }
            var maxSide = Math.max(vw, vh);
            var scale = Math.min(1, MAX_CAPTURE_EDGE / maxSide);
            var dw = Math.max(1, Math.round(vw * scale));
            var dh = Math.max(1, Math.round(vh * scale));
            if (canvas.width !== dw || canvas.height !== dh) {
                canvas.width = dw;
                canvas.height = dh;
            }
            ctx.clearRect(0, 0, dw, dh);
            ctx.drawImage(video, 0, 0, dw, dh);

            function encodeBlob(webpQ, jpegQ) {
                return new Promise(function(res, rej) {
                    canvas.toBlob(function(blob) {
                        if (blob && blob.type === "image/webp") {
                            res(blob);
                            return;
                        }
                        canvas.toBlob(function(jpegBlob) {
                            if (!jpegBlob || jpegBlob.type !== "image/jpeg") {
                                rej(new Error("WebP and JPEG encoding unsupported"));
                                return;
                            }
                            res(jpegBlob);
                        }, "image/jpeg", jpegQ);
                    }, "image/webp", webpQ);
                });
            }

            encodeBlob(0.6, 0.65).then(function(blob) {
                if (blob.size > MAX_UPLOAD_BYTES) {
                    return encodeBlob(0.45, 0.45);
                }
                return blob;
            }).then(function(blob) {
                if (blob.size > MAX_UPLOAD_BYTES) {
                    return encodeBlob(0.3, 0.3);
                }
                return blob;
            }).then(resolve, reject);
        });
    }

    function fetchWithTimeout(url, options, timeoutMs) {
        if (typeof window.AbortController !== "function" || !timeoutMs || timeoutMs <= 0) {
            return fetch(url, options);
        }
        var controller = new window.AbortController();
        var timer = window.setTimeout(function() {
            controller.abort();
        }, timeoutMs);
        var reqOptions = {};
        if (options) {
            Object.keys(options).forEach(function(k) {
                reqOptions[k] = options[k];
            });
        }
        reqOptions.signal = controller.signal;
        return fetch(url, reqOptions).then(function(res) {
            window.clearTimeout(timer);
            return res;
        }, function(err) {
            window.clearTimeout(timer);
            throw err;
        });
    }

    function postAction(action, blob) {
        var sentToken = CFG.token;
        var fd = new FormData();
        fd.append("t", sentToken);
        fd.append("action", action);
        fd.append("cameraactive", isCameraActive() ? "1" : "0");
        if (blob) {
            var ext = blob.type === "image/jpeg" ? "jpg" : "webp";
            fd.append("image", blob, "capture." + ext);
        }
        return fetchWithTimeout(CFG.apiUrl, {
            method: "POST",
            body: fd,
            credentials: "omit",
            cache: "no-store"
        }, UPLOAD_TIMEOUT_MS).then(function(response) {
            return response.json().then(function(data) {
                if (data && data.expired) {
                    terminateSession(data.status === "finished", data.message);
                    return data;
                }
                if (response.status === 401 && data && data.error === "invalid_token") {
                    if (sentToken !== CFG.token || (action !== "pair_test" && pairingInFlight)) {
                        return {ok: false, stale: true};
                    }
                    terminateSession(false, data.message || CFG.strings.errorInvalidToken);
                    return data;
                }
                if (!response.ok || !data.ok) {
                    throw new Error((data && data.message) || CFG.strings.errorUpload);
                }
                if (data && data.sessiontoken) {
                    setActiveToken(data.sessiontoken);
                }
                return data;
            });
        });
    }

    function postJsonHeartbeat(cameraActiveFlag) {
        var sentToken = CFG.token;
        return fetchWithTimeout(CFG.apiUrl, {
            method: "POST",
            headers: {
                "Content-Type": "application/json"
            },
            body: JSON.stringify({
                t: sentToken,
                action: "heartbeat",
                cameraactive: cameraActiveFlag ? 1 : 0
            }),
            credentials: "omit",
            cache: "no-store"
        }, HEARTBEAT_TIMEOUT_MS).then(function(response) {
            return response.json().then(function(data) {
                if (data && data.expired) {
                    terminateSession(data.status === "finished", data.message);
                    return data;
                }
                if (response.status === 401 && data && data.error === "invalid_token") {
                    if (sentToken !== CFG.token || pairingInFlight) {
                        return {ok: false, stale: true};
                    }
                    terminateSession(false, data.message || CFG.strings.errorInvalidToken);
                    return data;
                }
                if (!response.ok || !data.ok) {
                    throw new Error((data && data.message) || CFG.strings.heartbeatLost);
                }
                if (data && data.sessiontoken) {
                    setActiveToken(data.sessiontoken);
                }
                return data;
            });
        });
    }

    function waitForVideoReady() {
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
    }

    function enterStandby() {
        if (terminated) {
            return;
        }
        if (isStandby) {
            if (stream) {
                stopCamera();
            }
            return;
        }
        isStandby = true;
        standbyEnteredAt = Date.now();
        standbyPaused = false;
        isPaired = false;
        isDisconnectedState = false;
        clearMuteRecoveryTimer();
        clearHeartbeatTimer();
        if (captureTimer !== null) {
            window.clearTimeout(captureTimer);
            captureTimer = null;
        }
        if (dimOverlay) {
            dimOverlay.classList.add("tv-hidden");
        }
        stopCamera();
        if (wakeLock && typeof wakeLock.release === "function") {
            var wl = wakeLock;
            wakeLock = null;
            wl.release().catch(function() {});
        }
        setBadge("pending", CFG.strings.standbyBadge);
        if (standbyHintEl && CFG.strings.standbyHint) {
            standbyHintEl.textContent = CFG.strings.standbyHint;
        }
        if (activeView) {
            activeView.classList.add("tv-hidden");
        }
        if (standbyView) {
            standbyView.classList.remove("tv-hidden");
        }
        document.body.classList.add("tv-state-page");
        window.scrollTo(0, 0);
        startHeartbeatLoop(STANDBY_FAST_MS);
    }

    function resumeFromStandby(data) {
        if (terminated || !isStandby || resumingFromStandby) {
            return;
        }
        resumingFromStandby = true;
        isStandby = false;
        standbyPaused = false;
        isPaired = false;
        isDisconnectedState = false;
        if (data && data.status) {
            sessionStatus = data.status;
        }
        if (data && data.shotinterval) {
            shotIntervalSec = Math.max(10, Number(data.shotinterval));
        }
        if (standbyView) {
            standbyView.classList.add("tv-hidden");
        }
        if (activeView) {
            activeView.classList.remove("tv-hidden");
        }
        document.body.classList.remove("tv-state-page");
        testBtn.disabled = true;
        setBadge("pending", CFG.strings.connecting);
        setBanner("info", CFG.strings.connecting);
        syncInitOverlay();
        requestWakeLock();
        startCamera(false).then(function() {
            if (terminated || isStandby) {
                return null;
            }
            pairingInFlight = true;
            return postJsonHeartbeat(true).then(function(hbData) {
                if (terminated || !hbData) {
                    return null;
                }
                if (hbData.standby || hbData.pcactive === false) {
                    enterStandby();
                    return null;
                }
                if (hbData.ok && hbData.mobilepaired) {
                    openedFromQr = false;
                    isPaired = true;
                    isDisconnectedState = false;
                    heartbeatStatus.textContent = CFG.strings.heartbeatOk;
                    setTileState(heartbeatTile, "ok");
                    startHeartbeatLoop(HEARTBEAT_MS);
                    updateSessionUI(hbData);
                    return null;
                }
                return waitForVideoReady().then(function() {
                    return captureWebPBlob();
                }).then(function(blob) {
                    isDisconnectedState = false;
                    return postAction("pair_test", blob);
                }).then(function(pairData) {
                    if (terminated || !pairData) {
                        return;
                    }
                    if (pairData.standby || pairData.pcactive === false) {
                        enterStandby();
                        return;
                    }
                    if (pairData.ok) {
                        openedFromQr = false;
                        isPaired = true;
                        isDisconnectedState = false;
                        flashCaptureSuccess();
                        heartbeatStatus.textContent = CFG.strings.heartbeatOk;
                        setTileState(heartbeatTile, "ok");
                        startHeartbeatLoop(HEARTBEAT_MS);
                        updateSessionUI(pairData);
                    }
                });
            });
        }).catch(function() {
            if (!terminated && !isStandby) {
                setBadge("pending", CFG.strings.pendingBadge);
                setBanner("info", CFG.strings.pairingStep);
                syncInitOverlay();
            }
        }).finally(function() {
            pairingInFlight = false;
            resumingFromStandby = false;
            testBtn.disabled = false;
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
        if (terminated || isStandby || !isPaired || (sessionStatus !== "active" && sessionStatus !== "paused")) {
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
            if (terminated || !data) {
                return;
            }
            if (data.standby || data.pcactive === false) {
                enterStandby();
                return;
            }
            if (data.ok) {
                flashCaptureSuccess();
                heartbeatStatus.textContent = CFG.strings.heartbeatOk;
                setTileState(heartbeatTile, "ok");
                updateSessionUI(data);
            }
        }).catch(function() {
            if (!terminated && !isStandby) {
                setBadge("error", CFG.strings.pausedBadge);
                heartbeatStatus.textContent = CFG.strings.heartbeatLost;
                setTileState(heartbeatTile, "error");
            }
        }).finally(function() {
            if (!terminated && !isStandby && (sessionStatus === "active" || sessionStatus === "paused")) {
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

    function clearHeartbeatTimer() {
        if (heartbeatTimer !== null) {
            window.clearTimeout(heartbeatTimer);
            heartbeatTimer = null;
        }
    }

    function computeNextHeartbeatDelayMs() {
        if (isStandby) {
            if (standbyPaused) {
                return 0;
            }
            var elapsed = standbyEnteredAt > 0 ? (Date.now() - standbyEnteredAt) : 0;
            if (elapsed >= STANDBY_MAX_AUTO_MS) {
                standbyPaused = true;
                if (standbyHintEl && CFG.strings.standbyPausedHint) {
                    standbyHintEl.textContent = CFG.strings.standbyPausedHint;
                }
                return 0;
            }
            if (elapsed < 30000) {
                return STANDBY_FAST_MS;
            }
            if (elapsed < 120000) {
                return STANDBY_MED_MS;
            }
            return STANDBY_SLOW_MS;
        }
        if (!isPaired) {
            return PREPAIR_HEARTBEAT_MS;
        }
        var jitter = Math.round((Math.random() - 0.5) * 1000);
        return HEARTBEAT_MS + jitter;
    }

    function scheduleNextHeartbeat(customDelayMs) {
        clearHeartbeatTimer();
        if (terminated || !initCompleted || !CFG.token) {
            return;
        }
        var delay = (customDelayMs && customDelayMs > 0) ? customDelayMs : computeNextHeartbeatDelayMs();
        if (!delay || delay <= 0) {
            return;
        }
        heartbeatIntervalMs = delay;
        heartbeatTimer = window.setTimeout(function() {
            heartbeatTimer = null;
            sendHeartbeat();
        }, delay);
    }

    function sendHeartbeat() {
        if (terminated || !CFG.token || !initCompleted || (isStandby && standbyPaused)) {
            return;
        }
        if (document.visibilityState === "hidden" || heartbeatInFlight || pairingInFlight || resumingFromStandby) {
            scheduleNextHeartbeat();
            return;
        }
        var activeCam = !isStandby && isPaired && isCameraActive();
        heartbeatInFlight = true;
        if (activeCam) {
            isDisconnectedState = false;
        }
        postJsonHeartbeat(activeCam).then(function(data) {
            if (terminated || !data || !data.ok) {
                return;
            }
            if (data.standby || data.pcactive === false) {
                enterStandby();
                return;
            }
            if (isStandby) {
                resumeFromStandby(data);
                return;
            }
            if (activeCam) {
                if (data.mobilepaired) {
                    isPaired = true;
                }
                heartbeatStatus.textContent = CFG.strings.heartbeatOk;
                setTileState(heartbeatTile, "ok");
                updateSessionUI(data);
            }
        }).catch(function() {
            if (!terminated && activeCam) {
                setBadge("error", CFG.strings.pausedBadge);
                heartbeatStatus.textContent = CFG.strings.heartbeatLost;
                setTileState(heartbeatTile, "error");
            }
        }).finally(function() {
            heartbeatInFlight = false;
            if (!terminated && initCompleted && !(isStandby && standbyPaused)) {
                scheduleNextHeartbeat();
            }
        });
    }

    function startHeartbeatLoop(intervalMs) {
        if (terminated || !initCompleted || !CFG.token) {
            return;
        }
        scheduleNextHeartbeat(intervalMs);
    }

    function switchCamera() {
        facingMode = facingMode === "environment" ? "user" : "environment";
        return startCamera(true).then(function() {
            if (!terminated && isPaired && isCameraActive()) {
                sendHeartbeat();
            }
        }).catch(function() {});
    }

    if (switchBtn) {
        switchBtn.addEventListener("click", function() {
            switchCamera();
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

    if (standbyReconnectBtn) {
        standbyReconnectBtn.addEventListener("click", function() {
            if (terminated) {
                return;
            }
            standbyEnteredAt = Date.now();
            standbyPaused = false;
            if (standbyHintEl && CFG.strings.standbyHint) {
                standbyHintEl.textContent = CFG.strings.standbyHint;
            }
            sendHeartbeat();
            scheduleNextHeartbeat(STANDBY_FAST_MS);
        });
    }

    function triggerPairTest() {
        if (pairingInFlight || terminated) {
            return;
        }
        pairingInFlight = true;
        testBtn.disabled = true;
        setBadge("pending", CFG.strings.connecting);
        setBanner("info", CFG.strings.connecting);
        requestWakeLock();
        var camPromise = (stream && isCameraActive()) ? Promise.resolve() : startCamera(false);
        camPromise.then(function() {
            return waitForVideoReady();
        }).then(function() {
            return captureWebPBlob();
        }).then(function(blob) {
            isDisconnectedState = false;
            return postAction("pair_test", blob);
        }).then(function(data) {
            if (terminated || !data) {
                return;
            }
            if (data.standby || data.pcactive === false) {
                enterStandby();
                return;
            }
            if (data.ok) {
                openedFromQr = false;
                isPaired = true;
                isDisconnectedState = false;
                flashCaptureSuccess();
                heartbeatStatus.textContent = CFG.strings.heartbeatOk;
                setTileState(heartbeatTile, "ok");
                startHeartbeatLoop(HEARTBEAT_MS);
                updateSessionUI(data);
            }
        }).catch(function(err) {
            if (!terminated && !isStandby) {
                setBadge("error", CFG.strings.pausedBadge);
                setBanner("error", (err && err.message) ? err.message : CFG.strings.errorUpload);
            }
        }).finally(function() {
            pairingInFlight = false;
            testBtn.disabled = false;
        });
    }

    testBtn.addEventListener("click", function() {
        if (pairingInFlight || terminated) {
            return;
        }
        if (!initCompleted || initPendingRetry) {
            initPendingRetry = false;
            testBtn.disabled = true;
            setBadge("pending", CFG.strings.connecting);
            setBanner("info", CFG.strings.connecting);
            requestWakeLock();
            startCamera(false).catch(function() {});
            runInit(0, true);
            return;
        }
        triggerPairTest();
    });

    window.addEventListener("pagehide", sendDisconnect);
    window.addEventListener("beforeunload", sendDisconnect);

    document.addEventListener("visibilitychange", function() {
        if (terminated) {
            return;
        }
        if (document.visibilityState === "hidden") {
            if (!isStandby) {
                sendDisconnect();
            }
            return;
        }
        if (document.visibilityState === "visible") {
            if (isStandby) {
                standbyEnteredAt = Date.now();
                standbyPaused = false;
                if (standbyHintEl && CFG.strings.standbyHint) {
                    standbyHintEl.textContent = CFG.strings.standbyHint;
                }
                sendHeartbeat();
                scheduleNextHeartbeat(STANDBY_FAST_MS);
                return;
            }
            requestWakeLock();
            if (!isPaired && !stream) {
                sendHeartbeat();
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
                    if (terminated || isStandby || document.visibilityState !== "visible") {
                        return;
                    }
                    if (isCameraActive()) {
                        sendHeartbeat();
                    } else {
                        startCamera(true).then(function() {
                            if (!terminated && !isStandby && isCameraActive()) {
                                sendHeartbeat();
                            }
                        }).catch(function() {});
                    }
                }, 600);
            } else {
                startCamera(true).then(function() {
                    if (!terminated && !isStandby && isCameraActive()) {
                        sendHeartbeat();
                    }
                }).catch(function() {});
            }
        }
    });

    document.addEventListener("click", function() {
        if (!wakeLock && !terminated && !isStandby) {
            requestWakeLock();
        }
    });

    function bootMonitoring() {
        if (isPaired && openedFromQr) {
            startCamera(false).then(function() {
                if (terminated || isStandby) {
                    stopCamera();
                    return null;
                }
                pairingInFlight = true;
                return waitForVideoReady().then(function() {
                    return captureWebPBlob();
                }).then(function(blob) {
                    isDisconnectedState = false;
                    return postAction("pair_test", blob);
                }).then(function(pairData) {
                    if (terminated || !pairData) {
                        return;
                    }
                    if (pairData.standby || pairData.pcactive === false) {
                        enterStandby();
                        return;
                    }
                    if (pairData.ok) {
                        openedFromQr = false;
                        isPaired = true;
                        isDisconnectedState = false;
                        flashCaptureSuccess();
                        heartbeatStatus.textContent = CFG.strings.heartbeatOk;
                        setTileState(heartbeatTile, "ok");
                        startHeartbeatLoop(HEARTBEAT_MS);
                        updateSessionUI(pairData);
                    }
                }).catch(function() {
                    if (!terminated && !isStandby) {
                        isPaired = false;
                        syncInitOverlay();
                        startHeartbeatLoop(HEARTBEAT_MS);
                    }
                }).finally(function() {
                    pairingInFlight = false;
                });
            }).catch(function() {
                if (!terminated && !isStandby) {
                    isPaired = false;
                    syncInitOverlay();
                    startHeartbeatLoop(HEARTBEAT_MS);
                }
            });
            requestWakeLock();
            return;
        }

        startHeartbeatLoop(HEARTBEAT_MS);
        startCamera(false).then(function() {
            if (terminated || isStandby) {
                stopCamera();
                return;
            }
            if (isPaired) {
                startHeartbeatLoop(HEARTBEAT_MS);
                if (!terminated && isCameraActive() && document.visibilityState !== "hidden") {
                    sendHeartbeat();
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
                }
            }
        }).catch(function() {
            // Keep camera activation overlay visible if browser permission requires user gesture.
        });
        requestWakeLock();
    }

    if (!isValidToken(CFG.token)) {
        terminateSession(false, CFG.strings.errorInvalidToken);
        return;
    }

    function runInit(attempt, pairAfterInit) {
        fetchWithTimeout(CFG.apiUrl, {
            method: "POST",
            headers: {"Content-Type": "application/json"},
            body: JSON.stringify({t: CFG.token, action: "init"}),
            credentials: "omit",
            cache: "no-store"
        }, INIT_TIMEOUT_MS).then(function(response) {
            return response.json().catch(function() {
                return {};
            }).then(function(data) {
                return {status: response.status, ok: response.ok, data: data};
            });
        }).then(function(res) {
            var data = res.data || {};
            if (data.expired) {
                terminateSession(data.status === "finished", data.message);
                return;
            }
            if (res.status === 401 && data.error === "invalid_token") {
                terminateSession(false, data.message || CFG.strings.errorInvalidToken);
                return;
            }
            if (res.status === 403 && data.error === "session_expired") {
                terminateSession(false, data.message || CFG.strings.errorExpired);
                return;
            }
            if (!res.ok || !data.ok) {
                throw new Error(data.message || CFG.strings.errorUpload);
            }
            initCompleted = true;
            initPendingRetry = false;
            if (data.sessiontoken) {
                setActiveToken(data.sessiontoken);
            }
            clearTokenFromAddressBar();
            isPaired = Boolean(data.mobilepaired);
            sessionStatus = data.status || "preflight";
            shotIntervalSec = Math.max(10, Number(data.shotinterval) || 30);
            if (subtitleEl) {
                if (data.quizname) {
                    subtitleEl.textContent = data.quizname;
                    subtitleEl.classList.remove("tv-hidden");
                } else {
                    subtitleEl.textContent = "";
                    subtitleEl.classList.add("tv-hidden");
                }
            }
            testBtn.disabled = false;
            if (data.standby || data.pcactive === false) {
                enterStandby();
                return;
            }
            setBadge("pending", CFG.strings.pendingBadge);
            setBanner("info", CFG.strings.pairingStep);
            if (pairAfterInit) {
                triggerPairTest();
                return;
            }
            bootMonitoring();
        }).catch(function() {
            if (attempt < 3 && !terminated) {
                var retryDelays = [1200, 2500, 4500];
                var delay = retryDelays[attempt] || 3000;
                window.setTimeout(function() {
                    if (!terminated) {
                        runInit(attempt + 1, pairAfterInit);
                    }
                }, delay);
                return;
            }
            if (!terminated) {
                initPendingRetry = true;
                testBtn.disabled = false;
                setBadge("error", CFG.strings.pausedBadge);
                setBanner("error", CFG.strings.heartbeatLost || CFG.strings.errorUpload);
                syncInitOverlay();
            }
        });
    }

    if (CFG.needsInit) {
        testBtn.disabled = true;
        setBadge("pending", CFG.strings.connecting);
        setBanner("info", CFG.strings.connecting);
        requestWakeLock();
        startCamera(false).catch(function() {
            // Keep camera activation overlay ready if permission requires user gesture.
        });
        runInit(0, false);
    } else {
        initCompleted = true;
        clearTokenFromAddressBar();
        bootMonitoring();
    }
})();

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
