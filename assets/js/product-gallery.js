/**
 * Tiny product image gallery: click a thumbnail to swap the main image.
 * No dependencies. CSP-safe when loaded as a script src.
 */
(function () {
  'use strict';
  function initGallery(gallery) {
    var main = gallery.querySelector('[data-gallery-main]');
    var thumbs = gallery.querySelectorAll('[data-gallery-thumb]');
    if (!main || !thumbs.length) return;
    thumbs.forEach(function (thumb) {
      thumb.addEventListener('click', function () {
        var src = thumb.getAttribute('data-gallery-src');
        if (!src) return;
        main.setAttribute('src', src);
        thumbs.forEach(function (t) { t.classList.remove('is-active'); });
        thumb.classList.add('is-active');
      });
    });
  }
  function init() {
    document.querySelectorAll('[data-product-gallery]').forEach(initGallery);
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
