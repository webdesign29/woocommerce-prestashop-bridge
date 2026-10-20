<?php
namespace WD29\Bridge\Shopify;

/** Creation uses Shopify unique custom IDs, never SKU/email matching or blind create retries. */
trait Exports
{
    private function definition(string $owner): void
    {
        $value=$this->api->query('query InkluraDefinition($owner:MetafieldOwnerType!) { metafieldDefinitions(first:2,ownerType:$owner,namespace:"$app:inklura_sync",key:"source_id") { nodes { id type { name } } } }',['owner'=>$owner]);
        $nodes=$value['metafieldDefinitions']['nodes'] ?? [];
        if ($nodes) { if (count($nodes)!==1 || $nodes[0]['type']['name']!=='id') { throw new Failure('custom_id_definition_needs_review'); } return; }
        $this->api->mutation('metafieldDefinitionCreate','mutation InkluraDefinitionCreate($definition:MetafieldDefinitionInput!) { metafieldDefinitionCreate(definition:$definition) { createdDefinition { id } userErrors { code field message } } }',
            ['definition'=>['name'=>'Inklura source identity','namespace'=>'$app:inklura_sync','key'=>'source_id','type'=>'id','ownerType'=>$owner]]);
    }
    private function customId(string $kind,int $id): array
    {
        $uuid=(string)($this->config['source_uuid'] ?? '');
        if (!preg_match('/^[a-f0-9]{32}$/D',$uuid)) { throw new Failure('source_identity_not_configured'); }
        return ['namespace'=>'$app:inklura_sync','key'=>'source_id','value'=>$uuid.':'.$kind.':'.$id];
    }
    private function export(string $kind,int $id,array $job): void
    {
        if ($kind==='customer' && (empty($this->config['customers']) || ($this->config['customer_direction'] ?? '')!=='both')) { throw new Failure('customer_export_not_enabled'); }
        if ($kind==='product' && ($this->config['catalog_direction'] ?? '')!=='both') { throw new Failure('product_export_not_enabled'); }
        if ($known=$this->repo->local($kind,$id)) { $this->repo->enqueue($kind,$known['remote_id']); return; }
        $data=$kind==='product'?$this->native->exportProduct($id):$this->native->customer($id);
        if (($this->config['mode'] ?? '')!=='live') { return; }
        $intent=!empty($job['intent'])?json_decode($job['intent'],true,64,JSON_THROW_ON_ERROR):[];
        $hash=Model::hash($data);
        if (isset($intent['export_hash']) && $intent['export_hash']!==$hash) { throw new Failure('native_export_changed_needs_review'); }
        $this->repo->intent($job,['export_hash'=>$hash]);
        $this->definition(strtoupper($kind)); $identifier=['customId'=>$this->customId($kind,$id)];
        if ($kind==='customer') {
            $result=$this->api->query('query InkluraCustomerLookup($identifier:CustomerIdentifierInput!) { customerByIdentifier(identifier:$identifier) { '.Model::CUSTOMER_FIELDS.' } }',['identifier'=>$identifier]);
            $row=$result['customerByIdentifier'] ?? null;
            if (!$row) {
                $created=$this->api->mutation('customerSet','mutation InkluraCustomerCreate($identifier:CustomerSetIdentifiers!,$input:CustomerSetInput!) { customerSet(identifier:$identifier,input:$input) { customer { '.Model::CUSTOMER_FIELDS.' } userErrors { code field message } } }',
                    ['identifier'=>$identifier,'input'=>['firstName'=>$data['first_name'],'lastName'=>$data['last_name'],'email'=>$data['email'],'phone'=>$data['phone']!==''?$data['phone']:null]]);
                $row=$created['customer'] ?? null;
            }
            if (!$row || Model::customer($row)['email']!==$data['email'] || Model::customer($row)['first_name']!==$data['first_name'] || Model::customer($row)['last_name']!==$data['last_name']) { throw new Failure('created_customer_needs_review'); }
            $remote=Client::gid('Customer',$row['id']); $this->native->markCustomer($id,$remote); $this->repo->bind('customer',$remote,$id); $this->repo->hashes('customer',$remote,$data,Model::customer($row));
        } else {
            $result=$this->api->query('query InkluraProductLookup($identifier:ProductIdentifierInput!,$location:ID!) { productByIdentifier(identifier:$identifier) { '.Model::PRODUCT_FIELDS.' } }',['identifier'=>$identifier,'location'=>$this->config['location']]);
            $row=$result['productByIdentifier'] ?? null;
            if (!$row) {
                $input=$data; unset($input['native_quantity']);
                $input['variants'][0]['inventoryQuantities']=[];
                if ($data['native_quantity']!==null) { $input['variants'][0]['inventoryQuantities']=[['locationId'=>$this->config['location'],'name'=>'available','quantity'=>0]]; }
                $created=$this->api->mutation('productSet','mutation InkluraProductCreate($identifier:ProductSetIdentifiers!,$input:ProductSetInput!,$location:ID!) { productSet(identifier:$identifier,input:$input,synchronous:true) { product { '.Model::PRODUCT_FIELDS.' } userErrors { code field message } } }',['identifier'=>$identifier,'input'=>$input,'location'=>$this->config['location']]);
                $row=$created['product'] ?? null;
            }
            if (!$row) { throw new Failure('created_product_missing'); }
            $projection=Model::product($row); $variant=$projection['variants'][0] ?? [];
            if (count($projection['variants'])!==1 || $projection['title']!==$data['title'] || $projection['description']!==$data['descriptionHtml'] || $variant['sku']!==$data['variants'][0]['inventoryItem']['sku'] || $variant['price']!==$data['variants'][0]['price']) { throw new Failure('created_product_needs_review'); }
            $remote=Client::gid('Product',$row['id']);$remoteVariant=Client::gid('ProductVariant',$variant['id']);$item=Client::gid('InventoryItem',$row['variants']['nodes'][0]['inventoryItem']['id']);
            $this->repo->sql('START TRANSACTION');
            try {
                $this->repo->bind('product',$remote,$id);$this->repo->bind('variant',$remoteVariant,$id,$remote,$item);
                // New exported drafts start at zero; the normal journalled stock operation transfers the count.
                $this->repo->sql("UPDATE {s}map SET quantity=? WHERE kind='variant' AND remote_id=?",[$data['native_quantity']===null?null:0,$remoteVariant]);
                $this->repo->hashes('product',$remote,$this->native->product($id,$this->repo),$projection);$this->repo->sql('COMMIT');
            } catch (\Throwable $error) { $this->repo->sql('ROLLBACK'); throw $error; }
            $this->repo->enqueue('product',$remote);
        }
    }
}
