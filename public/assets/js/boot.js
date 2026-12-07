// boot.js — the only script loaded by base.twig. It lives in <head>, so it survives
// hx-boost navigations: boosted swaps replace the body and scripts inside swapped
// markup never run, so every component is initialized here on each htmx:load instead.
// Leaflet is fetched lazily, only when a page actually contains a map.
import { scan } from './dom.js';
import { initSheets } from './ui.js';
import { initLiveMap } from './map.js';
import { initMiniMaps } from './mini-map.js';
import { initFilters } from './filters.js';
import { initPhotoUploads } from './listing-photos.js';
import { initPinMaps, initAreaFilters } from './pin-map.js';
import { initPointMaps } from './point-map.js';
import { initDevUploads } from './upload.js';
import { initGalleries } from './gallery.js';
import { initTurnstile } from './turnstile.js';
import './forms.js';

const LEAFLET_CSS = '/assets/vendor/leaflet/1.9.4/leaflet.css';
const LEAFLET_JS = '/assets/vendor/leaflet/1.9.4/leaflet.js';
const MAP_SELECTOR = '#map, .js-mini-map, .pin-map, .point-map';

let leafletReady = null;

function ensureLeaflet() {
    if (typeof L !== 'undefined') return Promise.resolve();
    if (leafletReady) return leafletReady;
    leafletReady = new Promise((resolve, reject) => {
        const css = document.createElement('link');
        css.rel = 'stylesheet';
        css.href = LEAFLET_CSS;
        document.head.append(css);
        const script = document.createElement('script');
        script.src = LEAFLET_JS;
        script.onload = resolve;
        script.onerror = () => reject(new Error('Could not load the map.'));
        document.head.append(script);
    }).catch(() => { leafletReady = null; });
    return leafletReady;
}

function boot(root) {
    // These need no Leaflet — init immediately.
    initSheets(root);
    initFilters(root);
    initGalleries(root);
    initPhotoUploads(root);
    initAreaFilters(root);
    initDevUploads(root);
    initTurnstile(root);

    if (root.querySelector?.(MAP_SELECTOR) || (root.nodeType === 1 && root.matches(MAP_SELECTOR))) {
        ensureLeaflet().then(() => {
            initLiveMap(root);
            initMiniMaps(root);
            initPinMaps(root);
            initPointMaps(root);
        });
    }
}

// A history restore re-inserts a body snapshot: DOM clones lose event listeners and
// Leaflet's live state, so clear the guards and let each component re-initialize.
function reset(root) {
    for (const el of scan(root, '[data-boot]')) delete el.dataset.boot;
    for (const el of scan(root, '#map, .js-mini-map, .pin-map__map, .point-map__map')) {
        el.innerHTML = '';
        el.classList.remove('is-ready');
    }
}

document.addEventListener('htmx:load', (e) => boot(e.detail?.elt ?? document));
document.addEventListener('htmx:historyRestore', () => { reset(document); boot(document); });
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => boot(document), { once: true });
} else {
    boot(document);
}
