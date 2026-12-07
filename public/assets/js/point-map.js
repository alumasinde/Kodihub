// point-map.js — the landmark editor's multi-point picker (S3).
// <div class="point-map" data-center="lat,lng" data-tile="https://…" data-max="30"> holding
// .point-map__map; the form carries [data-point-input] (hidden "lat,lng;lat,lng"),
// [data-point-radius], [data-point-count] and [data-point-clear].
// Click adds a point, clicking a point removes it; one point draws a circle, several a trail.
import { parseCenter, tileLayer } from './pins.js';
import { scan } from './dom.js';
import { toast } from './ui.js';

export function initPointMaps(root = document) {
    for (const wrap of scan(root, '.point-map')) {
        if (typeof L === 'undefined' || wrap.dataset.boot) continue;
        wrap.dataset.boot = 'point-map';
        wire(wrap);
    }
}

function parsePoints(value) {
    return String(value || '').split(';').map((pair) => pair.split(',').map(Number))
        .filter(([lat, lng]) => Number.isFinite(lat) && Number.isFinite(lng));
}

function wire(wrap) {
    const form = wrap.closest('form');
    const mapEl = wrap.querySelector('.point-map__map');
    const input = form?.querySelector('[data-point-input]');
    const radiusInput = form?.querySelector('[data-point-radius]');
    const count = form?.querySelector('[data-point-count]');
    if (!mapEl || !input) return;

    const max = Number(wrap.dataset.max) || 30;
    let points = parsePoints(input.value);
    const map = L.map(mapEl).setView(points[0] ?? parseCenter(wrap.dataset.center), points.length ? 15 : 13);
    tileLayer(wrap.dataset.tile).addTo(map);
    const layer = L.layerGroup().addTo(map);

    const radius = () => Math.min(5000, Math.max(100, Number(radiusInput?.value) || 1500));

    const draw = () => {
        layer.clearLayers();
        if (points.length > 1) L.polyline(points, { color: '#ea580c', weight: 4 }).addTo(layer);
        points.forEach((p, i) => {
            L.circle(p, { radius: radius(), color: '#ea580c', weight: 1, fillOpacity: 0.06, interactive: false }).addTo(layer);
            L.circleMarker(p, { radius: 7, color: '#fff', weight: 2, fillColor: '#ea580c', fillOpacity: 1 })
                .on('click', (e) => {
                    L.DomEvent.stopPropagation(e);
                    points.splice(i, 1);
                    sync();
                })
                .addTo(layer);
        });
    };

    const sync = () => {
        input.value = points.map(([lat, lng]) => `${lat.toFixed(6)},${lng.toFixed(6)}`).join(';');
        if (count) count.textContent = `${points.length} of ${max} points placed.`;
        draw();
    };

    map.on('click', (e) => {
        if (points.length >= max) {
            toast(`At most ${max} points.`, 'err');
            return;
        }
        points.push([e.latlng.lat, e.latlng.lng]);
        sync();
    });
    radiusInput?.addEventListener('input', draw);
    form.querySelector('[data-point-clear]')?.addEventListener('click', () => { points = []; sync(); });

    sync();
    if (points.length > 1) map.fitBounds(points, { padding: [40, 40] });
    requestAnimationFrame(() => map.invalidateSize());
}
