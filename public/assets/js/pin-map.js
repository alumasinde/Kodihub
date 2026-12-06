// pin-map.js — draggable single-pin picker on the building form (replaces the old
// inline script so it also works after hx-boost navigations).
// Contract: <div class="pin-map" data-center="lat,lng" data-tile="https://…"> holding
// .pin-map__map and .pin-map__readout; the enclosing form carries [name=lat]/[name=lng].
import { parseCenter, tileLayer } from './pins.js';
import { scan } from './dom.js';
import { toast } from './ui.js';

export function initPinMaps(root = document) {
    for (const wrap of scan(root, '.pin-map')) {
        if (typeof L === 'undefined' || wrap.dataset.boot) continue;
        wrap.dataset.boot = 'pin-map';
        wire(wrap);
    }
}

// The "type to filter" input above long area selects:
// <input data-area-filter="#f-area"> + <select id="f-area"> with <optgroup>/<option data-search>.
export function initAreaFilters(root = document) {
    for (const filter of scan(root, 'input[data-area-filter]')) {
        if (filter.dataset.boot) continue;
        const select = root.querySelector?.(filter.dataset.areaFilter)
            ?? document.querySelector(filter.dataset.areaFilter);
        if (!select) continue;
        filter.dataset.boot = 'area-filter';
        filter.hidden = false;
        filter.addEventListener('input', () => {
            const q = filter.value.trim().toLowerCase();
            select.querySelectorAll('optgroup').forEach((group) => {
                let shown = 0;
                group.querySelectorAll('option').forEach((opt) => {
                    const hit = q === '' || opt.dataset.search?.includes(q) || group.label.toLowerCase().includes(q);
                    opt.hidden = !hit;
                    opt.disabled = !hit && !opt.selected;
                    if (hit) shown++;
                });
                group.hidden = shown === 0;
            });
        });
    }
}

function wire(wrap) {
    const form = wrap.closest('form');
    const mapEl = wrap.querySelector('.pin-map__map');
    const latInput = form?.querySelector('[name="lat"]');
    const lngInput = form?.querySelector('[name="lng"]');
    const readout = form?.querySelector('#pin-readout');
    if (!mapEl || !latInput || !lngInput) return;

    const [cLat, cLng] = parseCenter(wrap.dataset.center);
    const hasPin = latInput.value !== '' && lngInput.value !== '';

    const map = L.map(mapEl).setView(
        hasPin ? [Number(latInput.value), Number(lngInput.value)] : [cLat, cLng],
        hasPin ? 17 : 14,
    );
    tileLayer(wrap.dataset.tile).addTo(map);

    const pinIcon = L.divIcon({
        className: '',
        html: '<span class="map-pin map-pin--brand"><svg class="icon"><use href="/assets/icons.svg#i-map-pin"/></svg></span>',
        iconSize: [32, 32], iconAnchor: [16, 32],
    });

    let marker = null;
    const setPin = (latlng) => {
        if (marker) { marker.setLatLng(latlng); } else {
            marker = L.marker(latlng, { icon: pinIcon, draggable: true }).addTo(map);
            marker.on('dragend', () => setPin(marker.getLatLng()));
        }
        latInput.value = latlng.lat.toFixed(7);
        lngInput.value = latlng.lng.toFixed(7);
        if (readout) readout.textContent = `Pinned at ${latlng.lat.toFixed(5)}, ${latlng.lng.toFixed(5)}`;
    };

    if (hasPin) setPin({ lat: Number(latInput.value), lng: Number(lngInput.value) });
    map.on('click', (e) => setPin(e.latlng));

    // "Use my GPS" — GPS-stamped pin for field onboarding.
    const gps = wrap.querySelector('.js-pin-gps');
    gps?.addEventListener('click', () => {
        if (!('geolocation' in navigator)) {
            toast('Location needs a secure connection, open the site over https.', 'err');
            return;
        }
        gps.disabled = true;
        gps.classList.add('is-busy');
        const done = () => { gps.disabled = false; gps.classList.remove('is-busy'); };
        navigator.geolocation.getCurrentPosition(
            (pos) => {
                const ll = { lat: pos.coords.latitude, lng: pos.coords.longitude };
                setPin(ll);
                map.setView(ll, 18);
                done();
            },
            (err) => {
                toast(err.code === 1
                    ? 'Location is blocked, allow it for this site in the browser, then try again.'
                    : 'Could not pin your location, step outside or try again.', 'err', 5000);
                done();
            },
            { enableHighAccuracy: true, timeout: 10000, maximumAge: 30000 },
        );
    });

    requestAnimationFrame(() => map.invalidateSize());
}
