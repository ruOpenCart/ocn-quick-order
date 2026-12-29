<?php
// Loaded by automation.php on an empty disposable database.
use Opencart\System\Library\Extension\OcnQuickOrder\{Workflow,Sales,Service,Schedule,Jobs};

$db->query("ALTER TABLE oc_order ADD customer_id INT DEFAULT 7, ADD invoice_no INT DEFAULT 0, ADD PRIMARY KEY(order_id)");
$db->query("INSERT INTO oc_order SET order_id=45,store_id=0,order_status_id=17");
Workflow::created($db,0,45,Workflow::read([]),[]);
verify(!array_filter(array_intersect_key(Workflow::read([])['sales'],array_flip(Sales::FLAGS))),'all optional modules off on upgrade');
foreach ([[0,45,17,8],[1,45,17,7],[0,45,5,7]] as $args) {
	try { Service::pending($db,...$args); verify(false,'unexpected access'); }
	catch (DomainException) { verify(true,'wrong customer, store or status blocked'); }
}
$owned = Service::pending($db,0,45,17,7);
verify($owned['revision']===null,'new request without call');
$windows = Service::slots([Schedule::KEY=>['enabled'=>1]+Schedule::defaults()],new DateTimeImmutable('2026-12-28 08:00:00',$zone));
verify(reset($windows)==='28.12.2026 09:00–10:00 UTC+00:00','account slots in store zone');
Service::change($db,0,45,0,'later',array_key_first($windows));
try { Service::change($db,0,45,2,'declined');verify(false,'stale'); } catch (DomainException) { verify(true,'stale action refused'); }
$handoff = Sales::settings(['checkout'=>1]);
$ticket = Sales::issue($db,0,45,1,'checkout',$handoff);
$configFixture = new class {
	public function get($key){return $key==='config_void_status_id'?16:[2,5];}
};
$orderFixture = new class($db) {
	public function __construct(private object $db){}
	public function addHistory($id,$status){$this->db->query("UPDATE oc_order SET order_status_id=$status WHERE order_id=$id");}
};
$convert = function($id) use ($db,$configFixture,$orderFixture) {
	$row=Service::pending($db,0,$id,17,7);
	Service::close($db,$configFixture,$orderFixture,0,$id,(int)$row['revision'],true);
};
try {
	Sales::redeem($db,0,$ticket,'checkout',$handoff,function($id) use ($convert){$convert($id);throw new DomainException();},45);
	verify(false,'rollback');
} catch (DomainException) {
	verify((int)Service::pending($db,0,45,17,7)['revision']===1,'handoff rollback');
}
verify(Sales::redeem($db,0,$ticket,'checkout',$handoff,$convert,45)===45 &&
	$db->query("SELECT order_id FROM oc_order JOIN oc_ocn_quick_order_handoff USING(store_id,order_id) WHERE order_status_id=16 AND order_id=45")->num_rows===1,'handoff recorded once');
try { Sales::redeem($db,0,$ticket,'checkout',$handoff,$convert,45); verify(false,'reuse'); }
catch (InvalidArgumentException) { verify(true,'checkout replay refused'); }

