/*
 * Inklura Sync: show every photo of the chosen variation in the product gallery
 * (setting "variation_gallery"). Loaded only on variable product pages where a
 * variation has two or more photos. Uses WooCommerce's default gallery markup
 * (.woocommerce-product-gallery > .woocommerce-product-gallery__wrapper >
 * .woocommerce-product-gallery__image); when it is not found, nothing changes and
 * WooCommerce's own main image switch keeps working.
 * jQuery is used only to listen to the variation form events, which WooCommerce
 * triggers through jQuery.
 */
(function ($) {
  'use strict';
  if (!$ || !window.document) return;

  var SLIDE = 'woocommerce-product-gallery__image';

  function galleryOf(form) {
    var product = form.closest('.product');
    var gallery = product ? product.querySelector('.woocommerce-product-gallery') : null;
    if (!gallery) gallery = document.querySelector('.woocommerce-product-gallery');
    return gallery;
  }

  function wrapperOf(gallery) {
    return gallery ? gallery.querySelector('.woocommerce-product-gallery__wrapper') : null;
  }

  function slideFor(image, index) {
    var slide = document.createElement('div');
    slide.className = SLIDE;
    if (image.thumb_src) slide.setAttribute('data-thumb', image.thumb_src);
    slide.setAttribute('data-thumb-alt', image.alt || '');
    var link = document.createElement('a');
    link.href = image.full_src || image.src;
    var img = document.createElement('img');
    img.src = image.src || image.full_src;
    if (image.src_w) img.setAttribute('width', image.src_w);
    if (image.src_h) img.setAttribute('height', image.src_h);
    img.alt = image.alt || '';
    if (image.title) img.title = image.title;
    img.setAttribute('data-caption', image.caption || '');
    img.setAttribute('data-src', image.full_src || image.src);
    img.setAttribute('data-large_image', image.full_src || image.src);
    if (image.full_src_w) img.setAttribute('data-large_image_width', image.full_src_w);
    if (image.full_src_h) img.setAttribute('data-large_image_height', image.full_src_h);
    if (image.srcset) img.setAttribute('srcset', image.srcset);
    if (image.sizes) img.setAttribute('sizes', image.sizes);
    if (index === 0) img.className = 'wp-post-image';
    img.decoding = 'async';
    link.appendChild(img);
    slide.appendChild(link);
    return slide;
  }

  function initGallery(node) {
    var $node = $(node);
    if (typeof $.fn.wc_product_gallery === 'function' && typeof window.wc_single_product_params !== 'undefined') {
      $node.trigger('wc-product-gallery-before-init', [node, window.wc_single_product_params]);
      $node.wc_product_gallery(window.wc_single_product_params);
      $node.trigger('wc-product-gallery-after-init', [node, window.wc_single_product_params]);
    } else {
      node.style.opacity = '1';
    }
  }

  function setup(form) {
    if (form.getAttribute('data-inklura-gallery')) return;
    var gallery = galleryOf(form);
    var wrapper = wrapperOf(gallery);
    if (!wrapper || !wrapper.querySelector('.' + SLIDE)) return;
    form.setAttribute('data-inklura-gallery', '1');
    // Pristine copy, taken before WooCommerce initialises the slider when possible.
    var pristine = gallery.cloneNode(true);
    if (gallery.querySelector('.flex-viewport, .flex-control-nav')) {
      // Already initialised (scripts delayed by an optimiser): rebuild from the real slides.
      var cleanWrapper = wrapperOf(pristine);
      var viewport = pristine.querySelector('.flex-viewport');
      if (viewport && cleanWrapper) viewport.parentNode.replaceChild(cleanWrapper, viewport);
      Array.prototype.forEach.call(pristine.querySelectorAll('.flex-control-nav, .flex-direction-nav, .woocommerce-product-gallery__trigger, .zoomImg'), function (n) { n.parentNode.removeChild(n); });
      if (cleanWrapper) {
        cleanWrapper.removeAttribute('style');
        Array.prototype.forEach.call(cleanWrapper.querySelectorAll('.clone'), function (n) { n.parentNode.removeChild(n); });
        Array.prototype.forEach.call(cleanWrapper.querySelectorAll('.' + SLIDE), function (n) { n.removeAttribute('style'); n.classList.remove('flex-active-slide'); });
      }
    }
    var shown = 'original';

    function replace(next) {
      var current = galleryOf(form);
      if (!current || !current.parentNode) return false;
      $(current).off();
      current.parentNode.replaceChild(next, current);
      initGallery(next);
      return true;
    }

    function restore() {
      if (shown === 'original') return;
      if (replace(pristine.cloneNode(true))) shown = 'original';
    }

    $(form).on('found_variation.inklura', function (event, variation) {
      var images = variation && Array.isArray(variation.inklura_gallery) ? variation.inklura_gallery : [];
      if (images.length < 2) {
        if (shown === 'original') return; // WooCommerce already switched the main image.
        restore();
        if (typeof $.fn.wc_variations_image_update === 'function') $(form).wc_variations_image_update(variation);
        return;
      }
      var key = String(variation.variation_id) + ':' + images.map(function (i) { return i.id; }).join(',');
      if (shown === key) return;
      var next = pristine.cloneNode(true);
      var slides = wrapperOf(next);
      if (!slides) return;
      while (slides.firstChild) slides.removeChild(slides.firstChild);
      images.forEach(function (image, index) { slides.appendChild(slideFor(image, index)); });
      next.setAttribute('data-inklura-variation', String(variation.variation_id));
      if (replace(next)) shown = key;
    });
    $(form).on('reset_data.inklura', restore);
  }

  function scan() {
    Array.prototype.forEach.call(document.querySelectorAll('form.variations_form'), setup);
  }

  // Run at once (footer script) to copy the gallery before the slider starts, and again
  // when the page is ready for forms rendered later (quick views are not handled).
  scan();
  $(scan);
})(window.jQuery);
