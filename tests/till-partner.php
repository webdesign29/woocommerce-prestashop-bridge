<?php
/** 0.9.0 partner till features: order details, stock reservation decision, till order statuses. No WordPress needed. */
namespace WD29\Bridge { class Licence {public static $allowed=true;public function __construct($a){}public function allowsLive(){return self::$allowed;}public function gate($now){return [true,'active'];}public function state(){return [];}public function graceEnds(){return 0;}} }
namespace {
require __DIR__.'/../includes/Protocol.php';require __DIR__.'/../includes/Engine.php';
use WD29\Bridge\Engine;use WD29\Bridge\TillPartner;
function check($value,$label){if(!$value)throw new RuntimeException($label);}
function refuses($f,$label){try{$f();}catch(Throwable $e){return;}throw new RuntimeException($label);}

// ---- partner profile from tick/health answers
$now=1764600000;
check(TillPartner::profileFromAnswer(['ok'=>true],$now)===null,'An old partner answer must change nothing');
check(TillPartner::profileFromAnswer('x',$now)===null,'Non-array answer accepted');
$p=TillPartner::profileFromAnswer(['ok'=>true,'software'=>'caisse.bzh<script>','accepts'=>['order_details','order_handling','BAD KEY',3],'settings'=>['reserve_stock'=>'order']],$now);
check($p['software']==='caisse.bzhscript','Software name not cleaned');
check($p['accepts']===['order_details','order_handling'],'Accepted features not filtered');
check($p['settings']===['reserve_stock'=>'order'],'Reservation setting lost');
check(TillPartner::profileFromAnswer(['settings'=>['reserve_stock'=>'always']],$now)['settings']===[],'Unknown reservation value kept');
check(TillPartner::accepts($p,'order_details') && !TillPartner::accepts([],'order_details'),'accepts() wrong');

// ---- effective reservation moment
check(TillPartner::reserveMode([],[])==='payment','Default must stay WooCommerce\'s "at payment"');
check(TillPartner::reserveMode([],$p)==='order','Partner setting not followed by default');
check(TillPartner::reserveMode(['reserve_stock'=>'payment'],$p)==='payment','Local choice must win over the partner');
check(TillPartner::reserveMode(['reserve_stock'=>'order'],[])==='order','Local "at order" ignored');
check(TillPartner::reserveMode(['reserve_stock'=>'partner'],['settings'=>['reserve_stock'=>'weird']])==='payment','Invalid partner value must fall back to payment');
check(TillPartner::reserveAtOrder('order','live','pending',false,false),'Pending checkout order not reserved');
check(!TillPartner::reserveAtOrder('payment','live','pending',false,false),'Reserved while setting is at payment');
check(!TillPartner::reserveAtOrder('order','audit','pending',false,false),'Reserved in audit mode');
check(!TillPartner::reserveAtOrder('order','live','processing',false,false),'Paid order reduced again by the plugin');
check(!TillPartner::reserveAtOrder('order','live','pending',true,false),'Order reduced twice');
check(!TillPartner::reserveAtOrder('order','live','pending',false,true),'Mirror order reduced');
check(TillPartner::releaseOnFailure(true,true,false),'Failed payment did not release reserved stock');
check(!TillPartner::releaseOnFailure(false,true,false),'Released stock not reserved by the plugin');
check(!TillPartner::releaseOnFailure(true,false,false),'Released stock already given back');
echo "PASS: partner profile, reservation setting precedence and reservation decisions\n";

// ---- payment and shipping statuses
check(TillPartner::paymentStatus('processing',true,50,0)==='paid','Paid order');
check(TillPartner::paymentStatus('processing',false,50,0)==='paid','Processing without date treated as unpaid');
check(TillPartner::paymentStatus('pending',false,50,0)==='awaiting_payment','Pending order');
check(TillPartner::paymentStatus('on-hold',false,50,0)==='on_hold','Bank transfer waiting');
check(TillPartner::paymentStatus('failed',false,50,0)==='failed','Failed payment');
check(TillPartner::paymentStatus('cancelled',false,50,0)==='cancelled','Cancelled');
check(TillPartner::paymentStatus('completed',true,50,20)==='partially_refunded','Partial refund');
check(TillPartner::paymentStatus('completed',true,50,50)==='refunded','Full refund');
check(TillPartner::paymentStatus('refunded',true,50,0)==='refunded','Refunded status');
check(TillPartner::paymentStatus('completed',false,0,0,false)==='not_required','Free order');
check(TillPartner::paymentStatus('custom-x',false,50,0)==='unknown','Unknown status');
check(TillPartner::fulfilment(['local_pickup:3'],true)==='pickup','Local pickup not detected');
check(TillPartner::fulfilment(['pickup_location'],true)==='pickup','Blocks pickup not detected');
check(TillPartner::fulfilment(['flat_rate:1'],true)==='delivery','Delivery');
check(TillPartner::fulfilment([],false)==='none','Virtual order');
check(TillPartner::shippingStatus('processing','delivery',[])==='to_ship','To ship');
check(TillPartner::shippingStatus('processing','delivery',[['number'=>'X']])==='shipped','Tracking means shipped');
check(TillPartner::shippingStatus('processing','pickup',[['number'=>'X']])==='to_ship','Pickup with tracking is not shipped');
check(TillPartner::shippingStatus('completed','delivery',[])==='shipped','Completed delivery');
check(TillPartner::shippingStatus('completed','pickup',[])==='picked_up','Completed pickup');
check(TillPartner::shippingStatus('cancelled','delivery',[])==='cancelled','Cancelled shipment');
check(TillPartner::shippingStatus('processing','none',[])==='not_required','Virtual shipment');
check(TillPartner::shippingStatus('delivered','delivery',[])==='delivered','Delivered custom status');
$t=TillPartner::tracking(['_wc_shipment_tracking_items'=>[['tracking_provider'=>'colissimo','tracking_number'=>'6A123','custom_tracking_link'=>'javascript:alert(1)','date_shipped'=>1764600000],['tracking_number'=>'']],'_tracking_number'=>'6A123','_tracking_provider'=>'colissimo']);
check(count($t)===1 && $t[0]['number']==='6A123' && $t[0]['url']==='' && $t[0]['date']===gmdate('c',1764600000),'Tracking not cleaned or deduplicated');
check(count(TillPartner::tracking(['_aftership_tracking_items'=>array_fill(0,9,['slug'=>'ups','tracking_number'=>'1','tracking_link'=>'https://t.example/1'])]))===1,'Duplicates kept');
$d=TillPartner::orderDetails(['status'=>'processing','status_label'=>'En cours','payment_method'=>'axepta','payment_method_title'=>'Carte bancaire','date_paid'=>'2026-12-01T10:00:00+00:00','total'=>89.5,'refunded'=>0,'shipping_method_ids'=>['flat_rate:2'],'shipping_method'=>'Colissimo','needs_shipping'=>true,'meta'=>[]]);
check($d['payment_method']==='axepta' && $d['payment_status']==='paid' && $d['shipping_status']==='to_ship' && $d['fulfilment']==='delivery' && $d['status_label']==='En cours' && $d['shipping_method']==='Colissimo','Order details incomplete');
foreach(['status_label','payment_method','payment_method_title','date_paid','payment_status','fulfilment','shipping_method','shipping_status','tracking','date_completed'] as $f){check(array_key_exists($f,$d),'Missing field '.$f);}
echo "PASS: payment status, fulfilment, shipping status, tracking and order details\n";

// ---- till status events
check(TillPartner::handling(['data'=>['key'=>'woo:order:1'],'hash'=>'x'])===null,'A snapshot is not a till status');
$h=TillPartner::handling(['status'=>'ready','at'=>'2026-12-01T10:00:00Z','by'=>"Marie <b>\n"]);
check($h['status']==='ready' && $h['by']==='Marie b' && $h['at']==='2026-12-01T10:00:00+00:00','Till status not cleaned');
refuses(fn()=>TillPartner::handling(['status'=>'shipped','at'=>'2026-12-01T10:00:00Z']),'Unknown till status accepted');
refuses(fn()=>TillPartner::handling(['status'=>'ready','at'=>'nope']),'Invalid date accepted');
check(strpos(TillPartner::handlingNote($h),'prête à retirer (Marie b)')!==false,'Note text');
check(strpos(TillPartner::handlingNote(['status'=>'cancelled','by'=>'','at'=>'']),'pas modifiés')!==false,'Cancellation note must say nothing changed');
check(TillPartner::completesOrder(['status'=>'collected'],true,'processing'),'Collected order not completed when allowed');
check(!TillPartner::completesOrder(['status'=>'collected'],false,'processing'),'Completed without permission');
check(!TillPartner::completesOrder(['status'=>'ready'],true,'processing'),'Ready completed the order');
check(!TillPartner::completesOrder(['status'=>'collected'],true,'cancelled'),'Cancelled order completed');

class TillAdapter {
 public $db,$engine,$orders=[],$handled=[],$profile=[],$config=['mode'=>'live'];
 function __construct(){$this->db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
 $this->db->exec("CREATE TABLE t_wd29_bridge_map(record_key TEXT PRIMARY KEY,kind TEXT,local_id INTEGER,fingerprint TEXT DEFAULT '',local_hash TEXT DEFAULT '',snapshot TEXT,quantity INTEGER,stock_initialized INTEGER DEFAULT 0,UNIQUE(kind,local_id));CREATE TABLE t_wd29_bridge_queue(seq INTEGER PRIMARY KEY AUTOINCREMENT,event_id TEXT,direction TEXT,kind TEXT,record_key TEXT,payload TEXT,state TEXT DEFAULT 'pending',attempts INTEGER DEFAULT 0,next_try INTEGER DEFAULT 0,error TEXT DEFAULT '',created_at TEXT,UNIQUE(event_id,direction));CREATE TABLE t_wd29_bridge_issues(issue_key TEXT PRIMARY KEY,code TEXT,first_seen INTEGER,last_seen INTEGER,occurrences INTEGER);");}
 function prefix(){return 't_';}function site(){return 'woo';}function config(){return $this->config;}function saveConfig($c){$this->config=$c;}
 function pluginVersion(){return '0.9.0';}function workerStatus($s=null){return ['state'=>'completed','at'=>gmdate('c')];}function notice($t){}
 function partnerProfile($p=null){if($p!==null)$this->profile=$p;return $this->profile;}
 function sql($query,$args=[]){if(strpos($query,'GET_LOCK')!==false)return [['acquired'=>1]];if(strpos($query,'RELEASE_LOCK')!==false)return [];if($query==='START TRANSACTION')$query='BEGIN';$query=str_replace('INSERT IGNORE','INSERT OR IGNORE',$query);$s=$this->db->prepare($query);$s->execute($args);return preg_match('/^\s*SELECT/',$query)?$s->fetchAll(PDO::FETCH_ASSOC):$s->rowCount();}
 function applyTillHandling($id,$h,$complete){$this->handled[]=[$id,$h['status'],$complete];}
}
$a=new TillAdapter();$e=new Engine($a);$a->engine=$e;
// health: old fields kept, new ones added
$health=$e->receive(['source'=>'ps','op'=>'health']);
check($health['protocol']===1 && $health['platform']==='woo' && isset($health['diagnostics']),'Health answer lost its fields');
check($health['version']==='0.9.0' && in_array('order_handling',$health['capabilities'],true) && $health['reserve_stock']==='payment' && $health['diagnostics']['orders']===true,'Health does not announce 0.9.0 capabilities');
// tick answer remembered; an answer without profile keeps the last one
$e->rememberPartner(['ok'=>true,'software'=>'caisse.bzh','accepts'=>['order_details','order_handling'],'settings'=>['reserve_stock'=>'order']]);
check($e->reserveMode()==='order','Partner reservation setting not applied');
$e->rememberPartner(['ok'=>true]);
check($e->reserveMode()==='order','A bare tick answer erased the partner profile');
$a->config['reserve_stock']='payment';check($e->reserveMode()==='payment','Local setting not applied');unset($a->config['reserve_stock']);
check($e->receive(['source'=>'ps','op'=>'health'])['reserve_stock']==='order','Health does not report the effective setting');
check($e->receive(['source'=>'ps','op'=>'health'])['reserve_stock_local']==='partner','Health does not report the local choice');
// a till status about a mapped native order is applied, not failed
$e->bind('woo:order:7','order',7);
$e->receive(['source'=>'ps','op'=>'events','events'=>[['id'=>str_repeat('b',32),'kind'=>'order','key'=>'woo:order:7','payload'=>['status'=>'ready','at'=>'2026-12-01T10:00:00Z','by'=>'Marie']]]]);
$apply=new ReflectionMethod(Engine::class,'apply');$apply->setAccessible(true);
$row=$e->sql("SELECT * FROM {b}queue WHERE event_id=?",[str_repeat('b',32)])[0];$apply->invoke($e,$row);
$row=$e->sql("SELECT * FROM {b}queue WHERE event_id=?",[str_repeat('b',32)])[0];
check($row['state']==='applied' && $a->handled===[[7,'ready',false]],'Till status not applied: '.$row['state'].' '.$row['error']);
check($e->mapping('woo:order:7')['fingerprint']==='','A till status changed the order fingerprint');
$a->config['till_collected_completes']=true;
$e->receive(['source'=>'ps','op'=>'events','events'=>[['id'=>str_repeat('c',32),'kind'=>'order','key'=>'woo:order:7','payload'=>['status'=>'collected','at'=>'2026-12-01T11:00:00Z']]]]);
$row=$e->sql("SELECT * FROM {b}queue WHERE event_id=?",[str_repeat('c',32)])[0];$apply->invoke($e,$row);
check($a->handled[1]===[7,'collected',true],'Completion permission not passed');
// unknown order or foreign key: failed, never applied
$e->receive(['source'=>'ps','op'=>'events','events'=>[['id'=>str_repeat('d',32),'kind'=>'order','key'=>'woo:order:99','payload'=>['status'=>'ready','at'=>'2026-12-01T10:00:00Z']]]]);
$row=$e->sql("SELECT * FROM {b}queue WHERE event_id=?",[str_repeat('d',32)])[0];$apply->invoke($e,$row);
$row=$e->sql("SELECT * FROM {b}queue WHERE event_id=?",[str_repeat('d',32)])[0];
check($row['state']!=='applied' && count($a->handled)===2,'Status for an unknown order applied');
// a snapshot without data still fails as before (identity check kept)
$e->receive(['source'=>'ps','op'=>'events','events'=>[['id'=>str_repeat('e',32),'kind'=>'order','key'=>'woo:order:7','payload'=>['hash'=>'x']]]]);
$row=$e->sql("SELECT * FROM {b}queue WHERE event_id=?",[str_repeat('e',32)])[0];$apply->invoke($e,$row);
$row=$e->sql("SELECT * FROM {b}queue WHERE event_id=?",[str_repeat('e',32)])[0];
check($row['state']!=='applied' && strpos($row['error'],'identity')!==false,'Snapshot identity check bypassed: '.$row['error']);
echo "PASS: health capabilities, partner profile memory, till status events applied as notes, unknown orders refused\n";
}
