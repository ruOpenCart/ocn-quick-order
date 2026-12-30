<?php
// Loaded by automation.php on an empty disposable database.
use Opencart\System\Library\Extension\OcnQuickOrder\{Workflow,Sales,Service,Schedule,Jobs};

$db->query("ALTER TABLE oc_order ADD date_modified DATETIME DEFAULT CURRENT_TIMESTAMP, ADD customer_id INT DEFAULT 7, ADD invoice_no INT DEFAULT 0, ADD PRIMARY KEY(order_id)");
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
$legacyDigest=hash('sha256',$ticket);
verify(!$db->query("SELECT order_id FROM oc_ocn_quick_order_link WHERE purpose='checkout' AND digest='$legacyDigest'")->num_rows,'1.20 cannot consume new checkout ticket');
$legacyTicket=bin2hex(random_bytes(32));
$legacyDigest=hash('sha256',$legacyTicket);
$db->query("UPDATE oc_ocn_quick_order_link SET digest='$legacyDigest' WHERE order_id=45 AND purpose='checkout'");
try { Sales::redeem($db,0,$legacyTicket,'checkout',$handoff,fn()=>null,45); verify(false,'legacy checkout'); }
catch (InvalidArgumentException) { verify(true,'reissue required after upgrade'); }
$ticket=Sales::issue($db,0,45,1,'checkout',$handoff);
$configFixture = new class {
	public function get($key){return match($key){'config_void_status_id'=>16,'config_order_status_id','payment_cod_order_status_id'=>1,default=>[2,5]};}
};
$orderFixture = new class($db) {
	public function __construct(private object $db){}
	public int $calls=0;
	public function addHistory($id,$status,$comment,$notify){
		if ($notify) throw new RuntimeException('duplicate notification');
		$this->calls++;$this->db->query("UPDATE oc_order SET order_status_id=$status WHERE order_id=$id");}
};
$attempt = '';
$convert = function($id) use ($db,&$attempt) {
	$row=Service::pending($db,0,$id,17,7);
	$attempt=Service::begin($db,0,$id);
};
try {
	Sales::redeem($db,0,$ticket,'checkout',$handoff,function($id) use ($convert){$convert($id);throw new DomainException();},45);
	verify(false,'rollback');
} catch (DomainException) {
	verify((int)Service::pending($db,0,45,17,7)['revision']===1,'handoff rollback');
}
verify(Sales::redeem($db,0,$ticket,'checkout',$handoff,$convert,45)===45 &&
	$db->query("SELECT order_id FROM oc_order WHERE order_status_id=17 AND order_id=45")->num_rows===1,'abandonment preserves source');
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
$active=$calls->agenda(0,['desk'=>'1','order'=>'45'],$zone,1,0,$editorSales)['current'];
verify($active['editable'] && $active['in_checkout'],'unfinished request can be resumed');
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
$old=$attempt;
$ticket=Sales::issue($db,0,45,1,'checkout',$handoff);
Sales::redeem($db,0,$ticket,'checkout',$handoff,$convert,45);
$session=['store'=>0,'until'=>time()+60,'items'=>[123],'order'=>45];
$r->get('session')->data['qo_handoff']=$session+['attempt'=>$old];
$args=[['store_id'=>0,'products'=>[['cart_id'=>'123']]]];
$output=47;
$event->link($route,$args,$output);
$db->query("INSERT INTO oc_order SET order_id=47,store_id=0,order_status_id=0,total=333,currency_code='USD'");
$finish=fn()=>Service::complete($db,$configFixture,$orderFixture,0,47,17);
verify(!$finish(),'previous tab cannot claim new attempt');
$r->get('session')->data['qo_handoff']=$session+['attempt'=>$attempt];
$changed=[['store_id'=>0,'products'=>[['cart_id'=>124]]]];
$event->link($route,$changed,$output);
verify((int)$db->query("SELECT COUNT(*) n FROM oc_ocn_quick_order_link WHERE purpose='attempt' AND order_id=45")->row['n']===1,'different cart cannot bind draft');
$r->get('session')->data['qo_handoff']=$session+['attempt'=>$attempt];
$event->link($route,$args,$output);
$r->get('session')->data['qo_handoff']=$session+['attempt'=>$attempt];
$other=48;
$event->link($route,$args,$other);
verify((int)$db->query("SELECT COUNT(*) n FROM oc_ocn_quick_order_link WHERE digest='".Service::draft(0,47)."'")->row['n']===1,'second tab cannot overwrite draft');
verify(!$finish() && Service::pending($db,0,45,17)['outcome']==='later','draft preserves original callback');
$db->query("ALTER TABLE oc_order_product ADD product_id INT DEFAULT 40");
$db->query("CREATE TEMPORARY TABLE oc_order_option (order_id INT,order_product_id INT,product_option_id INT,product_option_value_id INT)");
$db->query("INSERT INTO oc_order_product VALUES(45,2,'Demo',2,40),(47,3,'Demo',3,40)");
$db->query("INSERT INTO oc_order_option VALUES(45,2,1,13),(47,3,1,14)");
$db->query("UPDATE oc_order SET order_status_id=5 WHERE order_id=47");
verify(!$finish(),'quantity mismatch prevents conversion');
$db->query("UPDATE oc_order_product SET quantity=2 WHERE order_id=47");
verify(!$finish(),'option mismatch prevents conversion');
$db->query("UPDATE oc_order_option SET product_option_value_id=13 WHERE order_id=47");
$db->query("UPDATE oc_order SET order_status_id=10 WHERE order_id=47");
verify(!$finish(),'failed checkout remains open');
$db->query("UPDATE oc_order SET order_status_id=5 WHERE order_id=47");
verify($finish() && !$finish() && $orderFixture->calls===1,'single conversion without customer notification');
verify((int)$db->query("SELECT COUNT(*) n FROM oc_ocn_quick_order_activity WHERE action='converted' AND order_id=45")->row['n']===1,'single conversion log');
verify(!$calls->agenda(0,['desk'=>'1','order'=>'45'],$zone,1,0,$editorSales)['current']['editable'],'void order locked in card');
$summary=$desk->listing(0,[],[5],$zone,['dashboard'=>1]);
foreach (['stats','trend'] as $part) {
	$usd=array_filter($summary[$part],fn($row)=>$row['currency_code']==='USD');
	verify(count($usd)===1 && (float)reset($usd)['revenue']===666.0 && (int)reset($usd)['paid']===1,"linked checkout in $part");
}
$db->query("UPDATE oc_order SET date_added=CURDATE()-INTERVAL 2 DAY WHERE order_id=45");
$db->query("UPDATE oc_ocn_quick_order_flow SET utm='{\"source\":\"shop\"}' WHERE order_id=45");
$comparison=$desk->listing(0,[],[5],$zone,['insights'=>1])['comparison'];
$source=array_values(array_filter($comparison['channel'],fn($r)=>$r['segment']==='shop'));
verify(count($source)===1 && (int)$source[0]['linked']===1 && (float)$source[0]['average']===666.0 && $source[0]['recent'],'linked order counted once by source and currency');
$db->query("UPDATE oc_order SET date_added=CURDATE()-INTERVAL 31 DAY WHERE order_id=45");
$previous=$desk->listing(0,[],[5],$zone,['insights'=>1])['comparison']['overall'];
verify(count(array_filter($previous,fn($r)=>!$r['recent'] && (float)$r['revenue']===666.0))===1,'previous complete period');
if (!getenv('QO_SKIP_LOAD')) {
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
}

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

