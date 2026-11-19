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

/**
 * Initializes clickable thumbnail lightbox gallery inspection on report.php.
 */
export const init = () => {
    const root = document.getElementById('quizaccess-triview-report-root');
    if (!root || root.dataset.triviewReportInit === '1') {
        return;
    }
    root.dataset.triviewReportInit = '1';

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
            if (e.target.closest('a, button, input, select, textarea, label')) {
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

    const isOpen = () => !lightbox.classList.contains('quizaccess-triview-hidden');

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
        const url = galleryItems[idx].dataset.imgUrl || '';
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

    const showAtIndex = (idx) => {
        if (idx < 0 || idx >= galleryItems.length) {
            return;
        }
        const trigger = galleryItems[idx];
        const url = trigger.dataset.imgUrl || '';
        if (!url) {
            return;
        }

        currentIndex = idx;
        const student = trigger.dataset.student || '';
        const angle = trigger.dataset.angle || '';
        const time = trigger.dataset.time || '';
        const sessionId = trigger.dataset.sessionid || '';
        const attemptId = trigger.dataset.attemptid || '';
        const notes = trigger.dataset.notes || '';
        const isIncident = trigger.dataset.isIncident === '1';

        imgEl.src = url;
        imgEl.alt = angle ? `${captureAltBase} — ${angle}` : captureAltBase;

        if (titleEl) {
            titleEl.textContent = `${student} — ${angle}`;
        }

        if (incidentBadgeEl) {
            incidentBadgeEl.classList.toggle('quizaccess-triview-hidden', !isIncident);
        }

        if (metaEl) {
            const parts = [];
            if (time) {
                parts.push(time);
            }
            if (sessionId) {
                parts.push(`#${sessionId}`);
            }
            if (attemptId) {
                parts.push(`${attemptLabel} ${attemptId}`);
            }
            metaEl.textContent = parts.join(' · ');
        }

        if (notesEl) {
            if (notes) {
                notesEl.textContent = notes;
                notesEl.classList.remove('quizaccess-triview-hidden');
            } else {
                notesEl.textContent = '';
                notesEl.classList.add('quizaccess-triview-hidden');
            }
        }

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
