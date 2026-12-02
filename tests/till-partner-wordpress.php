<?php
/**
 * 0.9.0 partner till features against a real, DISPOSABLE WordPress + WooCommerce
 * (database wd29woo, home https://woo.example.test). Run with WP-CLI:
 *   wp core install --url=https://woo.example.test ...; wp plugin install woocommerce --activate
 *   wp plugin install dist/woocommerce-prestashop-bridge-<version>.zip --activate
 *   wp eval-file tests/till-partner-wordpress.php
 * Covers: reservation at order (classic and block checkout hooks), no second reduction at
 * payment, release on failed payment (with and without WooCommerce 11's own restore) and on
 * cancellation, local override, audit mode, order details, tracking, pickup, till statuses.
 */
if (DB_NAME !== 'wd29woo' || parse_url(home_url(), PHP_URL_HOST) !== 'woo.example.test') { throw new RuntimeException('Refusing to run outside the disposable test database.'); }
use WD29\Bridge\Engine;
function ok($c, $m) { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } echo "ok - $m\n"; }
add_filter('pre_wp_mail', '__return_true');
$e = wd29_bridge();
$e->install(); foreach (['queue','map'] as $t) { $e->sql('DELETE FROM {b}' . $t); }
update_option('wd29_bridge_config', ['mode' => 'live', 'peer' => 'https://ps.example.test/webhook', 'secret' => str_repeat('fixture-', 8)], false);
delete_option('wd29_bridge_partner');
ok($e->mode() === 'live', 'bridge live (licence grace)');
$p = new WC_Product_Simple(); $p->set_name('Robe test'); $p->set_regular_price('80'); $p->set_manage_stock(true); $p->set_stock_quantity(5); $p->set_status('publish'); $p->save();
$pid = $p->get_id();
$stock = function () use ($pid) { return (int) wc_get_product($pid)->get_stock_quantity(); };
$make = function ($qty, $method = 'bacs') use ($pid) {
    $o = wc_create_order(); $o->add_product(wc_get_product($pid), $qty); $o->set_payment_method($method); $o->set_payment_method_title($method === 'bacs' ? 'Virement bancaire' : 'Carte bancaire');
    $o->set_billing_email('client@example.invalid'); $o->calculate_totals(); $o->set_status('pending'); $o->save(); return $o;
};
$checkout = function ($o) { do_action('woocommerce_checkout_order_processed', $o->get_id(), [], $o); };

// 1. default: at payment, nothing reserved at order creation
$a = $make(1); $checkout($a);
ok($stock() === 5, 'default setting: pending order does not reserve (stock 5)');
ok($e->reserveMode() === 'payment', 'default effective mode is payment');

// 2. partner till says "order"
$e->rememberPartner(['ok' => true, 'software' => 'caisse.bzh', 'accepts' => ['order_details', 'order_handling'], 'settings' => ['reserve_stock' => 'order']]);
ok($e->reserveMode() === 'order', 'partner setting learned from tick answer');
$b = $make(2); $checkout($b);
ok($stock() === 3, 'at order: stock reserved when the order is placed (5 -> 3)');
$b = wc_get_order($b->get_id());
ok((bool) $b->get_meta('_inklura_reserved_at_order'), 'reservation meta written');
$b->payment_complete('TX-1');
ok($stock() === 3, 'payment does not reduce a second time');
$b = wc_get_order($b->get_id());
// 3. failed payment releases
$c = $make(1); $checkout($c); ok($stock() === 2, 'second order reserved (3 -> 2)');
wc_get_order($c->get_id())->update_status('failed');
ok($stock() === 3, 'failed payment releases reserved stock (2 -> 3)');
// older WooCommerce (before 11) has no core restore on "failed": the plugin does it
remove_action('woocommerce_order_status_failed', 'wc_maybe_increase_stock_levels');
$c2 = $make(1); $checkout($c2); ok($stock() === 2, 'order reserved (3 -> 2), core failed-restore removed');
wc_get_order($c2->get_id())->update_status('failed');
ok($stock() === 3, 'plugin releases stock on failed payment when WooCommerce does not (2 -> 3)');
$notes = wc_get_order_notes(['order_id' => $c2->get_id()]);
ok((bool) array_filter($notes, function ($n) { return strpos($n->content, 'released') !== false || strpos($n->content, 'disponible') !== false; }), 'failure note written');
add_action('woocommerce_order_status_failed', 'wc_maybe_increase_stock_levels');
// 4. cancelled releases (WooCommerce core)
$d = $make(1); $checkout($d); ok($stock() === 2, 'third order reserved (3 -> 2)');
wc_get_order($d->get_id())->update_status('cancelled');
ok($stock() === 3, 'cancelled order releases stock (WooCommerce core)');
// 4b. block checkout (Store API) hook
$bk = $make(1); do_action('woocommerce_store_api_checkout_order_processed', $bk); ok($stock() === 2, 'block checkout hook reserves too (3 -> 2)');
wc_get_order($bk->get_id())->update_status('cancelled'); ok($stock() === 3, 'released on cancel');
// 5. local override back to payment
update_option('wd29_bridge_config', ['reserve_stock' => 'payment'] + get_option('wd29_bridge_config'), false);
$f = $make(1); $checkout($f); ok($stock() === 3, 'local "at payment" overrides partner');
update_option('wd29_bridge_config', ['reserve_stock' => 'partner'] + get_option('wd29_bridge_config'), false);
// 6. audit mode never reserves
update_option('wd29_bridge_config', ['mode' => 'audit'] + get_option('wd29_bridge_config'), false);
$g = $make(1); $checkout($g); ok($stock() === 3, 'audit mode does not reserve');
update_option('wd29_bridge_config', ['mode' => 'live'] + get_option('wd29_bridge_config'), false);