// Exercise the actual OpenCart stock and status transitions, with no outbound mail transport.
require_once "$core/catalog/model/checkout/order.php";
$db->query("ALTER TABLE oc_order_product ADD master_id INT DEFAULT 0");
$db->query("CREATE TEMPORARY TABLE oc_order_history (id INT AUTO_INCREMENT PRIMARY KEY,order_id INT,order_status_id INT,notify INT,comment TEXT,date_added DATETIME)");
$db->query("CREATE TEMPORARY TABLE oc_product (product_id INT, quantity INT, subtract INT)");
$db->query("DROP TABLE oc_product_option_value");
$db->query("CREATE TABLE oc_product_option_value (product_option_value_id INT, quantity INT, subtract INT)");
$db->query("INSERT INTO oc_product VALUES(40,10,1)");
$db->query("INSERT INTO oc_product_option_value VALUES(13,8,1)");
$db->query("INSERT INTO oc_order (order_id,store_id,order_status_id) VALUES(51,0,17),(52,0,0)");
$db->query("INSERT INTO oc_order_product VALUES(51,51,'Demo',2,40,0),(52,52,'Demo',2,40,0)");
$db->query("INSERT INTO oc_order_option VALUES(51,51,1,13),(52,52,1,13)");
$native=new class($r) extends \Opencart\Catalog\Model\Checkout\Order {
	public function getOrder(int $order_id): array {return $this->db->query("SELECT * FROM oc_order WHERE order_id=$order_id")->row;}
	public function getSubscriptions(int $order_id): array {return [];}
	public function getTotals(int $order_id): array {return [];}
};
$r->set('model_checkout_order',$native);
$r->set('model_account_customer',new class {public function getCustomer($id){return ['safe'=>1];}});
$r->set('cache',new class {public function delete($key){}});
foreach (['module_quick_order_status'=>1,'module_quick_order_sales'=>['checkout'=>1],'module_quick_order_order_status_id'=>17] as $k=>$v) $r->get('config')->set($k,$v);
Workflow::created($db,0,51,Workflow::read([]),[]);
$attempt=Service::begin($db,0,51);
$r->get('session')->data['qo_handoff']=['store'=>0,'order'=>51,'until'=>time()+100,'items'=>[123],'attempt'=>$attempt];
$output=52;
$args=[['store_id'=>0,'products'=>[['cart_id'=>123]]]];
$event->link($route,$args,$output);
$stock=fn()=>array_map('intval',array_values($db->query("SELECT (SELECT quantity FROM oc_product) p,(SELECT quantity FROM oc_product_option_value) v")->row));
verify($stock()===[10,8],'abandoned draft reserves no stock');
$output=$native->addHistory(52,2,'',false);
$args=[52,2];
$event->completed($route,$args,$output);
$event->completed($route,$args,$output);
verify($stock()===[8,6],'only native order subtracts product and option once');
verify($db->query("SELECT * FROM oc_order_history")->num_rows===2 &&
	$db->query("SELECT * FROM oc_order_history WHERE order_id=51 AND order_status_id=16 AND notify=0")->num_rows===1,'one silent source closure after two callbacks');

