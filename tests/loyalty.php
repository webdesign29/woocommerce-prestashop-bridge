<?php
/** 0.9.3 common loyalty with the partner till. Synthetic customers only; no WordPress or network. */
namespace {
define('ABSPATH', __DIR__);
define('WD29_BRIDGE_VERSION', 'test');
$meta = []; $transients = []; $notes = [];
function get_user_meta($id, $k, $single) { global $meta; return $meta[$id][$k] ?? ''; }
function update_user_meta($id, $k, $v) { global $meta; $meta[$id][$k] = $v; }
function delete_user_meta($id, $k) { global $meta; unset($meta[$id][$k]); }
function get_transient($k) { global $transients; return $transients[$k] ?? false; }
function set_transient($k, $v, $ttl) { global $transients; $transients[$k] = $v; }
function delete_transient($k) { global $transients; unset($transients[$k]); }
function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES); }
function esc_attr($s) { return htmlspecialchars((string) $s, ENT_QUOTES); }
function wp_nonce_field() { return '<input type="hidden" name="_wd29_loyalty" value="n">'; }
function is_user_logged_in() { return true; }
function get_current_user_id() { return 7; }
require __DIR__ . '/../includes/Loyalty.php';
use WD29\Bridge\Loyalty;
$checks = 0;
function check($truth, $label) { global $checks; if (!$truth) { throw new RuntimeException($label); } $checks++; }

// the till, as seen through the signed link (src/lib/native-loyalty-web.ts answers)
$calls = []; $down = false; $active = true; $points = 1200; $made = []; $held = []; $released = [];
Loyalty::$customer = function ($id) { return $id === 7 ? 'woo:customer:7' : null; };
Loyalty::$peer = function ($p) use (&$calls, &$down, &$active, &$points, &$made, &$held, &$released) {
    $calls[] = $p;
    if ($down) { throw new RuntimeException('Peer request failed (HTTP 0).'); }
    if (!$active) { return $p['op'] === 'loyalty_account' ? ['ok' => true, 'active' => false] : ['ok' => true, 'refused' => 'not_active']; }
    switch ($p['op']) {
        case 'loyalty_account': return ['ok' => true, 'active' => true, 'enabled' => true, 'known' => true, 'points' => $points, 'palier' => ['points' => 500, 'cents' => 1000, 'months' => 6]];
        case 'loyalty_vouchers':
            $out = [['vid' => 'v_bad<b>', 'code' => 'ABCDABCDABCD', 'available_cents' => 100], ['vid' => 'v_zero00001', 'code' => 'ZZZZ00000000', 'available_cents' => 0]];
            foreach ($made as $rid => $v) { $out[] = ['vid' => $v['vid'], 'code' => $v['code'], 'available_cents' => isset($held[$v['code']]) ? 0 : 1000, 'valid_to' => '2027-06-01']; }
            return ['ok' => true, 'known' => true, 'vouchers' => $out];
        case 'loyalty_convert':
            if (isset($made[$p['request_id']])) { return ['ok' => true, 'replayed' => true] + $made[$p['request_id']]; }
            if ($points < 500) { return ['ok' => true, 'refused' => 'loyalty_insufficient']; }
            $points -= 500; $n = count($made);
            return $made[$p['request_id']] = ['ok' => true, 'vid' => 'v_web00000' . $n, 'code' => 'ABCD' . str_pad((string) $n, 8, '0', STR_PAD_LEFT), 'cents' => 1000, 'valid_to' => '2027-06-01'];
        case 'loyalty_voucher_check':
            $known = ['ABCD00000000' => 1000, 'ABCD00000001' => 1000];
            if (!isset($known[$p['code']])) { return ['ok' => true, 'valid' => false]; }
            $mine = isset($held[$p['code']]) && $held[$p['code']] === ($p['order_key'] ?? '');
            return ['ok' => true, 'valid' => true, 'available_cents' => isset($held[$p['code']]) && !$mine ? 0 : $known[$p['code']]];
        case 'loyalty_voucher_hold':
            if (isset($held[$p['code']]) && $held[$p['code']] !== $p['order_key']) { return ['ok' => true, 'refused' => 'insufficient']; }
            $held[$p['code']] = $p['order_key']; return ['ok' => true, 'held_cents' => $p['cents']];
        case 'loyalty_voucher_release':
            $released[] = $p['code'] . '@' . $p['order_key'];
            if (($held[$p['code']] ?? '') === $p['order_key']) { unset($held[$p['code']]); return ['ok' => true, 'released' => true]; }
            return ['ok' => true, 'released' => false];
    }
    throw new RuntimeException('unexpected');
};
$fresh = function () { global $transients; $transients = []; Loyalty::forget(null); };

