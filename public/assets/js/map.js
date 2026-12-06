// map.js — the live map (design §5). Leaflet pins + debounced viewport fetch.
// The list panel refetches via htmx (`refreshListings` event); new pins arrive
// back in the response's HX-Trigger header as a `listings` event.

const mapEl = document.getElementById('map');
const pinsEl = document.getElementById('pins-data');

if (mapEl && typeof L !== 'undefined') {
    const [lat, lng] = (mapEl.dataset.center || '-1.2085,36.7880').split(',').map(Number);
    const map = L.map(mapEl).setView([lat, lng], 14);
    L.tileLayer(mapEl.dataset.tile, {
        maxZoom: 19,
        attribution: '&copy; OpenStreetMap contributors',
    }).addTo(map);

    const iconFor = (kind) => L.divIcon({
        className: '',
        html: `<span class="map-pin${kind === 'business-premises' ? ' map-pin--brand' : ''}">` +
            `<svg class="icon"><use href="/assets/icons.svg#i-${kind === 'business-premises' ? 'building-2' : 'home'}"/></svg></span>`,
        iconSize: [32, 32],
        iconAnchor: [16, 32],
        popupAnchor: [0, -30],
    });

    const markers = new Map(); // publicId -> L.marker
    const drawPins = (pins) => {
        for (const m of markers.values()) m.remove();
        markers.clear();
        for (const p of pins) {
            const m = L.marker([p.lat, p.lng], { icon: iconFor(p.kind) }).addTo(map);
            m.bindPopup(
                `<div class="map-popup">${p.photo ? `<img src="/files/${p.photo}" alt="">` : ''}` +
                `<b><a href="${p.url}">${p.title}</a></b>` +
                `<span class="money">KSh ${Number(p.rent).toLocaleString()}/mo</span></div>`,
            );
            m._listingId = p.id;
            markers.set(p.id, m);
        }
    };

    try {
        drawPins(JSON.parse(pinsEl?.textContent || '[]'));
    } catch { /* malformed bootstrap data */ }

    // New pins come back on every list refresh (HX-Trigger header -> htmx event).
    document.body.addEventListener('listings', (e) => drawPins(e.detail));

    // Hover a card -> pulse its pin.
    document.getElementById('listing-list')?.addEventListener('mouseover', (e) => {
        const card = e.target.closest('[data-listing]');
        const m = card && markers.get(card.dataset.listing);
        if (m) m.getElement()?.querySelector('.map-pin')?.classList.add('map-pin--hover');
    });
    document.getElementById('listing-list')?.addEventListener('mouseout', (e) => {
        const card = e.target.closest('[data-listing]');
        const m = card && markers.get(card.dataset.listing);
        if (m) m.getElement()?.querySelector('.map-pin')?.classList.remove('map-pin--hover');
    });

    // Viewport -> debounced list refresh; filters.js merges the bbox into the request.
    let timer = null;
    const refresh = () => {
        clearTimeout(timer);
        timer = setTimeout(() => document.body.dispatchEvent(new Event('refreshListings')), 300);
    };
    map.on('moveend zoomend', refresh);

    window.__KODIMAP__ = { map };
}
