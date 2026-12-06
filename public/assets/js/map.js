// map.js — the live map (design §5). Leaflet pins + debounced viewport fetch.
// The list panel refetches via htmx (`refreshListings` event); each response carries its
// pins as <script type="application/json" id="pins-update">, read after the swap.
// initLiveMap is called by boot.js on every htmx:load; it no-ops on initialized maps.
import { drawClustered, parseCenter, readPins, tileLayer } from './pins.js';
import { scan } from './dom.js';
import { goBack, toast } from './ui.js';

export function initLiveMap(root = document) {
    for (const mapEl of scan(root, '#map')) {
        if (typeof L === 'undefined' || mapEl.dataset.boot) continue;
        mapEl.dataset.boot = 'live-map';
        start(mapEl);
    }
}

/** Moves a template button into a Leaflet control corner (stacks with zoom). */
function adoptControl(map, el, position) {
    if (!el) return null;
    const ctl = L.control({ position });
    ctl.onAdd = () => el;
    ctl.addTo(map);
    el.hidden = false;
    return el;
}

function start(mapEl) {
    // Everything the map interacts with lives in the same .map-layout.
    const layout = mapEl.closest('.map-layout') ?? document;
    const list = layout.querySelector('#listing-list');

    const map = L.map(mapEl, { zoomControl: false, preferCanvas: true })
        .setView(parseCenter(mapEl.dataset.center), 14);
    L.control.zoom({ position: 'topright' }).addTo(map);
    tileLayer(mapEl.dataset.tile).addTo(map);

    // Back top-left; zoom then "Near me" stack top-right. Leaflet stops
    // propagation inside control containers, so these need direct listeners.
    const back = adoptControl(map, layout.querySelector('.map-back'), 'topleft');
    back?.addEventListener('click', () => goBack(back.dataset.back || '/'));
    const locate = adoptControl(map, layout.querySelector('#locate-me'), 'topright');

    let markers = new Map(); // publicId -> L.marker (un-clustered pins only)
    const layer = L.layerGroup().addTo(map);
    let pins = readPins('pins-data');
    const drawPins = (next) => {
        if (next) pins = next;
        markers = drawClustered(map, layer, pins);
    };
    drawPins();
    // The cluster cell size is zoom-relative — regroup when it changes.
    map.on('zoomend', () => drawPins());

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

    if (locate) wireLocate(map, locate);

    window.__KODIMAP__ = { map };
    mapEl.classList.add('is-ready');
    requestAnimationFrame(() => map.invalidateSize());
}

// "Near me": centre on the user's position and mark it; nothing leaves the
// browser except the bbox on the next list refresh. The button stays visible
// even without geolocation so the failure is a clear toast, not a dead control.
function wireLocate(map, locate) {
    const you = L.layerGroup().addTo(map);
    const done = () => { locate.disabled = false; locate.classList.remove('is-busy'); };

    locate.addEventListener('click', () => {
        if (!('geolocation' in navigator)) {
            toast('Location needs a secure connection, open the site over https.', 'err');
            return;
        }
        locate.disabled = true;
        locate.classList.add('is-busy');
        navigator.geolocation.getCurrentPosition(
            (pos) => {
                const ll = [pos.coords.latitude, pos.coords.longitude];
                you.clearLayers();
                L.marker(ll, {
                    icon: L.divIcon({ className: '', html: '<span class="map-you"></span>', iconSize: [16, 16], iconAnchor: [8, 8] }),
                    interactive: false,
                }).addTo(you);
                if (pos.coords.accuracy > 0 && pos.coords.accuracy < 2000) {
                    L.circle(ll, { radius: pos.coords.accuracy, weight: 1, opacity: 0.5, fillOpacity: 0.08, color: '#2563eb' }).addTo(you);
                }
                map.setView(ll, 15);
                done();
            },
            (err) => {
                toast(err.code === 1
                    ? 'Location is blocked, allow it for this site in the browser, then try again.'
                    : 'Could not pin your location, step outside or try again.', 'err', 5000);
                done();
            },
            { enableHighAccuracy: false, timeout: 10000, maximumAge: 60000 },
        );
    });
}