$db->query("INSERT INTO oc_order SET order_id=46,store_id=0,order_status_id=17");
$flow = Workflow::read([Workflow::KEY=>['assign'=>1,'pool'=>[1]],Sales::KEY=>['sequence'=>1,'supervisor'=>2,'api'=>1]]);
$flow['callback']=17;
Workflow::created($db,0,46,$flow,[]);
$db->query("CREATE TEMPORARY TABLE oc_order_product (order_id INT,order_product_id INT,name VARCHAR(32),quantity INT)");
$db->query("INSERT INTO oc_order_product VALUES(46,1,'Demo',2)");
$editorSales=['editor'=>1,'checkout'=>1,'callback'=>17];
$sample=$calls->agenda(0,['desk'=>'1','order'=>'46'],$zone,1,0,$editorSales)['current'];
verify($sample['editable'] && (int)$sample['lines'][0]['quantity']===2,'card with products for open order');
verify(!$calls->agenda(0,['desk'=>'1','order'=>'45'],$zone,1,0,$editorSales)['current']['editable'],'void order locked in card');
try { Sales::settings(['sequence'=>1,'supervisor'=>1,'follow'=>90,'escalate'=>60]); verify(false,'bad delays'); }
catch (InvalidArgumentException) {verify(true,'invalid escalation schedule rejected');}
$sent = [];
$send = function($job,$row) use (&$sent) {
	$sent[] = [$job['kind'],(int)$row['manager_id']];
	return ['accepted',200];
};
$runner = new Jobs($db);
foreach ([1,31,35,121,122] as $age) {
	$db->query("UPDATE oc_ocn_quick_order_flow SET created=UTC_TIMESTAMP()-INTERVAL $age MINUTE WHERE order_id=46");
	$runner->tick(0,$flow,$send);
	verify(count($sent)===($age<30?0:($age<120?1:2)),"sequence minute $age");
}
verify($sent===[['follow',1],['escalate',2]],'SLA recipients and deduplication');
$db->query("INSERT INTO oc_order SET order_id=39,store_id=0,order_status_id=17");
Workflow::created($db,0,39,$flow,[]);
$db->query("UPDATE oc_ocn_quick_order_flow SET created=UTC_TIMESTAMP()-INTERVAL 3 HOUR,first_action=UTC_TIMESTAMP() WHERE order_id=39");
$runner->tick(0,$flow,$send);
verify(count($sent)===2,'no escalation after first action');
$key = bin2hex(random_bytes(24));
putenv("OCN_QO_API_TOKEN_0=$key");
$headers = ['REQUEST_METHOD'=>'POST','HTTPS'=>'on','HTTP_AUTHORIZATION'=>"Bearer $key"];
verify(Service::authorized(0,$headers) && !Service::authorized(1,$headers) && !Service::authorized(0,['HTTPS'=>'off']+$headers)
	&& !Service::authorized(0,['HTTP_AUTHORIZATION'=>'Bearer bogus']+$headers),'HTTPS and dedicated API credentials');
putenv('OCN_QO_API_TOKEN_0');
$feed = Service::exchange($db,0,17,['action'=>'list','after'=>'45'])['orders'];
verify(count($feed)===1 && (int)$feed[0]['order_id']===46 && !isset($feed[0]['telephone']),'CRM cursor and data minimization');
$post = ['action'=>'update','order_id'=>'46','revision'=>'1','outcome'=>'missed'];
verify(Service::exchange($db,0,17,$post)['revision']===2,'CRM result');
foreach ([0,1] as $id) {
	try {Service::exchange($db,$id,17,$post);verify(false,'conflict');} catch (DomainException) {verify(true,'CRM replay or wrong store blocked');}
}
putenv('OCN_QO_CRM_URL_0=https://crm.invalid/events');
$sync = ['outbound'=>true,'contacts'=>0];
$desk->change(0,['sync'=>'46'],1,0,$sync);
try {$desk->change(0,['sync'=>'46'],1,0,$sync);verify(false,'duplicate sync');} catch (InvalidArgumentException) {verify(true,'pending CRM duplicate blocked');}
$runner->tick(0,['crm'=>1]+$flow,$send);
verify(end($sent)===['sync',1],'manual sync delivered to test callback');
putenv('OCN_QO_CRM_URL_0');

