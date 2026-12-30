<?php
// Only the isolated manager.php database, no live configuration.
use Opencart\System\Library\Extension\OcnQuickOrder\{Sales,Commerce};
if (PHP_SAPI!=='cli' || !getenv('QO_TEST_PASSWORD') || (int)($argv[2] ?? 0)<1024) exit(2);
const DB_PREFIX='oc_';
require $argv[1].'/system/library/db.php';
require $argv[1].'/system/library/db/mysqli.php';
require dirname(__DIR__).'/ocn_quick_order.ocmod/system/library/workflow.php';
$db = new \Opencart\System\Library\DB('mysqli','127.0.0.1','root',getenv('QO_TEST_PASSWORD'),'qo_protection_test',(int)$argv[2]);
$team = ['assign'=>1,'pool'=>[1,2],'callback'=>17,'sales'=>Sales::settings(['response'=>1,'redistribute'=>1])];
echo "ready\n";
if ($argv[3]==='transfer') {
	Sales::transfer($db,92,$team,new DateTimeImmutable());
	echo 'ok';
} else {
	$db->query('START TRANSACTION');
	try {
		(new Commerce($db,92))->reserve((int)$argv[3],[['product_id'=>123,'quantity'=>1,'option'=>[]]]);
		$db->query('COMMIT');
		echo 'reserved';
	} catch (DomainException) {
		$db->query('ROLLBACK');
		echo 'rejected';
	}
}
