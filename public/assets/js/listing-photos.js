// listing-photos.js — photo picker on the post-a-vacancy form.
// Per file: uploadPhoto() (sign -> send to R2 or to us -> complete -> poll until 'ready'),
// then a hidden photos[] input joins the form POST (design §7 upload pipeline).
// initPhotoUploads runs on each htmx:load so boosted navigations still wire the widget.
import { scan } from './dom.js';
import { uploadPhoto } from './upload.js';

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
            const status = await uploadPhoto(file, { csrf });

            const box = el.querySelector('.photo-item__img');
            box.classList.remove('skeleton');
            const img = document.createElement('img');
            img.src = status.thumb_url || status.url;
            img.alt = '';
            box.replaceChildren(img);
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
