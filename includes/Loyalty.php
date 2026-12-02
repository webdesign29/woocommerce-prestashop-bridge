<?php
namespace WD29\Bridge;

require_once __DIR__ . '/I18n.php';

/**
 * Common loyalty with the partner till (caisse.bzh), introduced in 0.9.3.
 * Setting `common_loyalty` in `wd29_bridge_config`, off by default.
 *
 * The till (with the Inklura ledger behind it) holds the points and the vouchers;
 * this module keeps no balance. It only asks the till through the signed link of
 * the extension (Engine::peer), with the customer identity the extension already
 * uses for customers (OrderCustomers::source, "woo:customer:<id>"):
 *
 *   loyalty_account          points, value of a point, palier of the card
 *   loyalty_vouchers         the customer's loyalty vouchers still usable
 *   loyalty_convert          palier of points into a voucher; the request id stays in
 *                            the user's meta until the till answered (no double conversion)
 *   loyalty_voucher_check    a code at the cart: amount available
 *   loyalty_voucher_hold     the voucher held for the order when it is placed; the till
 *                            captures it when the order snapshot says paid, releases it
 *                            when cancelled or failed, and puts a taken amount back when
 *                            the order is cancelled or refunded in full
 *   loyalty_voucher_release  a hold let go by this shop (checkout stopped, voucher removed)
 *
 * Nothing is shown unless the till answers that the common balance is active (its own
 * setting "Fidélité commune avec le site", off by default too). The older mu-plugin
 * companion (inklura-fidelite-commune.php) wins when it is installed: this module then
 * stands aside so nothing is registered twice.
 */
final class Loyalty
{
    public const ENDPOINT = 'ma-fidelite';
    private const ACCOUNT_TTL = 120;
    private const CHECK_TTL = 60;

    /** @var callable|null tests replace the signed link */
    public static $peer = null;
    /** @var callable|null tests replace the customer identity */
    public static $customer = null;
    /** @var array<string,array> answers kept for the current request */
    private static $memo = [];

    public static function enabledIn(array $config): bool
    {
        return !empty($config['common_loyalty']);
    }

    /** The module runs: setting on, link enabled, no mu-plugin companion. */
    public static function active(): bool
    {
        if (class_exists('Inklura_Fidelite_Commune', false) || !function_exists('wd29_bridge')) { return false; }
        $engine = \wd29_bridge();
        return self::enabledIn($engine->config()) && $engine->enabled();
    }

    public static function register(): void
    {
        // the endpoint must exist even before the first request that turns the module on,
        // so the rewrite rules written by a flush keep it
        add_filter('woocommerce_get_query_vars', function ($vars) {
            if (self::active()) { $vars[self::ENDPOINT] = self::ENDPOINT; }
            return $vars;
        });
        add_action('init', function () {
            if (!self::active()) { return; }
            // one flush after the module is turned on (or the plugin updated), never on every request
            if (get_option('wd29_bridge_loyalty_rewrite') !== WD29_BRIDGE_VERSION) {
                add_action('wp_loaded', function () { flush_rewrite_rules(false); update_option('wd29_bridge_loyalty_rewrite', WD29_BRIDGE_VERSION, false); });
            }
        }, 20);
        add_action('wp_loaded', function () {
            if (!self::active()) { return; }
            add_filter('woocommerce_account_menu_items', [self::class, 'menu'], 20);
            add_filter('woocommerce_endpoint_' . self::ENDPOINT . '_title', function () { return I18n::t('My loyalty'); });
            add_action('woocommerce_account_' . self::ENDPOINT . '_endpoint', function () {
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- account_html escapes every dynamic value.
                echo self::account_html((int) get_current_user_id());
            });
            add_action('template_redirect', [self::class, 'handle_post']);
            add_filter('woocommerce_get_shop_coupon_data', [self::class, 'coupon_data'], 10, 2);
            add_action('woocommerce_before_cart', [self::class, 'cart_box']);
            add_action('woocommerce_before_checkout_form', [self::class, 'cart_box'], 5);
            add_action('woocommerce_checkout_order_processed', function ($id, $posted = null, $order = null) {
                self::hold_order($order ?: wc_get_order($id));
            }, 10, 3);
            add_action('woocommerce_store_api_checkout_order_processed', function ($order) {
                try { self::hold_order($order); }
                catch (\Exception $error) {
                    if (class_exists('\\Automattic\\WooCommerce\\StoreApi\\Exceptions\\RouteException')) {
                        throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException('inklura_loyalty_voucher', $error->getMessage(), 400);
                    }
                    throw $error;
                }
            }, 10, 1);
        });
    }

