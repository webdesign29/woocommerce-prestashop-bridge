<?php
/**
 * Received attributes named like a store's shared attribute (Products > Attributes, the
 * ones the shop filters use) stay on that shared attribute, against a real, DISPOSABLE
 * WordPress + WooCommerce (database wd29woo, home https://woo.example.test):
 *   wp eval-file tests/shared-attributes-wordpress.php
 * Covers: an existing variable product on pa_couleur / pa_taille-vetement that receives a
 * new colour (new term created, variation on the term slug), the export reads back the same
 * labels and values, a second identical apply changes nothing, a label with no shared
 * attribute stays on the product, and the shared_attributes=false setting.
 */
if (DB_NAME !== 'wd29woo' || parse_url(home_url(), PHP_URL_HOST) !== 'woo.example.test') { throw new RuntimeException('Refusing to run outside the disposable test database.'); }
function ok($c, $m) { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } echo "ok - $m\n"; }
$e = wd29_bridge(); $a = $e->adapter;
$e->install(); foreach (['queue','map'] as $t) { $e->sql('DELETE FROM {b}' . $t); }
update_option('wd29_bridge_config', ['mode' => 'live', 'peer' => 'https://ps.example.test/webhook', 'secret' => str_repeat('fixture-', 8)], false);

function sharedTax(string $label, string $slug, array $terms): string {
    $tax = wc_attribute_taxonomy_name($slug);
    if (!wc_attribute_taxonomy_id_by_name($tax)) { wc_create_attribute(['name' => $label, 'slug' => $slug, 'type' => 'select', 'order_by' => 'menu_order']); }
    // what WooCommerce registers at init for a store's attributes (a fixture created now misses it)
    register_taxonomy($tax, ['product'], ['hierarchical' => false, 'show_ui' => false, 'query_var' => true, 'rewrite' => false]);
    global $wc_product_attributes; $wc_product_attributes[$tax] = (object) ['attribute_name' => $slug, 'attribute_label' => $label];
    delete_transient('wc_attribute_taxonomies'); WC_Cache_Helper::invalidate_cache_group('woocommerce-attributes'); wp_cache_flush();
    foreach ($terms as $t) { if (!term_exists($t, $tax)) { wp_insert_term($t, $tax); } }
    return $tax;
}
$colour = sharedTax('Couleur', 'couleur', ['Bleu']);
$size = sharedTax('Taille Vêtement', 'taille-vetement', ['0', '1']);
ok(taxonomy_exists($colour) && taxonomy_exists($size), 'shared attributes exist');

// a variable product as the client's site has them: colour (not a variation axis) and size
$p = new WC_Product_Variable(); $p->set_name('Chemise test'); $p->set_status('publish');
$ca = new WC_Product_Attribute(); $ca->set_id(wc_attribute_taxonomy_id_by_name($colour)); $ca->set_name($colour); $ca->set_options([get_term_by('name', 'Bleu', $colour)->term_id]); $ca->set_visible(true); $ca->set_variation(false);
$sa = new WC_Product_Attribute(); $sa->set_id(wc_attribute_taxonomy_id_by_name($size)); $sa->set_name($size); $sa->set_options([get_term_by('name', '0', $size)->term_id, get_term_by('name', '1', $size)->term_id]); $sa->set_visible(true); $sa->set_variation(true);
$p->set_attributes([$ca, $sa]); $p->save(); $pid = $p->get_id();
foreach (['0', '1'] as $s) {
    $v = new WC_Product_Variation(); $v->set_parent_id($pid); $v->set_attributes([$size => get_term_by('name', $s, $size)->slug]); $v->set_regular_price('125'); $v->set_manage_stock(true); $v->set_stock_quantity(2); $v->set_status('publish'); $v->save();
}
WC_Product_Variable::sync($pid);
$e->capture('product', $pid);
$key = $e->identity('product', $pid);
ok(strpos($key, 'woo:product:') === 0, 'product has its Woo identity');

$data = $a->product($pid);
ok(array_column($data['attributes'], 'name') === ['Couleur', 'Taille Vêtement'], 'export reads shared attributes by label');