// setting
check(!Loyalty::enabledIn([]) && !Loyalty::enabledIn(['common_loyalty' => false]) && Loyalty::enabledIn(['common_loyalty' => true]), 'off by default, on when set');

// account page
$html = Loyalty::account_html(7);
check(strpos($html, '1 200 points') !== false, 'balance shown');
check(strpos($html, 'Turn 500 points into a voucher') !== false, 'conversion offered at the palier');
check(strpos($html, 'No voucher available') !== false, 'no voucher yet');
check(strpos(Loyalty::account_html(8), 'not linked') !== false, 'a customer without a link is told so, no call made for him');
$n = count($calls); Loyalty::account_html(7);
check(count($calls) === $n, 'answers kept a short time: no second call for the same page');
$fresh(); $active = false;
check(strpos(Loyalty::account_html(7), 'not active yet') !== false, 'till not active: nothing but a short sentence');
check(Loyalty::menu(['dashboard' => 'Tableau de bord', 'customer-logout' => 'Déconnexion']) === ['dashboard' => 'Tableau de bord', 'customer-logout' => 'Déconnexion'], 'till not active: no tab');
$fresh(); $active = true;
check(array_keys(Loyalty::menu(['dashboard' => 'Tableau de bord', 'orders' => 'Commandes', 'customer-logout' => 'Déconnexion'])) === ['dashboard', 'orders', 'ma-fidelite', 'customer-logout'], 'tab before log out');
$fresh(); $down = true;
check(strpos(Loyalty::account_html(7), 'temporarily unavailable') !== false, 'till unreachable: the customer is told');
$down = false; $fresh();

// conversion: a lost answer is sent again with the same request id
$down = true;
$r = Loyalty::convert(7);
check(!$r['ok'] && $points === 1200, 'transport error: nothing converted');
$first = $calls[count($calls) - 1]['request_id'];
check(preg_match('/^[A-Za-z0-9]{20}$/', $first) === 1, 'request id kept');
$down = false;
$r = Loyalty::convert(7);
check($r['ok'] && $r['code'] === 'ABCD00000000' && $calls[count($calls) - 1]['request_id'] === $first, 'retry reuses the request id');
check($points === 700 && !isset($meta[7]['_wd29_loyalty_pending']), 'one palier debited, request id forgotten once answered');
$r2 = Loyalty::convert(7);
check($r2['ok'] && $calls[count($calls) - 1]['request_id'] !== $first && $points === 200, 'a new gesture is a new request');
$r3 = Loyalty::convert(7);
check(!$r3['ok'] && strpos($r3['message'], 'enough points') !== false && $points === 200, 'refusal explained, nothing debited');

// vouchers listed (all of the customer's, also those made at the till), cleaned
$html = Loyalty::account_html(7);
check(strpos($html, '200 points') !== false, 'balance refreshed after the conversion');
check(strpos($html, 'ABCD00000000') !== false && strpos($html, 'ABCD00000001') !== false && strpos($html, '01/06/2027') !== false, 'vouchers listed with validity');
check(strpos($html, 'v_bad') === false && strpos($html, 'ZZZZ00000000') === false, 'malformed or empty vouchers left out');
check(strpos($html, 'value="v_web000000"') !== false && strpos($html, 'Use in my cart') !== false, 'each voucher can be used in the cart by its id');
check(Loyalty::code_of(7, 'v_web000001') === 'ABCD00000001' && Loyalty::code_of(7, 'v_other0001') === '' && Loyalty::code_of(8, 'v_web000001') === '', 'use: only the customer\'s own voucher gives its code');

