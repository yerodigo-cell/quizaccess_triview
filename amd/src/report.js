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
 * @module      quizaccess_triview/report
 * @copyright   2026 EduPlugins Studio
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const THUMB_MAX_CONCURRENT = 4;
const THUMB_RETRY_DELAYS = [500, 1200, 2500];
const THUMB_OBSERVER_MARGIN = '300px 0px';

/**
 * Builds a retry URL with `?retry=N` (or `&retry=N` when the URL already has query params).
 *
 * @param {string} baseUrl Original pluginfile capture URL.
 * @param {number} retryCount Retry attempt counter (0 returns baseUrl unchanged).
 * @return {string}
 */
const buildRetryUrl = (baseUrl, retryCount) => {
    if (!baseUrl || retryCount <= 0) {
        return baseUrl;
    }
    const hashIdx = baseUrl.indexOf('#');
    const withoutHash = hashIdx === -1 ? baseUrl : baseUrl.slice(0, hashIdx);
    const hashPart = hashIdx === -1 ? '' : baseUrl.slice(hashIdx);
    const sep = withoutHash.indexOf('?') === -1 ? '?' : '&';
    return `${withoutHash}${sep}retry=${retryCount}${hashPart}`;
};

/**
 * Initializes viewport-aware staggered thumbnail loading with a maximum concurrency queue
 * and exponential auto-retry so PHP-FPM / WAF burst limits never leave broken thumbnails.
 *
 * @param {HTMLElement} root Report root element.
 * @return {{retryTrigger: function(HTMLElement): void}} Controller hooks.
 */
const initThumbnailLoader = (root) => {
    const thumbImgs = Array.from(root.querySelectorAll('img.quizaccess-triview-thumb-img[data-src]'));
    if (thumbImgs.length === 0) {
        return {
            retryTrigger: () => undefined,
        };
    }

    const queue = [];
    const itemsByImg = new WeakMap();
    const itemsByBtn = new WeakMap();
    let activeCount = 0;
    let observer = null;
    let pumpQueue = () => undefined;

    const dequeueNext = () => {
        if (queue.length === 0) {
            return null;
        }
        const visibleIdx = queue.findIndex((entry) => entry.isNearViewport);
        if (visibleIdx > 0) {
            return queue.splice(visibleIdx, 1)[0];
        }
        return queue.shift();
    };

    const enqueue = (item) => {
        if (item.status === 'queued' || item.status === 'loading' || item.status === 'loaded') {
            return;
        }
        if (item.retryTimer !== null) {
            window.clearTimeout(item.retryTimer);
            item.retryTimer = null;
        }
        item.status = 'queued';
        queue.push(item);
        pumpQueue();
    };

    const startLoad = (item) => {
        item.status = 'loading';
        activeCount += 1;

        const targetUrl = buildRetryUrl(item.baseUrl, item.retries);
        let settled = false;
        let onLoad = null;
        let onError = null;

        const cleanup = () => {
            if (onLoad) {
                item.img.removeEventListener('load', onLoad);
            }
            if (onError) {
                item.img.removeEventListener('error', onError);
            }
        };

        onError = () => {
            if (settled) {
                return;
            }
            settled = true;
            cleanup();
            activeCount = Math.max(0, activeCount - 1);

            // Restore the valid dark SVG placeholder immediately so a broken-image icon never renders.
            if (item.placeholderSrc) {
                item.img.src = item.placeholderSrc;
            }

            if (item.retries < THUMB_RETRY_DELAYS.length) {
                const delay = THUMB_RETRY_DELAYS[item.retries];
                item.retries += 1;
                item.status = 'retrying';
                item.retryTimer = window.setTimeout(() => {
                    item.retryTimer = null;
                    if (item.status === 'retrying') {
                        enqueue(item);
                    }
                }, delay);
            } else {
                item.status = 'failed';
                if (item.btn) {
                    item.btn.classList.remove('is-loading');
                    item.btn.classList.add('is-failed');
                }
                if (observer) {
                    observer.unobserve(item.img);
                }
            }

            pumpQueue();
        };

        onLoad = () => {
            if (settled) {
                return;
            }
            const resolvedSrc = item.img.currentSrc || item.img.getAttribute('src') || '';
            if (resolvedSrc.indexOf('data:image/svg+xml') === 0) {
                return;
            }
            if (!item.img.naturalWidth) {
                onError();
                return;
            }
            settled = true;
            cleanup();
            activeCount = Math.max(0, activeCount - 1);
            item.status = 'loaded';
            item.img.removeAttribute('data-src');
            item.img.classList.add('is-loaded');
            if (item.btn) {
                item.btn.classList.remove('is-loading', 'is-failed');
                item.btn.classList.add('is-loaded');
                item.btn.dataset.loadedUrl = targetUrl;
            }
            if (observer) {
                observer.unobserve(item.img);
            }
            pumpQueue();
        };

        item.img.addEventListener('load', onLoad);
        item.img.addEventListener('error', onError);
        item.img.src = targetUrl;
    };

    pumpQueue = () => {
        while (queue.length > 0) {
            if (activeCount >= THUMB_MAX_CONCURRENT) {
                break;
            }
            const nextItem = dequeueNext();
            if (!nextItem) {
                break;
            }
            if (nextItem.status !== 'queued') {
                continue;
            }
            startLoad(nextItem);
        }
    };

    const items = thumbImgs.map((img) => {
        const btn = img.closest('.quizaccess-triview-thumb-btn');
        const item = {
            img,
            btn,
            baseUrl: img.dataset.src || '',
            placeholderSrc: img.getAttribute('src') || '',
            status: 'idle',
            retries: 0,
            retryTimer: null,
            isNearViewport: false,
        };
        itemsByImg.set(img, item);
        if (btn) {
            itemsByBtn.set(btn, item);
        }
        return item;
    }).filter((item) => item.baseUrl !== '');

    if (items.length === 0) {
        return {
            retryTrigger: () => undefined,
        };
    }

    if (typeof window.IntersectionObserver === 'function') {
        observer = new window.IntersectionObserver((entries) => {
            entries.forEach((entry) => {
                const item = itemsByImg.get(entry.target);
                if (!item) {
                    return;
                }
                item.isNearViewport = entry.isIntersecting;
                if (entry.isIntersecting && item.status === 'idle') {
                    enqueue(item);
                }
            });
        }, {
            rootMargin: THUMB_OBSERVER_MARGIN,
            threshold: 0,
        });

        items.forEach((item) => {
            observer.observe(item.img);
        });
    } else {
        items.forEach((item) => {
            item.isNearViewport = true;
            enqueue(item);
        });
    }

    return {
        retryTrigger: (trigger) => {
            const item = itemsByBtn.get(trigger);
            if (!item || item.status === 'loaded' || item.status === 'loading') {
                return;
            }
            if (item.status === 'failed') {
                item.retries = 0;
                if (item.btn) {
                    item.btn.classList.remove('is-failed');
                    item.btn.classList.add('is-loading');
                }
            }
            item.isNearViewport = true;
            enqueue(item);
        },
    };
};