    // ── signed link ─────────────────────────────────────────────────────────

    public static function peer(array $payload): array
    {
        if (self::$peer) { return (self::$peer)($payload); }
        $engine = \wd29_bridge();
        if (!$engine->enabled()) { throw new \RuntimeException('Inklura Sync disabled.'); }
        return $engine->peer($payload, 10);
    }

    public static function customer_key(int $userId): ?string
    {
        if (self::$customer) { return (self::$customer)($userId); }
        if ($userId < 1 || !function_exists('wd29_bridge')) { return null; }
        return OrderCustomers::source(\wd29_bridge(), $userId);
    }

    /** Answer of the till, kept for this request and a short time (transient) when $ttl > 0. */
    private static function ask(array $payload, int $ttl): array
    {
        $id = 'wd29_lyl_' . md5(json_encode($payload));
        if (isset(self::$memo[$id])) { return self::$memo[$id]; }
        if ($ttl > 0 && function_exists('get_transient')) {
            $kept = get_transient($id);
            if (is_array($kept)) { return self::$memo[$id] = $kept; }
        }
        $answer = self::peer($payload);
        if ($ttl > 0 && function_exists('set_transient')) { set_transient($id, $answer, $ttl); }
        return self::$memo[$id] = $answer;
    }

    /** Forget what was kept for a customer (after a conversion or a hold). */
    public static function forget(?string $key): void
    {
        self::$memo = [];
        if (!$key || !function_exists('delete_transient')) { return; }
        foreach ([['op' => 'loyalty_account', 'customer_key' => $key], ['op' => 'loyalty_vouchers', 'customer_key' => $key]] as $payload) {
            delete_transient('wd29_lyl_' . md5(json_encode($payload)));
        }
    }

    // ── pure helpers ────────────────────────────────────────────────────────

    /** A loyalty voucher code of the till: 12 letters and digits, any case or spacing. */
    public static function code($raw): string
    {
        $code = strtoupper((string) preg_replace('/[^0-9A-Za-z]/', '', is_string($raw) ? $raw : ''));
        return preg_match('/^[0-9A-Z]{12}$/D', $code) ? $code : '';
    }

    public static function euros(int $cents): string
    {
        return number_format($cents / 100, 2, ',', ' ') . ' €';
    }

    public static function date($iso): string
    {
        $time = is_string($iso) && $iso !== '' ? strtotime($iso) : false;
        return $time ? gmdate('d/m/Y', $time) : '';
    }

    /** Usable vouchers of an answer, cleaned (the till's answer is data, never markup). */
    public static function vouchers(array $answer): array
    {
        $out = [];
        foreach ((array) ($answer['vouchers'] ?? []) as $v) {
            if (!is_array($v)) { continue; }
            $code = self::code($v['code'] ?? '');
            $vid = is_string($v['vid'] ?? null) && preg_match('/^v_[a-z0-9]{6,40}$/D', $v['vid']) ? $v['vid'] : '';
            $cents = (int) ($v['available_cents'] ?? 0);
            if (!$code || !$vid || $cents <= 0) { continue; }
            $out[$vid] = ['vid' => $vid, 'code' => $code, 'cents' => $cents, 'valid_to' => (string) ($v['valid_to'] ?? '')];
        }
        return array_values($out);
    }

    /** Holds to let go: codes held for this order before and no longer on it. */
    public static function stale(array $before, array $now): array
    {
        return array_values(array_diff(array_map([self::class, 'code'], $before), array_map([self::class, 'code'], $now), ['']));
    }

    // ── account ─────────────────────────────────────────────────────────────

    public static function account(int $userId): ?array
    {
        $key = self::customer_key($userId);
        if (!$key) { return null; }
        $a = self::ask(['op' => 'loyalty_account', 'customer_key' => $key], self::ACCOUNT_TTL);
        return !empty($a['active']) ? $a + ['customer_key' => $key] : ['active' => false];
    }

    public static function customer_vouchers(int $userId, bool $fresh = false): array
    {
        $key = self::customer_key($userId);
        if (!$key) { return []; }
        if ($fresh) { self::forget($key); }
        return self::vouchers(self::ask(['op' => 'loyalty_vouchers', 'customer_key' => $key], self::ACCOUNT_TTL));
    }