// coupon at the cart
check(Loyalty::code('abcd-0000 0000') === 'ABCD00000000' && Loyalty::code('SUMMER10') === '' && Loyalty::code(['x']) === '', 'code normalised');
$c = Loyalty::coupon_data(false, 'abcd00000000');
check(is_array($c) && $c['amount'] === 10 && $c['discount_type'] === 'fixed_cart' && $c['code'] === 'abcd00000000', 'voucher becomes a fixed cart amount');
check(Loyalty::coupon_data(false, 'ZZZZ00000009') === false, 'unknown voucher: no coupon');
check(Loyalty::coupon_data(['id' => 3], 'abcd00000000') === ['id' => 3], 'a real coupon wins');
check(Loyalty::coupon_data(false, 'SUMMER10') === false, 'other codes untouched, no call');
$n = count($calls); Loyalty::coupon_data(false, 'abcd00000000'); Loyalty::coupon_data(false, 'abcd00000000');
check(count($calls) === $n, 'cart recalculations do not call the till again');

final class SyntheticCouponItem { public $code; public $cents; function __construct($c, $cents = 1000) { $this->code = $c; $this->cents = $cents; } function get_code() { return $this->code; } function get_discount() { return round($this->cents / 120, 2); } function get_discount_tax() { return round($this->cents / 100 - round($this->cents / 120, 2), 2); } }
final class SyntheticOrder {
    public $id; public $codes; public $meta = []; public $notes = []; public $saved = 0;
    function __construct($id, $codes) { $this->id = $id; $this->codes = $codes; }
    function get_id() { return $this->id; }
    function get_items($t) { return array_map(function ($c) { return new SyntheticCouponItem($c); }, $this->codes); }
    function get_meta($k) { return $this->meta[$k] ?? ''; }
    function update_meta_data($k, $v) { $this->meta[$k] = $v; }
    function add_order_note($n) { $this->notes[] = $n; }
    function save() { $this->saved++; }
}
$o = new SyntheticOrder(55, ['abcd00000000', 'summer10']);
Loyalty::hold_order($o);
$last = $calls[count($calls) - 1];
check($last['op'] === 'loyalty_voucher_hold' && $last['order_key'] === 'woo:order:55' && $last['cents'] === 1000, 'voucher held for the order, amount tax included');
check($o->meta['_wd29_loyalty_holds'] === ['ABCD00000000'] && count($o->notes) === 1, 'holds kept on the order, private note');
// the same order placed again (payment retried): same hold, nothing released
Loyalty::hold_order($o);
check($held['ABCD00000000'] === 'woo:order:55' && !$released, 'placing the same order again keeps its hold');
// the session pays this order again: its own hold is not a use
$check = Loyalty::coupon_data(false, 'abcd00000000');
check(is_array($check), 'coupon still valid in the cart while the order holds it (cache)');
// the customer removed the voucher and placed the same order again: the hold is let go
$o->codes = ['summer10'];
Loyalty::hold_order($o);
check($released === ['ABCD00000000@woo:order:55'] && !isset($held['ABCD00000000']) && $o->meta['_wd29_loyalty_holds'] === [], 'a voucher removed from the order is released');
// a voucher held by another order stops the checkout, the first voucher of this one is let go
$held['ABCD00000001'] = 'woo:order:99'; $released = [];
$stopped = '';
try { Loyalty::hold_order(new SyntheticOrder(56, ['abcd00000000', 'abcd00000001'])); } catch (Exception $e) { $stopped = $e->getMessage(); }
check(strpos($stopped, 'no longer available') !== false, 'a voucher used elsewhere stops the checkout');
check($released === ['ABCD00000000@woo:order:56'] && !isset($held['ABCD00000000']), 'what this checkout held is let go');
$down = true; $stopped = false;
try { Loyalty::hold_order(new SyntheticOrder(57, ['abcd00000000'])); } catch (Exception $e) { $stopped = strpos($e->getMessage(), 'cannot be checked') !== false; }
check($stopped, 'till unreachable: the order is not placed with an unchecked voucher');
$down = false;
check(Loyalty::stale(['abcd00000000', 'ABCD00000001'], ['ABCD00000001']) === ['ABCD00000000'] && Loyalty::stale([], ['ABCD00000001']) === [], 'stale holds');
check(Loyalty::euros(123456) === '1 234,56 €' && Loyalty::date('2027-06-01') === '01/06/2027' && Loyalty::date('') === '', 'French amounts and dates');
echo "ok $checks checks\n";
}
