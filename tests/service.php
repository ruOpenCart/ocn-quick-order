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
