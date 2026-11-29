/**
 * Lightbox of the gallery module (modules/galerie): PhotoSwipe 5, MIT.
 *
 * Built with `npm run vendor:photoswipe` into modules/galerie/public, where
 * the module installer fetches it from - no CDN (see CLAUDE.md).
 * galerie.js loads it only on pages that contain a gallery.
 */

import PhotoSwipeLightbox from 'photoswipe/lightbox';
import PhotoSwipe from 'photoswipe';

window.PhotoSwipeLightbox = PhotoSwipeLightbox;
window.PhotoSwipe = PhotoSwipe;
