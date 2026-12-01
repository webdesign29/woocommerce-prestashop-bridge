<?php
namespace WD29\Bridge;

/**
 * Partner till (caisse.bzh) features of the WooCommerce side, introduced in 0.9.0.
 *
 * The till takes the place of the PrestaShop partner on the same signed protocol.
 * It announces, in its answer to `tick` and `health`, what it accepts and one
 * setting the web shop must follow:
 *
 *   { software: "caisse.bzh", accepts: ["order_details", "order_handling"],
 *     settings: { reserve_stock: "payment" | "order" } }
 *
 * - order_details: native order snapshots carry the payment method, payment and
 *   shipping statuses, shipping method and tracking. Gated on the partner so a
 *   PrestaShop partner keeps receiving exactly the snapshot shape it knows.
 * - order_handling: the till sends status-only `order` events (preparing, ready,
 *   collected, cancelled) about orders of this shop. They are written as private
 *   order notes and one meta field; they never change money, stock or a status,
 *   unless the merchant explicitly allows "collected" to complete the order.
 * - reserve_stock "order": a pending order created at checkout reduces stock at
 *   once (wc_maybe_reduce_stock_levels), instead of WooCommerce's default "at payment".
 *   A failed payment gives the stock back; WooCommerce already restores stock of
 *   cancelled orders, including unpaid orders cancelled after the hold time.
 *
 * Everything here is pure (no WordPress call) so the regression fixtures can run
 * it; WooAdapter and the plugin bootstrap call these helpers.
 */
final class TillPartner
{
    public const CAPABILITIES = ['order_details', 'order_handling', 'reserve_stock', 'payment_fields'];
    public const HANDLING = ['preparing', 'ready', 'collected', 'cancelled'];
    public const RESERVE = ['payment', 'order'];
    public const LOCAL_RESERVE = ['partner', 'payment', 'order'];
    public const PAYMENT_STATUSES = ['paid', 'awaiting_payment', 'on_hold', 'failed', 'cancelled', 'refunded', 'partially_refunded', 'not_required', 'unknown'];
    public const SHIPPING_STATUSES = ['to_ship', 'ready_for_pickup', 'shipped', 'delivered', 'picked_up', 'cancelled', 'not_required'];
    public const PICKUP_METHODS = ['local_pickup', 'local_pickup_plus', 'pickup_location', 'wc_pickup_store', 'local-pickup'];

    /** The partner profile kept from a tick/health answer, or null when the answer says nothing. */
    public static function profileFromAnswer($answer, int $now): ?array
    {
        if (!is_array($answer)) { return null; }
        $hasSettings = isset($answer['settings']) && is_array($answer['settings']);
        $hasAccepts = isset($answer['accepts']) && is_array($answer['accepts']);
        if (!$hasSettings && !$hasAccepts) { return null; }
        $accepts = [];
        foreach ($hasAccepts ? $answer['accepts'] : [] as $value) {
            if (is_string($value) && preg_match('/^[a-z_]{1,40}$/D', $value) && !in_array($value, $accepts, true)) { $accepts[] = $value; }
            if (count($accepts) >= 20) { break; }
        }
        $settings = [];
        $reserve = $hasSettings ? ($answer['settings']['reserve_stock'] ?? null) : null;
        if (is_string($reserve) && in_array($reserve, self::RESERVE, true)) { $settings['reserve_stock'] = $reserve; }
        $software = is_string($answer['software'] ?? null) ? substr(preg_replace('/[^A-Za-z0-9._ -]/', '', $answer['software']), 0, 40) : '';
        return ['software' => $software, 'accepts' => $accepts, 'settings' => $settings, 'at' => gmdate('c', $now)];
    }

    public static function accepts(array $profile, string $feature): bool
    {
        return in_array($feature, (array) ($profile['accepts'] ?? []), true);
    }

    /** Effective reservation moment: the local choice, or the partner's when the local choice is "partner". */
    public static function reserveMode(array $config, array $profile): string
    {
        $local = $config['reserve_stock'] ?? 'partner';
        if ($local === 'payment' || $local === 'order') { return $local; }
        $partner = $profile['settings']['reserve_stock'] ?? 'payment';
        return in_array($partner, self::RESERVE, true) ? $partner : 'payment';
    }