// 7. order snapshot details for a partner till
$snap = $e->adapter->order($b->get_id());
ok($snap['payment_method'] === 'bacs' && $snap['payment_method_title'] === 'Virement bancaire', 'snapshot carries payment method and title');
ok($snap['payment_status'] === 'paid' && $snap['date_paid'] !== '', 'snapshot payment status paid with date');
ok($snap['shipping_status'] === 'not_required' || $snap['shipping_status'] === 'to_ship', 'snapshot shipping status present (' . $snap['shipping_status'] . ')');
ok(isset($snap['status_label']) && $snap['status_label'] !== '', 'snapshot status label (' . $snap['status_label'] . ')');
$pend = $e->adapter->order($a->get_id());
ok($pend['payment_status'] === 'awaiting_payment', 'pending order awaiting payment');
// shipping + tracking
$s = $make(1, 'axepta'); $item = new WC_Order_Item_Shipping(); $item->set_method_id('flat_rate'); $item->set_method_title('Colissimo'); $item->set_total('6'); $s->add_item($item); $s->calculate_totals();
$s->update_meta_data('_wc_shipment_tracking_items', [['tracking_provider' => 'colissimo', 'tracking_number' => '6A0001', 'date_shipped' => time()]]); $s->save(); $s->payment_complete('TX-2');
$ss = $e->adapter->order($s->get_id());
ok($ss['fulfilment'] === 'delivery' && $ss['shipping_method'] === 'Colissimo' && $ss['shipping_status'] === 'shipped' && $ss['tracking'][0]['number'] === '6A0001', 'delivery with tracking reads as shipped');
$pk = $make(1); $pi = new WC_Order_Item_Shipping(); $pi->set_method_id('local_pickup'); $pi->set_method_title('Retrait en boutique'); $pk->add_item($pi); $pk->calculate_totals(); $pk->save(); $pk->payment_complete('TX-3');
$ps = $e->adapter->order($pk->get_id());
ok($ps['fulfilment'] === 'pickup' && $ps['shipping_status'] === 'to_ship', 'pickup order to prepare');
// a PrestaShop partner keeps the old snapshot shape
update_option('wd29_bridge_partner', [], false);
$old = $e->adapter->order($b->get_id());
ok(!isset($old['payment_method']) && !isset($old['payment_status']), 'no extra fields without a partner that accepts them');
$e->rememberPartner(['ok' => true, 'software' => 'caisse.bzh', 'accepts' => ['order_details', 'order_handling'], 'settings' => ['reserve_stock' => 'order']]);

// 8. till status events on a native order
$key = $e->identity('order', $pk->get_id());
$apply = new ReflectionMethod(Engine::class, 'apply'); $apply->setAccessible(true);
$send = function ($id, $payload) use ($e, $key, $apply) {
    $e->receive(['source' => 'ps', 'op' => 'events', 'events' => [['id' => $id, 'kind' => 'order', 'key' => $key, 'payload' => $payload]]]);
    $row = $e->sql('SELECT * FROM {b}queue WHERE event_id=? AND direction=\'in\'', [$id])[0]; $apply->invoke($e, $row);
    return $e->sql('SELECT * FROM {b}queue WHERE event_id=? AND direction=\'in\'', [$id])[0];
};
$r = $send(str_repeat('1', 32), ['status' => 'ready', 'at' => gmdate('c'), 'by' => 'Marie']);
ok($r['state'] === 'applied', 'till status "ready" applied (' . $r['state'] . ' ' . $r['error'] . ')');
$o = wc_get_order($pk->get_id());
ok(($o->get_meta('_inklura_till_handling')['status'] ?? '') === 'ready', 'handling meta stored');
ok((bool) array_filter(wc_get_order_notes(['order_id' => $pk->get_id()]), function ($n) { return strpos($n->content, 'prête à retirer (Marie)') !== false; }), 'private note "prête à retirer" written');
ok($o->get_status() === 'processing', 'status unchanged by "ready"');
$r = $send(str_repeat('2', 32), ['status' => 'collected', 'at' => gmdate('c')]);
ok(wc_get_order($pk->get_id())->get_status() === 'processing', 'collected does not complete without permission');
update_option('wd29_bridge_config', ['till_collected_completes' => true] + get_option('wd29_bridge_config'), false);
$r = $send(str_repeat('3', 32), ['status' => 'collected', 'at' => gmdate('c', time() + 5)]);
ok(wc_get_order($pk->get_id())->get_status() === 'completed', 'collected completes the order when allowed');
$cs = $e->adapter->order($pk->get_id());
ok($cs['shipping_status'] === 'picked_up', 'completed pickup reads as picked up');
// 9. health answer
$h = $e->receive(['source' => 'ps', 'op' => 'health']);
ok($h['version'] === WD29_BRIDGE_VERSION && $h['reserve_stock'] === 'order' && $h['diagnostics']['orders'] === true, 'health announces version, setting, order statuses');
echo "ALL INTEGRATION CHECKS PASSED\n";
