<?php
/**
 * 0.9.3 common loyalty module against a real, DISPOSABLE WordPress + WooCommerce
 * (database wd29woo, home https://woo.example.test). The till is a fake behind
 * Loyalty::$peer: no network call. Run with WP-CLI, setting first:
 *   wp option update WPLANG fr_FR
 *   wp eval 'update_option("wd29_bridge_config", ["mode"=>"live","peer"=>"https://till.example.test/api/sync","secret"=>str_repeat("fixture-",8),"common_loyalty"=>true], false);'
 *   wp eval-file tests/loyalty-wordpress.php
 * and, after `wp eval 'update_option("wd29_bridge_config", ["common_loyalty"=>false] + get_option("wd29_bridge_config"), false);'`:
 *   wp eval-file tests/loyalty-wordpress.php off
 */
if (DB_NAME !== 'wd29woo' || parse_url(home_url(), PHP_URL_HOST) !== 'woo.example.test') { throw new RuntimeException('Refusing to run outside the disposable test database.'); }
use WD29\Bridge\Loyalty;
function ok($c, $m) { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } echo "ok - $m\n"; }
add_filter('pre_wp_mail', '__return_true');

if (($args[0] ?? '') === 'off') {
    ok(!Loyalty::active(), 'setting off: module inactive');
    ok(!has_filter('woocommerce_get_shop_coupon_data', [Loyalty::class, 'coupon_data']) && !has_filter('woocommerce_account_menu_items', [Loyalty::class, 'menu']), 'setting off: no hook on the cart or the account');
    ok(!isset(WC()->query->get_query_vars()['ma-fidelite']), 'setting off: no account endpoint');
    return;
}

ok(Loyalty::active(), 'setting on, link live: module active');
ok(has_filter('woocommerce_get_shop_coupon_data', [Loyalty::class, 'coupon_data']) !== false && has_filter('woocommerce_account_menu_items', [Loyalty::class, 'menu']) !== false, 'hooks registered');
ok(isset(WC()->query->get_query_vars()['ma-fidelite']), 'account endpoint declared to WooCommerce');
flush_rewrite_rules(false);
ok((bool) array_filter(array_keys((array) get_option('rewrite_rules')), function ($r) { return strpos($r, 'ma-fidelite') !== false; }), 'rewrite rule for /mon-compte/ma-fidelite/');

// the till (native-loyalty-web.ts answers)
$calls = []; $held = []; $points = 700;
Loyalty::$peer = function ($p) use (&$calls, &$held, &$points) {
    $calls[] = $p;
    switch ($p['op']) {
        case 'loyalty_account': return ['ok' => true, 'active' => true, 'enabled' => true, 'known' => true, 'points' => $points, 'palier' => ['points' => 500, 'cents' => 1000, 'months' => 6]];
        case 'loyalty_vouchers': return ['ok' => true, 'known' => true, 'vouchers' => [['vid' => 'v_till000001', 'code' => 'K7M2Q9X4H1PZ', 'available_cents' => isset($held['K7M2Q9X4H1PZ']) ? 0 : 1000, 'valid_to' => '2027-06-01']]];
        case 'loyalty_convert': $points -= 500; return ['ok' => true, 'vid' => 'v_web0000001', 'code' => 'ABCD00000000', 'cents' => 1000, 'valid_to' => '2027-06-01'];
        case 'loyalty_voucher_check': return $p['code'] === 'K7M2Q9X4H1PZ' ? ['ok' => true, 'valid' => true, 'available_cents' => 1000] : ['ok' => true, 'valid' => false];
        case 'loyalty_voucher_hold':
            if (isset($held[$p['code']]) && $held[$p['code']] !== $p['order_key']) { return ['ok' => true, 'refused' => 'insufficient']; }
            $held[$p['code']] = $p['order_key']; return ['ok' => true, 'held_cents' => $p['cents']];
        case 'loyalty_voucher_release': unset($held[$p['code']]); return ['ok' => true, 'released' => true];
    }
    throw new RuntimeException('unexpected ' . $p['op']);
};

