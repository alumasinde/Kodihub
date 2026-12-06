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

/** Adds markers for pins to a map and returns them keyed by listing id. */
export function addPins(map, pins) {
    const markers = new Map();
    for (const p of pins) {
        const m = L.marker([p.lat, p.lng], { icon: pinIcon(p.kind), title: String(p.title ?? '') })
            .bindPopup(() => popupFor(p))
            .addTo(map);
        markers.set(String(p.id), m);
    }
    return markers;
}

export function tileLayer(url) {
    // Only https tile templates; anything else falls back to OpenStreetMap.
    const safe = typeof url === 'string' && url.startsWith('https://') ? url : 'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png';
    return L.tileLayer(safe, { maxZoom: 19, attribution: '&copy; OpenStreetMap contributors' });
}

/** "lat,lng" -> [lat, lng], with the launch centre as fallback. */
export function parseCenter(value) {
    const [lat, lng] = String(value || '').split(',').map(Number);
    return Number.isFinite(lat) && Number.isFinite(lng) ? [lat, lng] : [-1.2085, 36.7880];
}
