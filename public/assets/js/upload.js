// Photo upload: sign -> send file (with progress) -> complete -> poll until processed.
// The same calls work for every storage driver; with S3 the "send" step goes to the bucket.
import { scan } from './dom.js';
//
//   import { uploadPhoto } from '/assets/js/upload.js';
//   const photo = await uploadPhoto(file, { csrf, onProgress: (pct) => … });
//   // photo = { id, status: 'ready', url, thumb_url, width, height, has_gps }

const POLL_MS = 800;
const POLL_LIMIT = 75; // about a minute

async function postJson(url, csrf, body) {
    const res = await fetch(url, {
        method: 'POST',
        headers: { 'X-Csrf-Token': csrf, 'Accept': 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams(body ?? {}),
        credentials: 'same-origin',
    });
    return readJson(res);
}

async function readJson(res) {
    let data = {};
    try { data = await res.json(); } catch { /* empty or HTML error page */ }
    if (!res.ok) {
        throw new Error(data.error || (res.status === 429 ? 'Too many uploads. Wait a moment.' : `Upload failed (${res.status}).`));
    }
    return data;
}

// XHR, not fetch: fetch cannot report upload progress.
function sendFile(target, file, csrf, onProgress) {
    return new Promise((resolve, reject) => {
        const form = new FormData();
        form.append(target.field, file);
        const xhr = new XMLHttpRequest();
        xhr.open(target.method, target.url);
        xhr.setRequestHeader('X-Csrf-Token', csrf);
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.upload.onprogress = (e) => { if (e.lengthComputable) onProgress(Math.round((e.loaded / e.total) * 100)); };
        xhr.onload = () => {
            let data = {};
            try { data = JSON.parse(xhr.responseText); } catch { /* ignore */ }
            if (xhr.status >= 200 && xhr.status < 300) resolve(data);
            else reject(new Error(data.error || `Upload failed (${xhr.status}).`));
        };
        xhr.onerror = () => reject(new Error('Network error. Check your connection and try again.'));
        xhr.send(form);
    });
}

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

export async function uploadPhoto(file, { csrf, onProgress = () => {} } = {}) {
    const signed = await postJson('/uploads/sign', csrf);
    if (file.size > signed.max_bytes) {
        throw new Error(`The photo is larger than ${Math.floor(signed.max_bytes / 1048576)} MB.`);
    }
    if (signed.accept.length && !signed.accept.includes(file.type)) {
        throw new Error('Only JPEG, PNG and WebP photos are accepted.');
    }

    await sendFile(signed.upload, file, csrf, onProgress);
    let state = await postJson('/uploads/complete', csrf, { id: signed.id });

    for (let i = 0; i < POLL_LIMIT && state.status === 'processing'; i++) {
        await sleep(POLL_MS);
        state = await readJson(await fetch(`/uploads/${signed.id}`, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' }));
    }

    if (state.status === 'failed') throw new Error(state.error || 'The photo was not accepted.');
    if (state.status !== 'ready') throw new Error('Still processing. Check back in a minute.');
    return state;
}

// Wires every <form data-photo-upload> inside a swapped root (dev test page; boot.js
// calls this on each htmx:load, and the dev page also loads this file directly).
export function initDevUploads(root = document) {
    for (const form of scan(root, 'form[data-photo-upload]')) {
        if (form.dataset.boot) continue;
        form.dataset.boot = 'dev-upload';
        wireForm(form);
    }
}

function wireForm(form) {
    const input = form.querySelector('input[type=file]');
    const bar = form.querySelector('progress');
    const out = form.querySelector('[data-result]');
    const csrf = form.querySelector('input[name=_token]')?.value ?? '';

    input?.addEventListener('change', async () => {
        const file = input.files?.[0];
        if (!file) return;
        input.disabled = true;
        out.textContent = 'Uploading…';
        try {
            const photo = await uploadPhoto(file, { csrf, onProgress: (p) => { bar.value = p; } });
            out.textContent = '';
            const img = document.createElement('img');
            img.src = photo.url;
            img.alt = 'Uploaded photo';
            img.width = photo.width;
            img.height = photo.height;
            img.className = 'card__media';
            out.append(img, document.createTextNode(` ${photo.width}×${photo.height} WebP${photo.has_gps ? ', GPS kept for verification' : ''}`));
        } catch (err) {
            out.textContent = err.message;
        } finally {
            input.disabled = false;
            input.value = '';
        }
    });
}
