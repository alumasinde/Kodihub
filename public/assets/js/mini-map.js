// mini-map.js — the small, non-scrolling maps on the home and area pages.
// <div class="js-mini-map" data-center="lat,lng" data-tile="https://…" data-pins="pins-data">
// initMiniMaps is called by boot.js on every htmx:load; it no-ops on initialized maps.
import { addPins, parseCenter, readPins, tileLayer } from './pins.js';
import { scan } from './dom.js';

export function initMiniMaps(root = document) {
    for (const el of scan(root, '.js-mini-map')) init(el);
}

function init(el) {
    if (typeof L === 'undefined' || el.dataset.boot) return;
    el.dataset.boot = 'mini-map';

    const pins = readPins(el.dataset.pins || 'pins-data');
    const map = L.map(el, { scrollWheelZoom: false, tap: false }).setView(parseCenter(el.dataset.center), 13);
    tileLayer(el.dataset.tile).addTo(map);
    addPins(map, pins);

    if (pins.length > 1) {
        map.fitBounds(pins.map((p) => [p.lat, p.lng]), { padding: [28, 28], maxZoom: 15 });
    } else if (pins.length === 1) {
        map.setView([pins[0].lat, pins[0].lng], 15);
    }
    el.classList.add('is-ready');

    // The container can be laid out after Leaflet measured it (grids, fonts): re-measure once.
    requestAnimationFrame(() => map.invalidateSize());
}
