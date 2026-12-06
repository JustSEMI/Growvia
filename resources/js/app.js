import './theme.js';
import './language.js';
import { initCustomSelects } from './custom-select.js';
import { initTrendCharts } from './trend-chart.js';
import { initValidation } from './validation.js';
import { enhanceFlashes } from './notifications.js';

const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)');

// Turbo Drive menukar <body> tiap navigasi; listener global dipasang sekali di bawah.
const approved = new WeakSet();
const submissions = new WeakSet();
const submissionTimers = new WeakMap();
let confirmation = null;
let confirmationReady = false;
let pending = null;

const resetSubmission = (form) => {
    clearTimeout(submissionTimers.get(form));
    submissionTimers.delete(form);
    submissions.delete(form);
    approved.delete(form);
    form.removeAttribute('aria-busy');
    form.querySelectorAll('.is-submitting').forEach((button) => button.classList.remove('is-submitting'));
};

const resetSubmissions = () => document.querySelectorAll('form[aria-busy="true"]').forEach(resetSubmission);

// Pengiriman ulang terkunci + tombol beranimasi selama permintaan berjalan.
document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || event.defaultPrevented) return;
    if (form.hasAttribute('data-confirm-message') && !approved.has(form)) {
        event.preventDefault();
        if (confirmationReady) {
            pending = { form, submitter: event.submitter };
            confirmation.querySelector('[data-confirm-text]').textContent = form.dataset.confirmMessage;
            const heading = confirmation.querySelector('[data-confirm-title]');
            if (heading) heading.textContent = form.dataset.confirmTitle || 'Konfirmasi';
            confirmation.querySelector('[data-confirm-accept]').textContent = form.dataset.confirmAccept || 'Lanjutkan';
            confirmation.showModal();
        }
        return;
    }
    if (form.hasAttribute('data-confirm-name') && !approved.has(form)) {
        const kind = form.dataset.confirmKind;
        const title = kind === 'deactivate' ? 'Nonaktifkan akun' : kind === 'activate' ? 'Aktifkan akun' : 'Hapus akun';
        const detail = kind === 'deactivate' ? 'Sesi aktifnya akan diakhiri. Akun dapat diaktifkan kembali.' : kind === 'activate' ? 'Pengguna dapat masuk kembali dengan kata sandinya.' : 'Tindakan ini tidak bisa dibatalkan.';
        const message = `${title} ${form.dataset.confirmName}? ${detail}`;
        event.preventDefault();
        if (confirmationReady) {
            pending = { form, submitter: event.submitter };
            confirmation.querySelector('[data-confirm-text]').textContent = message;
            const heading = confirmation.querySelector('[data-confirm-title]');
            if (heading) heading.textContent = `Konfirmasi ${title.toLocaleLowerCase()}`;
            confirmation.querySelector('[data-confirm-accept]').textContent = title;
            confirmation.showModal();
        }
        return;
    }
    if (submissions.has(form)) {
        event.preventDefault();
        return;
    }
    submissions.add(form);
    form.setAttribute('aria-busy', 'true');
    event.submitter?.classList.add('is-submitting');
    submissionTimers.set(form, setTimeout(() => resetSubmission(form), 8000));
});
window.addEventListener('pageshow', resetSubmissions);
window.addEventListener('focus', resetSubmissions);
document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') resetSubmissions();
});

// Tutup menu navigasi seluler saat klik di luar atau tekan Escape.
document.addEventListener('click', (event) => {
    for (const menu of document.querySelectorAll('details[data-mobile-nav][open]')) {
        if (!menu.contains(event.target)) menu.open = false;
    }
});
document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') return;
    const menu = document.querySelector('details[data-mobile-nav][open]');
    if (!menu) return;
    menu.open = false;
    menu.querySelector('summary')?.focus();
});

const revealed = new WeakSet();
const revealObserver = !reduceMotion.matches && 'IntersectionObserver' in window
    ? new IntersectionObserver((entries) => {
        for (const entry of entries) {
            if (!entry.isIntersecting) continue;
            entry.target.classList.add('reveal-in');
            revealObserver.unobserve(entry.target);
        }
    }, { threshold: 0.04 })
    : null;

let navSectionState = null;
let liveRefreshTimer = null;
let liveRefreshController = null;
let liveRefreshVisibilityBound = false;
let lastLiveRefreshAt = 0;

const stopLiveRefresh = () => {
    if (liveRefreshTimer !== null) {
        clearInterval(liveRefreshTimer);
        liveRefreshTimer = null;
    }
    if (liveRefreshController) {
        liveRefreshController.abort();
        liveRefreshController = null;
    }
};