    /** The "My loyalty" entry, before "Log out", for a customer the till knows of. */
    public static function menu($items)
    {
        if (!is_array($items) || !is_user_logged_in() || !self::customer_key((int) get_current_user_id())) { return $items; }
        try { $a = self::account((int) get_current_user_id()); } catch (\Throwable $e) { $a = ['active' => true]; }
        if (empty($a['active'])) { return $items; }
        $out = [];
        foreach ($items as $slug => $label) {
            if ($slug === 'customer-logout') { $out[self::ENDPOINT] = I18n::t('My loyalty'); }
            $out[$slug] = $label;
        }
        if (!isset($out[self::ENDPOINT])) { $out[self::ENDPOINT] = I18n::t('My loyalty'); }
        return $out;
    }

    private static function nonce_field(string $action): string
    {
        return function_exists('wp_nonce_field') ? wp_nonce_field($action, '_wd29_loyalty', true, false) : '';
    }

    public static function account_html(int $userId): string
    {
        $html = '<section class="wd29-loyalty">';
        try { $a = self::account($userId); }
        catch (\Throwable $e) { return $html . '<p>' . esc_html(I18n::t('Your loyalty balance is temporarily unavailable. Please try again in a moment.')) . '</p></section>'; }
        if ($a === null) { return $html . '<p>' . esc_html(I18n::t('Your account is not linked to the shop loyalty programme yet.')) . '</p></section>'; }
        if (empty($a['active'])) { return $html . '<p>' . esc_html(I18n::t('The loyalty programme shared with the shop is not active yet.')) . '</p></section>'; }
        $points = max(0, (int) ($a['points'] ?? 0));
        $html .= '<p class="wd29-loyalty-balance"><strong>' . esc_html(sprintf(I18n::t('%s points'), number_format($points, 0, ',', ' '))) . '</strong></p>';
        $html .= '<p>' . esc_html(I18n::t('The same balance in the shop and on this site.')) . '</p>';
        $palier = is_array($a['palier'] ?? null) ? $a['palier'] : null;
        if ($palier && (int) ($palier['points'] ?? 0) > 0) {
            $html .= '<p>' . esc_html(sprintf(I18n::t('%1$d points give a voucher of %2$s, valid for %3$d months.'), (int) $palier['points'], self::euros((int) $palier['cents']), (int) $palier['months'])) . '</p>';
            if ($points >= (int) $palier['points'] && !empty($a['enabled'])) {
                $html .= '<form method="post" class="wd29-loyalty-convert">' . self::nonce_field('wd29_loyalty_convert')
                    . '<button type="submit" class="button" name="wd29_loyalty_convert" value="1">' . esc_html(sprintf(I18n::t('Turn %d points into a voucher'), (int) $palier['points'])) . '</button></form>';
            }
        }
        try { $vouchers = self::customer_vouchers($userId); } catch (\Throwable $e) { $vouchers = null; }
        $html .= '<h3>' . esc_html(I18n::t('My loyalty vouchers')) . '</h3>';
        if ($vouchers === null) {
            $html .= '<p>' . esc_html(I18n::t('Your vouchers are temporarily unavailable.')) . '</p>';
        } elseif (!$vouchers) {
            $html .= '<p>' . esc_html(I18n::t('No voucher available at the moment.')) . '</p>';
        } else {
            $html .= '<table class="shop_table wd29-loyalty-vouchers"><thead><tr><th>' . esc_html(I18n::t('Code')) . '</th><th>' . esc_html(I18n::t('Available')) . '</th><th>' . esc_html(I18n::t('Valid until')) . '</th><th></th></tr></thead><tbody>';
            foreach ($vouchers as $v) {
                $html .= '<tr><td><code>' . esc_html($v['code']) . '</code></td><td>' . esc_html(self::euros($v['cents'])) . '</td><td>' . esc_html(self::date($v['valid_to'])) . '</td><td>'
                    . self::use_form($v['vid']) . '</td></tr>';
            }
            $html .= '</tbody></table><p>' . esc_html(I18n::t('A voucher can be used on this site or in the shop. Online, it applies to the cart; you can also type its code as a coupon.')) . '</p>';
        }
        return $html . '</section>';
    }

    private static function use_form(string $vid): string
    {
        return '<form method="post">' . self::nonce_field('wd29_loyalty_use') . '<button type="submit" class="button" name="wd29_loyalty_use" value="' . esc_attr($vid) . '">' . esc_html(I18n::t('Use in my cart')) . '</button></form>';
    }

