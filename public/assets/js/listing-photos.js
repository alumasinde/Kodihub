// listing-photos.js — photo picker on the post-a-vacancy form.
// Per file: sign -> PUT-ish multipart -> complete -> poll until 'ready', then a
// hidden photos[] input joins the form POST (design §7 upload pipeline).
// initPhotoUploads runs on each htmx:load so boosted navigations still wire the widget.
import { scan } from './dom.js';

export function initPhotoUploads(root = document) {
    for (const widget of scan(root, '#photo-widget')) {
        if (widget.dataset.boot) continue;
        widget.dataset.boot = 'photos';
        wire(widget);
    }
}

function wire(widget) {
    const input = widget.querySelector('#photo-input');
    const addBtn = widget.querySelector('#photo-add');
    const list = widget.querySelector('#photo-list');
    const csrf = widget.dataset.csrf;
    const MAX = 12;

    const api = async (url, opts = {}) => {
        const res = await fetch(url, {
            ...opts,
            headers: { 'X-Csrf-Token': csrf, ...(opts.headers || {}) },
        });
        const body = await res.json().catch(() => ({}));
        if (!res.ok) throw new Error(body.error || 'Upload failed.');
        return body;
    };

    const tile = () => {
        const el = document.createElement('div');
        el.className = 'photo-item';
        el.innerHTML = '<div class="photo-item__img skeleton"></div><span class="photo-item__status">Uploading…</span>';
        list.appendChild(el);
        return el;
    };

    const upload = async (file) => {
        const el = tile();
        try {
            const signed = await api('/uploads/sign', { method: 'POST' });
            const form = new FormData();
            form.append('file', file);
            await api(signed.upload.url, { method: 'POST', body: form });
            const done = await api('/uploads/complete', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: `id=${encodeURIComponent(signed.id)}`,
            });

            let status = done;
            for (let i = 0; i < 30 && status.status !== 'ready' && status.status !== 'failed'; i++) {
                await new Promise((r) => setTimeout(r, 1500));
                status = await api(done.status_url);
            }
            if (status.status !== 'ready') {
                throw new Error(status.error || 'The photo was not accepted.');
            }

            el.querySelector('.photo-item__img').classList.remove('skeleton');
            el.querySelector('.photo-item__img').innerHTML = `<img src="${status.thumb_url || status.url}" alt="">`;
            el.querySelector('.photo-item__status').remove();
            const hidden = document.createElement('input');
            hidden.type = 'hidden';
            hidden.name = 'photos[]';
            hidden.value = status.id;
            el.appendChild(hidden);
        } catch (err) {
            el.classList.add('photo-item--failed');
            el.querySelector('.photo-item__status').textContent = err.message;
        }
    };

    addBtn.addEventListener('click', () => input.click());
    input.addEventListener('change', () => {
        for (const file of [...input.files].slice(0, MAX - list.children.length)) {
            upload(file);
        }
        input.value = '';
    });
}
