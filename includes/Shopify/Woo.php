<?php
namespace WD29\Bridge\Shopify;

/** Native WooCommerce operations. Shopify order mirrors never charge, mail or move stock. */
final class Woo
{
    use Orders;
    public function product(int $id, Repository $repo): array
    {
        $p = wc_get_product($id);
        if (!$p || !in_array($p->get_type(), ['simple','variable'], true)) { throw new Failure('unsupported_native_product'); }
        $variants = [];
        $maps = $repo->sql("SELECT * FROM {s}map WHERE kind='variant' AND parent_id=? ORDER BY remote_id", [$repo->local('product',$id)['remote_id'] ?? '']);
        $expected = $p->is_type('variable') ? array_map('intval',$p->get_children()) : [$id]; $actual = [];
        foreach ($maps as $map) {
            $v = wc_get_product((int)$map['local_id']);
            if (!$v || ($v->is_type('variation') && $v->get_parent_id() !== $id)) { throw new Failure('native_variant_identity_changed'); }
            $actual[] = (int)$v->get_id();
            $attrs = [];
            if ($v->is_type('variation')) {
                $stored = (array)$v->get_meta('_inklura_shopify_options');
                foreach ($stored as $name=>$value) {
                    $native = $v->get_attribute(sanitize_title($name));
                    if ($native !== $value) { throw new Failure('variant_options_need_review'); }
                    $attrs[$name] = $value;
                }
            } else { $attrs = ['Title'=>'Default Title']; }
            $regular = (string)$v->get_regular_price('edit'); $sale = (string)$v->get_sale_price('edit');
            if ($v->get_date_on_sale_from() || $v->get_date_on_sale_to()) { throw new Failure('scheduled_price_needs_review'); }
            $variants[] = ['id'=>$map['remote_id'],'sku'=>(string)$v->get_sku('edit'),'barcode'=>(string)$v->get_global_unique_id('edit'),
                'price'=>Model::money($sale !== '' ? $sale : $regular),'compare_at'=>$sale !== '' ? Model::money($regular) : '', 'attributes'=>$attrs];
        }
        sort($expected); sort($actual);
        if ($actual !== $expected) { throw new Failure('variant_structure_needs_review'); }
        usort($variants, static function ($a,$b) { return strcmp($a['id'],$b['id']); });
        return ['title'=>$p->get_name('edit'),'description'=>$p->get_description('edit'),'status'=>$p->get_status('edit'),'variants'=>$variants];
    }
    public function applyProduct(array $row, Repository $repo, array $config): int
    {
        $data = Model::product($row); $map = $repo->map('product',$row['id']);
        $simple = count($data['variants']) === 1 && $data['variants'][0]['attributes'] === ['Title'=>'Default Title'];
        $id = $map ? (int)$map['local_id'] : $this->recover('product',$row['id']);
        $p = $id ? wc_get_product($id) : ($simple ? new \WC_Product_Simple() : new \WC_Product_Variable());
        if (!$p || $p->get_type() !== ($simple ? 'simple' : 'variable')) { throw new Failure('product_type_needs_review'); }
        // Never remove variants, including a default variant that used to be simple.
        $old = $map ? $repo->sql("SELECT remote_id FROM {s}map WHERE kind='variant' AND parent_id=?", [$row['id']]) : [];
        foreach ($old as $variant) { if (!in_array($variant['remote_id'],array_column($data['variants'],'id'),true)) { throw new Failure('variant_removal_needs_review'); } }
        $p->set_name($data['title']); $p->set_description(wp_kses_post($data['description']));
        if (!$id) { $p->set_status(!empty($config['publish_imports']) && $data['status']==='ACTIVE' ? 'publish' : 'draft'); $p->set_tax_status(!empty($row['variants']['nodes'][0]['taxable'])?'taxable':'none'); }
        elseif ($data['status'] !== 'ACTIVE') { $p->set_status('draft'); }
        $p->update_meta_data('_inklura_shopify_gid',$row['id']);
        if (!$simple) {
            $attrs = [];
            foreach ($row['options'] as $pos=>$option) {
                $attr = new \WC_Product_Attribute(); $attr->set_name($option['name']); $attr->set_options($option['values']); $attr->set_position($pos); $attr->set_visible(true); $attr->set_variation(true); $attrs[] = $attr;
            }
            $p->set_attributes($attrs);
        }
        $p->save(); $repo->bind('product',$row['id'],$p->get_id());
        foreach ($data['variants'] as $index=>$dataVariant) {
            $source = $row['variants']['nodes'][$index]; $vm = $repo->map('variant',$dataVariant['id']);
            $vid = $vm ? (int)$vm['local_id'] : $this->recover($simple ? 'product' : 'product_variation',$dataVariant['id']);
            $v = $simple ? $p : ($vid ? wc_get_product($vid) : new \WC_Product_Variation());
            if (!$v || (!$simple && $vid && $v->get_parent_id() !== $p->get_id())) { throw new Failure('native_variant_identity_changed'); }
            if (!$simple) {
                $v->set_parent_id($p->get_id()); $v->set_status('publish'); $attrs = [];
                foreach ($dataVariant['attributes'] as $name=>$value) { $attrs[sanitize_title($name)] = $value; }
                $v->set_attributes($attrs); $v->update_meta_data('_inklura_shopify_options',$dataVariant['attributes']);
            }
            $v->set_sku($dataVariant['sku']); $v->set_global_unique_id($dataVariant['barcode']);
            if (!$vm) { $v->set_tax_status(!empty($source['taxable'])?'taxable':'none'); }
            $v->set_regular_price($dataVariant['compare_at'] !== '' ? $dataVariant['compare_at'] : $dataVariant['price']);
            $v->set_sale_price($dataVariant['compare_at'] !== '' ? $dataVariant['price'] : '');
            $v->set_price($dataVariant['price']); $v->set_date_on_sale_from(null); $v->set_date_on_sale_to(null);
            if (!$simple) { $v->update_meta_data('_inklura_shopify_gid',$dataVariant['id']); }
            if (!$vm) {
                $quantity = Model::quantity($source); $v->set_manage_stock($quantity !== null);
                if ($quantity !== null) { $v->set_stock_quantity($quantity); }
            }
            $v->save();
            $repo->bind('variant',$dataVariant['id'],$v->get_id(),$row['id'],Client::gid('InventoryItem',$source['inventoryItem']['id']));
            if (!$vm) { $repo->sql("UPDATE {s}map SET quantity=? WHERE kind='variant' AND remote_id=?", [Model::quantity($source),$dataVariant['id']]); }
        }
        if (!$simple) { \WC_Product_Variable::sync($p->get_id()); }
        return $p->get_id();
    }
    private function recover(string $type, string $remote): int
    {
        $ids = get_posts(['post_type'=>$type,'post_status'=>'any','fields'=>'ids','posts_per_page'=>2,'meta_key'=>'_inklura_shopify_gid','meta_value'=>$remote]);
        if (count($ids) > 1) { throw new Failure('native_identity_ambiguous'); }
        return (int)($ids[0] ?? 0);
    }
    public function quantity(int $id): ?int
    {
        $p = wc_get_product($id);
        if (!$p) { throw new Failure('native_product_missing'); }
        if ($p->get_manage_stock('edit') !== true) { return null; }
        if ($p->get_stock_managed_by_id() !== $id) { throw new Failure('shared_stock_owner_needs_review'); }
        global $wpdb;
        return \WD29\Bridge\Protocol::quantity($wpdb->get_var($wpdb->prepare("SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key='_stock'",$id)));
    }
    /** Caller owns transaction; lock the row used by Woo's native stock SQL. */
    public function stock(int $id, int $before, int $target): void
    {
        global $wpdb;
        $wpdb->get_results($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key='_stock' FOR UPDATE",$id));
        if ($this->quantity($id) !== $before) { throw new Failure('native_inventory_compare_conflict'); }
        $result = wc_update_product_stock($id,$target,'set');
        if (is_wp_error($result) || $this->quantity($id) !== $target) { throw new Failure('native_inventory_update_failed'); }
    }
    public function customer(int $id): array
    {
        $user = get_userdata($id);
        if (!$user || array_values((array)$user->roles) !== ['customer']) { throw new Failure('native_customer_identity_changed'); }
        $c = new \WC_Customer($id); $billing = [];
        foreach (array_keys(Model::address(null)) as $field) { $getter = 'get_billing_' . $field; $billing[$field] = (string)$c->$getter('edit'); }
        return ['first_name'=>$c->get_first_name('edit'),'last_name'=>$c->get_last_name('edit'),'email'=>$c->get_email('edit'),'phone'=>$c->get_billing_phone('edit'),'billing'=>$billing];
    }
    public function applyCustomer(array $row, Repository $repo): int
    {
        $data = Model::customer($row); $map = $repo->map('customer',$row['id']);
        $id = $map ? (int)$map['local_id'] : 0;
        if (!$id) {
            $ids = get_users(['meta_key'=>'_inklura_shopify_gid','meta_value'=>$row['id'],'fields'=>'ID','number'=>2]);
            if (count($ids)>1) { throw new Failure('native_identity_ambiguous'); } $id = (int)($ids[0] ?? 0);
        }
        if (!is_email($data['email'])) { throw new Failure('customer_email_unavailable'); }
        $collision = email_exists($data['email']);
        if ($collision && (int)$collision !== $id) { throw new Failure('customer_email_identity_conflict'); }
        if ($id) { $this->customer($id); if (get_user_meta($id,'_inklura_shopify_gid',true) !== $row['id']) { throw new Failure('native_customer_identity_changed'); } }
        $c = $id ? new \WC_Customer($id) : new \WC_Customer();
        if (!$id) { $c->set_username('shopify_' . substr(hash('sha256',$row['id']),0,24)); $c->set_password(wp_generate_password(48,true,true)); $c->set_role('customer'); }
        $c->set_email($data['email']); $c->set_first_name($data['first_name']); $c->set_last_name($data['last_name']);
        if ($row['defaultAddress']!==null) { foreach ($data['billing'] as $field=>$value) { $setter='set_billing_'.$field; $c->$setter($value); } }
        $c->set_billing_email($data['email']); $c->set_billing_phone($data['phone']); $c->update_meta_data('_inklura_shopify_gid',$row['id']); $c->save();
        $repo->bind('customer',$row['id'],$c->get_id()); return $c->get_id();
    }
    public function markCustomer(int $id,string $remote):void
    {
        $this->customer($id);$known=(string)get_user_meta($id,'_inklura_shopify_gid',true);
        if ($known!=='' && $known!==$remote) { throw new Failure('native_customer_identity_changed'); }
        update_user_meta($id,'_inklura_shopify_gid',$remote);
    }
    public function taxable(int $id):bool { $p=wc_get_product($id);if(!$p)throw new Failure('native_product_missing');return $p->get_tax_status('edit')==='taxable'; }
    public function setTaxable(int $id,bool $taxable):void { $p=wc_get_product($id);if(!$p)throw new Failure('native_product_missing');if($p->is_type('variation')){$p=wc_get_product($p->get_parent_id());if(!$p)throw new Failure('native_product_missing');}$p->set_tax_status($taxable?'taxable':'none');$p->save(); }
    public function exportProduct(int $id):array
    {
        $p=wc_get_product($id);
        if (!$p || !$p->is_type('simple') || $p->get_date_on_sale_from() || $p->get_date_on_sale_to()) { throw new Failure('new_product_export_requires_simple_product'); }
        $regular=Model::money((string)$p->get_regular_price('edit'));$sale=(string)$p->get_sale_price('edit');$quantity=$this->quantity($id);
        return ['title'=>$p->get_name('edit'),'descriptionHtml'=>$p->get_description('edit'),'status'=>'DRAFT','native_quantity'=>$quantity,
            'productOptions'=>[['name'=>'Title','values'=>[['name'=>'Default Title']]]],
            'variants'=>[['optionValues'=>[['optionName'=>'Title','name'=>'Default Title']],'price'=>$sale!==''?Model::money($sale):$regular,'compareAtPrice'=>$sale!==''?$regular:null,
                'barcode'=>(string)$p->get_global_unique_id('edit'),'taxable'=>$p->get_tax_status('edit')==='taxable','inventoryItem'=>['sku'=>(string)$p->get_sku('edit'),'tracked'=>$quantity!==null]]]];
    }
}