const morphLiveNode = (currentNode, nextNode) => {
    if (typeof window.Turbo?.morphChildren === 'function') {
        window.Turbo.morphChildren(currentNode, nextNode);
        return;
    }
    const clones = [...nextNode.childNodes].map((node) => document.importNode(node, true));
    currentNode.replaceChildren(...clones);
};

const refreshLiveRegions = async () => {
    const liveTarget = document.querySelector('turbo-frame[data-turbo-refresh-interval], [data-live-refresh-interval]');
    if (!liveTarget?.isConnected) {
        stopLiveRefresh();
        return;
    }
    if (document.hidden || navigator.onLine === false) return;
    if (confirmation?.open || document.querySelector('dialog[open]')) return;
    if (document.querySelector('details[data-mobile-nav][open]')) return;
    if (document.querySelector('form[aria-busy="true"]')) return;

    const active = document.activeElement;
    if (active && liveTarget.contains(active) && ['INPUT', 'TEXTAREA', 'SELECT'].includes(active.tagName)) return;

    if (liveTarget.dataset.liveSync === 'history-table') {
        const page = new URLSearchParams(window.location.search).get('page');
        if (page && page !== '1') return;
    }
    if (liveRefreshController) return;

    const controller = new AbortController();
    liveRefreshController = controller;
    lastLiveRefreshAt = Date.now();
    try {
        const requestUrl = liveTarget.getAttribute('src') || window.location.href;
        const response = await fetch(requestUrl, {
            method: 'GET',
            credentials: 'same-origin',
            headers: {
                Accept: 'text/html',
                'X-Growvia-Live-Poll': '1',
            },
            signal: controller.signal,
        });
        if (!response.ok) return;
        const resolvedUrl = response.url ? new URL(response.url, window.location.href) : null;
        if (response.redirected && resolvedUrl && resolvedUrl.pathname !== window.location.pathname) {
            stopLiveRefresh();
            return;
        }
        const contentType = response.headers.get('content-type') || '';
        if (!contentType.includes('text/html')) return;

        const html = await response.text();
        if (controller.signal.aborted || !liveTarget.isConnected) return;

        const parsed = new DOMParser().parseFromString(html, 'text/html');
        if (liveTarget.tagName === 'TURBO-FRAME' && liveTarget.id) {
            const nextFrame = parsed.getElementById(liveTarget.id);
            if (nextFrame) {
                morphLiveNode(liveTarget, nextFrame);
                liveTarget.dispatchEvent(new CustomEvent('turbo:frame-render', { bubbles: true }));
            }
        }
        for (const region of document.querySelectorAll('[data-live-sync]')) {
            const key = region.dataset.liveSync;
            if (!key) continue;
            const nextRegion = parsed.querySelector(`[data-live-sync="${CSS.escape(key)}"]`);
            if (nextRegion) morphLiveNode(region, nextRegion);
        }
        await initTrendCharts();
    } catch (error) {
        if (error?.name !== 'AbortError') {
            // Kegagalan jaringan sementara tidak mengganggu data terakhir di layar.
        }
    } finally {
        if (liveRefreshController === controller) {
            liveRefreshController = null;
        }
    }
};

const bindLiveRefresh = () => {
    stopLiveRefresh();
    const liveTarget = document.querySelector('turbo-frame[data-turbo-refresh-interval], [data-live-refresh-interval]');
    if (!liveTarget) return;

    const rawMs = Number(liveTarget.dataset.turboRefreshInterval || liveTarget.dataset.liveRefreshInterval);
    const intervalMs = Number.isFinite(rawMs) && rawMs >= 5000 ? rawMs : 15000;
    lastLiveRefreshAt = Date.now();
    liveRefreshTimer = setInterval(() => {
        void refreshLiveRegions();
    }, intervalMs);

    if (!liveRefreshVisibilityBound) {
        liveRefreshVisibilityBound = true;
        document.addEventListener('visibilitychange', () => {
            if (document.hidden) return;
            const activeTarget = document.querySelector('turbo-frame[data-turbo-refresh-interval], [data-live-refresh-interval]');
            if (!activeTarget) return;
            const currentRaw = Number(activeTarget.dataset.turboRefreshInterval || activeTarget.dataset.liveRefreshInterval);
            const currentMs = Number.isFinite(currentRaw) && currentRaw >= 5000 ? currentRaw : 15000;
            if (Date.now() - lastLiveRefreshAt >= currentMs) {
                void refreshLiveRegions();
            }
        });
        document.addEventListener('turbo:before-cache', stopLiveRefresh);
    }
};

document.addEventListener('hashchange', () => navSectionState?.onHash());

