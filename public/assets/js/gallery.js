// gallery.js — listing photo gallery: scroll-snap track + arrows + thumbs + counter.
// Progressive: without JS the track still scrolls and snaps; arrows/thumbs stay hidden.
import { scan } from './dom.js';

export function initGalleries(root = document) {
    for (const gal of scan(root, '[data-gallery]')) {
        if (gal.dataset.boot) continue;
        gal.dataset.boot = 'gallery';
        wire(gal);
    }
}

function wire(gal) {
    const track = gal.querySelector('.listing-gallery__track');
    const slides = track ? [...track.children] : [];
    const thumbs = gal.querySelector('.listing-gallery__thumbs');
    const count = gal.querySelector('[data-gal-count]');
    const prev = gal.querySelector('[data-gal-prev]');
    const next = gal.querySelector('[data-gal-next]');
    if (!track || slides.length < 2) return;

    if (thumbs) thumbs.hidden = false;
    if (prev) prev.hidden = false;
    if (next) next.hidden = false;

    let index = 0;
    const thumbBtns = thumbs ? [...thumbs.querySelectorAll('[data-gal-to]')] : [];

    const mark = () => {
        const w = slides[0].offsetWidth || 1;
        index = Math.max(0, Math.min(slides.length - 1, Math.round(track.scrollLeft / w)));
        if (count) count.innerHTML = `${index + 1} / ${slides.length}`;
        thumbBtns.forEach((t, i) => t.classList.toggle('is-active', i === index));
        thumbBtns[index]?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    };

    const go = (i) => track.scrollTo({ left: slides[Math.max(0, Math.min(slides.length - 1, i))].offsetLeft, behavior: 'smooth' });

    prev?.addEventListener('click', () => go(index - 1));
    next?.addEventListener('click', () => go(index + 1));
    thumbBtns.forEach((t, i) => t.addEventListener('click', () => go(i)));
    track.addEventListener('scroll', mark, { passive: true });
    mark();
}
