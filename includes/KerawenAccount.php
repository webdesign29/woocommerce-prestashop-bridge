<?php
namespace WD29\Bridge;

/** Displays the authoritative ledger without creating a second spendable balance. */
final class KerawenAccount
{
    public static function render(): void
    {
        $e=\wd29_bridge();
        if (empty($e->config()['kerawen_accounts']) || !$e->enabled() || !is_user_logged_in()) { return; }
        $key=OrderCustomers::source($e,(int)get_current_user_id());
        if (!$key) { return; }
        echo '<section class="wd29-kerawen-account"><h2>'.esc_html__('Fidélité et avantages KerAwen','wd29-bridge').'</h2>';
        try {
            $data=$e->peer(['op'=>'commerce_account','customer_key'=>$key]);
            if (($data['authority']??'')!=='kerawen' || ($data['customer_key']??'')!==$key || !is_array($data['rules']??null)) { throw new \RuntimeException('Authoritative account response unavailable.'); }
            echo '<p>'.esc_html__('Informations consultées en temps réel dans KerAwen.','wd29-bridge').'</p>';
            if (isset($data['loyalty']['points']) && is_numeric($data['loyalty']['points'])) {
                echo '<p><strong>'.esc_html__('Points de fidélité :','wd29-bridge').' '.esc_html((string)$data['loyalty']['points']).'</strong></p>';
            }
            $labels=['gift_card'=>__('Carte cadeau','wd29-bridge'),'store_credit'=>__('Avoir','wd29-bridge'),'loyalty_voucher'=>__('Bon de fidélité','wd29-bridge'),'coupon'=>__('Bon de réduction','wd29-bridge')];
            $rows=array_values(array_filter($data['rules'],static function($row){return is_array($row) && !empty($row['available']);}));
            if ($rows) {
                echo '<table class="shop_table"><thead><tr>';
                foreach (['Avantage','Code','Valeur','Valable jusqu’au'] as $label) { echo '<th>'.esc_html($label).'</th>'; }
                echo '</tr></thead><tbody>';
                foreach ($rows as $row) {
                    $label=$labels[$row['kind']??'']??__('Bon de réduction','wd29-bridge');
                    $value=(float)($row['reduction_percent']??0)>0?((string)$row['reduction_percent'].' %'):((string)($row['reduction_amount']??'').' '.(string)($row['currency']??''));
                    echo '<tr><td>'.esc_html($label).'</td><td>'.esc_html((string)($row['code']??'')).'</td><td>'.esc_html($value).'</td><td>'.esc_html((string)($row['date_to']??'')).'</td></tr>';
                }
                echo '</tbody></table><p>'.esc_html__('Les conditions de chaque avantage sont vérifiées lors de son utilisation dans KerAwen.','wd29-bridge').'</p>';
            }
        } catch (\Throwable $error) {
            echo '<p>'.esc_html__('Les informations KerAwen sont temporairement indisponibles. Veuillez réessayer ultérieurement.','wd29-bridge').'</p>';
        }
        echo '</section>';
    }
}