    /** Reduce stock at order creation? Only a live bridge, a pending checkout order not yet reduced and not a mirror. */
    public static function reserveAtOrder(string $mode, string $bridgeMode, string $status, bool $alreadyReduced, bool $mirror): bool
    {
        return $mode === 'order' && $bridgeMode === 'live' && $status === 'pending' && !$alreadyReduced && !$mirror;
    }

    /** Give the stock back when the payment of an order reserved at creation fails. */
    public static function releaseOnFailure(bool $reservedAtOrder, bool $stockReduced, bool $mirror): bool
    {
        return $reservedAtOrder && $stockReduced && !$mirror;
    }

    /** A status-only event sent by the till about an order of this shop, cleaned; null when the payload is a snapshot. */
    public static function handling(array $payload): ?array
    {
        if (array_key_exists('data', $payload) || !array_key_exists('status', $payload)) { return null; }
        $status = $payload['status'];
        if (!is_string($status) || !in_array($status, self::HANDLING, true)) { throw new \RuntimeException('Unknown till order status.'); }
        $at = is_string($payload['at'] ?? null) ? strtotime($payload['at']) : false;
        if ($at === false) { throw new \RuntimeException('Invalid till status date.'); }
        $by = is_string($payload['by'] ?? null) ? trim(preg_replace('/[\x00-\x1F<>"]+/', '', $payload['by'])) : '';
        if (function_exists('mb_substr')) { $by = mb_substr($by, 0, 40); } else { $by = substr($by, 0, 40); }
        return ['status' => $status, 'at' => gmdate('c', $at), 'by' => $by];
    }

    /** Text of the private order note written for a till status (French: the till's language). */
    public static function handlingNote(array $handling): string
    {
        $labels = ['preparing' => 'en préparation', 'ready' => 'prête à retirer', 'collected' => 'remise au client', 'cancelled' => 'annulée en boutique'];
        $text = 'Caisse : commande ' . ($labels[$handling['status']] ?? $handling['status']);
        if ($handling['by'] !== '') { $text .= ' (' . $handling['by'] . ')'; }
        if ($handling['status'] === 'cancelled') { $text .= '. Le paiement et le stock du site ne sont pas modifiés : à traiter ici si besoin.'; }
        return $text . '.';
    }

    /** Should a "collected" event complete the order? Only when allowed and the order is still being processed. */
    public static function completesOrder(array $handling, bool $allowed, string $status): bool
    {
        return $allowed && $handling['status'] === 'collected' && in_array($status, ['processing', 'on-hold'], true);
    }

    /**
     * Payment status of a native order from plain values.
     * $paid: WooCommerce recorded a payment date. $refunded: total refunded amount.
     */
    public static function paymentStatus(string $status, bool $paid, float $total, float $refunded, bool $needsPayment = true): string
    {
        if ($status === 'refunded' || ($refunded > 0 && $total > 0 && $refunded >= $total - 0.005)) { return 'refunded'; }
        if ($refunded > 0) { return 'partially_refunded'; }
        if ($status === 'cancelled') { return 'cancelled'; }
        if ($status === 'failed') { return 'failed'; }
        if ($paid) { return 'paid'; }
        if (in_array($status, ['processing', 'completed'], true)) { return $total > 0 && $needsPayment ? 'paid' : 'not_required'; }
        if ($status === 'on-hold') { return 'on_hold'; }
        if ($status === 'pending') { return $total > 0 ? 'awaiting_payment' : 'not_required'; }
        return 'unknown';
    }

    /** "pickup", "delivery" or "none" from the order's shipping method ids. */
    public static function fulfilment(array $methodIds, bool $needsShipping): string
    {
        foreach ($methodIds as $id) {
            $base = strtolower(explode(':', (string) $id)[0]);
            if (in_array($base, self::PICKUP_METHODS, true) || strpos($base, 'pickup') !== false || strpos($base, 'retrait') !== false) { return 'pickup'; }
        }
        if ($methodIds) { return 'delivery'; }
        return $needsShipping ? 'delivery' : 'none';
    }