/**
 * Applies the checked state of the target checkbox across all checkboxes between start and end inclusive.
 *
 * @param {HTMLInputElement[]} checkboxes Ordered session row checkboxes.
 * @param {HTMLInputElement} startCheckbox Anchor checkbox from the previous selection.
 * @param {HTMLInputElement} endCheckbox Newly toggled checkbox.
 */
const applyCheckboxRange = (checkboxes, startCheckbox, endCheckbox) => {
    const startIndex = checkboxes.indexOf(startCheckbox);
    const endIndex = checkboxes.indexOf(endCheckbox);
    if (startIndex === -1 || endIndex === -1) {
        return;
    }
    const low = Math.min(startIndex, endIndex);
    const high = Math.max(startIndex, endIndex);
    for (let i = low; i <= high; i++) {
        checkboxes[i].checked = endCheckbox.checked;
    }
};

/**
 * Initializes multi-select checkboxes and bulk deletion bar for the sessions table.
 *
 * @param {HTMLElement} root Report root container.
 * @param {HTMLElement} sessionsTable Sessions table element.
 */
const initBulkSessionSelection = (root, sessionsTable) => {
    const bulkForm = root.querySelector('#triview-bulk-delete-form');
    const bulkBar = root.querySelector('[data-role="bulk-bar"]');
    const bulkCountEl = root.querySelector('[data-role="bulk-count"]');
    const bulkClearBtn = root.querySelector('[data-role="bulk-clear"]');
    const bulkDeleteBtn = root.querySelector('[data-role="bulk-delete-btn"]');
    const selectAllCheckbox = sessionsTable.querySelector('[data-role="select-all-sessions"]');
    if (!bulkForm || !bulkBar || !bulkDeleteBtn) {
        return;
    }

    const strOne = bulkBar.dataset.strCountOne || '1 selected';
    const strMany = bulkBar.dataset.strCountMany || '__COUNT__ selected';
    let lastClickedCheckbox = null;

    const getRowCheckboxes = () => Array.from(sessionsTable.querySelectorAll('[data-role="select-session"]'));

    const syncSelectionState = () => {
        const checkboxes = getRowCheckboxes();
        let checkedCount = 0;
        checkboxes.forEach((cb) => {
            if (cb.checked) {
                checkedCount++;
            }
            const row = cb.closest('tr');
            if (row) {
                row.classList.toggle('is-checked', cb.checked);
            }
        });

        if (selectAllCheckbox) {
            const totalCount = checkboxes.length;
            selectAllCheckbox.checked = totalCount > 0 && checkedCount === totalCount;
            selectAllCheckbox.indeterminate = checkedCount > 0 && checkedCount < totalCount;
        }

        bulkBar.classList.toggle('quizaccess-triview-hidden', checkedCount === 0);
        bulkDeleteBtn.disabled = checkedCount === 0;
        if (bulkCountEl) {
            bulkCountEl.textContent = checkedCount === 1
                ? strOne
                : strMany.replace('__COUNT__', String(checkedCount));
        }
    };

    const setAllCheckboxes = (checked) => {
        getRowCheckboxes().forEach((cb) => {
            cb.checked = checked;
        });
        lastClickedCheckbox = null;
        syncSelectionState();
    };

    if (selectAllCheckbox) {
        selectAllCheckbox.addEventListener('change', () => {
            setAllCheckboxes(selectAllCheckbox.checked);
        });
    }

    sessionsTable.addEventListener('click', (e) => {
        const cell = e.target.closest('.triview-col-select');
        if (!cell) {
            return;
        }
        let checkbox = e.target.closest('input[type="checkbox"]');
        if (!checkbox) {
            checkbox = cell.querySelector('input[type="checkbox"]');
            if (!checkbox) {
                return;
            }
            e.preventDefault();
            checkbox.checked = !checkbox.checked;
            if (checkbox === selectAllCheckbox) {
                setAllCheckboxes(checkbox.checked);
                return;
            }
        }
        if (!checkbox.matches('[data-role="select-session"]')) {
            return;
        }
        if (e.shiftKey && lastClickedCheckbox && lastClickedCheckbox !== checkbox) {
            applyCheckboxRange(getRowCheckboxes(), lastClickedCheckbox, checkbox);
        }
        lastClickedCheckbox = checkbox;
        syncSelectionState();
    });

    sessionsTable.addEventListener('change', (e) => {
        if (e.target.matches('[data-role="select-session"]')) {
            syncSelectionState();
        }
    });

    if (bulkClearBtn) {
        bulkClearBtn.addEventListener('click', () => {
            setAllCheckboxes(false);
        });
    }

    bulkForm.addEventListener('submit', (e) => {
        const hasSelection = getRowCheckboxes().some((cb) => cb.checked);
        if (!hasSelection) {
            e.preventDefault();
            syncSelectionState();
        }
    });

    window.addEventListener('pageshow', () => {
        syncSelectionState();
    });

    syncSelectionState();
};

