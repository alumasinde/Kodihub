// filters.js — the chips above the list (design §5).
// Toggling a chip refetches /api/listings; the request's params come from the
// current chips plus the map's viewport. initFilters runs on each htmx:load.
import { scan } from './dom.js';

export function initFilters(root = document) {
    for (const chips of scan(root, '#filters')) {
        if (chips.dataset.boot) continue;
        chips.dataset.boot = 'filters';
        const list = chips.closest('.map-layout')?.querySelector('#listing-list');
        if (!list) continue;
        wire(chips, list);
    }
}

function wire(chips, list) {
    const state = () => {
        const params = {};
        for (const el of chips.querySelectorAll('[data-filter]')) {
            if (el.tagName === 'INPUT') {
                if (el.value !== '') params[el.dataset.filter] = el.value;
                continue;
            }
            if (el.getAttribute('aria-pressed') === 'true') {
                params[el.dataset.filter] = el.dataset.value;
            }
        }
        const b = window.__KODIMAP__?.map?.getBounds();
        if (b) params.bbox = `${b.getWest()},${b.getSouth()},${b.getEast()},${b.getNorth()}`;
        return params;
    };

    // Every list request carries the current chips + viewport.
    list.addEventListener('htmx:configRequest', (e) => {
        Object.assign(e.detail.parameters, state());
    });

    const refresh = () => document.body.dispatchEvent(new Event('refreshListings'));

    // "Tell me when": the alert form gets this view and these chips (kind defaults to houses).
    const cta = chips.querySelector('[data-alert-cta]');
    cta?.addEventListener('click', () => {
        const p = state();
        const q = new URLSearchParams({ from: '/map' });
        for (const key of ['kind', 'category', 'max_move_in', 'bbox']) {
            if (p[key]) q.set(key, p[key]);
        }
        if (!q.has('kind') && !q.has('category')) q.set('kind', 'house');
        cta.href = `/alerts/new?${q}`;
    });

    chips.addEventListener('click', (e) => {
        const chip = e.target.closest('[data-filter]');
        // The alert link is a plain link, not a chip toggle.
        if (!chip || chip.tagName === 'INPUT') return;
        const on = chip.getAttribute('aria-pressed') === 'true';
        // kind and category are single-select; toggles flip independently.
        if (chip.dataset.filter === 'kind' || chip.dataset.filter === 'category') {
            for (const sib of chips.querySelectorAll(`[data-filter="${chip.dataset.filter}"]`)) {
                sib.setAttribute('aria-pressed', 'false');
            }
        }
        chip.setAttribute('aria-pressed', on ? 'false' : 'true');
        refresh();
    });

    let debounce = null;
    chips.addEventListener('input', (e) => {
        if (e.target.matches('input[data-filter]')) {
            clearTimeout(debounce);
            debounce = setTimeout(refresh, 400);
        }
    });
}
