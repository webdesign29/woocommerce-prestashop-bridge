<?php
/**
 * 0.9.2 gallery per variation: the woocommerce_available_variation data filter and the
 * "load the script" decision, with WordPress/WooCommerce stubbed. No WordPress needed:
 *   php tests/variation-gallery.php
 */
namespace {
    $GLOBALS['options'] = [];
    $GLOBALS['attachments'] = [11 => true, 12 => true, 13 => true, 14 => true]; // 99 is gone
    $GLOBALS['postmeta'] = [];
    $GLOBALS['admin'] = false;
    function get_option($name, $default = false) { return $GLOBALS['options'][$name] ?? $default; }
    function get_post_type($id) { return isset($GLOBALS['attachments'][(int) $id]) ? 'attachment' : false; }
    function get_post_meta($id, $key, $single = false) { return $GLOBALS['postmeta'][(int) $id][$key] ?? ''; }
    function is_admin() { return $GLOBALS['admin']; }
    function wp_doing_ajax() { return false; }
    function wc_get_product_attachment_props($id, $product = false) {
        return ['title' => 'Photo ' . $id, 'caption' => '', 'url' => '', 'alt' => 'Robe ' . $id, 'src' => "https://shop.example.test/$id-600.jpg", 'srcset' => "https://shop.example.test/$id-600.jpg 600w", 'sizes' => '(max-width: 600px) 100vw, 600px', 'full_src' => "https://shop.example.test/$id.jpg", 'full_src_w' => 1200, 'full_src_h' => 1600, 'gallery_thumbnail_src' => "https://shop.example.test/$id-100.jpg", 'thumb_src' => "https://shop.example.test/$id-300.jpg", 'src_w' => 600, 'src_h' => 800];
    }
    final class FakeVariation {
        public $id; public $image; public $meta;
        public function __construct($id, $image, $meta) { $this->id = $id; $this->image = $image; $this->meta = $meta; }
        public function get_id() { return $this->id; }
        public function get_image_id($context = 'view') { return $this->image; }
        public function get_meta($key) { return $key === '_wd29_variant_image_ids' ? $this->meta : ''; }
    }
    final class FakeProduct {
        public $type; public $children;
        public function __construct($type, $children) { $this->type = $type; $this->children = $children; }
        public function is_type($t) { return $t === $this->type; }
        public function get_children() { return $this->children; }
    }
    require __DIR__ . '/../includes/VariationGallery.php';
    use WD29\Bridge\VariationGallery;
    $checks = 0;
    function check($ok, $message) { global $checks; $checks++; if (!$ok) { throw new RuntimeException($message); } }

    $parent = new FakeProduct('variable', [101, 102]);
    $variation = new FakeVariation(101, 12, [12, 99, 13, 11, 13]);
    $base = ['variation_id' => 101, 'image' => ['src' => 'x']];

    // Setting absent, then explicitly off: data unchanged.
    check(VariationGallery::data($base, $parent, $variation) === $base, 'Setting absent added data');
    $GLOBALS['options']['wd29_bridge_config'] = ['mode' => 'live', 'variation_gallery' => false];
    check(!array_key_exists('inklura_gallery', VariationGallery::data($base, $parent, $variation)), 'Setting off added inklura_gallery');

    // On: gallery in order, image first, duplicates and missing attachments skipped.
    $GLOBALS['options']['wd29_bridge_config']['variation_gallery'] = true;
    $data = VariationGallery::data($base, $parent, $variation);
    check(isset($data['inklura_gallery']) && $data['image'] === ['src' => 'x'] && $data['variation_id'] === 101, 'Existing variation data changed');
    check(array_column($data['inklura_gallery'], 'id') === [12, 13, 11], 'Gallery order or missing-attachment skip wrong: ' . json_encode(array_column($data['inklura_gallery'], 'id')));
    $first = $data['inklura_gallery'][0];
    check($first['full_src'] === 'https://shop.example.test/12.jpg' && $first['src'] === 'https://shop.example.test/12-600.jpg' && $first['thumb_src'] === 'https://shop.example.test/12-100.jpg', 'Image sources wrong');
    check($first['srcset'] !== '' && $first['sizes'] !== '' && $first['alt'] === 'Robe 12' && $first['full_src_w'] === 1200 && $first['src_h'] === 800, 'srcset/sizes/alt/dimensions missing');

    // Variation image replaced by hand, not in the imported list: shown first, then the photos.
    $data = VariationGallery::data($base, $parent, new FakeVariation(101, 14, [12, 13]));
    check(array_column($data['inklura_gallery'], 'id') === [14, 12, 13], 'Manual variation image not first');
    // No photos at all: empty gallery (the script then leaves the page alone).
    $data = VariationGallery::data($base, $parent, new FakeVariation(101, 0, ''));
    check($data['inklura_gallery'] === [], 'Variation without photos produced a gallery');
    // Admin screens (not AJAX) are never touched.
    $GLOBALS['admin'] = true;
    check(VariationGallery::data($base, $parent, $variation) === $base, 'Admin screen received storefront data');
    $GLOBALS['admin'] = false;
    // Defensive: unexpected filter arguments pass through.
    check(VariationGallery::data(false, $parent, $variation) === false && VariationGallery::data($base, $parent, null) === $base, 'Unexpected arguments not passed through');

    // Script only for variable products with a variation holding 2+ photos.
    $GLOBALS['postmeta'] = [101 => ['_wd29_variant_image_ids' => [12]], 102 => ['_wd29_variant_image_ids' => [13, 13]]];
    check(!VariationGallery::worthLoading($parent), 'Loaded with single-photo variations');
    $GLOBALS['postmeta'][102]['_wd29_variant_image_ids'] = [13, 11];
    check(VariationGallery::worthLoading($parent), 'Not loaded with a two-photo variation');
    check(!VariationGallery::worthLoading(new FakeProduct('simple', [101, 102])) && !VariationGallery::worthLoading(null) && !VariationGallery::worthLoading(new FakeProduct('variable', [])), 'Loaded for a simple or empty product');

    // The storefront script stays defensive and dependency-light.
    $js = file_get_contents(__DIR__ . '/../includes/variation-gallery.js');
    foreach (['found_variation', 'reset_data', 'woocommerce-product-gallery__wrapper', 'wc_product_gallery', 'cloneNode'] as $needle) { check(strpos($js, $needle) !== false, 'Script lost ' . $needle); }
    check(strpos($js, 'innerHTML') === false, 'Script builds markup from strings');

    echo "PASS variation gallery: $checks checks\n";
}
