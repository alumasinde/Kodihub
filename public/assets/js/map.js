// map.js — the live map (design §5). Leaflet pins + debounced viewport fetch.
// The list panel refetches via htmx (`refreshListings` event); each response carries its
// pins as <script type="application/json" id="pins-update">, read after the swap.
// initLiveMap is called by boot.js on every htmx:load; it no-ops on initialized maps.
import { addPins, parseCenter, readPins, tileLayer } from './pins.js';
import { scan } from './dom.js';

export function initLiveMap(root = document) {
    for (const mapEl of scan(root, '#map')) {
        if (typeof L === 'undefined' || mapEl.dataset.boot) continue;
        mapEl.dataset.boot = 'live-map';
        start(mapEl);
    }
}

function start(mapEl) {
    // Everything the map interacts with lives in the same .map-layout.
    const layout = mapEl.closest('.map-layout') ?? document;
    const list = layout.querySelector('#listing-list');

    const map = L.map(mapEl, { zoomControl: true }).setView(parseCenter(mapEl.dataset.center), 14);
    tileLayer(mapEl.dataset.tile).addTo(map);

    let markers = new Map(); // publicId -> L.marker
    const layer = L.layerGroup().addTo(map);
    const drawPins = (pins) => {
        layer.clearLayers();
        markers = addPins(layer, pins);
    };
    drawPins(readPins('pins-data'));

    // After each list swap, redraw from the fresh pins block.
    list?.addEventListener('htmx:afterSwap', () => drawPins(readPins('pins-update')));
    list?.addEventListener('htmx:beforeRequest', () => list.classList.add('is-loading-list'));
    list?.addEventListener('htmx:afterRequest', () => list.classList.remove('is-loading-list'));

    // Hover or focus a card -> highlight its pin.
    const pinOf = (e) => {
        const card = e.target.closest?.('[data-listing]');
        return card ? markers.get(card.dataset.listing)?.getElement()?.querySelector('.map-pin') : null;
    };
    for (const [on, off] of [['mouseover', 'mouseout'], ['focusin', 'focusout']]) {
        list?.addEventListener(on, (e) => pinOf(e)?.classList.add('map-pin--hover'));
        list?.addEventListener(off, (e) => pinOf(e)?.classList.remove('map-pin--hover'));
    }

    // Viewport -> debounced list refresh; filters.js merges the bbox into the request.
    let timer = null;
    map.on('moveend', () => {
        clearTimeout(timer);
        timer = setTimeout(() => document.body.dispatchEvent(new Event('refreshListings')), 300);
    });

    // "Near me": centre on the user's position; nothing leaves the browser except the bbox.
    const locate = layout.querySelector('#locate-me');
    if (locate && 'geolocation' in navigator) {
        locate.hidden = false;
        locate.addEventListener('click', () => {
            locate.disabled = true;
            navigator.geolocation.getCurrentPosition(
                (pos) => { map.setView([pos.coords.latitude, pos.coords.longitude], 15); locate.disabled = false; },
                () => { locate.disabled = false; },
                { enableHighAccuracy: false, timeout: 8000, maximumAge: 60000 },
            );
        });
    }

    window.__KODIMAP__ = { map };
    requestAnimationFrame(() => map.invalidateSize());
}
