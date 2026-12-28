<?php
// Called by protection.php in an empty disposable database only.
use Opencart\System\Library\Extension\OcnQuickOrder\Journal;

verify(Journal::days([]) === 30 && Journal::days(['module_quick_order_journal_days'=>'3650']) === 3650, 'retention default and upper bound');
foreach (['0','-1','3651','1.5',[],true] as $bad) {
	verify(Journal::days(['module_quick_order_journal_days'=>$bad]) === null, 'invalid retention rejected');
}
try {
	$schema->apply($journalPlan, true, false);
	throw new LogicException('Populated journal was dropped');
} catch (RuntimeException $e) {
	verify($e->getMessage() === 'data', 'rollback refuses populated diagnostics');
}
$table = 'oc_ocn_quick_order_journal';
verify(array_column($db->query("SHOW COLUMNS FROM $table")->rows, 'Field') ===
	['id','store_id','product_id','order_id','result','mail','date_added'], 'only event metadata is stored');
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
foreach ([['from'=>'2026-02-30'],['from'=>'2026-05-02','to'=>'2026-05-01'],['product_id'=>'1 OR 1'],['page'=>'0'],['result'=>[]],['result'=>'unknown']] as $bad) {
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