// a customer of the shop, signed in
$email = 'loyalty-' . wp_generate_password(6, false) . '@example.invalid';
$uid = wc_create_new_customer($email, '', wp_generate_password());
ok(is_int($uid), 'synthetic customer');
wp_set_current_user($uid);
switch_to_locale('fr_FR');
$menu = wc_get_account_menu_items();
ok(($menu['ma-fidelite'] ?? '') === 'Ma fidélité', 'tab « Ma fidélité » in the account menu (French)');
$keys = array_keys($menu);
ok(array_search('ma-fidelite', $keys, true) === array_search('customer-logout', $keys, true) - 1, 'tab just before « Se déconnecter »');
ob_start(); do_action('woocommerce_account_ma-fidelite_endpoint'); $page = ob_get_clean();
ok(strpos($page, '700 points') !== false && strpos($page, 'Le même solde en boutique et sur ce site.') !== false, 'balance shown in French');
ok(strpos($page, 'Transformer 500 points en bon') !== false, 'conversion offered');
ok(strpos($page, 'K7M2Q9X4H1PZ') !== false && strpos($page, '10,00 €') !== false && strpos($page, '01/06/2027') !== false && strpos($page, 'Utiliser dans mon panier') !== false, 'voucher listed with amount, date and « Utiliser »');
ok(end($calls)['customer_key'] === 'woo:customer:' . $uid, 'customer identity of the extension sent to the till');
$r = Loyalty::convert($uid);
ok($r['ok'] && strpos($r['message'], 'Votre bon de 10,00 € est prêt') !== false && $points === 200, 'conversion, message in French');

// cart: the voucher becomes a fixed amount
update_option('woocommerce_calc_taxes', 'no');
$p = new WC_Product_Simple(); $p->set_name('Robe fidélité'); $p->set_regular_price('60'); $p->set_status('publish'); $p->save();
wc_load_cart();
WC()->cart->empty_cart();
WC()->cart->add_to_cart($p->get_id(), 1);
ok(WC()->cart->apply_coupon('k7m2q9x4h1pz'), 'loyalty voucher accepted as a coupon');
WC()->cart->calculate_totals();
ok(abs((float) WC()->cart->get_discount_total() - 10.0) < 0.001 && abs((float) WC()->cart->get_total('edit') - 50.0) < 0.001, 'cart: 60 € less 10 € = 50 €');
ob_start(); Loyalty::cart_box(); $box = ob_get_clean();
ok($box === '', 'a voucher already applied is not offered again above the cart');
ok(!WC()->cart->apply_coupon('zzzz00000009'), 'an unknown code is refused');
wc_clear_notices();

// checkout: the voucher is held for the order
$order = wc_create_order(['customer_id' => $uid]);
$order->add_product($p, 1);
$order->apply_coupon('k7m2q9x4h1pz');
$order->set_billing_email($email); $order->calculate_totals(); $order->save();
do_action('woocommerce_checkout_order_processed', $order->get_id(), [], $order);
$order = wc_get_order($order->get_id());
$hold = array_values(array_filter($calls, function ($c) { return $c['op'] === 'loyalty_voucher_hold'; }));
ok(count($hold) === 1 && $hold[0]['order_key'] === 'woo:order:' . $order->get_id() && $hold[0]['cents'] === 1000, 'voucher held at the till for this order, 10 €');
ok($order->get_meta('_wd29_loyalty_holds') === ['K7M2Q9X4H1PZ'], 'hold kept on the order');
ok((bool) array_filter(wc_get_order_notes(['order_id' => $order->get_id()]), function ($n) { return strpos($n->content, 'K7M2Q9X4H1PZ') !== false; }), 'private order note');

// the same voucher on another order: refused, the Store API gets a clean error
$other = wc_create_order(); $other->add_product($p, 1); $other->apply_coupon('k7m2q9x4h1pz'); $other->calculate_totals(); $other->save();
$classic = '';
try { do_action('woocommerce_checkout_order_processed', $other->get_id(), [], $other); } catch (Exception $e) { $classic = $e->getMessage(); }
ok(strpos($classic, 'n’est plus disponible pour ce montant') !== false, 'classic checkout stopped, French message');
$store = null;
try { do_action('woocommerce_store_api_checkout_order_processed', $other); } catch (Throwable $e) { $store = $e; }
ok($store instanceof \Automattic\WooCommerce\StoreApi\Exceptions\RouteException && $store->getErrorCode() === 'inklura_loyalty_voucher', 'block checkout stopped with a Store API error');

// the customer removes the voucher and places the first order again: hold released
foreach ($order->get_coupon_codes() as $c) { $order->remove_coupon($c); }
$order->calculate_totals(); $order->save();
do_action('woocommerce_checkout_order_processed', $order->get_id(), [], $order);
ok(end($calls)['op'] === 'loyalty_voucher_release' && !isset($held['K7M2Q9X4H1PZ']) && wc_get_order($order->get_id())->get_meta('_wd29_loyalty_holds') === [], 'voucher removed from the order: hold released');

// cleanup of the synthetic records
foreach ([$order, $other] as $o) { $o->delete(true); }
$p->delete(true);
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user($uid);
echo "done\n";
