// ui.js — toasts, dialogs, bottom sheet. No dependencies; loaded via boot.js.
// Server markup works without this file; everything here is enhancement.
// Listeners sit on document/documentElement: hx-boost swaps body content, and
// delegated handlers keep working across navigations.
import { scan } from './dom.js';

const toastRoot = () => document.getElementById('toasts');

/** Show a toast. tone: 'ok' | 'err' */
export function toast(message, tone = 'ok', timeout = 4000) {
    const root = toastRoot();
    if (!root) return;

    const el = document.createElement('div');
    el.className = `toast toast--${tone}`;
    el.setAttribute('role', 'status');
    el.innerHTML = `<svg class="icon" aria-hidden="true"><use href="/assets/icons.svg#i-${
        tone === 'err' ? 'triangle-alert' : 'circle-check'
    }"/></svg><span></span>`;
    el.querySelector('span').textContent = message;
    root.appendChild(el);

    setTimeout(() => el.remove(), timeout);
}

// Auto-dismiss server-rendered toasts (e.g. swapped in by HTMX).
const dismiss = (el) => {
    const ms = Number(el.dataset.autodismiss || 4000);
    setTimeout(() => el.remove(), ms);
};

new MutationObserver((muts) => {
    for (const m of muts) {
        for (const node of m.addedNodes) {
            if (node.nodeType !== 1) continue;
            if (node.matches?.('.toast[data-autodismiss]')) dismiss(node);
            node.querySelectorAll?.('.toast[data-autodismiss]').forEach(dismiss);
        }
    }
}).observe(document.documentElement, { childList: true, subtree: true });

document.querySelectorAll('.toast[data-autodismiss]').forEach(dismiss);

// Server can push a toast via HX-Trigger: {"toast": {"message": "...", "tone": "ok"}}
document.addEventListener('htmx:afterRequest', (e) => {
    const hdr = e.detail.xhr?.getResponseHeader('HX-Trigger');
    if (!hdr) return;
    try {
        const triggers = JSON.parse(hdr);
        const t = triggers.toast;
        if (t && t.message) toast(t.message, t.tone || 'ok');
    } catch { /* not JSON, ignore */ }
});

/** Bottom sheet: click the handle to cycle peek -> half -> full. */
function initSheet(el) {
    if (el.dataset.boot === 'sheet') return;
    el.dataset.boot = 'sheet';
    const states = ['peek', 'half', 'full'];
    el.addEventListener('click', (e) => {
        if (!e.target.closest('.sheet__handle')) return;
        const cur = el.dataset.state || 'peek';
        el.dataset.state = states[(states.indexOf(cur) + 1) % states.length];
    });
}

/** Init every .sheet inside the swapped root (boot.js calls this on each htmx:load). */
export function initSheets(root = document) {
    for (const el of scan(root, '.sheet')) initSheet(el);
}

/** history.back() when there is somewhere to go, else the fallback URL
 * (direct landings must not strand the user). */
export function goBack(fallback = '/') {
    if (window.history.length > 1) history.back();
    else window.location.assign(fallback);
}

document.addEventListener('click', (e) => {
    const btn = e.target.closest('[data-back]');
    if (!btn) return;
    e.preventDefault();
    goBack(btn.dataset.back || '/');
});

/** Modal helper: <dialog class="modal"> opened by [data-modal-open="#id"]. */
document.addEventListener('click', (e) => {
    const opener = e.target.closest('[data-modal-open]');
    if (opener) {
        document.querySelector(opener.dataset.modalOpen)?.showModal();
        return;
    }
    const closer = e.target.closest('[data-modal-close]');
    if (closer) closer.closest('dialog')?.close();
});
