<?php
// Called by protection.php in an empty disposable database only.
use Opencart\System\Library\Extension\OcnQuickOrder\Journal;

verify(Journal::days([]) === 30 && Journal::days(['module_quick_order_journal_days'=>'3650']) === 3650, 'retention default and upper bound');
foreach (['0','-1','3651','1.5',[],true] as $bad) {
	verify(Journal::days(['module_quick_order_journal_days'=>$bad]) === null, 'invalid retention rejected');
}
try {
	$schema->apply($analyticsPlan, true, false);
	throw new LogicException('Populated source was dropped');
} catch (RuntimeException $e) {
	verify($e->getMessage() === 'data', 'rollback refuses populated source');
}
$table = 'oc_ocn_quick_order_journal';
verify(array_column($db->query("SHOW COLUMNS FROM $table")->rows, 'Field') ===
	['id','store_id','product_id','order_id','result','mail','date_added','source'], 'only event metadata is stored');
$db->query("CREATE TABLE oc_order (order_id INT,store_id INT)");
$db->query("INSERT INTO oc_order VALUES (42,0),(43,1)");
Journal::record($db, 1, 90, 43, 'created', 'sent', 30);
$db->query("UPDATE $table SET date_added=NOW()-INTERVAL 2 DAY");
Journal::record($db, 0, 91, 42, 'created', 'partial', 1);
$rows = $editor->journal(0, [], true);
verify($rows['total'] === 1 && $editor->journal(1, [], false)['total'] === 1, 'retention scoped to store');
verify((int)$rows['rows'][0]['order_id'] === 42 && !(int)$editor->journal(0, [], false)['rows'][0]['order_id'], 'order visibility');
Journal::record($db, 0, 92, 43, 'created', 'sent', 30);
verify(!(int)$editor->journal(0, [], true)['rows'][0]['order_id'], 'foreign order not linked');
for ($n=0; $n<21; $n++) Journal::record($db, 0, 91, 0, 'stock', 'none', 30);
$day = substr(latestAttempt()['date_added'], 0, 10);
$filter = ['from'=>$day, 'to'=>$day, 'product_id'=>'91', 'result'=>'stock', 'page'=>'2'];
$list = $editor->journal(0, $filter, true);
verify($list['total'] === 21 && count($list['rows']) === 1 && $list['pages'] === 2, 'date product result and paging');
$stats = $list['statistics'];
verify($stats === ['attempts'=>22,'created'=>1,'rejected'=>21,'conversion'=>4.55,'replay'=>0,'resends'=>0,'reasons'=>['stock'=>21]],
	'conversion across pages ignores the outcome filter and includes all matching submissions');
verify($editor->journal(0, ['result'=>'created'] + $filter, false)['statistics'] === $stats,
	'order permissions and result selection do not affect statistics');
verify($editor->journal(0, ['to'=>'2001-01-01'], false)['statistics']['conversion'] === null, 'empty period has no conversion');
verify($editor->journal(1, [], false)['statistics']['conversion'] === 100.0, 'statistics limited to one store');
foreach ([['from'=>'2026-02-30'],['from'=>'2026-05-02','to'=>'2026-05-01'],['product_id'=>'1 OR 1'],['page'=>'0'],['result'=>[]],['result'=>'unknown'],['source'=>[]],['source'=>'invalid']] as $bad) {
	try {
		$editor->journal(0, $bad, false);
		throw new LogicException('Bad filter accepted');
	} catch (InvalidArgumentException $e) {}
}
verify(true, 'invalid filters rejected');
Journal::record($db, 0, 93, 0, 'captcha', 'none', 30);
$editor->clearJournal(0, $list['through']);
verify($editor->journal(0, [], true)['total'] === 1 && $editor->journal(1, [], true)['total'] === 1, 'clear retains newer and foreign events');
verify($db->query('SELECT * FROM oc_ocn_quick_order')->num_rows && $db->query('SELECT * FROM oc_ocn_quick_order_consent')->num_rows && $db->query('SELECT * FROM oc_order')->num_rows === 2, 'clear keeps receipts, consent links and orders');
verify($editor->journal(0, [], false)['statistics']['conversion'] === 0.0, 'after clear only a rejection remains');
foreach (['replay','customer','resend_manager','resend_customer'] as $event) {
	Journal::record($db, 0, 94, 42, $event, 'failed', 30);
}
$stats = $editor->journal(0, ['product_id'=>'94'], false)['statistics'];
verify($stats['conversion'] === null && !$stats['attempts'] && $stats['replay'] === 1 && $stats['resends'] === 2,
	'replayed forms and mail, including failed resends, are not attempts');
