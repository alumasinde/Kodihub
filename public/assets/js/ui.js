// ui.js — toasts, dialogs, bottom sheet. No dependencies; loaded as a module.
// Server markup works without this file; everything here is enhancement.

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
}).observe(document.body, { childList: true, subtree: true });

document.querySelectorAll('.toast[data-autodismiss]').forEach(dismiss);

// Server can push a toast via HX-Trigger: {"toast": {"message": "...", "tone": "ok"}}
document.body.addEventListener('htmx:afterRequest', (e) => {
    const hdr = e.detail.xhr?.getResponseHeader('HX-Trigger');
    if (!hdr) return;
    try {
        const triggers = JSON.parse(hdr);
        const t = triggers.toast;
        if (t && t.message) toast(t.message, t.tone || 'ok');
    } catch { /* not JSON, ignore */ }
});

/** Bottom sheet: click the handle to cycle peek -> half -> full. */
export function initSheet(el) {
    const states = ['peek', 'half', 'full'];
    el.addEventListener('click', (e) => {
        if (!e.target.closest('.sheet__handle')) return;
        const cur = el.dataset.state || 'peek';
        const next = states[(states.indexOf(cur) + 1) % states.length];
        el.dataset.state = next;
    });
}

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

document.querySelectorAll('.sheet').forEach(initSheet);
