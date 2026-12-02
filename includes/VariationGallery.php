<?php
namespace WD29\Bridge;

/**
 * Optional storefront gallery per variation (setting `variation_gallery`, off by default).
 * Gallery::apply stores every imported photo of a variation in `_wd29_variant_image_ids`;
 * WooCommerce only switches the main image. When the setting is on, each variation's data
 * carries `inklura_gallery` and a small script swaps the product gallery slides when a
 * variation is chosen, then restores the original gallery on reset. Read only: nothing is
 * written to products or attachments.
 */
final class VariationGallery
{
    const META = '_wd29_variant_image_ids';
    const HANDLE = 'inklura-sync-variation-gallery';

    public static function register(string $pluginFile): void
    {
        add_filter('woocommerce_available_variation', [self::class, 'data'], 20, 3);
        add_action('wp_enqueue_scripts', static function () use ($pluginFile) { self::enqueue($pluginFile); });
    }

    public static function enabled(): bool
    {
        $config = function_exists('get_option') ? (array) get_option('wd29_bridge_config', []) : [];
        return !empty($config['variation_gallery']);
    }

    /** Attachment ids of a variation in display order: its current image first, then the imported photos. */
    public static function ids($variation): array
    {
        $ids = array_merge([(int) $variation->get_image_id('edit')], array_map('intval', (array) $variation->get_meta(self::META)));
        $ids = array_values(array_unique(array_filter($ids)));
        return array_values(array_filter($ids, static function ($id) { return get_post_type($id) === 'attachment'; }));
    }

    /** woocommerce_available_variation filter: adds `inklura_gallery` (storefront only, setting on). */
    public static function data($data, $product = null, $variation = null)
    {
        if (!is_array($data) || !is_object($variation) || !self::enabled()) { return $data; }
        if (function_exists('is_admin') && is_admin() && !(function_exists('wp_doing_ajax') && wp_doing_ajax())) { return $data; }
        $gallery = [];
        foreach (self::ids($variation) as $id) {
            $props = wc_get_product_attachment_props($id, $variation);
            if (empty($props['full_src']) && empty($props['src'])) { continue; }
            $gallery[] = [
                'id' => $id,
                'src' => (string) ($props['src'] ?? ''),
                'src_w' => (int) ($props['src_w'] ?? 0),
                'src_h' => (int) ($props['src_h'] ?? 0),
                'srcset' => (string) ($props['srcset'] ?? ''),
                'sizes' => (string) ($props['sizes'] ?? ''),
                'full_src' => (string) ($props['full_src'] ?? ''),
                'full_src_w' => (int) ($props['full_src_w'] ?? 0),
                'full_src_h' => (int) ($props['full_src_h'] ?? 0),
                'thumb_src' => (string) (($props['gallery_thumbnail_src'] ?? '') ?: ($props['thumb_src'] ?? '')),
                'alt' => (string) ($props['alt'] ?? ''),
                'title' => (string) ($props['title'] ?? ''),
                'caption' => (string) ($props['caption'] ?? ''),
            ];
        }
        $data['inklura_gallery'] = $gallery;
        return $data;
    }

    /** True when at least one variation of this variable product has two or more photos. */
    public static function worthLoading($product): bool
    {
        if (!is_object($product) || !$product->is_type('variable')) { return false; }
        $children = array_map('intval', (array) $product->get_children());
        if (!$children) { return false; }
        if (function_exists('update_meta_cache')) { update_meta_cache('post', $children); }
        foreach ($children as $id) {
            $ids = array_filter(array_map('intval', (array) get_post_meta($id, self::META, true)));
            if (count(array_unique($ids)) >= 2) { return true; }
        }
        return false;
    }

    public static function enqueue(string $pluginFile): void
    {
        if (!function_exists('is_product') || !is_product() || !self::enabled()) { return; }
        $product = wc_get_product(get_queried_object_id());
        if (!self::worthLoading($product)) { return; }
        wp_enqueue_script(self::HANDLE, plugins_url('includes/variation-gallery.js', $pluginFile), ['jquery'], WD29_BRIDGE_VERSION, true);
    }
}