    /** The customer's vouchers above the cart and the checkout form, each with "Use". */
    public static function cart_box(): void
    {
        if (!is_user_logged_in() || !function_exists('WC') || !WC()->cart) { return; }
        try {
            $a = self::account((int) get_current_user_id());
            if (empty($a['active'])) { return; }
            $vouchers = self::customer_vouchers((int) get_current_user_id());
        } catch (\Throwable $e) { return; }
        $applied = array_map('strtoupper', (array) WC()->cart->get_applied_coupons());
        $vouchers = array_values(array_filter($vouchers, function ($v) use ($applied) { return !in_array($v['code'], $applied, true); }));
        if (!$vouchers) { return; }
        echo '<div class="woocommerce-info wd29-loyalty-cart"><p>' . esc_html(I18n::t('You have loyalty vouchers:')) . '</p><ul>';
        foreach ($vouchers as $v) {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- use_form escapes its values.
            echo '<li>' . esc_html(sprintf(I18n::t('Voucher of %s'), self::euros($v['cents']))) . ($v['valid_to'] ? esc_html(' (' . sprintf(I18n::t('until %s'), self::date($v['valid_to'])) . ')') : '') . ' ' . self::use_form($v['vid']) . '</li>';
        }
        echo '</ul></div>';
    }

    // ── conversion and "use" ────────────────────────────────────────────────

    private static function request_id(int $userId): string
    {
        $id = (string) get_user_meta($userId, '_wd29_loyalty_pending', true);
        if (!preg_match('/^[A-Za-z0-9]{20}$/D', $id)) {
            $id = substr(bin2hex(random_bytes(16)), 0, 20);
            update_user_meta($userId, '_wd29_loyalty_pending', $id);
        }
        return $id;
    }

    /** Turns the palier into a voucher. Returns ok and a message for the customer. */
    public static function convert(int $userId): array
    {
        $key = self::customer_key($userId);
        if (!$key) { return ['ok' => false, 'message' => I18n::t('Your account is not linked to the shop loyalty programme yet.')]; }
        $rid = self::request_id($userId);
        try {
            $r = self::peer(['op' => 'loyalty_convert', 'customer_key' => $key, 'request_id' => $rid]);
        } catch (\Throwable $e) {
            // the same request id is sent again next time: never two vouchers
            return ['ok' => false, 'message' => I18n::t('Loyalty is temporarily unavailable. Please try again in a moment.')];
        }
        delete_user_meta($userId, '_wd29_loyalty_pending');
        self::forget($key);
        if (!empty($r['refused'])) {
            $why = ['loyalty_insufficient' => I18n::t('You do not have enough points yet.'), 'loyalty_too_small' => I18n::t('You do not have enough points yet.'),
                'not_active' => I18n::t('The loyalty programme shared with the shop is not active yet.'), 'loyalty_off' => I18n::t('The loyalty programme is paused.')];
            return ['ok' => false, 'message' => $why[$r['refused']] ?? I18n::t('The voucher could not be created.')];
        }
        $code = self::code($r['code'] ?? '');
        if (!$code) { return ['ok' => false, 'message' => I18n::t('Unexpected answer. Please try again in a moment.')]; }
        return ['ok' => true, 'code' => $code, 'message' => sprintf(I18n::t('Your voucher of %1$s is ready (code %2$s). You can use it on this site and in the shop.'), self::euros((int) ($r['cents'] ?? 0)), $code)];
    }

    /** The code of one of the customer's vouchers, read fresh from the till. */
    public static function code_of(int $userId, string $vid): string
    {
        foreach (self::customer_vouchers($userId, true) as $v) {
            if ($v['vid'] === $vid) { return $v['code']; }
        }
        return '';
    }