/**
 * Initializes clickable thumbnail lightbox gallery inspection and staggered thumbnail loading on report.php.
 */
export const init = () => {
    const root = document.getElementById('quizaccess-triview-report-root');
    if (!root || root.dataset.triviewReportInit === '1') {
        return;
    }
    root.dataset.triviewReportInit = '1';

    const thumbLoader = initThumbnailLoader(root);

    const sessionsTable = root.querySelector('.quizaccess-triview-sessions-table');
    if (sessionsTable) {
        const closeAllActionMenus = (exceptMenu = null) => {
            sessionsTable.querySelectorAll('[data-role="session-action-menu"].is-open').forEach((menu) => {
                if (exceptMenu && menu === exceptMenu) {
                    return;
                }
                menu.classList.remove('is-open');
                const btn = menu.querySelector('[data-role="session-action-toggle"]');
                if (btn) {
                    btn.setAttribute('aria-expanded', 'false');
                }
            });
        };

        const positionActionMenu = (menu, toggleBtn) => {
            const menuEl = menu.querySelector('.triview-kebab-menu');
            if (!menuEl || !toggleBtn || typeof toggleBtn.getBoundingClientRect !== 'function') {
                return;
            }
            const rect = toggleBtn.getBoundingClientRect();
            const viewportWidth = document.documentElement.clientWidth || window.innerWidth || 0;
            const viewportHeight = window.innerHeight || document.documentElement.clientHeight || 0;
            const rightOffset = Math.max(8, viewportWidth - rect.right);
            menuEl.style.left = 'auto';
            menuEl.style.right = `${rightOffset}px`;
            menuEl.style.top = `${rect.bottom + 4}px`;
            const menuHeight = menuEl.offsetHeight || 0;
            if (menuHeight > 0 && rect.bottom + 4 + menuHeight > viewportHeight - 8 && rect.top - 4 - menuHeight >= 8) {
                menuEl.style.top = `${rect.top - menuHeight - 4}px`;
            }
        };

        sessionsTable.addEventListener('click', (e) => {
            const toggleBtn = e.target.closest('[data-role="session-action-toggle"]');
            if (toggleBtn) {
                e.preventDefault();
                e.stopPropagation();
                const menu = toggleBtn.closest('[data-role="session-action-menu"]');
                if (!menu) {
                    return;
                }
                const willOpen = !menu.classList.contains('is-open');
                closeAllActionMenus(menu);
                menu.classList.toggle('is-open', willOpen);
                toggleBtn.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
                if (willOpen) {
                    positionActionMenu(menu, toggleBtn);
                }
                return;
            }
            if (e.target.closest('[data-role="session-action-menu"]')) {
                return;
            }
            if (e.target.closest('.triview-attempt-pill')) {
                e.stopPropagation();
                return;
            }
            if (e.target.closest('a, button, input, select, textarea, label, .triview-col-select')) {
                return;
            }
            const selection = typeof window.getSelection === 'function' ? window.getSelection() : null;
            if (selection && String(selection).trim() !== '') {
                return;
            }
            const row = e.target.closest('tr[data-session-url]');
            if (!row || !row.dataset.sessionUrl) {
                return;
            }
            window.location.href = row.dataset.sessionUrl;
        });

        document.addEventListener('click', (e) => {
            if (!e.target.closest('[data-role="session-action-menu"]')) {
                closeAllActionMenus();
            }
        });

        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') {
                closeAllActionMenus();
            }
        });

        window.addEventListener('scroll', () => {
            closeAllActionMenus();
        }, {capture: true, passive: true});

        window.addEventListener('resize', () => {
            closeAllActionMenus();
        }, {passive: true});

        initBulkSessionSelection(root, sessionsTable);
    }

    const lightbox = root.querySelector('[data-role="lightbox"]');
    const lightboxBody = root.querySelector('[data-role="lightbox-body"]');
    const imgEl = root.querySelector('[data-role="lightbox-img"]');
    const titleEl = root.querySelector('[data-role="lightbox-title"]');
    const incidentBadgeEl = root.querySelector('[data-role="lightbox-incident-badge"]');
    const metaEl = root.querySelector('[data-role="lightbox-meta"]');
    const notesEl = root.querySelector('[data-role="lightbox-notes"]');
    const footerEl = root.querySelector('.quizaccess-triview-lightbox-footer');
    const counterEls = Array.from(root.querySelectorAll('[data-role="lightbox-counter"]'));
    const prevButtons = Array.from(root.querySelectorAll('[data-role="lightbox-prev"]'));
    const nextButtons = Array.from(root.querySelectorAll('[data-role="lightbox-next"]'));

    if (!lightbox || !imgEl) {
        return;
    }

    const closeBtn = lightbox.querySelector('button[data-role="lightbox-close"]');
    const attemptLabel = (footerEl && footerEl.dataset.strAttempt) || 'Attempt ID';
    const captureAltBase = (footerEl && footerEl.dataset.strCaptureAlt) || 'Proctoring capture';
    const preloadedUrls = new Set();

    let galleryItems = [];
    let currentIndex = -1;
    let lastFocusedEl = null;
    let touchStartX = null;
    let touchStartY = null;
    let lightboxRetryTimer = null;
    let lightboxLoadCleanup = null;
    let lightboxLoadToken = 0;

    const isOpen = () => !lightbox.classList.contains('quizaccess-triview-hidden');

    const clearLightboxLoader = () => {
        lightboxLoadToken += 1;
        if (lightboxRetryTimer !== null) {
            window.clearTimeout(lightboxRetryTimer);
            lightboxRetryTimer = null;
        }
        if (lightboxLoadCleanup) {
            lightboxLoadCleanup();
            lightboxLoadCleanup = null;
        }
    };

    const loadLightboxImage = (trigger, baseUrl, preferredUrl) => {
        clearLightboxLoader();
        const token = lightboxLoadToken;
        let retryCount = 0;

        const attemptLoad = (targetUrl) => {
            if (token !== lightboxLoadToken) {
                return;
            }
            let settled = false;
            let onLoad = null;
            let onError = null;

            const cleanup = () => {
                if (onLoad) {
                    imgEl.removeEventListener('load', onLoad);
                }
                if (onError) {
                    imgEl.removeEventListener('error', onError);
                }
                if (lightboxLoadCleanup === cleanup) {
                    lightboxLoadCleanup = null;
                }
            };

            onError = () => {
                if (settled || token !== lightboxLoadToken) {
                    return;
                }
                settled = true;
                cleanup();

                if (retryCount < THUMB_RETRY_DELAYS.length) {
                    const delay = THUMB_RETRY_DELAYS[retryCount];
                    retryCount += 1;
                    lightboxRetryTimer = window.setTimeout(() => {
                        lightboxRetryTimer = null;
                        if (token === lightboxLoadToken) {
                            attemptLoad(buildRetryUrl(baseUrl, retryCount));
                        }
                    }, delay);
                }
            };

            onLoad = () => {
                if (settled || token !== lightboxLoadToken) {
                    return;
                }
                if (!imgEl.naturalWidth) {
                    onError();
                    return;
                }
                settled = true;
                cleanup();
                trigger.dataset.loadedUrl = targetUrl;
            };

            lightboxLoadCleanup = cleanup;
            imgEl.addEventListener('load', onLoad);
            imgEl.addEventListener('error', onError);
            imgEl.src = targetUrl;
        };

        attemptLoad(preferredUrl);
    };

    const getVisibleTriggers = () => Array.from(
        root.querySelectorAll('[data-role="lightbox-trigger"]')
    ).filter((el) => {
        if (!el.dataset.imgUrl) {
            return false;
        }
        if (typeof el.closest === 'function' && el.closest('.quizaccess-triview-hidden, [hidden]')) {
            return false;
        }
        if (typeof el.getClientRects === 'function') {
            return el.offsetParent !== null || el.getClientRects().length > 0;
        }
        return true;
    });

    const preloadIndex = (idx) => {
        if (idx < 0 || idx >= galleryItems.length) {
            return;
        }
        const trigger = galleryItems[idx];
        if (trigger.dataset.loadedUrl) {
            return;
        }
        const url = trigger.dataset.imgUrl || '';
        if (!url || preloadedUrls.has(url)) {
            return;
        }
        let ImageCtor = null;
        if (typeof window.Image === 'function') {
            ImageCtor = window.Image;
        } else if (typeof Image === 'function') {
            ImageCtor = Image;
        }
        if (!ImageCtor) {
            return;
        }
        preloadedUrls.add(url);
        const preloader = new ImageCtor();
        preloader.src = url;
    };

    const updateLightboxDetails = (details) => {
        if (titleEl) {
            titleEl.textContent = `${details.student} — ${details.angle}`;
        }
        if (incidentBadgeEl) {
            incidentBadgeEl.classList.toggle('quizaccess-triview-hidden', !details.isIncident);
        }
        if (metaEl) {
            const parts = [];
            if (details.time) {
                parts.push(details.time);
            }
            if (details.sessionId) {
                parts.push(`#${details.sessionId}`);
            }
            if (details.attemptId) {
                parts.push(`${attemptLabel} ${details.attemptId}`);
            }
            metaEl.textContent = parts.join(' · ');
        }
        if (notesEl) {
            if (details.notes) {
                notesEl.textContent = details.notes;
                notesEl.classList.remove('quizaccess-triview-hidden');
            } else {
                notesEl.textContent = '';
                notesEl.classList.add('quizaccess-triview-hidden');
            }
        }
    };

    const updateLightboxNav = (idx) => {
        const positionText = `${idx + 1} / ${galleryItems.length}`;
        counterEls.forEach((el) => {
            el.textContent = positionText;
        });

        const atStart = idx <= 0;
        const atEnd = idx >= galleryItems.length - 1;
        prevButtons.forEach((btn) => {
            btn.disabled = atStart;
            btn.setAttribute('aria-disabled', atStart ? 'true' : 'false');
        });
        nextButtons.forEach((btn) => {
            btn.disabled = atEnd;
            btn.setAttribute('aria-disabled', atEnd ? 'true' : 'false');
        });
    };

    const showAtIndex = (idx) => {
        if (idx < 0 || idx >= galleryItems.length) {
            return;
        }
        const trigger = galleryItems[idx];
        const baseUrl = trigger.dataset.imgUrl || '';
        const preferredUrl = trigger.dataset.loadedUrl || baseUrl;
        if (!baseUrl) {
            return;
        }

        currentIndex = idx;
        const angle = trigger.dataset.angle || '';
        imgEl.alt = angle ? `${captureAltBase} — ${angle}` : captureAltBase;
        loadLightboxImage(trigger, baseUrl, preferredUrl);

        updateLightboxDetails({
            student: trigger.dataset.student || '',
            angle,
            time: trigger.dataset.time || '',
            sessionId: trigger.dataset.sessionid || '',
            attemptId: trigger.dataset.attemptid || '',
            notes: trigger.dataset.notes || '',
            isIncident: trigger.dataset.isIncident === '1',
        });
        updateLightboxNav(idx);

        preloadIndex(idx + 1);
        preloadIndex(idx - 1);
    };

    const stepGallery = (delta) => {
        if (!isOpen() || galleryItems.length === 0) {
            return;
        }
        const nextIdx = currentIndex + delta;
        if (nextIdx < 0 || nextIdx >= galleryItems.length) {
            return;
        }
        showAtIndex(nextIdx);
    };

    const closeModal = () => {
        clearLightboxLoader();
        lightbox.classList.add('quizaccess-triview-hidden');
        imgEl.removeAttribute('src');
        galleryItems = [];
        currentIndex = -1;
        if (lastFocusedEl && lastFocusedEl.isConnected && typeof lastFocusedEl.focus === 'function') {
            lastFocusedEl.focus();
        }
        lastFocusedEl = null;
    };

    const openModal = (trigger) => {
        const url = trigger.dataset.imgUrl || '';
        if (!url) {
            return;
        }

        thumbLoader.retryTrigger(trigger);
        lastFocusedEl = document.activeElement;
        galleryItems = getVisibleTriggers();
        let idx = galleryItems.indexOf(trigger);
        if (idx === -1) {
            galleryItems = [trigger];
            idx = 0;
        }

        showAtIndex(idx);
        lightbox.classList.remove('quizaccess-triview-hidden');
        if (closeBtn && typeof closeBtn.focus === 'function') {
            closeBtn.focus();
        }
    };

    root.addEventListener('click', (e) => {
        const trigger = e.target.closest('[data-role="lightbox-trigger"]');
        if (trigger) {
            e.preventDefault();
            openModal(trigger);
            return;
        }
        if (e.target.closest('[data-role="lightbox-prev"]')) {
            e.preventDefault();
            stepGallery(-1);
            return;
        }
        if (e.target.closest('[data-role="lightbox-next"]')) {
            e.preventDefault();
            stepGallery(1);
            return;
        }
        if (e.target.closest('[data-role="lightbox-close"]')) {
            e.preventDefault();
            closeModal();
        }
    });

    document.addEventListener('keydown', (e) => {
        if (!isOpen()) {
            return;
        }
        if (e.key === 'Escape') {
            e.preventDefault();
            closeModal();
        } else if (e.key === 'ArrowLeft') {
            e.preventDefault();
            stepGallery(-1);
        } else if (e.key === 'ArrowRight') {
            e.preventDefault();
            stepGallery(1);
        }
    });

    if (lightboxBody) {
        lightboxBody.addEventListener('touchstart', (e) => {
            if (!isOpen() || !e.touches || e.touches.length !== 1) {
                touchStartX = null;
                touchStartY = null;
                return;
            }
            touchStartX = e.touches[0].clientX;
            touchStartY = e.touches[0].clientY;
        }, {passive: true});

        lightboxBody.addEventListener('touchend', (e) => {
            if (
                !isOpen() ||
                touchStartX === null ||
                touchStartY === null ||
                !e.changedTouches ||
                e.changedTouches.length === 0
            ) {
                return;
            }
            const deltaX = e.changedTouches[0].clientX - touchStartX;
            const deltaY = e.changedTouches[0].clientY - touchStartY;
            touchStartX = null;
            touchStartY = null;

            if (Math.abs(deltaX) >= 40 && Math.abs(deltaX) > Math.abs(deltaY) * 1.2) {
                if (deltaX < 0) {
                    stepGallery(1);
                } else {
                    stepGallery(-1);
                }
            }
        }, {passive: true});
    }
};