$db->query("ALTER TABLE oc_product ADD minimum INT DEFAULT 1, ADD status INT DEFAULT 1");
$db->query("ALTER TABLE oc_order_option ADD type VARCHAR(12) DEFAULT 'select'");
$posted = [['product_id'=>'40','quantity'=>'2']];
$calls->verifyItems(51,$posted);
verify(true,'editor verifies stored products and options');
foreach (['oc_product','oc_product_option_value'] as $target) {
	$db->query("UPDATE $target SET quantity=1");
	try { $calls->verifyItems(51,$posted); verify(false,'insufficient stock'); }
	catch (\DomainException) { verify(true,'editor rejects insufficient '.$target); }
	$db->query("UPDATE $target SET quantity=10");
}
try { $calls->verifyItems(51,[['product_id'=>'40','quantity'=>'1']]); verify(false,'wrong quantity'); }
catch (\DomainException) { verify(true,'editor rejects silently skipped units'); }

require __DIR__ . '/outreach.php';

// First response is independent of the next scheduled call.
foreach ([['response_minutes'=>0],['response_minutes'=>10081],['redistribute'=>1]] as $bad) {
	try { Sales::settings($bad); verify(false,'invalid response settings'); }
	catch (InvalidArgumentException) { verify(true,'invalid response settings rejected'); }
}
$sla = Sales::settings(['response'=>1,'redistribute'=>1]) + ['callback'=>17];
$clock = new DateTimeImmutable('now',new DateTimeZone('UTC'));
$team = ['assign'=>1,'pool'=>[1,2],'callback'=>17,'sales'=>$sla];
foreach (range(181,188) as $id) {
	$db->query("INSERT INTO oc_order SET order_id=$id,store_id=91,order_status_id=17");
	$db->query("INSERT INTO oc_ocn_quick_order_flow SET store_id=91,order_id=$id,created=UTC_TIMESTAMP()-INTERVAL 30 MINUTE");
	$db->query("INSERT INTO oc_ocn_quick_order_call SET store_id=91,order_id=$id,manager_id=1,outcome='open',note='',revision=1");
}
$db->query("UPDATE oc_ocn_quick_order_flow SET created=UTC_TIMESTAMP() WHERE order_id=182");
$db->query("UPDATE oc_ocn_quick_order_flow SET first_action=UTC_TIMESTAMP() WHERE order_id=183");
$db->query("UPDATE oc_order SET order_status_id=5 WHERE order_id=184");
$db->query("UPDATE oc_order SET invoice_no=1 WHERE order_id=185");
$db->query("UPDATE oc_ocn_quick_order_call SET outcome='declined' WHERE order_id=186");
$db->query("INSERT INTO oc_ocn_quick_order_handoff SET store_id=91,order_id=187,checkout_id=184,created=UTC_TIMESTAMP()");
$db->query("DELETE FROM oc_ocn_quick_order_call WHERE order_id=188");
$zone91 = new DateTimeZone('Asia/Tokyo');
$view = $desk->listing(91,['state'=>'expired'],[5],$zone91,$sla);
verify($view['total']===2 && array_map('intval',$view['responseStats'])===['waiting'=>3,'expired'=>2,'unassigned'=>1],'response excludes handled, invoiced, linked and closed orders');
verify($desk->listing(91,['manager'=>'1','state'=>'unanswered'],[5],$zone91,$sla)['total']===2,'response manager filter');
verify(!$desk->listing(91,[],[5],$zone91)['responseStats'],'response off by default');
Sales::transfer($db,91,['pool'=>[1]]+$team,$clock);
verify(!$db->query("SELECT * FROM oc_ocn_quick_order_activity WHERE store_id=91")->num_rows,'no transfer to same owner');
for ($i=0;$i<2;$i++) Sales::transfer($db,91,$team,$clock);
verify($db->query("SELECT * FROM oc_ocn_quick_order_call WHERE order_id=181 AND manager_id=2 AND due_utc IS NULL AND revision=2")->num_rows===1 &&
	$db->query("SELECT * FROM oc_ocn_quick_order_activity WHERE store_id=91 AND action='transfer'")->num_rows===1,'first response transfer once without a scheduled call');

require __DIR__ . '/commerce.php';