// Turbo Drive mengganti <body> di tiap kunjungan; boundBody mencegah ikatan ganda pada body yang sama.
let boundBody = null;

const bindPage = () => {
    if (document.body === boundBody) return;
    boundBody = document.body;

    for (const button of document.querySelectorAll('[data-sidebar-toggle]')) {
        button.hidden = false;
        const apply = (collapsed) => {
            document.documentElement.dataset.sidebar = collapsed ? 'collapsed' : 'expanded';
            button.setAttribute('aria-expanded', String(!collapsed));
            button.setAttribute('aria-label', collapsed ? 'Bentangkan navigasi' : 'Ciutkan navigasi');
            button.setAttribute('title', collapsed ? 'Bentangkan navigasi' : 'Ciutkan navigasi');
        };
        // Pre-paint bootstrap (x-sidebar-bootstrap) sudah membaca localStorage dan
        // menyetel dataset.sidebar sebelum animasi first paint; di sini sinkronkan
        // hanya state toggle-nya agar terhindar dari animasi lebar sidebar. Bila
        // skrip itu tidak berjalan, jatuhkan diri ke localStorage agar preferensi
        // pengguna tetap pulih.
        let stored = null;
        try {
            stored = localStorage.getItem('growvia.sidebar');
        } catch {}
        const preset = document.documentElement.dataset.sidebar;
        let collapsed = preset ? preset === 'collapsed' : stored === 'collapsed';
        apply(collapsed);
        button.addEventListener('click', () => {
            collapsed = document.documentElement.dataset.sidebar !== 'collapsed';
            try {
                localStorage.setItem('growvia.sidebar', collapsed ? 'collapsed' : 'expanded');
            } catch {}
            apply(collapsed);
        });
    }

    for (const button of document.querySelectorAll('[data-copy-text]')) {
        if (!navigator.clipboard?.writeText) continue;
        button.hidden = false;
        const original = button.textContent;
        button.addEventListener('click', async () => {
            try {
                await navigator.clipboard.writeText(button.dataset.copyText ?? '');
                button.textContent = 'Tersalin';
                setTimeout(() => { button.textContent = original; }, 2000);
            } catch {}
        });
    }

    for (const button of document.querySelectorAll('[data-password-toggle]')) {
        const input = document.getElementById(button.getAttribute('aria-controls'));
        if (!input) continue;
        button.hidden = false;
        button.addEventListener('click', () => {
            const reveal = input.type === 'password';
            input.type = reveal ? 'text' : 'password';
            button.setAttribute('aria-pressed', String(reveal));
            button.setAttribute('aria-label', reveal ? 'Sembunyikan kata sandi' : 'Tampilkan kata sandi');
            input.focus({ preventScroll: true });
        });
    }

    for (const menu of document.querySelectorAll('[data-mobile-nav]')) {
        const trigger = menu.querySelector('summary');
        const closeButton = menu.querySelector('[data-mobile-close]');
        menu.addEventListener('toggle', () => {
            trigger.setAttribute('aria-expanded', String(menu.open));
            trigger.setAttribute('aria-label', menu.open ? 'Tutup navigasi' : 'Buka navigasi');
            if (menu.open) closeButton?.focus();
        });
        trigger.setAttribute('aria-expanded', String(menu.open));
        closeButton?.addEventListener('click', () => {
            menu.open = false;
            trigger.focus();
        });
        menu.addEventListener('click', (event) => {
            if (event.target.closest('a')) menu.open = false;
        });
    }

    // Dialog konfirmasi hanya ada di halaman tertentu; resolve ulang tiap kunjungan.
    confirmation = document.querySelector('[data-confirm-dialog]');
    confirmationReady = Boolean(confirmation)
        && typeof confirmation.showModal === 'function'
        && Boolean(confirmation.querySelector('[data-confirm-text]'))
        && Boolean(confirmation.querySelector('[data-confirm-cancel]'))
        && Boolean(confirmation.querySelector('[data-confirm-accept]'));

    confirmation?.querySelector('[data-confirm-cancel]')?.addEventListener('click', () => confirmation.close());
    confirmation?.addEventListener('close', () => {
        if (confirmation.open) return;
        pending?.submitter?.focus();
        pending = null;
    });
    confirmation?.querySelector('[data-confirm-accept]')?.addEventListener('click', () => {
        if (!pending) return;
        const { form, submitter } = pending;
        pending = null;
        approved.add(form);
        confirmation.close();
        form.requestSubmit(submitter ?? undefined);
    });

    for (const button of document.querySelectorAll('[data-confirm-trigger]')) {
        button.disabled = !confirmationReady;
    }
    document.querySelectorAll('[data-confirm-required]').forEach((notice) => { notice.hidden = Boolean(confirmationReady); });

    const errorSummary = document.querySelector('[data-error-summary]');
    errorSummary?.addEventListener('click', (event) => {
        const link = event.target.closest('a[href^="#"]');
        if (!link) return;
        const field = decodeURIComponent(link.getAttribute('href').slice(1));
        if (document.getElementById(field)) return;
        const control = document.querySelector(`[name="${CSS.escape(field.split('.')[0])}"]`);
        if (!control) return;
        event.preventDefault();
        const target = control.hidden ? control.parentElement?.querySelector('[data-select-trigger]') : control;
        target?.focus();
    });
    errorSummary?.focus();

    document.querySelectorAll('[data-reveal]').forEach((element, index) => {
        if (revealed.has(element) || !revealObserver) return;
        revealed.add(element);
        element.style.animationDelay = `${Math.min(index % 4, 3) * 45}ms`;
        revealObserver.observe(element);
    });

    // Scrollspy nav section: target dan link milik halaman aktif saja.
    const navSectionLinks = [...document.querySelectorAll('a[data-nav-section]')];
    const navSectionTargets = new Map();
    for (const link of navSectionLinks) {
        const section = link.dataset.navSection;
        if (section === 'top' || navSectionTargets.has(section)) continue;
        const target = document.getElementById(section);
        if (target) navSectionTargets.set(section, target);
    }

    navSectionState = null;
    if (navSectionLinks.length > 0 && navSectionTargets.size > 0 && 'IntersectionObserver' in window) {
        let activeNavSection = 'top';
        const visibleNavSections = new Set();
        const activateNavSection = (section) => {
            if (section === activeNavSection) return;
            activeNavSection = section;
            for (const link of navSectionLinks) {
                const on = link.dataset.navSection === section;
                link.classList.toggle('is-active', on);
                if (on) link.setAttribute('aria-current', 'page');
                else link.removeAttribute('aria-current');
            }
        };
        const firstNavOffset = () => {
            const first = navSectionTargets.values().next().value;
            return first.getBoundingClientRect().top + window.scrollY;
        };
        const sectionObserver = new IntersectionObserver((entries) => {
            for (const entry of entries) {
                if (entry.isIntersecting) visibleNavSections.add(entry.target.id);
                else visibleNavSections.delete(entry.target.id);
            }
            // Pilih section paling bawah yang bendera -35% sudah lewat, bukan
            // yang rentangnya paling atas, agar tidak mengaitkan offset halaman.
            const choice = [...visibleNavSections].sort((a, b) => {
                const targetA = navSectionTargets.get(a);
                const targetB = navSectionTargets.get(b);
                return (targetB?.offsetTop ?? 0) - (targetA?.offsetTop ?? 0);
            });
            const target = choice.find((id) => {
                const el = navSectionTargets.get(id);
                return el !== undefined && el.getBoundingClientRect().top <= window.innerHeight * 0.35 + 1;
            });
            if (target) {
                activateNavSection(target);
            } else if (window.scrollY + 140 < firstNavOffset()) activateNavSection('top');
        }, { rootMargin: '-35% 0px -60% 0px' });
        navSectionTargets.forEach((target) => sectionObserver.observe(target));
        navSectionState = {
            onHash: () => {
                const id = window.location.hash.slice(1);
                if (navSectionTargets.has(id)) activateNavSection(id);
            },
        };
    }

    // Putar ulang animasi masuk halaman setelah Turbo menukar body.
    const page = document.querySelector('.page-content');
    if (page && !reduceMotion.matches) {
        page.style.animation = 'none';
        void page.offsetWidth;
        page.style.animation = '';
    }
};

