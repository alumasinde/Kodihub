// mini-map.js — the small, non-scrolling maps on the home and area pages.
// <div class="js-mini-map" data-center="lat,lng" data-tile="https://…" data-pins="pins-data">
// initMiniMaps is called by boot.js on every htmx:load; it no-ops on initialized maps.
import { drawClustered, parseCenter, readPins, tileLayer } from './pins.js';
import { scan } from './dom.js';

export function initMiniMaps(root = document) {
    for (const el of scan(root, '.js-mini-map')) init(el);
}

function init(el) {
    if (typeof L === 'undefined' || el.dataset.boot) return;
    el.dataset.boot = 'mini-map';

    const pins = readPins(el.dataset.pins || 'pins-data');
    const map = L.map(el, { scrollWheelZoom: false, tap: false, preferCanvas: true }).setView(parseCenter(el.dataset.center), 13);
    tileLayer(el.dataset.tile).addTo(map);
    const layer = L.layerGroup().addTo(map);
    drawClustered(map, layer, pins);
    map.on('zoomend', () => drawClustered(map, layer, pins));

    // Landmark pages (S3): data-shape holds [[lat,lng],…] — one point draws a circle, several a trail.
    const shape = readShape(el.dataset.shape);
    if (shape.length) {
        const radius = Number(el.dataset.shapeRadius) || 0;
        if (shape.length > 1) L.polyline(shape, { color: '#ea580c', weight: 4, interactive: false }).addTo(map);
        for (const p of shape) {
            if (radius) L.circle(p, { radius, color: '#ea580c', weight: 1, fillOpacity: 0.05, interactive: false }).addTo(map);
            L.circleMarker(p, { radius: 7, color: '#fff', weight: 2, fillColor: '#ea580c', fillOpacity: 1, interactive: false }).addTo(map);
        }
    }

    if (shape.length && !pins.length) {
        map.fitBounds(L.latLngBounds(shape).pad(0.5), { maxZoom: 15 });
    } else if (pins.length > 1) {
        map.fitBounds(pins.map((p) => [p.lat, p.lng]), { padding: [28, 28], maxZoom: 15 });
    } else if (pins.length === 1) {
        map.setView([pins[0].lat, pins[0].lng], 15);
    }
    el.classList.add('is-ready');

    // The container can be laid out after Leaflet measured it (grids, fonts): re-measure once.
    requestAnimationFrame(() => map.invalidateSize());
}

function readShape(value) {
    try {
        const parsed = JSON.parse(value || '[]');
        return Array.isArray(parsed)
            ? parsed.filter((p) => Array.isArray(p) && p.length === 2 && p.every(Number.isFinite))
            : [];
    } catch {
        return [];
    }
}
