<?php
// Called by mail-diagnostics.py. Mutates settings, customers and orders on disposable shops only.
if (PHP_SAPI !== 'cli' || $argc !== 5 || $argv[1] !== '--disposable') exit(1);
require $argv[2] . '/config.php';
if (!preg_match('~^http://127\.0\.0\.1:(\d+)/$~D', HTTP_SERVER, $port)
	|| DB_DATABASE !== 'qo' . $port[1] || DB_HOSTNAME !== '127.0.0.1' || DB_PREFIX !== 'oc_'
	|| !ctype_digit($argv[3]) || !is_file($argv[4])) throw new RuntimeException('Invalid disposable fixture');

$db = new mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int)DB_PORT);
$db->set_charset('utf8mb4');
$db->query("SET SESSION sql_mode=''");
// The vanilla 4.1.0.4 fixture uses UTC even when MariaDB runs in another zone.
$db->query("SET SESSION time_zone='+00:00'");
$events = $argv[4];
$log = DIR_LOGS . 'error.log';
$theme = one("SELECT value FROM oc_setting WHERE store_id=0 AND `key`='config_theme'") === 'ai_simple' ? 'ai_simple' : 'default';
if (one('SELECT COUNT(*) FROM oc_order') || one('SELECT COUNT(*) FROM oc_ocn_quick_order')) {
	throw new RuntimeException('Expected a fresh test shop');
}

function one(string $sql) {
	global $db;
	return $db->query($sql)->fetch_row()[0] ?? null;
}

function setting(string $key, $value): void {
	global $db;
	$code = str_starts_with($key, 'config_') ? 'config' : 'module_quick_order';
	$serialized = (int)is_array($value);
	$val = $db->real_escape_string($serialized ? json_encode($value, JSON_THROW_ON_ERROR) : (string)$value);
	$db->query("DELETE FROM oc_setting WHERE store_id=0 AND oc_setting.key='$key'");
	$db->query("INSERT INTO oc_setting SET store_id=0,code='$code',oc_setting.key='$key',value='$val',serialized=$serialized");
}

function http(string $route, ?array $post = null): string {
	global $curl;
	curl_setopt_array($curl, [CURLOPT_URL => HTTP_SERVER . 'index.php?route=' . $route,
		CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_USERAGENT => 'QA', CURLOPT_PROXY => '']
		+ ($post === null ? [CURLOPT_HTTPGET => true] : [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]));
	return (string)curl_exec($curl);
}