let lastAlertId = null;
let alertFeedTimer = null;

const formatAlertTime = (iso) => {
    if (!iso) return '';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return '';
    try {
        const parts = new Intl.DateTimeFormat('en-GB', {
            timeZone: 'Asia/Jakarta',
            day: '2-digit',
            month: '2-digit',
            hour: '2-digit',
            minute: '2-digit',
            hour12: false,
        }).formatToParts(d);
        const get = (type) => parts.find((p) => p.type === type)?.value || '';
        return `${get('day')}/${get('month')} ${get('hour')}:${get('minute')} GMT+7`;
    } catch {
        return d.toISOString().slice(11, 16);
    }
};

const renderAlerts = (widget, payload, announceNew) => {
    const items = Array.isArray(payload?.data) ? payload.data : [];
    const unread = Number(payload?.unread_count || 0);
    const badge = widget.querySelector('[data-notif-badge]');
    const list = widget.querySelector('[data-notif-list]');
    const markBtn = widget.querySelector('[data-notif-mark-read]');

    if (badge) {
        badge.hidden = unread <= 0;
        badge.textContent = unread > 99 ? '99+' : String(unread);
    }
    if (markBtn) {
        markBtn.hidden = unread <= 0;
    }

    if (list) {
        list.replaceChildren();
        if (!items.length) {
            const empty = document.createElement('p');
            empty.className = 'notif-empty';
            empty.textContent = 'Belum ada peringatan perangkat.';
            list.appendChild(empty);
        } else {
            for (const item of items.slice(0, 12)) {
                const row = document.createElement('div');
                row.className = `notif-item${item.read ? '' : ' is-unread'}`;
                row.dataset.severity = item.severity || 'info';

                const top = document.createElement('div');
                top.className = 'notif-item-top';

                const title = document.createElement('strong');
                title.textContent = item.title || 'Peringatan';
                top.appendChild(title);

                const stamp = document.createElement('span');
                stamp.textContent = formatAlertTime(item.triggered_at);
                top.appendChild(stamp);

                const body = document.createElement('p');
                body.textContent = item.message || '';

                row.append(top, body);
                list.appendChild(row);
            }
        }
    }

    const newestId = items.reduce((max, item) => Math.max(max, Number(item.id || 0)), 0);
    if (announceNew && lastAlertId !== null && newestId > lastAlertId) {
        const fresh = items.filter((item) => !item.read && Number(item.id || 0) > lastAlertId).reverse();
        for (const item of fresh.slice(0, 2)) {
            const tone = item.severity === 'danger' ? 'error' : item.severity === 'warning' ? 'warning' : item.severity === 'success' ? 'success' : 'info';
            notify(item.message || '', { title: item.title || 'Peringatan', tone });
        }
    }
    lastAlertId = Math.max(lastAlertId ?? 0, newestId);
};

