<?php
// Run through manager.php --protection on its disposable database only.
use Opencart\System\Library\Extension\OcnQuickOrder\{Workflow,Fields,Jobs,Sales,Service};
require "$package/system/library/jobs.php";
require "$package/admin/model/desk.php";
$db->query("ALTER TABLE oc_order ADD total DECIMAL(12,4) DEFAULT 100, ADD currency_value DECIMAL(12,4) DEFAULT 2,
	ADD currency_code CHAR(3) DEFAULT 'EUR', ADD order_status_id INT DEFAULT 5, ADD date_added DATETIME DEFAULT CURRENT_TIMESTAMP,
	ADD firstname VARCHAR(20),ADD lastname VARCHAR(20),ADD telephone VARCHAR(20),ADD email VARCHAR(20)");
$db->query("CREATE TABLE oc_user (user_id INT,user_group_id INT,username VARCHAR(30),status INT)");
$db->query("CREATE TABLE oc_user_group (user_group_id INT,permission TEXT)");
$route = 'extension/ocn_quick_order/module/quick_order';
$permissions = json_encode(['access'=>[$route,'sale/order'],'modify'=>[$route]]);
$db->query("INSERT INTO oc_user_group VALUES (1,'$permissions')");
$db->query("INSERT INTO oc_user VALUES (1,1,'one',1),(2,1,'two',1),(3,1,'off',0)");
$settings = Workflow::settings(['assign'=>1,'pool'=>[1,2,3],'crm'=>1,'utm'=>1,'email'=>1,'telegram'=>1]);
verify(Workflow::managers($db)===[1=>'one',2=>'two'],'active managers only');
$fields = Fields::custom([]);
$fields['extra_1'] = ['enabled'=>1,'kind'=>'select','options_ru'=>"Да\nНет",'options_en'=>"Yes\nNo",'en-gb'=>'Test','ru-ru'=>'Тест'] + $fields['extra_1'];
$fields['extra_2'] = ['mask'=>'##-##','depends'=>'extra_1','equals'=>'1'] + $fields['extra_2'];
verify(Fields::custom([Fields::CUSTOM=>$fields]) !== null && Fields::accepts($fields['extra_2'],'12-34')
	&& !Fields::accepts($fields['extra_2'],'1A-34') && !Fields::accepts($fields['extra_1'],'3'),'mask and options');
$legacy = Fields::legacy($fields);
verify(count($legacy['extra_1'])===5 && !$legacy['extra_1']['enabled'] && Fields::custom([Fields::CUSTOM=>$legacy,Fields::VARIANTS=>$fields])!==null,'old field shape retained');
$fields['extra_2']['depends']='extra_2';
verify(Fields::custom([Fields::CUSTOM=>$fields])===null,'recursive condition rejected');
$db->query("DELETE FROM oc_ocn_quick_order_flow");
foreach ([42,42] as $id) Workflow::created($db,0,$id,$settings,['analytics'=>'1','utm_source'=>'demo','utm_term'=>'private@example.test']);
Workflow::created($db,1,43,$settings,['utm_source'=>'demo']);
$desk = new Opencart\Admin\Model\Extension\OcnQuickOrder\Desk($r);
$zone = new DateTimeZone('UTC');
$data = $desk->listing(0,['manager'=>'2'],[5],$zone);
verify($data['total']===1 && $data['rows'][0]['tags']===['source'=>'demo'] && (float)$data['stats'][0]['revenue']===200.0,'assignment, UTM and converted revenue once');
verify(!$desk->listing(1,[],[1],$zone)['rows'][0]['tags'],'no tracking without consent');
try {
	$desk->change(0,['action'=>'done','items'=>[42=>'1',43=>'1']]);
	throw new LogicException('store');
} catch (InvalidArgumentException) {
	verify((int)$desk->listing(0,[],[5],$zone)['rows'][0]['revision']===1,'cross-store batch rollback');
}
$desk->change(0,['action'=>'owner','owner'=>'1','items'=>[42=>'1']]);
$db->query("UPDATE oc_ocn_quick_order_call SET due_utc=UTC_TIMESTAMP()+INTERVAL 15 MINUTE WHERE order_id=42");
$queue = new Jobs($db);
$sent = [];
$transport = function ($job,$row) use (&$sent) {
	$sent[]=$job['channel'].'-'.$job['kind'];
	if ($job['channel']==='crm') {
		verify(!isset(Jobs::payload(0,$row,false)['customer']),'CRM contacts off');
		if (!$job['attempts']) return ['retry',503];
	}
	return ['accepted',200];
};
$queue->tick(0,$settings,$transport);
$queue->tick(0,$settings,$transport);
sort($sent);
verify($sent===['crm-created','email-before','telegram-before'],'one job per channel, no repeated reminder');
$db->query("UPDATE oc_ocn_quick_order_job SET available=UTC_TIMESTAMP() WHERE store_id=0");
$db->query("UPDATE oc_ocn_quick_order_call SET due_utc=UTC_TIMESTAMP()-INTERVAL 1 MINUTE WHERE order_id=42");
$sent=[];
$queue->tick(0,$settings,$transport);
sort($sent);
verify($sent===['crm-created','email-late','telegram-late'],'CRM retry and overdue reminders');
$desk->change(0,['action'=>'done','items'=>[42=>'2']]);
$sent=[];
$queue->tick(0,$settings,$transport);
verify(!$sent && !$desk->listing(0,['state'=>'late'],[5],$zone)['total'],'completed call silent');
verify($desk->listing(0,['state'=>'done'],[5],$zone)['stats'][0]['minutes']!==null,'first handling measured');

require_once "$package/admin/model/calls.php";
$calls = new Opencart\Admin\Model\Extension\OcnQuickOrder\Calls($r);
$db->query("UPDATE oc_order SET telephone='+1 (202) 555-0100' WHERE order_id=42");
putenv('OCN_QO_SIP_DOMAIN_0=pbx.example.test');
$desk->change(0,['action'=>'urgent','items'=>[42=>'3']],2);
verify($desk->listing(0,['priority'=>'urgent'],[5],$zone)['total']===1 && !$desk->listing(1,['priority'=>'urgent'],[5],$zone)['total'],'priority by store');
try {
	$desk->change(0,['action'=>'open','items'=>[42=>'3']],1);
	throw new LogicException('revision');
} catch (InvalidArgumentException) {
	verify($desk->listing(0,['state'=>'done'],[5],$zone)['total']===1,'stale card rejected');
}
$desk->change(0,['action'=>'open','items'=>[42=>'4']],1);
$input=['order'=>'42','desk'=>1];
$row=$calls->agenda(0,$input+['dial'=>'sip'],$zone,2)['current'];
verify($row['sip']==='sip:+12025550100@pbx.example.test' && $row['tel']==='tel:+12025550100'
	&& array_column(array_slice($row['activity'],0,3),'action')===['sip','open','urgent']
	&& !str_contains(json_encode($row['activity']),'5550100'),'dial and card history without phone');
putenv('OCN_QO_SIP_DOMAIN_0');
verify(!isset($calls->agenda(0,$input,$zone)['current']['sip']),'SIP requires configured PBX');

$desk->change(0,['action'=>'missed','items'=>[42=>'5']],1,120);
verify((int)$db->query("SELECT TIMESTAMPDIFF(MINUTE,UTC_TIMESTAMP(),due_utc) AS minutes FROM oc_ocn_quick_order_call WHERE order_id=42")->row['minutes']>=119,'missed call rescheduled');
$db->query("INSERT INTO oc_order SET order_id=44,store_id=0");
Workflow::created($db,0,44,$settings+['balanced'=>1,'initial'=>15],[]);
$next=$db->query("SELECT manager_id,due_utc FROM oc_ocn_quick_order_call WHERE order_id=44")->row;
verify((int)$next['manager_id']===2 && !empty($next['due_utc']),'least loaded manager and initial call');

$now = new DateTimeImmutable('2026-12-28 09:00:00',new DateTimeZone('Europe/Paris'));
$sales = Sales::settings(['shifts'=>1,'late'=>30,'roster'=>[
	['id'=>1,'days'=>'12345','time'=>'09:00-18:00','backup'=>2],
	['id'=>2,'days'=>'12345','time'=>'08:00-17:00']
],'automation'=>1,'rules'=>[
	['type'=>'total','value'=>'100','action'=>'urgent'],
	['type'=>'time','value'=>'00:00-24:00','action'=>'normal']
]]);
verify(Sales::available($sales,[1,2],$now)===[1,2] && Sales::available($sales,[1,2],$now,1)===[2],'shift boundaries and backup');
verify(!Sales::available($sales,[1,2],$now->modify('+5 days')) && !Sales::available($sales,[1,2],$now->modify('+9 hours')),'weekend and shift end');
foreach ([['roster'=>[['id'=>1,'days'=>'0','time'=>'09:00-18:00']]],['rules'=>[['type'=>'total','action'=>'urgent','value'=>'1x']]],['late'=>10081]] as $invalid) {
	try { Sales::settings($invalid); verify(false,'invalid settings'); } catch (InvalidArgumentException) { verify(true,'invalid sales settings rejected'); }
}
$db->query("UPDATE oc_ocn_quick_order_call SET manager_id=1,due_utc=UTC_TIMESTAMP()-INTERVAL 31 MINUTE WHERE order_id=44");
for ($i=0;$i<2;$i++) {
	Sales::transfer($db,0,$settings+['sales'=>$sales],$now);
	Sales::apply($db,0,44,$sales,'created',$now);
}
verify($db->query("SELECT * FROM oc_ocn_quick_order_call WHERE manager_id=2 AND order_id=44")->num_rows===1 &&
	$db->query("SELECT * FROM oc_ocn_quick_order_activity WHERE order_id=44 AND action='transfer'")->num_rows===1,'one overdue transfer');
verify(array_column($db->query("SELECT action FROM oc_ocn_quick_order_activity WHERE order_id=44 AND action IN ('normal','urgent')")->rows,'action')===['urgent'],'first matching priority once');

$contact = Sales::settings(['profile'=>1,'confirm'=>1,'message'=>1]);
$db->query("UPDATE oc_order SET telephone='+12025550100' WHERE order_id IN (43,44)");
$card = $calls->agenda(0,$input+['dial'=>'wa','issue'=>'confirm'],$zone,1,0,$contact)['current'];
verify(array_column($card['related'],'order_id')==[44,42] && $card['activity'][0]['action']==='wa','phone normalization and tenant isolation');
$noop = static function(){ throw new RuntimeException(); };
$token = Sales::issue($db,0,42,1,'confirm',$contact);
foreach ([[1,$token,'confirm'],[0,$token,'reorder'],[0,$card['ticket'],'confirm']] as [$shop,$value,$kind]) {
	try { Sales::redeem($db,$shop,$value,$kind,$contact,$noop,42); verify(false,'link scope'); }
	catch (InvalidArgumentException) { verify(true,'wrong store, action or replaced token rejected'); }
}
try { Sales::redeem($db,0,$token,'confirm',$contact,$noop,43); verify(false,'order mismatch'); }
catch (InvalidArgumentException) { verify(true,'order number bound to customer action'); }
verify(Sales::redeem($db,0,$token,'confirm',$contact,$noop,42)===42,'customer confirmation');
try { Sales::redeem($db,0,$token,'confirm',$contact,$noop,42); verify(false,'replay'); }
catch (InvalidArgumentException) { verify(true,'replay rejected'); }
$token = Sales::issue($db,0,42,1,'reorder',$contact);
try { Sales::redeem($db,0,$token,'reorder',$contact,$noop,42); } catch (RuntimeException) {}
verify($db->query("SELECT 1 FROM oc_ocn_quick_order_link WHERE order_id=42")->num_rows===1,'failed cart preserves link');
$db->query("UPDATE oc_ocn_quick_order_link SET expires=UTC_TIMESTAMP()-INTERVAL 1 MINUTE");
try { Sales::redeem($db,0,$token,'reorder',$contact,$noop,42); verify(false,'expired'); }
catch (InvalidArgumentException) { verify(true,'expiry enforced'); }

$report = Sales::settings(['report'=>1,'monitor'=>1]);
$change = ['order'=>'44','save'=>'1','manager'=>'2','revision'=>'2','note'=>'','outcome'=>'declined','reason'=>'price'];
$calls->agenda(0,$change,$zone,1,0,$report);
$data = $desk->listing(0,[],[5],$zone,$report);
verify($data['reasons'][0]['reason']==='price' && $data['reasons'][0]['n']==1 &&
	array_sum(array_column($data['stats'],'confirmed'))===1 && array_sum(array_column($data['stats'],'declined'))===1,'funnel, confirmation and reason counted once');
$change['revision']='3';
unset($change['reason']);
$calls->agenda(0,$change,$zone,1,0,$report);
verify($desk->listing(0,[],[5],$zone,$report)['reasons'][0]['reason']==='unspecified','old reason not carried forward');
$db->query("UPDATE oc_ocn_quick_order_job SET state='sending', updated=UTC_TIMESTAMP()-INTERVAL 31 MINUTE");
verify($desk->listing(0,[],[5],$zone,$report)['health']['stuck']>0,'monitor sees stalled deliveries');
$desk->change(0,['recover'=>'1'],1,0,$report);
verify(!$db->query("SELECT 1 FROM oc_ocn_quick_order_job WHERE store_id=0 AND state<>'unknown'")->num_rows &&
	$db->query("SELECT 1 FROM oc_ocn_quick_order_job WHERE store_id=1 AND state='sending'")->num_rows>0,'recovery isolated, no automatic resend');

$db->query("CREATE TEMPORARY TABLE qo_digits (n INT)");
$db->query("INSERT INTO qo_digits VALUES(0),(1),(2),(3),(4),(5),(6),(7),(8),(9)");
$db->query("INSERT INTO oc_ocn_quick_order_journal (store_id,product_id,order_id,result,mail,date_added,source)
	SELECT 8,40,0,'created','sent',NOW(),'product' FROM qo_digits a CROSS JOIN qo_digits b CROSS JOIN qo_digits c CROSS JOIN qo_digits d");
$start = microtime(true);
$deep = $editor->journal(8,['page'=>'500'],true);
verify($deep['total']===10000 && count($deep['rows'])===20 && $deep['rows'][0]['id']-$deep['rows'][19]['id']===19,
	'10000 events, page 500, ' . round(1000*(microtime(true)-$start)) . ' ms');

require __DIR__ . '/service.php';
