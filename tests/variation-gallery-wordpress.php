<?php
/**
 * 0.9.2 gallery per variation against a real, DISPOSABLE WordPress + WooCommerce
 * (database wd29woo, home https://woo.example.test):
 *   wp eval-file tests/variation-gallery-wordpress.php
 * Covers: photos imported through Gallery::apply reach the variation data only when the
 * setting is on, in order, without deleted attachments; the variable add-to-cart form
 * carries them; the script is enqueued only on a variable product page with a variation
 * holding 2+ photos and the setting on. Creates and removes its own products and images.
 */
if (DB_NAME !== 'wd29woo' || parse_url(home_url(), PHP_URL_HOST) !== 'woo.example.test') { throw new RuntimeException('Refusing to run outside the disposable test database.'); }
function ok($c, $m) { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } echo "ok - $m\n"; }
use WD29\Bridge\Gallery;
use WD29\Bridge\VariationGallery;
$saved = get_option('wd29_bridge_config');
$created = []; $attachments = [];
require_once ABSPATH . 'wp-admin/includes/image.php';
function fixtureImage(string $name, array &$attachments): int {
    $im = imagecreatetruecolor(800, 1000); imagefill($im, 0, 0, imagecolorallocate($im, random_int(0, 255), 120, 90));
    ob_start(); imagejpeg($im); $bytes = ob_get_clean();
    $upload = wp_upload_bits('wd29-vg-' . $name . '.jpg', null, $bytes);
    if (!empty($upload['error'])) { throw new RuntimeException($upload['error']); }
    $id = wp_insert_attachment(['post_title' => 'Robe ' . $name, 'post_mime_type' => 'image/jpeg', 'post_status' => 'inherit'], $upload['file']);
    wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, $upload['file']));
    update_post_meta($id, '_wp_attachment_image_alt', 'Robe ' . $name);
    return $attachments[] = $id;
}
try {
    $p = new WC_Product_Variable(); $p->set_name('Robe galerie test'); $p->set_status('publish');
    $att = new WC_Product_Attribute(); $att->set_name('Coloris'); $att->set_options(['Rouge', 'Bleu']); $att->set_visible(true); $att->set_variation(true);
    $p->set_attributes([$att]); $p->save(); $pid = $created[] = $p->get_id();
    $vars = [];
    foreach (['Rouge', 'Bleu'] as $colour) {
        $v = new WC_Product_Variation(); $v->set_parent_id($pid); $v->set_attributes(['coloris' => $colour]); $v->set_regular_price('59'); $v->set_status('publish'); $v->save();
        $vars[$colour] = $created[] = $v->get_id();
    }
    WC_Product_Variable::sync($pid);
    $red = [fixtureImage('rouge-1', $attachments), fixtureImage('rouge-2', $attachments), fixtureImage('rouge-3', $attachments)];
    $blue = [fixtureImage('bleu-1', $attachments)];
    // The import path used by WooAdapter::applyProduct for a variation row's images.
    $v = wc_get_product($vars['Rouge']); Gallery::apply($v, $red); $v->save();
    $v = wc_get_product($vars['Bleu']); Gallery::apply($v, $blue); $v->save();
    $product = wc_get_product($pid);

    update_option('wd29_bridge_config', ['mode' => 'live', 'peer' => 'https://ps.example.test/webhook', 'secret' => str_repeat('fixture-', 8)], false);
    $data = $product->get_available_variation(wc_get_product($vars['Rouge']));
    ok(is_array($data) && !array_key_exists('inklura_gallery', $data) && !empty($data['image']['src']), 'setting off: native variation data, no inklura_gallery');

    update_option('wd29_bridge_config', ['variation_gallery' => true] + get_option('wd29_bridge_config'), false);
    $data = $product->get_available_variation(wc_get_product($vars['Rouge']));
    ok(array_column($data['inklura_gallery'] ?? [], 'id') === $red, 'setting on: the variation photos in their imported order');
    $g = $data['inklura_gallery'][1];
    ok(strpos($g['full_src'], 'wd29-vg-rouge-2') !== false && $g['src'] !== '' && $g['thumb_src'] !== '' && $g['srcset'] !== '' && $g['alt'] === 'Robe rouge-2' && $g['full_src_w'] === 800, 'each photo has full, single, thumbnail, srcset and alt');
    ok($data['inklura_gallery'][0]['full_src'] === $data['image']['full_src'], 'first photo is the variation image WooCommerce switches to');

    wp_delete_attachment($red[1], true);
    $data = $product->get_available_variation(wc_get_product($vars['Rouge']));
    ok(array_column($data['inklura_gallery'], 'id') === [$red[0], $red[2]], 'a deleted photo is skipped');

    // The variable add-to-cart form carries the galleries.
    global $post; $post = get_post($pid); setup_postdata($post); $GLOBALS['product'] = $product;
    ob_start(); woocommerce_variable_add_to_cart(); $form = ob_get_clean();
    ok(strpos($form, 'inklura_gallery') !== false && strpos($form, 'wd29-vg-rouge-3') !== false, 'product page form data includes the gallery');
    wp_reset_postdata();

    // Script: only on this product page, setting on, a variation with 2+ photos.
    $file = WP_PLUGIN_DIR . '/woocommerce-prestashop-bridge/woocommerce-prestashop-bridge.php';
    query_posts(['p' => $pid, 'post_type' => 'product']); $GLOBALS['wp_query']->is_singular = true;
    ok(is_product(), 'fixture query is a single product page');
    VariationGallery::enqueue($file);
    ok(wp_script_is(VariationGallery::HANDLE, 'enqueued') && strpos(wp_scripts()->registered[VariationGallery::HANDLE]->src, 'includes/variation-gallery.js') !== false, 'script enqueued on the product page');
    wp_dequeue_script(VariationGallery::HANDLE);
    update_option('wd29_bridge_config', ['variation_gallery' => false] + get_option('wd29_bridge_config'), false);
    VariationGallery::enqueue($file);
    ok(!wp_script_is(VariationGallery::HANDLE, 'enqueued'), 'setting off: script not enqueued');
    update_option('wd29_bridge_config', ['variation_gallery' => true] + get_option('wd29_bridge_config'), false);
    $v = wc_get_product($vars['Rouge']); $v->update_meta_data('_wd29_variant_image_ids', [$red[0]]); $v->save();
    VariationGallery::enqueue($file);
    ok(!wp_script_is(VariationGallery::HANDLE, 'enqueued'), 'no variation with 2+ photos: script not enqueued');
    wp_reset_query();
    echo "PASS: gallery per variation (native WooCommerce)\n";
} finally {
    foreach (array_reverse($created) as $id) { $o = wc_get_product($id); if ($o) { $o->delete(true); } }
    foreach ($attachments as $id) { if (get_post_type($id) === 'attachment') { wp_delete_attachment($id, true); } }
    if ($saved === false) { delete_option('wd29_bridge_config'); } else { update_option('wd29_bridge_config', $saved, false); }
}