const pollAlerts = async (announceNew = true) => {
    const widget = document.querySelector('[data-notif-widget]');
    if (!widget || document.hidden) return;
    const url = widget.dataset.notifUrl;
    if (!url) return;
    try {
        const res = await fetch(url, {
            method: 'GET',
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
        });
        if (!res.ok) return;
        const payload = await res.json();
        if (widget.isConnected) renderAlerts(widget, payload, announceNew);
    } catch {}
};

const bindAlertCenter = () => {
    if (alertFeedTimer !== null) {
        clearInterval(alertFeedTimer);
        alertFeedTimer = null;
    }
    const widget = document.querySelector('[data-notif-widget]');
    if (!widget) return;

    const toggle = widget.querySelector('[data-notif-toggle]');
    const panel = widget.querySelector('[data-notif-panel]');
    const markBtn = widget.querySelector('[data-notif-mark-read]');

    if (toggle && panel && !widget.dataset.notifBound) {
        widget.dataset.notifBound = '1';
        toggle.addEventListener('click', (event) => {
            event.stopPropagation();
            const open = panel.hidden;
            panel.hidden = !open;
            toggle.setAttribute('aria-expanded', String(open));
            if (open) void pollAlerts(false);
        });
        markBtn?.addEventListener('click', async () => {
            const readUrl = widget.dataset.notifReadUrl;
            const csrf = widget.dataset.notifCsrf;
            if (!readUrl) return;
            try {
                const res = await fetch(readUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        ...(csrf ? { 'X-CSRF-TOKEN': csrf } : {}),
                    },
                    body: '{}',
                });
                if (res.ok) void pollAlerts(false);
            } catch {}
        });
        document.addEventListener('click', (event) => {
            if (!panel.hidden && !widget.contains(event.target)) {
                panel.hidden = true;
                toggle.setAttribute('aria-expanded', 'false');
            }
        });
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !panel.hidden) {
                panel.hidden = true;
                toggle.setAttribute('aria-expanded', 'false');
                toggle.focus();
            }
        });
    }

    void pollAlerts(false);
    alertFeedTimer = setInterval(() => {
        void pollAlerts(true);
    }, 15000);
};

const start = () => {
    bindPage();
    bindLiveRefresh();
    bindAlertCenter();
    initCustomSelects();
    initValidation();
    initTrendCharts();
    enhanceFlashes();
};

// Turbo Drive menukar isi halaman tanpa reload penuh, jadi ikatan dijalankan
// ulang di tiap turbo:load. Bootstrap di bawah menangani pemuatan pertama,
// termasuk saat app.js dimuat sendiri tanpa Turbo (harness tes UI).
document.addEventListener('turbo:load', start);
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start, { once: true });
} else {
    start();
}
