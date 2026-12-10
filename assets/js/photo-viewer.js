/*
 * Photo viewer: pictures shown large one at a time, over a dark page, with arrows, a counter
 * and a close button (Escape and a click beside the picture close it too). Used by the search
 * preview and, through lightbox.js, by the links with data-toggle="lightbox" (profile gallery,
 * profile picture, forum pictures).
 *
 * images: [{src, title, thumb, width, height}], index: the one shown first, labels: {labelClose, labelPrevious, labelNext}.
 * thumb (optional): a smaller copy, often already loaded by the page, shown at once while the large one loads;
 * width/height (optional): the original's size, so the frame has the large one's shape from the start.
 * The pictures before and after the one shown are loaded ahead, so the arrows show them at once.
 */
let viewer = null;

// A page shown in a side panel's frame (a profile opened from a trip...) opens the viewer in the window
// around it, so the pictures take the whole screen and not only the panel.
function hostWindow() {
    try {
        if (window.parent !== window && window.parent.location.origin === window.location.origin) {
            return window.parent;
        }
    } catch (error) {
        // Another site around the page: the viewer stays in it
    }
    return window;
}

// The large pictures asked for, by address: the browser keeps them, a second look is instant.
const loaded = new Map();
// The bound of the large copy (GalleryImageFiles::LARGE).
const LARGE_BOUND = 1600;

function load(src) {
    if (!src) {
        return null;
    }
    if (!loaded.has(src)) {
        const image = new Image();
        image.decoding = 'async';
        image.src = src;
        loaded.set(src, image);
    }
    return loaded.get(src);
}

function isReady(image) {
    return image.complete && image.naturalWidth > 0;
}

function buildViewer() {
    const host = hostWindow();
    // The viewer an earlier page of the same frame left in the window
    host.document.querySelectorAll('.p-photo-viewer.js-viewer-framed').forEach((old) => old.remove());
    viewer = host.document.createElement('div');
    if (host !== window) {
        viewer.classList.add('js-viewer-framed');
    }
    viewer.classList.add('p-photo-viewer');
    viewer.hidden = true;
    viewer.setAttribute('role', 'dialog');
    viewer.setAttribute('aria-modal', 'true');
    viewer.innerHTML = `
        <button type="button" class="p-photo-viewer__close js-viewer-close" aria-label="Close"><i class="fas fa-times" aria-hidden="true"></i></button>
        <span class="p-photo-viewer__counter js-viewer-counter"></span>
        <button type="button" class="p-photo-viewer__nav p-photo-viewer__nav--prev js-viewer-prev" aria-label="Previous"><i class="fas fa-chevron-left" aria-hidden="true"></i></button>
        <figure class="p-photo-viewer__figure">
            <img class="p-photo-viewer__img js-viewer-img" alt="">
            <figcaption class="p-photo-viewer__caption js-viewer-caption"></figcaption>
        </figure>
        <button type="button" class="p-photo-viewer__nav p-photo-viewer__nav--next js-viewer-next" aria-label="Next"><i class="fas fa-chevron-right" aria-hidden="true"></i></button>
    `;
    host.document.body.appendChild(viewer);

    viewer.querySelector('.js-viewer-close').addEventListener('click', closeViewer);
    viewer.querySelector('.js-viewer-prev').addEventListener('click', () => showImage(viewer.index - 1));
    viewer.querySelector('.js-viewer-next').addEventListener('click', () => showImage(viewer.index + 1));
    // A click beside the picture closes it.
    viewer.addEventListener('click', (event) => {
        if (event.target === viewer || event.target.classList.contains('p-photo-viewer__figure')) {
            closeViewer();
        }
    });
    // Before the page's own Escape (which closes the preview): only the viewer closes.
    const own = viewer;
    host.addEventListener('keydown', (event) => {
        if (own !== viewer || !own.isConnected || own.hidden) {
            return;
        }
        if (event.key === 'Escape') {
            event.stopPropagation();
            closeViewer();
        } else if (event.key === 'ArrowLeft') {
            showImage(viewer.index - 1);
        } else if (event.key === 'ArrowRight') {
            showImage(viewer.index + 1);
        }
    }, true);
}

function showImage(index) {
    const images = viewer.images;
    if (index < 0 || index >= images.length) {
        return;
    }
    viewer.index = index;
    const item = images[index];
    const img = viewer.querySelector('.js-viewer-img');
    // The large one's shape, so the smaller copy fills the same frame and nothing jumps when it arrives
    if (item.width > 0 && item.height > 0) {
        const scale = Math.min(1, LARGE_BOUND / Math.max(item.width, item.height));
        img.width = Math.round(item.width * scale);
        img.height = Math.round(item.height * scale);
    } else {
        img.removeAttribute('width');
        img.removeAttribute('height');
    }
    const large = load(item.src);
    // Its true size once it is there (a photo turned by its EXIF data has the original's sides swapped)
    const fit = () => {
        if (isReady(large)) {
            img.width = large.naturalWidth;
            img.height = large.naturalHeight;
        }
    };
    if (isReady(large) || !item.thumb) {
        fit();
        img.src = item.src;
        viewer.classList.remove('is-loading');
    } else {
        img.src = item.thumb;
        viewer.classList.add('is-loading');
        const swap = () => {
            if (viewer.images === images && viewer.index === index && !viewer.hidden) {
                fit();
                img.src = item.src;
                viewer.classList.remove('is-loading');
            }
        };
        large.addEventListener('load', swap, {once: true});
        large.addEventListener('error', swap, {once: true});
    }
    img.alt = item.title || '';
    viewer.querySelector('.js-viewer-caption').textContent = images[index].title || '';
    viewer.querySelector('.js-viewer-counter').textContent = images.length > 1 ? (index + 1) + ' / ' + images.length : '';
    viewer.querySelector('.js-viewer-prev').hidden = index <= 0;
    viewer.querySelector('.js-viewer-next').hidden = index >= images.length - 1;
    // The next ones ahead (the one after first: it is the likeliest)
    load(images[index + 1]?.src);
    load(images[index - 1]?.src);
}

export function openPhotoViewer(images, index, labels = {}) {
    if (!viewer || !viewer.isConnected) {
        buildViewer();
    }
    viewer.querySelector('.js-viewer-close').setAttribute('aria-label', labels.labelClose || 'Close');
    viewer.querySelector('.js-viewer-prev').setAttribute('aria-label', labels.labelPrevious || 'Previous');
    viewer.querySelector('.js-viewer-next').setAttribute('aria-label', labels.labelNext || 'Next');
    viewer.images = images;
    viewer.opener = document.activeElement;
    viewer.hidden = false;
    showImage(index);
    viewer.querySelector('.js-viewer-close').focus({preventScroll: true});
}

function closeViewer() {
    viewer.hidden = true;
    viewer.classList.remove('is-loading');
    viewer.querySelector('.js-viewer-img').removeAttribute('src');
    if (viewer.opener) {
        viewer.opener.focus({preventScroll: true});
    }
}
