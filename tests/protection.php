<?php
// Loaded by manager.php <upload> --protection <port>. Empty, disposable local DB only.
use Opencart\System\Library\Extension\OcnQuickOrder\Protection;
use Opencart\Admin\Model\Extension\OcnQuickOrder\QuickOrder as Editor;
use Opencart\Catalog\Model\Extension\OcnPrivacy\Other\Consent;
use OcnUpdater\Schema;

if (!isset($model, $argv[3]) || (int)$argv[3] < 1024) exit(1);
require "$core/system/library/db.php";
require "$core/system/library/db/mysqli.php";
require "$core/system/helper/general.php";
require "$package/admin/model/quick_order.php";
require "$package/admin/controller/event/order.php";
require dirname(__DIR__, 2) . '/privacy/ocn_privacy.ocmod/catalog/model/other/consent.php';
require dirname(__DIR__, 2) . '/updater/ocn_updater.ocmod/system/library/schema.php';
$db = new Opencart\System\Library\DB('mysqli', '127.0.0.1', 'root', (string)getenv('QO_TEST_PASSWORD'), 'qo_protection_test', $argv[3]);
if ($db->query('SHOW TABLES')->num_rows) throw new RuntimeException('Expected empty qo_protection_test');
if (getenv('QO_PREVIOUS_PACKAGE')) {
	// Run both versions in separate PHP processes to avoid reusing loaded classes.
	foreach (['seed','upgrade','rollback'] as $mode) {
		$job = proc_open([PHP_BINARY,__DIR__.'/upgrade.php',$core,$argv[3],$mode],[],$pipes);
		verify(proc_close($job)===0,"1.22 to 1.23 workflow $mode");
	}
}
$r->set('db', $db);
$editor = new Editor($r);
$meta = json_decode(file_get_contents("$package/install.json"), true, 512, JSON_THROW_ON_ERROR);
$schema = new Schema($db);
foreach (['1.21.0', '1.22.0', '1.23.0'] as $from) {
	verify($schema->plan($meta['code'], $from, $meta) === [], "1.23 updater preserves existing tables from $from");
}
$analytics = json_decode(file_get_contents(__DIR__ . '/schema-1.15.0.json'), true, 512, JSON_THROW_ON_ERROR);
$meta = json_decode(file_get_contents(__DIR__ . '/schema-1.7.0.json'), true, 512, JSON_THROW_ON_ERROR);
foreach ($meta['ocn_schema']['from'] as $from) {
	$journalPlan = $schema->plan($meta['code'], $from, $meta);
	$schema->apply($journalPlan, false, false);
	$schema->verify($journalPlan, true);
	$schema->apply($journalPlan, true, false);
	$schema->verify($journalPlan, false);
	verify(true, "journal update and empty rollback from $from");
}
$meta = json_decode(file_get_contents(__DIR__ . '/schema-1.4.0.json'), true, 512, JSON_THROW_ON_ERROR);
foreach ($meta['ocn_schema']['from'] as $version) {
	$plan = $schema->plan($meta['code'], $version, $meta);
	$schema->apply($plan, false, false);
	$schema->verify($plan, true);
	$schema->apply($plan, true, false);
	$schema->verify($plan, false);
	verify(true, "schema and empty rollback $version");
}
$schema->apply($journalPlan, false, false);
$db->query("INSERT INTO oc_ocn_quick_order_journal (store_id, product_id, result) VALUES (0, 1, 'created')");
try {
	$schema->apply($journalPlan, true, false);
	throw new LogicException('Populated journal was dropped');
} catch (RuntimeException $e) {
	verify($e->getMessage() === 'data', 'rollback refuses populated journal table');
}
foreach ($analytics['ocn_schema']['from'] as $from) {
	$analyticsPlan = $schema->plan($analytics['code'], $from, $analytics);
	$schema->apply($analyticsPlan, false, false);
	$schema->verify($analyticsPlan, true);
	verify($db->query("SELECT id FROM oc_ocn_quick_order_journal WHERE source IS NULL")->num_rows === 1, "legacy source unknown from $from");
	$schema->apply($analyticsPlan, true, false);
	$schema->verify($analyticsPlan, false);
}
$db->query('DELETE FROM oc_ocn_quick_order_journal');
$editor->ensureTable();
$schema->verify($analyticsPlan, true);
$schema->apply($analyticsPlan, true, false);
$schema->apply($journalPlan, true, false);
$editor->ensureTable();
$editor->ensureTable();
$schema->verify($analyticsPlan, true);
verify(true, 'fresh install and manual upgrade match analytics migration');
$schema->verify($plan, true);
verify(true, 'repeated setup matches updater');
$db->query('CREATE TABLE oc_product (product_id INT, master_id INT, price DECIMAL(10,2))');
$db->query('INSERT INTO oc_product VALUES (1,0,10)');
$db->query('CREATE TABLE oc_product_discount (product_id INT, customer_group_id INT, quantity INT, priority INT, price INT, type CHAR(1), date_start DATE, date_end DATE)');
$db->query('CREATE TABLE oc_product_option_value (product_id INT, product_option_value_id INT)');
$db->query('CREATE TABLE oc_product_to_download (product_id INT)');
$config->set('config_language', 'en-gb');
$config->set('config_language_id', 1);
require "$package/catalog/language/en-gb/module/quick_order.php";
foreach ($_ as $key=>$value) $lang->set($key, $value);
function signedForm(): array {
	global $model;
	$form = $model->form(1);
	$post = ['quick_order_token'=>$form['token'],'name'=>'QA','telephone'=>'2025550101','agree'=>'1','product_id'=>1,'quantity'=>2];
	if ($form['captcha'] !== '') $post['captcha'] = (string)array_sum(explode(' + ', $form['captcha']));
	$post['signature'] = $model->process($post, false)['signature'];
	return $post;
}
function rejected(array $post, string $reason): bool {
	global $model;
	try { $model->process($post, true); } catch (DomainException $e) { return $e->getMessage() === $reason; }
	return false;
}
function latestAttempt(): array {
	global $db;
	return $db->query('SELECT * FROM oc_ocn_quick_order_journal ORDER BY id DESC LIMIT 1')->row;
}
$plain = signedForm();
verify(!latestAttempt(), 'form and quote are not logged');
verify(!isset($plain['captcha']) && Protection::read([]) === Protection::DEFAULTS, 'upgrade keeps original defaults');
$forged = str_replace('-product.', '-home.', $plain['quick_order_token']);
verify(rejected(['quick_order_token'=>$forged] + $plain, 'changed') && !latestAttempt(), 'source bound to form');
verify(rejected($plain + ['website'=>'bot'], 'warning') && latestAttempt()['source'] === 'product', 'honeypot');
foreach (['home','category','search','manufacturer','special','wishlist','other'] as $section) {
	$listing = $model->form(1, true, $section);
	verify(rejected(['quick_order_token'=>$listing['token'], 'website'=>'bot'] + $plain, 'warning') && latestAttempt()['source'] === $section, "listing source $section");
}
$s->settings['module_quick_order_captcha'] = 1;
verify(rejected($plain, 'form_changed'), 'captcha enabled after page load');
$post = signedForm();
verify(isset($model->process(['captcha'=>'0'] + $post, true)['error']['captcha']), 'wrong captcha');
verify(latestAttempt()['result'] === 'captcha', 'captcha diagnosis');
verify(!$db->query('SELECT * FROM oc_ocn_quick_order')->num_rows, 'invalid submissions leave no receipt');
verify(rejected(['signature'=>'invalid'] + $post, 'changed') && latestAttempt()['result'] === 'quote', 'stale quote diagnosis');
verify(rejected(['quantity'=>6] + $post, 'maximum') && latestAttempt()['result'] === 'stock', 'stock diagnosis');
verify($model->process($post, true)['order_id'] === 42, 'order without Privacy');
verify(latestAttempt()['result'] === 'created' && latestAttempt()['mail'] === 'disabled', 'order without notification');
verify($model->process($post, true)['order_id'] === 42, 'retry precedes limits');
verify(latestAttempt()['result'] === 'replay' && latestAttempt()['mail'] === 'none', 'replay does not send');
verify(rejected(['telephone'=>'2025550102'] + $post, 'limit') && latestAttempt()['result'] === 'conflict', 'phone change distinguished from limits');
$db->query('UPDATE oc_ocn_quick_order SET date_added=DATE_SUB(NOW(),INTERVAL 5 MINUTE)');
foreach (['product','phone','ip'] as $type) {
	$s->settings["module_quick_order_limit_$type"] = '1';
	$s->settings["module_quick_order_minutes_$type"] = '9';
	verify(rejected(signedForm(), 'limit') && latestAttempt()['result'] === "limit_$type", "limit $type");
	$s->settings["module_quick_order_minutes_$type"] = '4';
	$s->history = false;
	try {
		$model->process(signedForm(), true);
		throw new LogicException('Expected test rollback');
	} catch (RuntimeException $e) {
		verify($e->getMessage() === 'Order history creation failed', "expired $type window allows next order");
	} finally {
		$s->history = true;
	}
	$s->settings["module_quick_order_limit_$type"] = '10';
}
$db->query('UPDATE oc_ocn_quick_order SET order_id=39,date_added=DATE_SUB(NOW(),INTERVAL 3 DAY)');
$db->query('INSERT INTO oc_ocn_quick_order_consent (store_id,order_id,consent_id) VALUES (0,39,4),(1,40,5)');
$db->query("INSERT INTO oc_ocn_quick_order SELECT 'old',1,1,40,1,ip_hash,phone_hash,date_added FROM oc_ocn_quick_order WHERE order_id=39");
$s->settings['module_quick_order_retention_days'] = '2';
$s->privacyInstalled = true;
$r->set('model_extension_ocn_privacy_other_consent', new Consent($r));
foreach (['status','consent_status','consent_information_id'] as $key) $config->set('other_privacy_' . $key, 1);
$post = signedForm();
$s->policy = 'New revision';
verify(rejected($post, 'form_changed'), 'policy changed before submission');
$post = signedForm();
$model->process($post, true);
$s->policy = 'Later revision';
$model->process($post, true);
verify(!$s->log && $db->query('SELECT * FROM oc_ocn_consent')->num_rows === 1, 'one consent even after retry');
$row = $db->query('SELECT t.description FROM oc_ocn_quick_order_consent q JOIN oc_ocn_consent c USING(consent_id,consent_text_id) JOIN oc_ocn_consent_text t USING(consent_text_id) WHERE q.order_id=42')->row;
verify($row['description'] === 'New revision', 'accepted text associated with order');
foreach (['oc_ocn_quick_order','oc_ocn_quick_order_consent'] as $table) {
	verify(array_map('intval', array_column($db->query("SELECT order_id FROM $table ORDER BY order_id")->rows,'order_id')) === [40,42], "expiry scoped to store in $table");
}
try {
	$schema->apply($plan, true, false);
	throw new LogicException('Expected rollback protection');
} catch (RuntimeException $e) {
	verify($e->getMessage() === 'data', 'updater blocks rollback with links');
}
$db->query('UPDATE oc_ocn_quick_order SET order_id=41 WHERE order_id=42');
$db->query('UPDATE oc_ocn_quick_order_consent SET order_id=41 WHERE order_id=42');
$db->query("CREATE TRIGGER qa_consent BEFORE INSERT ON oc_ocn_consent FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='private failure'");
verify($model->process(signedForm(), true)['order_id'] === 42, 'Privacy failure keeps order');
verify($editor->consentFailures(0) === [42] && !$editor->consentFailures(1) && !str_contains(implode('', $s->log), 'private failure'), 'store warning without private details');
require __DIR__ . '/journal.php';
$r->set('load', new class { public function language(...$args) {} });
require "$package/admin/language/en-gb/module/quick_order.php";
foreach ($_ as $key=>$value) $lang->set('ocn_quick_order_' . $key, $value);
$args = ['orders'=>array_map(fn($id)=>['order_id'=>$id,'order_status'=>'Pending'], [41,42,43])];
$route = 'sale/order_list';
(new Opencart\Admin\Controller\Extension\OcnQuickOrder\Event\Order($r))->badge($route, $args);
verify(str_contains($args['orders'][0]['order_status'], 'Consent #') && str_contains($args['orders'][1]['order_status'], 'Check consent') && $args['orders'][2]['order_status'] === 'Pending', 'consent badges and normal order');
require __DIR__ . '/automation.php';
