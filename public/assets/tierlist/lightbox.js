// Tier List Maker: click-to-expand viewer for Final Showdown items. Used on the
// list page (results), the host page and the voters' ranking page.
//
// Any ".showdown-media" element inside a "[data-lightbox-group]" container is
// expandable. Clicks are handled by delegation on the document, so media that
// other scripts add later (the ranking rows) works too. Left/right arrows (and
// the on-screen buttons) step through the items in the same group.
(function () {
    'use strict';

    var VIDEO_EXTS = ['mp4', 'webm', 'ogv', 'ogg', 'mov'];
    var SVG_NS = 'http://www.w3.org/2000/svg';

    var overlay = null;
    var stage = null;
    var captionEl = null;
    var closeBtn = null;
    var prevBtn = null;
    var nextBtn = null;
    var items = [];
    var index = 0;
    var opener = null;

    function build() {
        overlay = document.createElement('div');
        overlay.className = 'lightbox';
        overlay.hidden = true;
        overlay.setAttribute('role', 'dialog');
        overlay.setAttribute('aria-modal', 'true');
        overlay.setAttribute('aria-label', 'Expanded item');

        stage = document.createElement('div');
        stage.className = 'lightbox-stage';

        captionEl = document.createElement('p');
        captionEl.className = 'lightbox-caption';

        // Same round icon buttons as the editor's media viewer (.viewer-btn in
        // tierlist.css); iconPath is an SVG path on a 24x24 grid.
        function button(cls, label, iconPath, onClick) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'viewer-btn ' + cls;
            b.setAttribute('aria-label', label);

            var svg = document.createElementNS(SVG_NS, 'svg');
            svg.setAttribute('viewBox', '0 0 24 24');
            svg.setAttribute('aria-hidden', 'true');
            var path = document.createElementNS(SVG_NS, 'path');
            path.setAttribute('d', iconPath);
            svg.appendChild(path);
            b.appendChild(svg);

            b.addEventListener('click', function (event) {
                event.stopPropagation();
                onClick();
            });
            return b;
        }

        closeBtn = button('viewer-close', 'Close', 'M6 6l12 12M18 6 6 18', close);
        prevBtn = button('nav-btn prev-btn', 'Previous item', 'M15 5l-7 7 7 7', function () { step(-1); });
        nextBtn = button('nav-btn next-btn', 'Next item', 'M9 5l7 7-7 7', function () { step(1); });

        overlay.appendChild(stage);
        overlay.appendChild(captionEl);
        overlay.appendChild(closeBtn);
        overlay.appendChild(prevBtn);
        overlay.appendChild(nextBtn);

        // Clicking the dark area (not the media itself) closes it
        overlay.addEventListener('click', function (event) {
            if (event.target === overlay || event.target === stage) close();
        });

        document.body.appendChild(overlay);
    }

    function isVideo(src) {
        var ext = src.split('?')[0].split('.').pop().toLowerCase();
        return VIDEO_EXTS.indexOf(ext) !== -1;
    }

    // "#1 · 3 pts" for result cards; nothing for plain items
    function captionFor(el) {
        var figure = el.closest('figure');
        if (!figure) return '';
        var rank = figure.querySelector('.showdown-rank');
        var note = figure.querySelector('figcaption');
        return [rank && rank.textContent.trim(), note && note.textContent.trim()].filter(Boolean).join(' · ');
    }

    function show() {
        var source = items[index];
        var src = source.dataset.full || source.currentSrc || source.src;   // data-full: the element shows a preview

        stage.innerHTML = '';
        var media;
        if (isVideo(src)) {
            media = document.createElement('video');
            media.src = src;
            media.controls = true;
            media.autoplay = true;
            media.loop = true;
            media.playsInline = true;
        } else {
            media = document.createElement('img');
            media.src = src;
            media.alt = '';
        }
        media.className = 'lightbox-media';
        stage.appendChild(media);

        captionEl.textContent = captionFor(source);
        captionEl.hidden = !captionEl.textContent;
        prevBtn.hidden = nextBtn.hidden = items.length < 2;
    }

    function open(el) {
        if (!overlay) build();

        var group = el.closest('[data-lightbox-group]');
        items = Array.prototype.slice.call(group.querySelectorAll('.showdown-media'));
        index = Math.max(0, items.indexOf(el));
        opener = el;

        show();
        overlay.hidden = false;
        document.body.classList.add('lightbox-open');
        closeBtn.focus();
    }

    function close() {
        if (!overlay || overlay.hidden) return;
        var video = stage.querySelector('video');
        if (video) video.pause();
        stage.innerHTML = '';
        overlay.hidden = true;
        document.body.classList.remove('lightbox-open');
        if (opener && document.contains(opener)) opener.focus({ preventScroll: true });
        opener = null;
    }

    function step(delta) {
        if (items.length < 2) return;
        index = (index + delta + items.length) % items.length;
        show();
    }

    function expandable(target) {
        return target instanceof Element && target.matches('.showdown-media') && target.closest('[data-lightbox-group]');
    }

    document.addEventListener('click', function (event) {
        if (expandable(event.target)) open(event.target);
    });

    document.addEventListener('keydown', function (event) {
        if (overlay && !overlay.hidden) {
            if (event.key === 'Escape') close();
            else if (event.key === 'ArrowLeft') step(-1);
            else if (event.key === 'ArrowRight') step(1);
            return;
        }
        // Keyboard users can open a focused item
        if ((event.key === 'Enter' || event.key === ' ') && expandable(event.target)) {
            event.preventDefault();
            open(event.target);
        }
    });
})();
