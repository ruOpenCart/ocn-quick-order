<?php
use Opencart\System\Library\Extension\OcnQuickOrder\Commerce;
$commerce = new Commerce($db,91);
$lines = [['product_id'=>40,'quantity'=>10,'option'=>[['product_option_value_id'=>13]]]];
try { $commerce->reserve(181,$lines); verify(false,'reservation without transaction'); }
catch (LogicException) { verify($stock()===[10,10],'outside transaction leaves stock alone'); }
$db->query('START TRANSACTION');
$commerce->reserve(181,$lines);
$db->query('COMMIT');
verify($stock()===[0,0],'last units reserved for product and variant');
$db->query('START TRANSACTION');
try { $commerce->reserve(182,$lines); verify(false,'double reservation'); }
catch (DomainException) { $db->query('ROLLBACK'); verify(true,'second reservation rejected'); }
$db->query('UPDATE oc_ocn_quick_order_hold SET expires=UTC_TIMESTAMP()');
$db->query('START TRANSACTION');
$commerce->release(181);
$db->query('ROLLBACK');
verify($stock()===[0,0],'release respects outer transaction');
$commerce->expire(17);
$commerce->expire(17);
verify($stock()===[10,10],'repeat expiration returns stock once');
$db->query('START TRANSACTION');
$commerce->reserve(181,$lines);
$db->query('COMMIT');
Commerce::drain($db,91);
Commerce::drain($db,91);
verify($stock()===[10,10],'drain before rollback');
$db->query("ALTER TABLE oc_product ADD date_available DATE DEFAULT '2001-01-01'");
$db->query("ALTER TABLE oc_product_option_value ADD product_option_id INT DEFAULT 2");
$db->query("CREATE TEMPORARY TABLE oc_product_option(product_option_id INT,product_id INT,required INT)");
$db->query("CREATE TEMPORARY TABLE oc_product_to_store(product_id INT,store_id INT)");
$db->query("INSERT INTO oc_product_to_store VALUES(40,91)");
$db->query("UPDATE oc_customer SET email='qa@example.test'");
$sent = 0;
$deliver = function($id,$email) use (&$sent) { $sent++; return true; };
$commerce->watch(7,40,'qa@example.test',true);
$commerce->watch(7,40,'qa@example.test',false);
$commerce->notify($deliver);
verify(!$sent,'waitlist withdrawal');
$commerce->watch(7,40,'qa@example.test',true);
$commerce->notify($deliver);
$commerce->notify($deliver);
verify($sent===1,'one restock alert after two cron runs');

$db->query("UPDATE oc_order SET telephone='1111111111' WHERE order_id IN (181,182)");
$db->query("UPDATE oc_order SET customer_id=0 WHERE order_id=182");
$card = $commerce->client(181,[5],['memo'=>'Demo','tags'=>'VIP, VIP','client_rev'=>'0','person'=>'7']);
verify($card['tags']==='VIP' && in_array(182,$card['matches']) && !in_array(182,array_column($card['history'],'order_id')),'shared phone is not identity');
verify(empty($commerce->client(182,[5],[])['memo']),'guest does not inherit account notes');
try { $commerce->client(181,[5],['memo'=>'Stale','tags'=>'','client_rev'=>'2','person'=>'7']); verify(false,'stale profile'); }
catch (DomainException) { verify(true,'stale profile rejected'); }
$db->query("UPDATE oc_ocn_quick_order_client SET updated=UTC_TIMESTAMP()-INTERVAL 91 DAY");
$commerce->expire(17);
verify(empty($commerce->client(181,[5],[])['memo']),'90 day profile retention');

$nodes = [1=>['test'=>'created','yes'=>'2'],2=>['test'=>'total','amount'=>100,'yes'=>'mail1','no'=>'urgent','delay'=>30]];
$graph = \Opencart\System\Library\Extension\OcnQuickOrder\Sales::tree($nodes);
verify(\Opencart\System\Library\Extension\OcnQuickOrder\Sales::trace($graph,'created',100)===['path'=>['1 ✓','2 ✓'],'action'=>'mail1','delay'=>30],'trace path, threshold and delay');
verify(\Opencart\System\Library\Extension\OcnQuickOrder\Sales::trace($graph,'created',99)['action']==='urgent' && \Opencart\System\Library\Extension\OcnQuickOrder\Sales::trace($graph,'done',100)['action']==='stop','alternate path and stop on closure');
$nodes[2]['yes']='1';
try { \Opencart\System\Library\Extension\OcnQuickOrder\Sales::tree($nodes); verify(false,'cycle'); } catch (InvalidArgumentException) { verify(true,'reject automation cycle'); }

