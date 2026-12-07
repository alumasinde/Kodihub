// pins.js — shared by the live map and the mini maps (home, area pages).
// Pins are listing data typed by caretakers, so popups are built from DOM nodes with
// textContent, never from HTML strings, and only same-site links and photo keys pass.

const PHOTO_KEY = /^photos\/[A-Za-z0-9_-]+\.webp$/;
const LOCAL_URL = /^\/(?!\/)[A-Za-z0-9/_\-.?=&%]*$/;
const money = new Intl.NumberFormat('en-KE', { maximumFractionDigits: 0 });

/** Reads <script type="application/json" id="…">; [] when missing or malformed. */
export function readPins(id = 'pins-data') {
    try {
        // Page loads carry pins in a JSON <script>; htmx fragments in a data-pins attribute
        // (htmx drops <script> from swapped content while allowScriptTags is off).
        const el = document.getElementById(id);
        const data = JSON.parse((el?.dataset.pins ?? el?.textContent) || '[]');
        return Array.isArray(data) ? data.filter(validPin) : [];
    } catch {
        return [];
    }
}

/** A pin needs real coordinates inside Kenya's rough box; anything else is dropped. */
export function validPin(p) {
    return p && typeof p === 'object'
        && Number.isFinite(p.lat) && Number.isFinite(p.lng)
        && p.lat > -5 && p.lat < 5.5 && p.lng > 33.5 && p.lng < 42.5;
}

export function pinIcon(kind) {
    const business = kind === 'business-premises' || kind === 'shop';
    return L.divIcon({
        className: '',
        html: `<span class="map-pin${business ? ' map-pin--brand' : ''}">` +
            `<svg class="icon" aria-hidden="true"><use href="/assets/icons.svg#i-${business ? 'building-2' : 'home'}"/></svg></span>`,
        iconSize: [32, 32],
        iconAnchor: [16, 32],
        popupAnchor: [0, -30],
    });
}

/** The popup as a DOM element (Leaflet accepts elements as content). */
export function popupFor(p) {
    const box = document.createElement('div');
    box.className = 'map-popup';

    if (typeof p.photo === 'string' && PHOTO_KEY.test(p.photo)) {
        const img = document.createElement('img');
        img.src = `/files/${p.photo}`;
        img.alt = '';
        img.loading = 'lazy';
        img.width = 220;
        img.height = 140;
        box.append(img);
    }

    const title = document.createElement('b');
    const text = String(p.title ?? 'Listing');
    if (typeof p.url === 'string' && LOCAL_URL.test(p.url)) {
        const a = document.createElement('a');
        a.href = p.url;
        a.textContent = text;
        title.append(a);
    } else {
        title.textContent = text;
    }
    box.append(title);

    if (p.area) {
        const area = document.createElement('span');
        area.className = 'map-popup__area';
        area.textContent = String(p.area);
        box.append(area);
    }

    const rent = Number(p.rent);
    if (Number.isFinite(rent) && rent > 0) {
        const price = document.createElement('span');
        price.className = 'money';
        price.textContent = `KSh ${money.format(rent)}/mo`;
        box.append(price);
    }

    return box;
}

const CLUSTER_CELL = 56; // px of screen space a badge covers at the current zoom

/**
 * Groups pins into a world-pixel grid at the map's current zoom. World-pixel
 * cells are stable across pans at the same zoom, so re-clustering is only
 * needed on zoomend or fresh data — not on every moveend.
 */
export function clusterCells(map, pins, cell = CLUSTER_CELL) {
    const z = map.getZoom();
    const grid = new Map();
    for (const p of pins) {
        const pt = map.project([p.lat, p.lng], z);
        const key = `${Math.floor(pt.x / cell)}:${Math.floor(pt.y / cell)}`;
        const bucket = grid.get(key);
        if (bucket) bucket.push(p); else grid.set(key, [p]);
    }
    return [...grid.values()];
}

function clusterIcon(count) {
    const tier = count >= 50 ? 'lg' : count >= 10 ? 'md' : 'sm';
    return L.divIcon({
        className: '',
        html: `<span class="map-cluster map-cluster--${tier}">${count}</span>`,
        iconSize: [44, 44],
        iconAnchor: [22, 22],
    });
}

/**
 * Draws pins into a layer, grouping overlapping ones into count badges — a
 * dense area renders ~20 markers instead of 500+. Rebuilds the whole layer, so
 * call it on zoomend and whenever the pin data changes. Returns a map of
 * listing id -> marker for pins drawn singly (used for card-hover highlight).
 */
export function drawClustered(map, layer, pins) {
    layer.clearLayers();
    const markers = new Map();
    for (const cell of clusterCells(map, pins)) {
        if (cell.length === 1) {
            const p = cell[0];
            const m = L.marker([p.lat, p.lng], { icon: pinIcon(p.kind), title: String(p.title ?? '') })
                .bindPopup(() => popupFor(p))
                .addTo(layer);
            markers.set(String(p.id), m);
            continue;
        }
        const n = cell.length;
        const lat = cell.reduce((s, p) => s + p.lat, 0) / n;
        const lng = cell.reduce((s, p) => s + p.lng, 0) / n;
        const cm = L.marker([lat, lng], { icon: clusterIcon(n), title: `${n} listings, zoom in` });
        cm.on('click', () => {
            const b = L.latLngBounds(cell.map((p) => [p.lat, p.lng]));
            // Identical spots never split — just zoom a couple of levels.
            if (b.getNorthEast().distanceTo(b.getSouthWest()) < 20) {
                map.setView(b.getCenter(), Math.min(map.getZoom() + 2, 18));
            } else {
                map.fitBounds(b.pad(0.25), { maxZoom: 16 });
            }
        });
        cm.addTo(layer);
    }
    return markers;
}

export function tileLayer(url) {
    // Only https tile templates; anything else falls back to OpenStreetMap.
    const safe = typeof url === 'string' && url.startsWith('https://') ? url : 'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png';
    return L.tileLayer(safe, {
        maxZoom: 19,
        attribution: '&copy; OpenStreetMap contributors',
        // Fewer mid-pan tile requests (mobile data friendly), more cached
        // off-screen tiles so panning back is instant.
        updateWhenIdle: true,
        updateInterval: 150,
        keepBuffer: 4,
        crossOrigin: true,
    });
}

/** "lat,lng" -> [lat, lng], with the launch centre as fallback. */
export function parseCenter(value) {
    const [lat, lng] = String(value || '').split(',').map(Number);
    return Number.isFinite(lat) && Number.isFinite(lng) ? [lat, lng] : [-1.2085, 36.7880];
}