function sessionFor(string $code): void {
	global $curl, $lang, $db, $messages;
	$lang = $code;
	$_ = [];
	require __DIR__ . "/../ocn_quick_order.ocmod/catalog/language/$lang/module/quick_order.php";
	$messages = $_;
	$curl = curl_init();
	curl_setopt($curl, CURLOPT_COOKIEFILE, '');
	if ($lang === 'en-gb') {
		$email = bin2hex(random_bytes(6)) . '@example.test';
		$password = bin2hex(random_bytes(10));
		$hash = password_hash($password, PASSWORD_DEFAULT);
		$db->query("INSERT INTO oc_customer SET firstname='QA', lastname='Test', telephone='2025550141',
			email='$email', password='$hash', customer_group_id=2, status=1, date_added=NOW()");
		if (!preg_match('/login_token=([a-zA-Z0-9]+)/', http("account/login&language=$lang"), $m)) throw new RuntimeException('login page');
		$auth = json_decode(http("account/login.login&language=$lang&login_token=$m[1]", compact('email', 'password')), true);
		if (empty($auth['redirect'])) throw new RuntimeException('login rejected');
	}
}

function traceRow(array $data): void {
	global $theme, $lang;
	echo json_encode(['theme' => $theme, 'lang' => $lang] + $data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
	flush();
}

function form(string $phone): array {
	global $lang, $curl, $theme;
	$page = http("product/product&language=$lang&product_id=40");
	if (!preg_match('/ data-token="([^"]+)"/', $page, $m)
		|| !preg_match('/<label [^>]*for="input-qo-captcha"[^>]*>[^0-9]*(\d+) \+ (\d+)/u', $page, $q)
		|| str_contains($page, 'ocn_theme_ai_simple') !== ($theme === 'ai_simple')) {
		traceRow(['stage' => 'form', 'http' => curl_getinfo($curl, CURLINFO_HTTP_CODE), 'curl' => curl_errno($curl)]);
		throw new RuntimeException('form unavailable');
	}
	$data = ['product_id' => 40, 'quantity' => 1, 'quick_order_token' => $m[1], 'captcha' => $q[1] + $q[2],
		'name' => 'QA', 'telephone' => $phone, 'agree' => '1'];
	$quote = json_decode(http("extension/ocn_quick_order/module/quick_order.quote&language=$lang", $data), true);
	if (empty($quote['signature'])) {
		traceRow(['stage' => 'quote', 'http' => curl_getinfo($curl, CURLINFO_HTTP_CODE), 'curl' => curl_errno($curl),
			'response' => safeResponse($quote)]);
		throw new RuntimeException('quote failed');
	}
	return $data + ['signature' => $quote['signature']];
}

// Only report known translations and fields. Never dump cookies, phone hashes, POST data or raw HTML.
function safeResponse($json): array {
	global $messages;
	if (!is_array($json)) return ['type' => 'invalid_json'];
	$safe = array_intersect_key($json, array_flip(['retryable', 'form_changed']));
	$safe = array_filter($safe, 'is_bool');
	if (isset($json['order_id']) && is_numeric($json['order_id'])) $safe['order_id'] = (int)$json['order_id'];
	foreach ((array)($json['error'] ?? []) as $field => $value) {
		$key = array_search($value, $messages, true);
		$field = in_array($field, ['warning', 'captcha', 'quantity', 'option', 'telephone', 'agree'], true) ? $field : 'other';
		$safe['error'][$field] = $key ?: 'unclassified';
	}
	return $safe;
}

function counts(): array {
	return array_map(fn($t) => (int)one("SELECT COUNT(*) FROM oc_$t"), ['order','order_product','order_history','ocn_quick_order']);
}

function submit(string $case, array $data, string $expected, int $prior = 0): int {
	global $lang, $curl, $events, $log, $template, $db;
	$before = counts();
	$cursor = (int)one("SELECT MAX(id) FROM oc_ocn_quick_order_journal");
	$digits = preg_replace('/\D/', '', $data['telephone']);
	// The fixture has one store, one client IP and unformatted phones on accepted orders.
	$recent = $db->query("SELECT COUNT(IF(r.date_added>NOW()-INTERVAL 10 MINUTE,1,NULL)) ip,
		COUNT(IF(o.telephone='$digits' AND r.date_added>NOW()-INTERVAL 60 MINUTE,1,NULL)) phone,
		COUNT(IF(o.telephone='$digits' AND r.product_id=40 AND r.date_added>NOW()-INTERVAL 2 MINUTE,1,NULL)) pair
		FROM oc_ocn_quick_order r JOIN oc_order o ON o.order_id=r.order_id WHERE r.store_id=0")->fetch_assoc();
	$lines = count(file($events));
	clearstatcache();
	$offset = is_file($log) ? filesize($log) : 0;
	$raw = http("extension/ocn_quick_order/module/quick_order.submit&language=$lang", $data);
	$status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
	$json = json_decode($raw, true);
	$response = safeResponse($json);
	$id = $response['order_id'] ?? 0;
	$delta = array_map(fn($a, $b) => $a - $b, counts(), $before);
	$order = $id ? one("SELECT customer_group_id FROM oc_order WHERE order_id=$id") : null;
	$mail = array_map(fn($line) => json_decode($line, true), array_slice(file($events), $lines));
	$entries = [];
	foreach (explode("\n", is_file($log) ? file_get_contents($log, false, null, $offset) : '') as $line) {
		if (!trim($line)) continue;
		$entries[] = preg_match('/Quick order #\d+: manager mail failed \(recipient \d+\)/', $line, $match)
			? $match[0] : (str_contains($line, 'Quick order failed:') ? 'order_failed' : 'other');
	}
	$new = in_array($expected, ['create','smtp_failure'], true);
	$dbOK = $delta === array_fill(0, 4, (int)$new)
		&& (!$id || (int)$order === ($lang === 'en-gb' ? 2 : 1));
	$httpOK = $status === 200 && !curl_errno($curl) && match ($expected) {
		'create', 'smtp_failure' => $id > 0 && empty($response['error']),
		'replay' => $prior > 0 && $id === $prior && empty($response['error']),
		'limit' => !$id && ($response['error']['warning'] ?? '') === 'error_limit',
		'captcha' => !$id && isset($response['error']['captcha']),
	};
	$mailOK = $mail === ($new ? [['order' => $id, 'template' => $template, 'status' => $expected === 'smtp_failure' ? 550 : 250]] : []);
	$logOK = $entries === ($expected === 'smtp_failure' ? ["Quick order #$id: manager mail failed (recipient 1)"] : []);
	$limits = ['ip' => (int)one("SELECT value FROM oc_setting WHERE store_id=0 AND oc_setting.key='module_quick_order_limit_ip'"),
		'phone' => 3, 'pair' => 1];
	$active = array_keys(array_filter($limits, fn($limit, $scope) => $recent[$scope] >= $limit, ARRAY_FILTER_USE_BOTH));
	// error_limit also covers a changed phone with an old token. Check the fixture independently.
	$windowOK = $active === match ($case) {
		'first-phone', 'second-phone', 'third-phone', 'guest-retry', 'member-retry', 'retry-after-smtp-rejection' => ['pair'],
		'fourth-per-phone' => ['phone'],
		'ip-limit' => ['ip'],
		default => []
	};
	$journal = $db->query("SELECT store_id, product_id, order_id, result, mail, source FROM oc_ocn_quick_order_journal WHERE id > $cursor")->fetch_all(MYSQLI_ASSOC);
	$result = match ($case) {
		'changed-phone-old-token' => 'conflict',
		'fourth-per-phone' => 'limit_phone',
		'ip-limit' => 'limit_ip',
		default => match ($expected) {
			'create', 'smtp_failure' => 'created',
			'limit' => 'limit_product',
			default => $expected
		}
	};
	$delivery = match ($expected) { 'create' => 'sent', 'smtp_failure' => 'failed', default => 'none' };
	$journalOK = count($journal) === 1 && $journal[0]['source'] === 'product' && (int)$journal[0]['store_id'] === 0 && (int)$journal[0]['product_id'] === 40
		&& (int)$journal[0]['order_id'] === $id && $journal[0]['result'] === $result && $journal[0]['mail'] === $delivery;
	traceRow(['journal' => $journal, 'case' => $case, 'expected' => $expected, 'prior' => array_map('intval', $recent),
		'limits' => $limits, 'active' => $active,
		'http' => $status, 'curl' => curl_errno($curl), 'response' => $response,
		'db_delta' => array_combine(['orders','products','history','receipts'], $delta), 'group' => $order,
		'smtp' => $mail, 'log' => $entries, 'checks' => compact('httpOK','dbOK','mailOK','logOK','windowOK','journalOK')]);
	if (!$journalOK || !$dbOK || !$httpOK || !$mailOK || !$logOK || !$windowOK) throw new RuntimeException("Failed $case, see trace above");
	return $id;
}

foreach (['mail_engine'=>'smtp','mail_smtp_hostname'=>'127.0.0.1','mail_smtp_port'=>$argv[3],
	'mail_smtp_username'=>'fixture','mail_smtp_password'=>bin2hex(random_bytes(8)),'mail_smtp_timeout'=>3] as $key=>$value) setting("config_$key", $value);
foreach (['manager_status'=>1, 'manager_emails'=>'manager@example.test', 'manager_url'=>'https://shop.example.test/admin/index.php',
	'captcha'=>1, 'limit_ip'=>99, 'minutes_ip'=>10, 'limit_phone'=>3, 'minutes_phone'=>60,
	'limit_product'=>1, 'minutes_product'=>2, 'manager_templates'=>[]] as $key=>$value) setting("module_quick_order_$key", $value);
if (!one('SELECT COUNT(*) FROM oc_customer_group WHERE customer_group_id=2')) {
	$db->query("INSERT INTO oc_customer_group SET customer_group_id=2,approval=0,sort_order=2");
}
$db->query("INSERT INTO oc_product_discount SET product_id=40,customer_group_id=2,quantity=1,priority=0,type='F',price=77,date_start='2020-01-01',date_end='2035-01-01'");

$template = 'default';
$templates = [];
foreach (['ru-ru', 'en-gb'] as $code) {
	$_ = [];
	require __DIR__ . "/../ocn_quick_order.ocmod/catalog/language/$code/module/quick_order.php";
	$templates[$code] = $_['text_manager_body'] . "\nQA {order_id}";
}
setting('module_quick_order_manager_templates', $templates);
sessionFor('ru-ru');
submit('initial-guest', form('2025550116'), 'create');
sessionFor('en-gb');
submit('initial-member', form('2025550114'), 'create');
$template = 'custom';
$templates = [];
foreach (['ru-ru'=>'Быстрый заказ №','en-gb'=>'Quick order #'] as $code=>$title) {
	$templates[$code] = $title . "{order_id} — {store}\n{name} / {telephone}\n{product} × {quantity} = {total}\n{link}";
}
setting('module_quick_order_manager_templates', $templates);
sessionFor('ru-ru');
$post = form('2025550141');
$first = submit('custom-guest', $post, 'create');
submit('guest-retry', $post, 'replay', $first);
sessionFor('en-gb');
foreach (['first-phone'=>'2025550116', 'second-phone'=>'2025550114', 'third-phone'=>'(202) 555-0141'] as $case=>$phone) {
	submit($case, form($phone), 'limit');
}
$post = form('2025550150');
submit('wrong-captcha', ['captcha'=>'0'] + $post, 'captcha');
$second = submit('custom-member', $post, 'create');
submit('member-retry', $post, 'replay', $second);
submit('changed-phone-old-token', ['telephone'=>'2025550151'] + $post, 'limit');
foreach ([1,2] as $round) {
	$db->query("UPDATE oc_ocn_quick_order SET date_added=NOW()-INTERVAL 3 MINUTE");
	submit("product-window-expired-$round", form('2025550141'), 'create');
}
$db->query("UPDATE oc_ocn_quick_order SET date_added=NOW()-INTERVAL 3 MINUTE");
submit('fourth-per-phone', form('2025550141'), 'limit');
setting('module_quick_order_limit_ip', 5);
submit('ip-limit', form('2025550152'), 'limit');
setting('module_quick_order_limit_ip', 99);
$templates['en-gb'] .= "\nQA-REJECT";
setting('module_quick_order_manager_templates', $templates);
$post = form('2025550152');
$id = submit('smtp-rejection', $post, 'smtp_failure');
submit('retry-after-smtp-rejection', $post, 'replay', $id);
