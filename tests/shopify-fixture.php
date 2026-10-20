<?php
/** In-memory Shopify API emulator. Only native Woo/MySQL is real in the native suite. */
final class ShopifyFixture
{
    public $products=[],$customers=[],$orders=[],$requests=[],$inventoryKeys=[],$loseInventoryReply=false;
    public $shop='one.myshopify.com',$location='gid://shopify/Location/1';
    public $customProducts=[],$customCustomers=[],$definitions=[],$loseCreateProductReply=false;
    public function product(string $id,string $variant,string $item,string $sku,int $quantity=10):array
    {
        return ['id'=>$id,'title'=>'Shopify fixture '.$sku,'descriptionHtml'=>'<p>Native fixture</p>','status'=>'ACTIVE','options'=>[['name'=>'Title','values'=>['Default Title']]],
            'variants'=>['nodes'=>[['id'=>$variant,'title'=>'Default Title','sku'=>$sku,'barcode'=>'','price'=>'12.5','compareAtPrice'=>null,'taxable'=>false,'selectedOptions'=>[['name'=>'Title','value'=>'Default Title']],
                'inventoryItem'=>['id'=>$item,'tracked'=>true,'inventoryLevel'=>['quantities'=>[['name'=>'available','quantity'=>$quantity]]]]]],'pageInfo'=>['hasNextPage'=>false]]];
    }
    public function transport(string $url,string $token,string $body):array
    {
        $input=json_decode($body,true);$query=$input['query'];$v=$input['variables'];$this->requests[]=$input;
        if (strpos($query,'InkluraDefinitionCreate')!==false) { $this->definitions[$v['definition']['ownerType']]=true;$data=['metafieldDefinitionCreate'=>['createdDefinition'=>['id'=>'fixture-definition'],'userErrors'=>[]]]; }
        elseif (strpos($query,'InkluraDefinition(')!==false) { $data=['metafieldDefinitions'=>['nodes'=>isset($this->definitions[$v['owner']])?[['id'=>'fixture-definition','type'=>['name'=>'id']]]:[]]]; }
        elseif (strpos($query,'InkluraProductLookup')!==false) { $key=$v['identifier']['customId']['value'];$data=['productByIdentifier'=>isset($this->customProducts[$key])?$this->products[$this->customProducts[$key]]:null]; }
        elseif (strpos($query,'InkluraProductCreate')!==false) {
            $key=$v['identifier']['customId']['value'];$p=$v['input'];$seed=(string)(time()*100000+random_int(10000,99999));$id='gid://shopify/Product/'.$seed.'1';$vid='gid://shopify/ProductVariant/'.$seed.'2';$iid='gid://shopify/InventoryItem/'.$seed.'3';
            $row=$this->product($id,$vid,$iid,$p['variants'][0]['inventoryItem']['sku'],0);$row['title']=$p['title'];$row['descriptionHtml']=$p['descriptionHtml'];$row['status']=$p['status'];$row['variants']['nodes'][0]['taxable']=$p['variants'][0]['taxable'];$row['variants']['nodes'][0]['price']=$p['variants'][0]['price'];$row['variants']['nodes'][0]['compareAtPrice']=$p['variants'][0]['compareAtPrice'];$row['variants']['nodes'][0]['barcode']=$p['variants'][0]['barcode'];$row['variants']['nodes'][0]['inventoryItem']['tracked']=$p['variants'][0]['inventoryItem']['tracked'];
            $this->products[$id]=$row;$this->customProducts[$key]=$id;$data=['productSet'=>['product'=>$row,'userErrors'=>[]]];
            if($this->loseCreateProductReply){$this->loseCreateProductReply=false;return ['status'=>0,'body'=>''];}
        } elseif (strpos($query,'InkluraCustomerLookup')!==false) { $key=$v['identifier']['customId']['value'];$data=['customerByIdentifier'=>isset($this->customCustomers[$key])?$this->customers[$this->customCustomers[$key]]:null]; }
        elseif (strpos($query,'InkluraCustomerCreate')!==false) {
            $p=$v['input'];$key=$v['identifier']['customId']['value'];$id='gid://shopify/Customer/'.time().random_int(100000,999999);$row=['id'=>$id,'firstName'=>$p['firstName'],'lastName'=>$p['lastName'],'defaultEmailAddress'=>['emailAddress'=>$p['email']],'defaultPhoneNumber'=>['phoneNumber'=>$p['phone']],'defaultAddress'=>null];$this->customers[$id]=$row;$this->customCustomers[$key]=$id;$data=['customerSet'=>['customer'=>$row,'userErrors'=>[]]];
        } elseif (strpos($query,'InkluraConnection')!==false) { $data=['shop'=>['myshopifyDomain'=>$this->shop,'currencyCode'=>'EUR','taxesIncluded'=>false],'currentAppInstallation'=>['accessScopes'=>array_map(static function($s){return ['handle'=>$s];},['write_products','write_inventory','read_locations','write_customers','read_orders'])],'locations'=>['nodes'=>[['id'=>$this->location,'name'=>'Fixture','isActive'=>true]],'pageInfo'=>['hasNextPage'=>false]]]; }
        elseif (strpos($query,'InkluraPage')!==false) {
            $key=strpos($query,'products(')!==false?'products':(strpos($query,'customers(')!==false?'customers':'orders');$rows=$this->$key;
            $data=[$key=>['nodes'=>array_map(static function($r){return ['id'=>$r['id'],'updatedAt'=>$r['updatedAt']??'fixture-stable'];},array_values($rows)),'pageInfo'=>['hasNextPage'=>false,'endCursor'=>null]]];
        } elseif (strpos($query,'InkluraProductUpdate')!==false) { if(strpos($query,'userErrors { code')!==false)throw new RuntimeException('UserError has no code field');$p=$v['product'];$this->products[$p['id']]['title']=$p['title'];$this->products[$p['id']]['descriptionHtml']=$p['descriptionHtml'];$data=['productUpdate'=>['product'=>['id'=>$p['id']],'userErrors'=>[]]]; }
        elseif ((strpos($query,'InkluraVariantUpdate')!==false || strpos($query,'InkluraVariantTax')!==false)) {
            foreach($v['variants'] as $change){foreach($this->products[$v['id']]['variants']['nodes'] as &$row){if($row['id']!==$change['id'])continue;foreach(['price','compareAtPrice','barcode','taxable'] as $field){if(array_key_exists($field,$change))$row[$field]=$change[$field];}if(isset($change['inventoryItem']['sku']))$row['sku']=$change['inventoryItem']['sku'];}unset($row);}
            $data=['productVariantsBulkUpdate'=>['productVariants'=>[],'userErrors'=>[]]];
        } elseif (strpos($query,'InkluraProduct(')!==false) { $data=['product'=>$this->products[$v['id']] ?? null]; }
        elseif (strpos($query,'InkluraCustomerUpdate')!==false) {
            $p=$v['input'];$row=&$this->customers[$p['id']];$row['firstName']=$p['firstName'];$row['lastName']=$p['lastName'];$row['defaultEmailAddress']=['emailAddress'=>$p['email']];$row['defaultPhoneNumber']=['phoneNumber'=>$p['phone']];$data=['customerUpdate'=>['customer'=>$row,'userErrors'=>[]]];
        } elseif (strpos($query,'InkluraCustomer(')!==false) { $data=['customer'=>$this->customers[$v['id']] ?? null]; }
        elseif (strpos($query,'InkluraOrder(')!==false) { $data=['order'=>$this->orders[$v['id']] ?? null]; }
        elseif (strpos($query,'InkluraInventory(')!==false) {
            $key=$v['key'];$change=$v['input']['quantities'][0];if(!array_key_exists('changeFromQuantity',$change) || array_key_exists('compareQuantity',$change))throw new RuntimeException('2026-10 stock input contract mismatch');
            if(isset($this->inventoryKeys[$key])){$data=$this->inventoryKeys[$key];}
            else {
                $errors=[];$found=false;
                foreach($this->products as &$product){foreach($product['variants']['nodes'] as &$variant){if($variant['inventoryItem']['id']!==$change['inventoryItemId'])continue;$found=true;$q=&$variant['inventoryItem']['inventoryLevel']['quantities'][0]['quantity'];if($q!==$change['changeFromQuantity']){$errors[]=['code'=>'CHANGE_FROM_QUANTITY_STALE','field'=>['input'],'message'=>'Quantity changed'];}else{$q=$change['quantity'];}}unset($variant);}unset($product);
                if(!$found)throw new RuntimeException('Fixture inventory item missing');$data=['inventorySetQuantities'=>['inventoryAdjustmentGroup'=>['referenceDocumentUri'=>$v['input']['referenceDocumentUri']],'userErrors'=>$errors]];$this->inventoryKeys[$key]=$data;
                if($this->loseInventoryReply){$this->loseInventoryReply=false;return ['status'=>0,'body'=>''];}
            }
        } else { throw new RuntimeException('Unexpected fixture query'); }
        return ['status'=>200,'body'=>json_encode(['data'=>$data],JSON_THROW_ON_ERROR)];
    }
}
