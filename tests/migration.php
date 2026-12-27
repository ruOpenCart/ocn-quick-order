<?php
// php tests/migration.php <path to disposable OpenCart upload>
// All test data lives in temporary tables on one connection.
if (PHP_SAPI !== 'cli' || empty($argv[1])) exit(1);
require $argv[1] . '/config.php';
require DIR_SYSTEM . 'engine/registry.php';
require DIR_SYSTEM . 'engine/model.php';
require DIR_SYSTEM . 'library/db/mysqli.php';
require __DIR__ . '/../ocn_quick_order.ocmod/admin/model/migrate.php';

$db = new Opencart\System\Library\DB\MySQLi(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int)DB_PORT);
$registry = new Opencart\System\Engine\Registry();
$registry->set('db', $db);
$log = new class {
	public array $errors = [];
	public function write(string $message): void { $this->errors[] = $message; }
};
$registry->set('log', $log);
$model = new Opencart\Admin\Model\Extension\OcnQuickOrder\Migrate($registry);
$ext = DB_PREFIX . 'extension';
$groups = DB_PREFIX . 'user_group';
$db->query("CREATE TEMPORARY TABLE `$ext` (extension VARCHAR(64), type VARCHAR(32), code VARCHAR(64)) ENGINE=InnoDB");
$db->query("CREATE TEMPORARY TABLE `$groups` (user_group_id INT PRIMARY KEY, name VARCHAR(64), permission TEXT) ENGINE=InnoDB");
function verify(bool $ok, string $name): void {
	if (!$ok) throw new RuntimeException($name);
	echo "OK $name\n";
}
$old = 'extension/ocn_theme_ai_simple/module/quick_order';
$new = 'extension/ocn_quick_order/module/quick_order';
$db->query("INSERT INTO $ext SET extension='ocn_theme_ai_simple',type='module',code='quick_order'");
foreach ([1 => 'access', 2 => 'modify'] as $id => $right) {
	$permission = $db->escape(json_encode([$right => [$old]]));
	$db->query("INSERT INTO $groups SET user_group_id=$id, name='QA', permission='$permission'");
}
$owner = fn() => $db->query("SELECT extension FROM $ext")->row['extension'];
// Induce a write failure after the owner changes, before permissions can be saved.
$db->query("ALTER TABLE $groups ADD CONSTRAINT qa_fail CHECK (permission NOT LIKE '%ocn_quick_order%')");
verify($model->run() === 'none' && $owner() === 'ocn_theme_ai_simple' && count($log->errors) === 1, 'rollback on permission error');
$db->query("ALTER TABLE $groups DROP CONSTRAINT qa_fail");
verify($model->run() === 'done' && $owner() === 'ocn_quick_order', 'legacy owner migrated');
verify($model->run() === 'none', 'idempotent migration');
foreach ([1 => 'access', 2 => 'modify'] as $id => $right) {
	$row = $db->query("SELECT permission FROM $groups WHERE user_group_id=$id")->row;
	verify(json_decode($row['permission'], true) === [$right => [$old, $new]], "preserve $right only");
}
$db->query("UPDATE $ext SET extension='another_vendor'");
verify($model->run() === 'foreign' && $owner() === 'another_vendor', 'foreign owner preserved');