// what the caisse sends: colour becomes the first axis, a new colour Rose with size 0
$data['attributes'] = [['name' => 'Couleur', 'options' => ['Bleu', 'Rose'], 'variation' => true], ['name' => 'Taille Vêtement', 'options' => ['0', '1'], 'variation' => true], ['name' => 'Matière', 'options' => ['Coton'], 'variation' => false]];
foreach ($data['variants'] as &$row) { $row['attributes'] = ['Couleur' => 'Bleu'] + $row['attributes']; } unset($row);
$new = $data['variants'][0]; $new['key'] = 'ps:variant:9100000001'; $new['sku'] = ''; $new['attributes'] = ['Couleur' => 'Rose', 'Taille Vêtement' => '0']; unset($new['images']);
$data['variants'][] = $new;
$data['inventory'][] = ['key' => 'ps:variant:9100000001', 'quantity' => 3, 'status' => 'instock', 'backorders' => false];
$e->catalogApplying = true;
$a->applyProduct($data, $e->mapping($key));
$e->catalogApplying = false;

$p = wc_get_product($pid); $attrs = $p->get_attributes();
ok(isset($attrs[$colour]) && $attrs[$colour]->is_taxonomy() && $attrs[$colour]->get_variation(), 'Couleur stays on the shared attribute, now a variation axis');
ok(isset($attrs[$size]) && $attrs[$size]->is_taxonomy(), 'Taille Vêtement stays on the shared attribute');
ok(isset($attrs['matiere']) && !$attrs['matiere']->is_taxonomy(), 'an attribute with no shared one stays on the product');
ok((bool) get_term_by('name', 'Rose', $colour), 'the new colour is a term of the shared attribute');
ok(has_term('rose', $colour, $pid) && has_term('bleu', $colour, $pid), 'the product is in the shop filter for both colours');
$rose = null;
foreach ($p->get_children() as $vid) { $v = wc_get_product($vid); if ($v->get_attribute($colour) === 'Rose') { $rose = $v; } }
ok($rose && $rose->get_attributes()[$colour] === 'rose' && $rose->get_attributes()[$size] === get_term_by('name', '0', $size)->slug, 'the new variation uses the term slugs');
ok(count($p->get_children()) === 3, 'three variations');
$found = wc_get_products(['limit' => -1, 'return' => 'ids', 'tax_query' => [['taxonomy' => $colour, 'field' => 'slug', 'terms' => ['rose']]]]);
ok(in_array($pid, $found, true), 'a shop filter on Rose finds the product');

$back = $a->product($pid);
ok(array_column($back['attributes'], 'name') === ['Couleur', 'Taille Vêtement', 'Matière'], 'export gives the same labels back');
$roseRow = array_values(array_filter($back['variants'], function ($r) { return ($r['attributes']['Couleur'] ?? '') === 'Rose'; }))[0] ?? null;
ok($roseRow && $roseRow['attributes'] === ['Couleur' => 'Rose', 'Taille Vêtement' => '0'], 'export gives the same variation values back');

// the same snapshot again: nothing changes
$before = \WD29\Bridge\Engine::catalogHash($back);
$e->catalogApplying = true; $a->applyProduct($back, $e->mapping($key)); $e->catalogApplying = false;
ok(\WD29\Bridge\Engine::catalogHash($a->product($pid)) === $before, 'a second identical apply changes nothing');
ok(count(get_terms(['taxonomy' => $colour, 'hide_empty' => false])) === 2, 'no duplicate term');

// opt out: received attributes stay on the product
update_option('wd29_bridge_config', ['mode' => 'live', 'peer' => 'https://ps.example.test/webhook', 'secret' => str_repeat('fixture-', 8), 'shared_attributes' => false], false);
$p2 = new WC_Product_Simple(); $p2->set_name('Bague test'); $p2->set_regular_price('10'); $p2->save(); $e->capture('product', $p2->get_id());
$k2 = $e->identity('product', $p2->get_id()); $d2 = $a->product($p2->get_id());
$d2['attributes'] = [['name' => 'Couleur', 'options' => ['Or'], 'variation' => false]];
$e->catalogApplying = true; $a->applyProduct($d2, $e->mapping($k2)); $e->catalogApplying = false;
$attrs2 = wc_get_product($p2->get_id())->get_attributes();
ok(isset($attrs2['couleur']) && !$attrs2['couleur']->is_taxonomy() && !get_term_by('name', 'Or', $colour), 'shared_attributes=false keeps them on the product');

wp_delete_post($p2->get_id(), true);
foreach (wc_get_product($pid)->get_children() as $vid) { wp_delete_post($vid, true); }
wp_delete_post($pid, true);
echo "PASS: shared attributes kept on received products\n";
