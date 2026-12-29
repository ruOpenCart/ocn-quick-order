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
