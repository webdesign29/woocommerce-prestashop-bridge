<?php
/** Real WooCommerce/MySQL; mocked Shopify HTTP. Refuses all non-disposable stores. */
$root=getenv('WD29_WP_ROOT');
if (!$root || !is_file($root.'/wp-load.php')) { throw new RuntimeException('Set WD29_WP_ROOT to a disposable WordPress fixture.'); }
require $root.'/wp-load.php';
if (DB_NAME!=='wd29woo' || parse_url(home_url(),PHP_URL_HOST)!=='woo.example.test') { throw new RuntimeException('Disposable WooCommerce database and hostname required.'); }
if (!class_exists('WD29\\Bridge\\Shopify\\Admin')) { require_once __DIR__.'/../includes/Shopify/Admin.php'; }
require_once __DIR__.'/shopify-fixture.php';
use WD29\Bridge\Shopify\Admin;
use WD29\Bridge\Shopify\Client;
use WD29\Bridge\Shopify\Connector;
use WD29\Bridge\Shopify\Repository;
use WD29\Bridge\Shopify\Woo;
use WD29\Bridge\Shopify\Model;
$checks=0;
function native_check($value,string $message):void { global $checks;$checks++;if(!$value){throw new RuntimeException($message);} }
$fixture=new ShopifyFixture();$repo=new Repository(new WD29\Bridge\WooAdapter());$repo->install();$native=new Woo();
$config=['mode'=>'live','shop'=>$fixture->shop,'access_token'=>'fixture-only','client_secret'=>str_repeat('fixture-',5),'location'=>$fixture->location,'catalog_direction'=>'both','customer_direction'=>'both','stock_direction'=>'both','customers'=>true,'orders'=>true];
$config['source_uuid']=bin2hex(random_bytes(16));
$connector=new Connector($repo,new Client($config,[$fixture,'transport']),$native,$config);
$seed=(string)(time()*100000+random_int(10000,90000)); $pid=Client::gid('Product',$seed.'1');$vid=Client::gid('ProductVariant',$seed.'2');$iid=Client::gid('InventoryItem',$seed.'3');$cid=Client::gid('Customer',$seed.'4');
$fixture->products[$pid]=$fixture->product($pid,$vid,$iid,'ICP-SHOPIFY-'.$seed);
$fixture->customers[$cid]=['id'=>$cid,'firstName'=>'Shopify','lastName'=>'Fixture','defaultEmailAddress'=>['emailAddress'=>'shopify-'.$seed.'@example.invalid'],'defaultPhoneNumber'=>['phoneNumber'=>'+33600000000'],'defaultAddress'=>['firstName'=>'Shopify','lastName'=>'Fixture','address1'=>'1 Fixture Street','city'=>'Brest','zip'=>'29200','countryCodeV2'=>'FR','provinceCode'=>'','phone'=>'+33600000000']];
$oldBridge=get_option('wd29_bridge_config');$disabled=(array)$oldBridge;$disabled['mode']='disabled';update_option('wd29_bridge_config',$disabled,false);
$oldCurrency=get_option('woocommerce_currency');$oldTaxBasis=get_option('woocommerce_prices_include_tax');update_option('woocommerce_currency','EUR');update_option('woocommerce_prices_include_tax','no');
add_filter('pre_wp_mail','__return_true',PHP_INT_MAX);
try {
    native_check($connector->check()['shop']['currencyCode']==='EUR','native connection tax/currency basis');
    // Audit enqueues, validates and records without writing native or remote data.
    $auditConfig=$config;$auditConfig['mode']='audit';$audit=new Connector($repo,new Client($auditConfig,[$fixture,'transport']),$native,$auditConfig);
    $repo->enqueue('product',$pid);$audit->work(); native_check($repo->map('product',$pid)===null,'audit wrote native product');
    $auditJob=$repo->sql("SELECT * FROM {s}queue WHERE remote_id=? ORDER BY seq DESC LIMIT 1",[$pid])[0];native_check($auditJob['state']==='audit','audit state visible');$repo->retry((int)$auditJob['seq']);
    $connector->work();$map=$repo->map('product',$pid);native_check($map!==null,'native product imported: '.json_encode($repo->sql('SELECT state,error FROM {s}queue WHERE remote_id=?',[$pid])));
    $p=wc_get_product((int)$map['local_id']);native_check($p->get_status()==='draft','import defaults draft');native_check($p->get_regular_price()==='12.5','price imported');native_check($native->quantity($p->get_id())===10,'initial managed quantity');
    $repo->enqueue('product',$pid);$connector->work();native_check((int)$repo->map('product',$pid)['local_id']===$p->get_id(),'product replay duplicated');
    $fixture->products[$pid]['variants']['nodes'][0]['inventoryItem']['inventoryLevel']['quantities'][0]['quantity']=8;
    $repo->enqueue('product',$pid);$connector->work();native_check($native->quantity($p->get_id())===8,'Shopify stock movement not imported');
    wc_update_product_stock($p->get_id(),6,'set');$repo->enqueue('product',$pid);$connector->work();native_check($fixture->products[$pid]['variants']['nodes'][0]['inventoryItem']['inventoryLevel']['quantities'][0]['quantity']===6,'Woo stock not exported');
    $last=end($fixture->requests);native_check(isset($last['variables']['key']) && strpos($last['query'],'@idempotent(key:$key)')!==false,'inventory lacks durable idempotency');native_check($last['variables']['input']['quantities'][0]['changeFromQuantity']===8,'inventory lacks compare-and-set');
    wc_update_product_stock($p->get_id(),5,'set');$fixture->loseInventoryReply=true;$repo->enqueue('product',$pid);$connector->work();
    $lost=$repo->sql("SELECT * FROM {s}queue WHERE remote_id=? ORDER BY seq DESC LIMIT 1",[$pid])[0];native_check($lost['state']==='pending' && $lost['error']==='shopify_unavailable','ambiguous reply not deferred');
    native_check($fixture->products[$pid]['variants']['nodes'][0]['inventoryItem']['inventoryLevel']['quantities'][0]['quantity']===5,'fixture did not commit lost reply');
    $repo->sql('UPDATE {s}queue SET next_try=0 WHERE seq=?',[$lost['seq']]);$connector->work();native_check($repo->map('variant',$vid)['quantity']==5,'lost reply failed to recover baseline');
    native_check(count($fixture->inventoryKeys)===2,'lost reply changed its idempotency key');
    $p=wc_get_product($p->get_id());$p->set_name('Edited on Woo');$p->save();$repo->enqueue('product',$pid);$connector->work();native_check($fixture->products[$pid]['title']==='Edited on Woo','mapped product title not exported');
    $fixture->products[$pid]['title']='Edited on Shopify';$repo->enqueue('product',$pid);$connector->work();native_check(wc_get_product($p->get_id())->get_name()==='Edited on Shopify','remote catalog edit not imported');
    native_check(!$native->taxable($p->get_id()),'exempt source product became taxable');
    $fixture->products[$pid]['variants']['nodes'][0]['taxable']=true;$repo->enqueue('product',$pid);$connector->work();native_check($native->taxable($p->get_id()),'taxability-only source update ignored');
    $native->setTaxable($p->get_id(),false);$repo->enqueue('product',$pid);$connector->work();native_check(!$fixture->products[$pid]['variants']['nodes'][0]['taxable'] && !$native->taxable($p->get_id()),'taxability-only native update ignored or stale response echoed');
    // Two concurrent counts are held for review without overwriting either stock.
    wc_update_product_stock($p->get_id(),4,'set');$fixture->products[$pid]['variants']['nodes'][0]['inventoryItem']['inventoryLevel']['quantities'][0]['quantity']=3;$repo->enqueue('product',$pid);$connector->work();
    $conflict=$repo->sql('SELECT * FROM {s}queue WHERE remote_id=? ORDER BY seq DESC LIMIT 1',[$pid])[0];native_check($conflict['state']==='conflict' && $native->quantity($p->get_id())===4,'concurrent counts overwritten');
    // A matching explicit count resolves the conflict on retry without guessing deltas.
    wc_update_product_stock($p->get_id(),3,'set');$repo->retry((int)$conflict['seq']);$connector->work();native_check($repo->sql('SELECT state FROM {s}queue WHERE seq=?',[$conflict['seq']])[0]['state']==='done','resolved stock conflict did not recover');
    $repo->enqueue('customer',$cid);$connector->work();$cm=$repo->map('customer',$cid);native_check($cm!==null,'registered customer not imported');$uid=(int)$cm['local_id'];native_check(get_userdata($uid)->roles===['customer'],'customer gained privileges');
    $c=new WC_Customer($uid);$c->set_first_name('Woo edited');$c->save();$repo->enqueue('customer',$cid);$connector->work();native_check($fixture->customers[$cid]['firstName']==='Woo edited','mapped customer update not exported');
    $fixture->customers[$cid]['lastName']='Shopify edited';$repo->enqueue('customer',$cid);$connector->work();native_check((new WC_Customer($uid))->get_last_name()==='Shopify edited','remote customer update not imported');
    $other=Client::gid('Customer',$seed.'5');$fixture->customers[$other]=$fixture->customers[$cid];$fixture->customers[$other]['id']=$other;$repo->enqueue('customer',$other);$connector->work();native_check($repo->map('customer',$other)===null,'customer email collision merged identities');
    $body=json_encode(['id'=>substr($pid,strrpos($pid,'/')+1)]);$headers=['shop'=>$fixture->shop,'topic'=>'products/update','id'=>'native-delivery-'.$seed,'hmac'=>base64_encode(hash_hmac('sha256',$body,$config['client_secret'],true))];
    $before=(int)$repo->sql('SELECT COUNT(*) AS n FROM {s}queue')[0]['n'];$connector->webhook($body,$headers);$connector->webhook($body,$headers);native_check((int)$repo->sql('SELECT COUNT(*) AS n FROM {s}queue')[0]['n']===$before+1,'duplicate webhook queued twice');$connector->work();
    $oid=Client::gid('Order',$seed.'6');$bag=static function($amount){return ['shopMoney'=>['amount'=>$amount,'currencyCode'=>'EUR']];};
    $order=['id'=>$oid,'name'=>'#Fixture-'.$seed,'createdAt'=>'2026-10-20T10:00:00Z','cancelledAt'=>null,'displayFinancialStatus'=>'PAID','displayFulfillmentStatus'=>'UNFULFILLED','currencyCode'=>'EUR','taxesIncluded'=>false,'customer'=>['id'=>$cid],'email'=>$fixture->customers[$cid]['defaultEmailAddress']['emailAddress'],'billingAddress'=>$fixture->customers[$cid]['defaultAddress'],'shippingAddress'=>$fixture->customers[$cid]['defaultAddress'],'totalPriceSet'=>$bag('25'),'totalTaxSet'=>$bag('0'),'totalRefundedSet'=>$bag('0'),'shippingLines'=>['nodes'=>[],'pageInfo'=>['hasNextPage'=>false]],'lineItems'=>['nodes'=>[['id'=>'gid://shopify/LineItem/'.$seed,'name'=>'Fixture line','quantity'=>2,'variant'=>['id'=>$vid,'product'=>['id'=>$pid]],'discountedTotalSet'=>$bag('25'),'taxLines'=>[]]],'pageInfo'=>['hasNextPage'=>false]]];
    $fixture->orders[$oid]=$order;$repo->enqueue('order',$oid);$connector->work();$om=$repo->map('order',$oid);native_check($om!==null,'order mirror import failed: '.json_encode($repo->sql('SELECT state,error FROM {s}queue WHERE remote_id=?',[$oid])));
    $o=wc_get_order((int)$om['local_id']);native_check((float)$o->get_total()===25.0 && $o->get_customer_id()===$uid,'native order total/customer');native_check($o->get_payment_method()==='' && $o->get_transaction_id()==='','native order invented a payment');
    native_check($native->quantity($p->get_id())===3,'mirror deducted stock twice');native_check(!wd29_bridge()->adapter->orderSyncable($o->get_id()),'Shopify order leaked into Woo/PrestaShop financial ownership');
    $repo->enqueue('order',$oid);$connector->work();native_check((int)$repo->map('order',$oid)['local_id']===$o->get_id(),'order replay duplicated');
    $fixture->orders[$oid]['cancelledAt']='2026-10-20T11:00:00Z';$repo->enqueue('order',$oid);$connector->work();native_check(wc_get_order($o->get_id())->get_status()==='shopify-cancel','native cancellation status not mirrored');native_check($native->quantity($p->get_id())===3,'mirror cancellation restocked source quantity');
    $out=new WC_Product_Simple();$out->set_name('Woo creation '.$seed);$out->set_description('<p>Created in Woo</p>');$out->set_sku('ICP-OUT-'.$seed);$out->set_regular_price('17.50');$out->set_price('17.50');$out->set_status('draft');$out->set_manage_stock(true);$out->set_stock_quantity(12);$out->save();
    $fixture->loseCreateProductReply=true;$repo->enqueue('export_product','woo:product:'.$out->get_id());$connector->work();
    native_check($repo->local('product',$out->get_id())===null && count($fixture->customProducts)===1,'uncertain create did not preserve remote identity');
    $createJob=$repo->sql('SELECT * FROM {s}queue WHERE remote_id=? ORDER BY seq DESC LIMIT 1',['woo:product:'.$out->get_id()])[0];$repo->sql('UPDATE {s}queue SET next_try=0 WHERE seq=?',[$createJob['seq']]);$connector->work();$connector->work();
    $outMap=$repo->local('product',$out->get_id());native_check($outMap!==null && count($fixture->customProducts)===1,'new product retry duplicated');native_check($fixture->products[$outMap['remote_id']]['status']==='DRAFT','export unexpectedly published product');native_check($fixture->products[$outMap['remote_id']]['variants']['nodes'][0]['inventoryItem']['inventoryLevel']['quantities'][0]['quantity']===12,'export initial inventory not transferred');
    $newCustomer=new WC_Customer();$newCustomer->set_username('shopify_out_'.$seed);$newCustomer->set_password(wp_generate_password(48));$newCustomer->set_role('customer');$newCustomer->set_email('shopify-out-'.$seed.'@example.invalid');$newCustomer->set_first_name('Woo');$newCustomer->set_last_name('Creation');$newCustomer->set_billing_address_1('2 Native Street');$newCustomer->save();
    $repo->enqueue('export_customer','woo:customer:'.$newCustomer->get_id());$connector->work();$outCustomer=$repo->local('customer',$newCustomer->get_id());native_check($outCustomer!==null && count($fixture->customCustomers)===1,'new customer not created');
    $repo->enqueue('export_customer','woo:customer:'.$newCustomer->get_id());$connector->work();native_check(count($fixture->customCustomers)===1,'customer export replay duplicated');
    $fixture->customers[$outCustomer['remote_id']]['lastName']='Shopify changed';$repo->enqueue('customer',$outCustomer['remote_id']);$connector->work();native_check((new WC_Customer($newCustomer->get_id()))->get_billing_address_1()==='2 Native Street','unavailable Shopify address erased native address');
    $variableId=Client::gid('Product',$seed.'7');$redId=Client::gid('ProductVariant',$seed.'8');$blueId=Client::gid('ProductVariant',$seed.'9');
    $variable=$fixture->product($variableId,$redId,Client::gid('InventoryItem',$seed.'10'),'ICP-RED-'.$seed);$variable['options']=[['name'=>'Colour','values'=>['Red','Blue']]];$variable['variants']['nodes'][0]['selectedOptions']=[['name'=>'Colour','value'=>'Red']];
    $blue=$variable['variants']['nodes'][0];$blue['id']=$blueId;$blue['sku']='ICP-BLUE-'.$seed;$blue['selectedOptions']=[['name'=>'Colour','value'=>'Blue']];$blue['inventoryItem']['id']=Client::gid('InventoryItem',$seed.'11');$variable['variants']['nodes'][]=$blue;$fixture->products[$variableId]=$variable;
    $repo->enqueue('product',$variableId);$connector->work();$variableMap=$repo->map('product',$variableId);native_check($variableMap!==null && wc_get_product((int)$variableMap['local_id'])->is_type('variable'),'native variable product import');
    $red=$repo->map('variant',$redId);$blueMap=$repo->map('variant',$blueId);native_check($red!==null && $blueMap!==null && (int)$red['local_id']!==(int)$blueMap['local_id'],'variant identity mapping');
    wc_update_product_stock((int)$red['local_id'],9,'set');wc_update_product_stock((int)$blueMap['local_id'],8,'set');$fixture->loseInventoryReply=true;$repo->enqueue('product',$variableId);$connector->work();
    $variantJob=$repo->sql('SELECT * FROM {s}queue WHERE remote_id=? ORDER BY seq DESC LIMIT 1',[$variableId])[0];$repo->sql('UPDATE {s}queue SET next_try=0 WHERE seq=?',[$variantJob['seq']]);$connector->work();
    native_check((int)$repo->map('variant',$redId)['quantity']===9 && (int)$repo->map('variant',$blueId)['quantity']===8,'multi-variant recovery lost a journal step');
    $journal=json_decode($repo->sql('SELECT intent FROM {s}queue WHERE seq=?',[$variantJob['seq']])[0]['intent'],true);native_check(count($journal)===2 && $journal[$redId]['complete'] && $journal[$blueId]['complete'],'variant idempotency intents overwritten');
    array_pop($fixture->products[$variableId]['variants']['nodes']);$repo->enqueue('product',$variableId);$connector->work();native_check(wc_get_product((int)$blueMap['local_id'])!==false,'source variant deletion removed native history');
    $oldShopify=Admin::config();update_option('inklura_shopify_config',$config,false);
    $request=new WP_REST_Request('POST','/inklura-sync/v1/shopify/webhook');$request->set_body($body);$request->set_header('x-shopify-shop-domain',$fixture->shop);$request->set_header('x-shopify-webhook-id','rest-native-'.$seed);$request->set_header('x-shopify-topic','products/update');$request->set_header('x-shopify-hmac-sha256','invalid');
    native_check(rest_do_request($request)->get_status()===401,'REST accepted unsigned webhook');$request->set_header('x-shopify-hmac-sha256',base64_encode(hash_hmac('sha256',$body,$config['client_secret'],true)));native_check(rest_do_request($request)->get_status()===200,'REST rejected valid Shopify delivery');
    $uninstall='{}';$request->set_body($uninstall);$request->set_header('x-shopify-topic','app/uninstalled');$request->set_header('x-shopify-webhook-id','rest-uninstall-'.$seed);$request->set_header('x-shopify-hmac-sha256',base64_encode(hash_hmac('sha256',$uninstall,$config['client_secret'],true)));native_check(rest_do_request($request)->get_status()===200 && Admin::config()['mode']==='disabled' && Admin::config()['access_token']==='','uninstall did not pause/revoke cached token');update_option('inklura_shopify_config',$oldShopify,false);
    $cursors=$connector->poll([]);$n=(int)$repo->sql('SELECT COUNT(*) n FROM {s}queue')[0]['n'];$connector->poll($cursors);native_check((int)$repo->sql('SELECT COUNT(*) n FROM {s}queue')[0]['n']===$n,'unchanged scan flooded durable queue');
    echo 'PASS native Shopify/Woo/MySQL (mocked Shopify HTTP): '.$checks.' checks; product '.$p->get_id().', customer '.$uid.', order '.$o->get_id()."\n";
} finally { update_option('wd29_bridge_config',$oldBridge,false); update_option('woocommerce_currency',$oldCurrency);update_option('woocommerce_prices_include_tax',$oldTaxBasis); }