    public static function handle_post(): void
    {
        if (!is_user_logged_in() || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { return; }
        $nonce = (string) ($_POST['_wd29_loyalty'] ?? '');
        $userId = (int) get_current_user_id();
        if (!empty($_POST['wd29_loyalty_convert']) && wp_verify_nonce($nonce, 'wd29_loyalty_convert')) {
            $r = self::convert($userId);
            wc_add_notice($r['message'], $r['ok'] ? 'success' : 'error');
            wp_safe_redirect(wc_get_account_endpoint_url(self::ENDPOINT));
            exit;
        }
        if (!empty($_POST['wd29_loyalty_use']) && wp_verify_nonce($nonce, 'wd29_loyalty_use')) {
            $vid = sanitize_key((string) $_POST['wd29_loyalty_use']);
            try { $code = self::code_of($userId, $vid); } catch (\Throwable $e) { $code = ''; }
            if ($code === '') { wc_add_notice(I18n::t('This voucher is no longer available.'), 'error'); }
            elseif (WC()->cart) { WC()->cart->apply_coupon(strtolower($code)); }
            wp_safe_redirect(wc_get_cart_url());
            exit;
        }
    }

    // ── cart and checkout ───────────────────────────────────────────────────

    /** The order this checkout session is paying again, if any (its own hold is not a use). */
    private static function awaiting_order(): string
    {
        if (!function_exists('WC') || !WC()->session) { return ''; }
        $id = (int) WC()->session->get('order_awaiting_payment');
        return $id > 0 ? 'woo:order:' . $id : '';
    }

    /** A till loyalty voucher typed (or applied) as a coupon becomes a fixed cart amount. */
    public static function coupon_data($data, $raw)
    {
        if ($data) { return $data; } // a real WooCommerce coupon always wins
        $code = self::code($raw);
        if (!$code) { return $data; }
        $payload = ['op' => 'loyalty_voucher_check', 'code' => $code];
        $awaiting = self::awaiting_order();
        if ($awaiting !== '') { $payload['order_key'] = $awaiting; }
        try { $r = self::ask($payload, self::CHECK_TTL); } catch (\Throwable $e) { return $data; }
        $cents = (int) ($r['available_cents'] ?? 0);
        if (empty($r['valid']) || $cents <= 0) { return $data; }
        return ['code' => strtolower($code), 'discount_type' => 'fixed_cart', 'amount' => $cents / 100, 'individual_use' => false,
            'usage_limit' => 0, 'free_shipping' => false, 'description' => I18n::t('Loyalty voucher')];
    }

    /**
     * When the order is placed, each loyalty voucher on it is held for it at the till.
     * Vouchers this order held before and no longer carries are let go. When one cannot be
     * held, those held by this call are let go and the checkout stops with a message.
     */
    public static function hold_order($order): void
    {
        if (!is_object($order) || !method_exists($order, 'get_items')) { return; }
        $orderKey = 'woo:order:' . (int) $order->get_id();
        $wanted = [];
        foreach ($order->get_items('coupon') as $item) {
            $code = self::code($item->get_code());
            if (!$code) { continue; }
            $cents = (int) round(((float) $item->get_discount() + (float) $item->get_discount_tax()) * 100);
            if ($cents > 0) { $wanted[$code] = $cents; }
        }
        $before = method_exists($order, 'get_meta') ? (array) $order->get_meta('_wd29_loyalty_holds') : [];
        foreach (self::stale($before, array_keys($wanted)) as $code) {
            try { self::peer(['op' => 'loyalty_voucher_release', 'code' => $code, 'order_key' => $orderKey]); } catch (\Throwable $e) { /* the till releases it when the order ends */ }
        }
        $held = [];
        foreach ($wanted as $code => $cents) {
            $error = '';
            try {
                $r = self::peer(['op' => 'loyalty_voucher_hold', 'code' => $code, 'order_key' => $orderKey, 'cents' => $cents]);
                if (!empty($r['refused'])) { $error = I18n::t('This loyalty voucher is no longer available for this amount. Remove it from the cart and try again.'); }
            } catch (\Throwable $e) {
                $error = I18n::t('The loyalty voucher cannot be checked at the moment. Please try again in a moment.');
            }
            if ($error !== '') {
                foreach ($held as $done) {
                    try { self::peer(['op' => 'loyalty_voucher_release', 'code' => $done, 'order_key' => $orderKey]); } catch (\Throwable $e) { /* released when the order ends */ }
                }
                self::save_holds($order, []);
                throw new \Exception($error);
            }
            $held[] = $code;
        }
        if ($held || $before) {
            self::save_holds($order, $held);
            if ($held && method_exists($order, 'add_order_note')) {
                $order->add_order_note(sprintf(I18n::t('Loyalty voucher(s) held at the till for this order: %s.'), implode(', ', $held)), 0, false);
            }
        }
        self::$memo = [];
    }

    private static function save_holds($order, array $codes): void
    {
        if (!method_exists($order, 'update_meta_data')) { return; }
        $order->update_meta_data('_wd29_loyalty_holds', array_values($codes));
        $order->save();
    }
}