    /** Shipping status from the order status, fulfilment and tracking. */
    public static function shippingStatus(string $status, string $fulfilment, array $tracking): string
    {
        if ($fulfilment === 'none') { return 'not_required'; }
        if (in_array($status, ['cancelled', 'failed', 'refunded'], true)) { return 'cancelled'; }
        $pickup = $fulfilment === 'pickup';
        if (in_array($status, ['delivered', 'wc-delivered'], true)) { return $pickup ? 'picked_up' : 'delivered'; }
        if (in_array($status, ['ready-pickup', 'ready-for-pickup', 'ready_to_pickup', 'prete', 'ready'], true)) { return 'ready_for_pickup'; }
        if ($status === 'completed') { return $pickup ? 'picked_up' : 'shipped'; }
        if (in_array($status, ['shipped', 'wc-shipped', 'expediee', 'partial-shipped'], true) || ($tracking && !$pickup)) { return 'shipped'; }
        return 'to_ship';
    }

    /**
     * Tracking numbers from the meta of common shipment tracking extensions:
     * WooCommerce Shipment Tracking / AfterShip (`_wc_shipment_tracking_items`,
     * `_aftership_tracking_items`) and simple `_tracking_number` fields.
     * At most 5 entries; only provider, number, link and date leave the shop.
     */
    public static function tracking(array $meta): array
    {
        $out = [];
        foreach (['_wc_shipment_tracking_items', '_aftership_tracking_items'] as $field) {
            foreach ((array) ($meta[$field] ?? []) as $item) {
                if (!is_array($item)) { continue; }
                $number = self::clean($item['tracking_number'] ?? '', 60);
                if ($number === '') { continue; }
                $provider = self::clean(($item['custom_tracking_provider'] ?? '') ?: ($item['tracking_provider'] ?? ($item['slug'] ?? '')), 60);
                $url = self::url($item['custom_tracking_link'] ?? ($item['tracking_link'] ?? ''));
                $date = $item['date_shipped'] ?? '';
                $date = is_numeric($date) ? gmdate('c', (int) $date) : (is_string($date) && strtotime($date) !== false ? gmdate('c', strtotime($date)) : '');
                $out[] = ['provider' => $provider, 'number' => $number, 'url' => $url, 'date' => $date];
            }
        }
        $number = self::clean($meta['_tracking_number'] ?? '', 60);
        if ($number !== '') {
            $out[] = ['provider' => self::clean($meta['_tracking_provider'] ?? '', 60), 'number' => $number, 'url' => self::url($meta['_tracking_url'] ?? ''), 'date' => ''];
        }
        $unique = [];
        foreach ($out as $row) { $id = $row["provider"] . "|" . $row["number"]; if (!isset($unique[$id])) { $unique[$id] = $row; } }
        return array_slice(array_values($unique), 0, 5);
    }

    /** The optional order fields (all strings or arrays) sent to a partner that accepts order_details. */
    public static function orderDetails(array $o): array
    {
        $status = (string) ($o['status'] ?? '');
        $fulfilment = self::fulfilment((array) ($o['shipping_method_ids'] ?? []), (bool) ($o['needs_shipping'] ?? true));
        $tracking = self::tracking((array) ($o['meta'] ?? []));
        $paidAt = (string) ($o['date_paid'] ?? '');
        return [
            'status_label' => self::clean($o['status_label'] ?? $status, 100),
            'payment_method' => self::clean($o['payment_method'] ?? '', 60),
            'payment_method_title' => self::clean($o['payment_method_title'] ?? '', 100),
            'date_paid' => $paidAt,
            'payment_status' => self::paymentStatus($status, $paidAt !== '', (float) ($o['total'] ?? 0), (float) ($o['refunded'] ?? 0), (bool) ($o['needs_payment'] ?? true)),
            'fulfilment' => $fulfilment,
            'shipping_method' => self::clean($o['shipping_method'] ?? '', 100),
            'shipping_status' => self::shippingStatus($status, $fulfilment, $tracking),
            'tracking' => $tracking,
            'date_completed' => (string) ($o['date_completed'] ?? ''),
        ];
    }

    private static function clean($value, int $max): string
    {
        if (!is_scalar($value)) { return ''; }
        $text = trim(preg_replace('/[\x00-\x1F]+/', ' ', (string) $value));
        return function_exists('mb_substr') ? mb_substr($text, 0, $max) : substr($text, 0, $max);
    }

    private static function url($value): string
    {
        if (!is_string($value) || strlen($value) > 500) { return ''; }
        $value = trim($value);
        return preg_match('#^https://[^\s"<>]+$#iD', $value) ? $value : '';
    }
}
