# Recoverable gallery synchronization

The settings panel provides **Rattacher les images détachées** (Restore detached gallery images before 0.4). Enter a mapped product or variation key from the synchronization journal. Restoration uses the worker lock and a database transaction, saves the recovered associations, and captures the parent product for synchronization. No attachment or image file is deleted.

Option `sync_gallery_removals` defaults to false. The helper never deletes attachments. With removals disabled, incoming images are added and previous images remain. With it enabled, only images tagged with `_wd29_bridge_source` are detached when absent from the incoming image set. Manually uploaded, untagged images remain.

Integrate after importing URLs into attachment IDs:

```php
Gallery::apply($p, $images, !empty($this->config()['sync_gallery_removals']));
$p->save();
```

Use the same call for variations, replacing the direct set_image_id/_wd29_variant_image_ids overwrite. Execute even for an explicitly empty `images` array; omit execution when images field itself is omitted. The variation call uses its own image ID rather than the inherited parent thumbnail.

Detached IDs are retained in `_wd29_gallery_detached`. `Gallery::restore($product)` reattaches still-existing archived attachments; caller saves the product afterward. Reintroducing an image in source also restores the association. This archive does not recover files independently deleted by an administrator. Restore may select a previously detached image as primary; it does not preserve a complete historical ordering.

Private import markers prove an image was imported by the bridge, not that it was created exclusively for one product. The helper detaches only the current product association and never removes the attachment itself or its other usages. Tests create attachment records locally without network downloads.

## Gallery per variation on the product page (0.9.2)

Option `variation_gallery` defaults to false (Settings: "On the product page, show every photo of the chosen variation (gallery per colour)"). When enabled, each variation's storefront data carries `inklura_gallery`: the variation image, then the ids of `_wd29_variant_image_ids` in order, skipping ids that are no longer attachments. `includes/variation-gallery.js` loads only on single product pages of variable products where a variation has two or more photos. Choosing such a variation replaces the slides of the WooCommerce gallery (`.woocommerce-product-gallery__wrapper` > `.woocommerce-product-gallery__image`) and re-initialises WooCommerce's slider, zoom and lightbox; clearing the choice, or choosing a variation with fewer than two photos, restores the product gallery. Themes or page builders that replace this markup are left unchanged and keep WooCommerce's own main image switch. Nothing is written to products or attachments.