Journal::record($db, 0, 94, 42, 'created', 'failed', 30);
Journal::record($db, 0, 94, 0, 'fields', 'none', 30);
Journal::record($db, 0, 94, 0, 'limit_product', 'none', 30);
Journal::record($db, 0, 94, 0, 'fields', 'none', 30);
$stats = $editor->journal(0, ['product_id'=>'94','result'=>'replay'], false)['statistics'];
verify($stats['conversion'] === 25.0 && $stats['reasons'] === ['fields'=>2, 'limit_product'=>1],
	'failed mail does not cancel an order, rejection counts sorted by frequency');
$unknown = $editor->journal(0, ['source'=>'unknown'], false);
verify($unknown['sources'][0]['item'] === 'unknown' && $unknown['sources'][0]['attempts'] === 5, 'unknown source excludes mail and replay');
foreach (range(100, 111) as $id) Journal::record($db, 0, $id, 0, 'stock', 'none', 30, 'home');
Journal::record($db, 0, 111, 42, 'created', 'failed', 30, 'home');
Journal::record($db, 0, 111, 42, 'replay', 'none', 30, 'home');
Journal::record($db, 0, 111, 42, 'customer', 'sent', 30, 'home');
Journal::record($db, 1, 111, 42, 'created', 'sent', 30, 'home');
Journal::record($db, 0, 111, 42, 'created', 'sent', 30, 'search');
$rank = $editor->journal(0, ['result'=>'stock','source'=>'home'], false);
verify(count($rank['products']) === 10 && (int)$rank['products'][9]['item'] === 108 && $rank['sources'][0]['attempts'] === 13, 'stable top ten, store and source, result only affects events');
verify($rank['products'][0]['conversion'] === 50.0 && $rank['products'][0]['rejected'] === 1 && $rank['total'] === 12, 'conversion excludes replays and customer mail');
$pair = $editor->journal(0, ['product_id'=>'111','source'=>'search'], false);
verify($pair['total'] === 1 && $pair['sources'][0]['conversion'] === 100.0 && !$pair['rows'][0]['order_id'], 'combined filters respect order access');
verify(!$editor->journal(0, ['to'=>'2001-01-01'], false)['products'], 'date range also restricts ranking');
$today = $db->query("SELECT CURDATE() AS today, DATE_SUB(CURDATE(), INTERVAL 1 DAY) AS yesterday")->row;
$filters = ['product_id'=>'111','source'=>'home','from'=>$today['today'],'to'=>$today['today']];
$chart = $editor->journal(0, $filters, false);
verify($chart['trend'][$today['today']]['conversion'] === 50.0 && $chart['previous']['last'] === $today['yesterday']
	&& $chart['previous']['attempts'] === 0, 'chart excludes replay and email, compares equal calendar intervals');
$csv = $editor->journal(0, $filters + ['export'=>'csv','result'=>'created'], false);
verify(count($csv['events']) === 1 && !$csv['events'][0]['order_id'], 'CSV filters and access');
$db->query("CREATE TRIGGER fail_journal BEFORE INSERT ON $table FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='private error'");
try {
	$s->privacyInstalled = false;
	$s->settings['module_quick_order_information_id'] = 1;
	$sample = signedForm();
	verify($model->process($sample, true)['order_id'] === 42 && $model->process($sample, true)['order_id'] === 42, 'storage failure preserves order and replay');
	verify(!str_contains(implode('', $s->log), 'private error'), 'storage error redacted');
} finally {
	$db->query('DROP TRIGGER fail_journal');
}