$db->query("CREATE TEMPORARY TABLE `oc_return` (order_id INT)");
$db->query("INSERT INTO oc_return VALUES(184)");
$db->query("UPDATE oc_order SET order_status_id=5,total=10.5 WHERE order_id IN (181,183)");
$db->query("INSERT INTO oc_order_product(order_id,order_product_id,name,quantity,product_id) VALUES(181,20,'Item',1,40),(183,21,'Item',2,40)");
$plan = ['economy'=>1,'costs'=>'40=2.125','ads'=>'*=3'];
$report = $desk->economics(91,$plan,[5]);
verify(count($report)===1 && $report[0]['income']==='21.0000' && $report[0]['margin']==='11.6250' &&
	(int)$report[0]['returns']===1 && (int)$report[0]['again_count']===1 && $report[0]['roas']==700,'base currency, repeat, returns, linked destination and ROAS');
verify($desk->economics(91,['costs'=>'']+$plan,[5])[0]['margin']===null,'missing costs do not mean zero');
$report[0]['source_name']='=1+1';
verify(str_contains($desk->csv($report,['source']),"'=1+1"),'CSV escapes spreadsheet formulas');

if (!getenv('QO_SKIP_LOAD')) {
	$db->query("INSERT INTO oc_order SET order_id=190,store_id=92,order_status_id=17");
	$db->query("INSERT INTO oc_ocn_quick_order_flow SET store_id=92,order_id=190,created=UTC_TIMESTAMP()-INTERVAL 31 MINUTE");
	$db->query("INSERT INTO oc_ocn_quick_order_call SET store_id=92,order_id=190,manager_id=1,outcome='open',note='',revision=1");
	// Expose the original shared fixture to the parent and both worker connections.
	$db->query('DROP TEMPORARY TABLE oc_product');
	$db->query('ALTER TABLE oc_product ADD PRIMARY KEY(product_id),ADD quantity INT,ADD subtract INT,ENGINE=InnoDB');
	$db->query('INSERT INTO oc_product(product_id,quantity,subtract) VALUES(123,1,1)');
	foreach (['transfer','reserve'] as $mode) {
		$db->query('START TRANSACTION');
		$db->query($mode==='transfer' ? 'SELECT * FROM oc_ocn_quick_order_call WHERE order_id=190 FOR UPDATE' : 'SELECT * FROM oc_product FOR UPDATE');
		$workers=[];
		for ($i=0;$i<2;$i++) {
			$proc = proc_open([PHP_BINARY,__DIR__.'/worker.php',$core,$argv[3],$mode==='transfer' ? $mode : (string)(191+$i)],
				[1=>['pipe','w']],$pipes);
			$workers[]=[$proc,$pipes[1]];
		}
		foreach ($workers as [$proc,$out]) if (trim(fgets($out))!=='ready') throw new RuntimeException('worker startup');
		usleep(200000);
		$db->query('COMMIT');
		$replies=[];
		foreach ($workers as [$proc,$out]) {
			$replies[]=stream_get_contents($out);
			fclose($out);
			if (proc_close($proc)!==0) throw new RuntimeException('worker failed');
		}
		sort($replies);
		if ($mode==='transfer') verify($replies===['ok','ok'] && $db->query("SELECT 1 FROM oc_ocn_quick_order_activity WHERE store_id=92 AND action='transfer'")->num_rows===1,'concurrent cron transfers once');
		else verify($replies===['rejected','reserved'],'concurrent last unit has one winner');
	}
	$start = microtime(true);
	$db->query("UPDATE oc_order SET order_status_id=17 WHERE store_id=88");
	$db->query("UPDATE oc_ocn_quick_order_flow SET created=UTC_TIMESTAMP()-INTERVAL 31 MINUTE WHERE store_id=88");
	$batch=$desk->listing(88,['page'=>'4000','state'=>'expired'],[5],$zone91,$sla);
	verify($batch['total']===100000 && count($batch['rows'])===25 && (int)$batch['responseStats']['expired']===100000,
		'100000 filtered response deadlines, page 4000, '.round(1000*(microtime(true)-$start)).' ms including setup');
}