require "$package/catalog/controller/event/service.php";
$event = new Opencart\Catalog\Controller\Extension\OcnQuickOrder\Event\Service($r);
$r->get('config')->set('config_store_id',0);
$r->get('session')->data['qo_handoff']=['store'=>0,'until'=>time()+60,'items'=>[123],'order'=>45];
$args=[['store_id'=>0,'products'=>[['cart_id'=>'123']]]];
$output=47;
$event->link($route,$args,$output);
$db->query("INSERT INTO oc_order SET order_id=47,store_id=0,order_status_id=5,total=333,currency_code='USD'");
$summary=$desk->listing(0,[],[5],$zone,['dashboard'=>1]);
foreach (['stats','trend'] as $part) {
	$usd=array_filter($summary[$part],fn($row)=>$row['currency_code']==='USD');
	verify(count($usd)===1 && (float)reset($usd)['revenue']===666.0 && (int)reset($usd)['paid']===1,"linked checkout in $part");
}
$db->query("INSERT INTO oc_order (order_id,store_id,currency_code)
	SELECT 1000+a.n+10*b.n+100*c.n+1000*d.n+10000*e.n,88,IF(a.n<5,'USD','EUR')
	FROM qo_digits a CROSS JOIN qo_digits b CROSS JOIN qo_digits c CROSS JOIN qo_digits d CROSS JOIN qo_digits e");
$db->query("INSERT INTO oc_ocn_quick_order_flow (order_id,store_id,created)
	SELECT order_id,store_id,UTC_TIMESTAMP() FROM oc_order WHERE store_id=88");
$start=microtime(true);
$bulk=$desk->listing(88,['page'=>'4000'],[5],$zone,['dashboard'=>1,'report'=>1]);
verify($bulk['total']===100000 && count($bulk['rows'])===25 && $bulk['pages']===4000 && count($bulk['trend'])===2 &&
	array_sum(array_column($bulk['stats'],'paid'))===100000 && (float)$bulk['trend'][0]['revenue']===10000000.0,
	'100000 requests, staff, currencies, trend, page 4000, '.round(1000*(microtime(true)-$start)).' ms');

// Exercise the public actions with a real OpenCart registry and disposable order data.
require_once "$package/catalog/controller/module/quick_order.php";
$fixture = new class {
	public array $server=['REQUEST_METHOD'=>'POST'], $post=[], $headers=[], $data=['customer_token'=>'example'], $view=[];
	public string $output='';
	public function getId(){return 7;}
	public function isLogged(){return true;}
	public function model($name){}
	public function language(...$args){}
	public function view($name,$data){$this->view=$data;return 'example';}
	public function getSetting(...$args){return ['module_quick_order_status'=>1,'module_quick_order_order_status_id'=>17,
		Sales::KEY=>['account'=>1,'api'=>1],Schedule::KEY=>['enabled'=>1]+Schedule::defaults()];}
	public function addHeader($value){$this->headers[]=$value;}
	public function setOutput($value){$this->output=$value;}
	public function link($name,...$args){return $name;}
	public function redirect($url){}
};
foreach (['load','model_setting_setting','customer','request','response','url','session'] as $key) $r->set($key,$fixture);
$r->set('model_checkout_order',$orderFixture);
foreach (['config_void_status_id'=>16,'config_processing_status'=>[2],'config_complete_status'=>[5],'config_timezone'=>'UTC'] as $key=>$value) $r->get('config')->set($key,$value);
$controller = new Opencart\Catalog\Controller\Extension\OcnQuickOrder\Module\QuickOrder($r);
$controller->exchange();
verify(in_array('HTTP/1.1 403 Forbidden',$fixture->headers,true),'exchange rejects missing credentials');
$key=bin2hex(random_bytes(24));
putenv("OCN_QO_API_TOKEN_0=$key");
$fixture->server+=['HTTPS'=>'on','HTTP_AUTHORIZATION'=>'Bearer '.$key];
$fixture->post=['action'=>'list'];
$controller->exchange();
putenv('OCN_QO_API_TOKEN_0');
verify(!empty(json_decode($fixture->output,true)['orders']),'authorized exchange reads store');
$data=['orders'=>[['view'=>'index.php?route=account/order.info&amp;order_id=39']]];
$event->account($route,$data);
verify($data['content_top']==='example' && $fixture->view['rows'][0]['editable'],'account owner sees active order');
$fixture->post=['order'=>'39','action'=>'cancel','ack'=>'1','revision'=>'1','csrf'=>'invalid'];
$controller->manage();
verify(isset($fixture->data['qo_account']) && !isset($fixture->data['qo_flash']),'account cancellation requires CSRF');
$fixture->post['csrf']=$fixture->view['csrf'];
$controller->manage();
verify($fixture->data['qo_flash']==='saved' && (int)$db->query("SELECT order_status_id FROM oc_order WHERE order_id=39")->row['order_status_id']===16,'owner cancellation with acknowledgment');
