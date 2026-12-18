/*
 * Gallery on the website: turns every [data-galerie] grid into a lightbox
 * that behaves like a photo app on phones (PhotoSwipe): swipe between
 * pictures, swipe down to close, pinch or double tap to zoom, tap to hide
 * the controls, the back button closes the lightbox.
 *
 * PhotoSwipe (photoswipe.js/.css next to this file) is only loaded on pages
 * that contain a gallery. Without JavaScript every thumbnail simply links to
 * its picture.
 */
(function () {
    'use strict';

    var script = document.currentScript;

    function assetUrl(file) {
        // Same address as this script, other file: module_asset.php?m=galerie&f=…
        var url = new URL(script.src, location.href);
        url.searchParams.set('f', file);
        return url.href;
    }

    function load(file, done) {
        if (/\.css$/.test(file)) {
            var link = document.createElement('link');
            link.rel = 'stylesheet';
            link.href = assetUrl(file);
            document.head.appendChild(link);
            return;
        }
        var tag = document.createElement('script');
        tag.src = assetUrl(file);
        tag.onload = done;
        document.head.appendChild(tag);
    }

    var SHARE_ICON = '<svg aria-hidden="true" class="pswp__icn" viewBox="0 0 32 32" width="32" height="32">'
        + '<path d="M16 6v14M11 11l5-5 5 5M9 15v10h14V15" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>';

    function init(grids) {
        grids.forEach(function (grid) {
            var lightbox = new window.PhotoSwipeLightbox({
                gallery: grid,
                children: 'a',
                pswpModule: window.PhotoSwipe,
                bgOpacity: 1,
                showHideAnimationType: 'zoom',
                preload: [1, 2],
                closeOnVerticalDrag: true,
                pinchToClose: true,
                wheelToZoom: true,
                tapAction: 'toggle-controls',
                doubleTapAction: 'zoom',
                closeTitle: 'Schließen',
                zoomTitle: 'Zoomen',
                arrowPrevTitle: 'Vorheriges Bild',
                arrowNextTitle: 'Nächstes Bild',
                errorMsg: 'Das Bild konnte nicht geladen werden.',
                indexIndicatorSep: ' / '
            });

            lightbox.on('uiRegister', function () {
                var ui = lightbox.pswp.ui;
                ui.registerElement({
                    name: 'caption',
                    order: 9,
                    isButton: false,
                    appendTo: 'root',
                    onInit: function (el, pswp) {
                        pswp.on('change', function () {
                            var link = pswp.currSlide && pswp.currSlide.data.element;
                            var text = link ? (link.getAttribute('data-caption') || '') : '';
                            el.textContent = text;
                            el.hidden = text === '';
                        });
                    }
                });
                if (navigator.share) {
                    ui.registerElement({
                        name: 'share',
                        title: 'Teilen',
                        order: 8,
                        isButton: true,
                        html: SHARE_ICON,
                        onClick: function (event, el, pswp) {
                            navigator.share({
                                title: document.title,
                                url: new URL(pswp.currSlide.data.src, location.href).href
                            }).catch(function () {});
                        }
                    });
                }
            });

            // The back button (Android) closes the lightbox instead of leaving the page
            var closedByBack = false;
            lightbox.on('beforeOpen', function () {
                history.pushState({ galerie: true }, '');
            });
            window.addEventListener('popstate', function () {
                if (lightbox.pswp) {
                    closedByBack = true;
                    lightbox.pswp.close();
                }
            });
            // Marks the lightbox as ready for input once it has zoomed open
            lightbox.on('openingAnimationEnd', function () {
                document.documentElement.setAttribute('data-galerie-lightbox', 'open');
            });
            lightbox.on('destroy', function () {
                document.documentElement.removeAttribute('data-galerie-lightbox');
            });
            lightbox.on('close', function () {
                if (!closedByBack && history.state && history.state.galerie) {
                    history.back();
                }
                closedByBack = false;
            });

            lightbox.init();
        });
    }

    var KEEP = 'pms-galerie-zugang';

    function stored(value) {
        try {
            if (value === null) {
                window.localStorage.removeItem(KEEP);
                return '';
            }
            if (value !== undefined) {
                window.localStorage.setItem(KEEP, value);
            }
            return window.localStorage.getItem(KEEP) || '';
        } catch (e) {
            return '';
        }
    }

    // Members scan the QR code once: the browser keeps the access and
    // asks the server for the cookie again if it is gone.
    function keepAccess() {
        var keep = document.querySelector('[data-galerie-keep]');
        if (keep) {
            stored(keep.getAttribute('data-galerie-keep'));
            keep.addEventListener('submit', function () {
                stored(null);
            });
            return;
        }

        var box = document.querySelector('[data-galerie-restore]');
        if (!box) {
            return;
        }
        if (box.hasAttribute('data-expired')) {
            stored(null);
            return;
        }
        var token = stored();
        if (!token) {
            return;
        }
        // One attempt per tab; a wrong token must never loop
        try {
            if (window.sessionStorage.getItem(KEEP)) {
                return;
            }
            window.sessionStorage.setItem(KEEP, '1');
        } catch (e) {
            return;
        }
        var form = box.querySelector('form');
        if (!form) {
            return;
        }
        var field = document.createElement('input');
        field.type = 'hidden';
        field.name = 'token';
        field.value = token;
        form.appendChild(field);
        form.submit();
    }

    function start() {
        keepAccess();
        // The chosen year in view, even far along the row of years
        var active = document.querySelector('.galerie-years .is-active');
        if (active && active.parentNode.scrollWidth > active.parentNode.clientWidth) {
            active.parentNode.scrollLeft = active.offsetLeft - (active.parentNode.clientWidth - active.offsetWidth) / 2;
        }

        var grids = Array.prototype.slice.call(document.querySelectorAll('[data-galerie]'));
        if (grids.length === 0 || !script) {
            return;
        }
        load('photoswipe.css');
        load('photoswipe.js', function () {
            init(grids);
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
