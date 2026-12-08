// forms.js — makes every boosted form submit feel immediate and never silent:
//  * the pressed button shows a spinner and is disabled until the response
//    (one tap = one request; a second tap would hit the per-minute SMS limit);
//  * a form with a Turnstile widget waits for its token instead of failing
//    (the button reads "Checking…" and the request goes as soon as it is ready);
//  * errors htmx does not swap (429, 403, 500, offline) become a toast.
// Listeners sit on document, so they survive hx-boost navigations.
import { toast } from './ui.js';

const BUSY = 'is-busy';

function submitterOf(evt) {
    const form = evt.detail?.elt;
    if (!(form instanceof HTMLFormElement)) return null;
    const chosen = evt.detail?.requestConfig?.triggeringEvent?.submitter
        ?? evt.detail?.triggeringEvent?.submitter;
    return chosen ?? form.querySelector('button[type="submit"], button:not([type]), input[type="submit"]');
}

function setBusy(button, label) {
    if (!button || button.classList.contains(BUSY)) return;
    button.classList.add(BUSY);
    button.setAttribute('aria-busy', 'true');
    button.disabled = true;
    if (label) {
        button.dataset.label = button.innerHTML;
        button.textContent = label;
    }
}

function clearBusy(button) {
    if (!button) return;
    button.classList.remove(BUSY);
    button.removeAttribute('aria-busy');
    button.disabled = false;
    if (button.dataset.label !== undefined) {
        button.innerHTML = button.dataset.label;
        delete button.dataset.label;
    }
}

// Turnstile not solved yet: hold the request and send it when the token arrives.
document.addEventListener('htmx:confirm', (evt) => {
    const form = evt.detail?.elt;
    if (!(form instanceof HTMLFormElement)) return;
    const widget = form.querySelector('.cf-turnstile');
    if (!widget || !window.turnstile || widget.dataset.widgetId === undefined) return;
    if (window.turnstile.getResponse(widget.dataset.widgetId)) return;

    evt.preventDefault();
    const button = evt.detail.triggeringEvent?.submitter
        ?? form.querySelector('button[type="submit"], button:not([type])');
    setBusy(button, 'Checking…');
    const started = Date.now();
    const wait = setInterval(() => {
        const token = widget.isConnected && window.turnstile.getResponse(widget.dataset.widgetId);
        if (token) {
            clearInterval(wait);
            clearBusy(button);
            evt.detail.issueRequest(true);
        } else if (!widget.isConnected || Date.now() - started > 20000) {
            clearInterval(wait);
            clearBusy(button);
            if (widget.isConnected) toast('The anti-bot check is taking too long. Reload the page and try again.', 'err');
        }
    }, 150);
});

document.addEventListener('htmx:beforeRequest', (evt) => {
    const button = submitterOf(evt);
    if (button) setBusy(button);
});

document.addEventListener('htmx:afterRequest', (evt) => {
    // On success the form is usually swapped away; if it is still here, re-arm it.
    const button = submitterOf(evt);
    if (button?.isConnected) clearBusy(button);
});

const MESSAGES = {
    403: 'This page expired. Reload it and try again.',
    404: 'That page is no longer here.',
    413: 'That upload is too large.',
    429: 'Too many tries. Wait a minute, then try again.',
};

document.addEventListener('htmx:responseError', (evt) => {
    const status = evt.detail?.xhr?.status ?? 0;
    toast(MESSAGES[status] ?? 'Something went wrong. Please try again.', 'err', 6000);
});

document.addEventListener('htmx:sendError', () => {
    toast('No connection. Check your internet and try again.', 'err', 6000);
});

// "Send a new code in 42s": counts down on the code page, then unlocks the button.
// The server enforces the same minute, so this is only so nobody taps into a 429.
function armResend(root) {
    root.querySelectorAll('[data-resend-in]').forEach((button) => {
        if (button.dataset.armed) return;
        button.dataset.armed = '1';
        let left = parseInt(button.dataset.resendIn, 10) || 0;
        const label = button.querySelector('[data-resend-label]');
        if (left <= 0) return;
        const timer = setInterval(() => {
            left -= 1;
            if (!button.isConnected) return clearInterval(timer);
            if (left > 0) {
                if (label) label.textContent = `Send a new code in ${left}s`;
                return;
            }
            clearInterval(timer);
            button.disabled = false;
            if (label) label.textContent = 'Send a new code';
        }, 1000);
    });
}

document.addEventListener('htmx:load', (evt) => armResend(evt.detail?.elt ?? document));
armResend(document);
