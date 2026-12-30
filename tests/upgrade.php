<?php
// Launched only on the temporary database by tests/protection.php.
use Opencart\System\Library\Extension\OcnQuickOrder\{Workflow,Commerce,Sales};
if (PHP_SAPI!=='cli' || !getenv('QO_TEST_PASSWORD') || !getenv('QO_PREVIOUS_PACKAGE') || (int)($argv[2] ?? 0)<1024) exit(2);
const DB_PREFIX='migration_';
require $argv[1].'/system/library/db.php';
require $argv[1].'/system/library/db/mysqli.php';
$mode=$argv[3];
$root=$mode==='upgrade' ? dirname(__DIR__).'/ocn_quick_order.ocmod' : getenv('QO_PREVIOUS_PACKAGE');
$version=json_decode(file_get_contents($root.'/install.json'),true)['version'];
if ($version!==($mode==='upgrade' ? '1.23.0' : '1.22.0')) throw new RuntimeException('fixture version');
require $root.'/system/library/workflow.php';
$db = new \Opencart\System\Library\DB('mysqli','127.0.0.1','root',getenv('QO_TEST_PASSWORD'),'qo_protection_test',(int)$argv[2]);
Workflow::install($db);
if ($mode==='seed') {
	$db->query("CREATE TABLE migration_product (product_id INT PRIMARY KEY,quantity INT,subtract INT) ENGINE=InnoDB");
	$db->query("INSERT INTO migration_product VALUES(1,1,1)");
	$db->query("CREATE TABLE migration_config (data TEXT)");
	$settings = $db->escape(json_encode([Sales::KEY=>Sales::settings(['monitor'=>1,'profile'=>1])]));
	$db->query("INSERT INTO migration_config VALUES('$settings')");
	$db->query("INSERT INTO migration_ocn_quick_order_flow SET store_id=1,order_id=11,created=UTC_TIMESTAMP()");
} elseif ($mode==='upgrade') {
	$db->query('START TRANSACTION');
	(new Commerce($db,1))->reserve(11,[['product_id'=>1,'option'=>[],'quantity'=>1]]);
	$db->query('COMMIT');
	Workflow::install($db);
	if (!$db->query('SELECT 1 FROM migration_product WHERE quantity=0')->num_rows) throw new RuntimeException('lost hold');
	Commerce::drain($db,1);
}
$data = Workflow::read(json_decode($db->query("SELECT data FROM migration_config")->row['data'],true));
if (!$data['sales']['monitor'] || !$data['sales']['profile'] || !empty($data['sales']['reserve'])
	|| !$db->query('SELECT 1 FROM migration_ocn_quick_order_flow WHERE store_id=1 AND order_id=11')->num_rows
	|| !$db->query('SELECT 1 FROM migration_product WHERE quantity=1')->num_rows) throw new RuntimeException('workflow compatibility');
