// turnstile.js — renders Cloudflare Turnstile widgets explicitly. The implicit
// <script> in a page's head only runs on a full page load, so a form that comes back
// from htmx (a 422 after a wrong code) or a boosted visit lost its widget and every
// retry failed the anti-bot check. Here each .cf-turnstile is rendered on htmx:load.
import { scan } from './dom.js';

const API = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';
let ready = null;

function ensureApi() {
    if (window.turnstile) return Promise.resolve();
    if (ready) return ready;
    ready = new Promise((resolve, reject) => {
        const script = document.createElement('script');
        script.src = API;
        script.async = true;
        script.onload = resolve;
        script.onerror = () => reject(new Error('Could not load the anti-bot check.'));
        document.head.append(script);
    }).catch(() => { ready = null; });
    return ready;
}

export function initTurnstile(root) {
    const widgets = scan(root, '.cf-turnstile').filter((el) => !el.dataset.boot && el.dataset.sitekey);
    if (widgets.length === 0) return;
    ensureApi().then(() => {
        for (const el of widgets) {
            if (el.dataset.boot || !el.isConnected || !window.turnstile) continue;
            el.dataset.boot = '1';
            el.innerHTML = '';
            // The id lets forms.js ask for the token before sending.
            el.dataset.widgetId = window.turnstile.render(el, { sitekey: el.dataset.sitekey });
        }
    });
}
