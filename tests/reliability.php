<?php
// Loaded by fixed-tax.php on a disposable store only. The second port must serve
// the same store and sessions. This creates orders and simulates a history failure.
if (!isset($db, $shop, $base, $language, $argv[3])) exit(1);
$second = filter_var($argv[3], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
if (!$second || $second == $port) throw new RuntimeException('Expected a second HTTP worker port');
$route = "index.php?route=extension/ocn_quick_order/module/quick_order.";
$submit = $route . "submit&language=$language";
function requestData(int $id, string $phone): array {
	global $shop, $language;
	$page = http($shop, "index.php?route=product/product&language=$language&product_id=$id");
	if (!preg_match('/ data-token="([^"]+)"/', $page, $m)) throw new RuntimeException("No form for $id");
	return ['product_id' => $id, 'quick_order_token' => html_entity_decode($m[1]), 'quantity' => 1,
		'name' => 'QA', 'telephone' => $phone, 'agree' => '1'];
}
function preview(array $data): array {
	global $shop, $route, $language;
	return json_decode(http($shop, $route . "quote&language=$language", $data), true, 512, JSON_THROW_ON_ERROR);
}
function sendOrder(array $data): array {
	global $shop, $submit;
	return json_decode(http($shop, $submit, $data), true, 512, JSON_THROW_ON_ERROR);
}
function signedOrder(int $id, string $phone): array {
	$data = requestData($id, $phone);
	return $data + ['signature' => preview($data)['signature']];
}
function counts(): array {
	return array_map(fn($table) => (int)one("SELECT COUNT(*) FROM oc_$table"), ['order', 'order_product', 'order_history', 'ocn_quick_order']);
}

$db->query('DELETE FROM oc_ocn_quick_order');
$phone = '2025550100';
$data = signedOrder(40, $phone);
$before = counts();
$lock = hash('sha256', one('SELECT DATABASE()') . ':oc_ocn_quick_order:0');
if (!one("SELECT GET_LOCK('$lock', 1)")) throw new RuntimeException('Cannot simulate lock contention');
try {
	check(!empty(sendOrder($data)['retryable']) && counts() === $before, 'busy store allows explicit retry', counts());
} finally {
	one("SELECT RELEASE_LOCK('$lock')");
}
$db->query('UPDATE oc_product SET price=102 WHERE product_id=40');
check(isset(sendOrder($data)['error']) && counts() === $before, 'price change requires confirmation', counts());
$db->query('UPDATE oc_product SET price=101 WHERE product_id=40');

$db->query("CREATE TRIGGER qo_fail_history BEFORE INSERT ON oc_order_history FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='QA history failure'");
try {
	check(isset(sendOrder($data)['error']) && counts() === $before, 'history failure rolls back order and receipt', counts());
} finally {
	$db->query('DROP TRIGGER qo_fail_history');
}

// Send the same session and payload through independent PHP workers.
$multi = curl_multi_init();
$workers = [];
foreach ([$base, str_replace(":$port/", ":$second/", $base)] as $address) {
	$worker = curl_init($address . $submit);
	curl_setopt_array($worker, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
		CURLOPT_USERAGENT => 'Mozilla/5.0 QA', CURLOPT_POSTFIELDS => http_build_query($data)]);
	foreach (curl_getinfo($shop, CURLINFO_COOKIELIST) as $cookie) curl_setopt($worker, CURLOPT_COOKIELIST, $cookie);
	curl_multi_add_handle($multi, $worker);
	$workers[] = $worker;
}
do {
	if (curl_multi_exec($multi, $running) !== CURLM_OK) throw new RuntimeException('Parallel submit failed');
	if ($running) curl_multi_select($multi);
} while ($running);
$ids = [];
foreach ($workers as $worker) {
	$ids[] = json_decode(curl_multi_getcontent($worker), true)['order_id'] ?? 0;
	curl_multi_remove_handle($multi, $worker);
}
$after = counts();
check($ids[0] && $ids[0] === $ids[1] && $after === array_map(fn($n) => $n + 1, $before), 'parallel requests create one order', $ids);
$db->query('UPDATE oc_product SET quantity=0 WHERE product_id=40');
try {
	check($ids[0] && (sendOrder($data)['order_id'] ?? 0) === $ids[0] && counts() === $after, 'recover after stock change', counts());
	check(isset(sendOrder(['telephone' => '2025550101'] + $data)['error']), 'another phone cannot retrieve receipt', []);
} finally {
	$db->query('UPDATE oc_product SET quantity=1000 WHERE product_id=40');
}
check(isset(json_decode(http(curl_init(), $submit, $data), true)['error']), 'another session cannot retrieve receipt', []);
check(isset(sendOrder(['product_id' => 33] + $data)['error']), 'another product cannot retrieve receipt', []);

check(isset(sendOrder(signedOrder(40, $phone))['error']), 'same phone and product within two minutes', []);
foreach ([33, 36] as $id) check(isset(sendOrder(signedOrder($id, $phone))['order_id']), "phone allowed for product $id", []);
$db->query('UPDATE oc_ocn_quick_order SET date_added=NOW()-INTERVAL 3 MINUTE');
check(isset(sendOrder(signedOrder(40, $phone))['error']) && counts()[3] === 3, 'fourth order per phone blocked', []);
foreach (['2025550102', '2025550103'] as $number) check(isset(sendOrder(signedOrder(40, $number))['order_id']), 'IP below limit', []);
check(isset(sendOrder(signedOrder(40, '2025550104'))['error']) && counts()[3] === 5, 'sixth order per IP blocked', []);

$option = $db->query("SELECT option_id, option_value_id FROM oc_option_value JOIN oc_option USING(option_id) WHERE type='select' LIMIT 1")->fetch_assoc();
$db->query('UPDATE oc_product SET minimum=2 WHERE product_id=40');
$db->query("INSERT INTO oc_product_option SET product_id=40,option_id={$option['option_id']},required=1");
$group = $db->insert_id;
try {
	$db->query("INSERT INTO oc_product_option_value SET product_id=40,product_option_id=$group,option_id={$option['option_id']},option_value_id={$option['option_value_id']},quantity=2,subtract=1,price_prefix='+',price=5");
	$value = $db->insert_id;
	$data = requestData(40, $phone);
	check(isset(preview($data)['error']['quantity']), 'minimum quantity', []);
	$data['quantity'] = 2;
	check(isset(preview($data)['error']['option']), 'required option', []);
	$data['option'] = [$group => $value];
	$preview = preview($data);
	check($preview['maximum'] === 2, 'available quantity with option', []);
	$total = amount($preview['total']);
	check(abs($total - 256.4) < .001, 'option surcharge and mixed tax', $total);
	$data['quantity'] = 3;
	$preview = preview($data);
	check(isset($preview['error']['quantity']) && $preview['maximum'] === 2, 'option stock', []);
} finally {
	$db->query("DELETE FROM oc_product_option_value WHERE product_option_id=$group");
	$db->query("DELETE FROM oc_product_option WHERE product_option_id=$group");
	$db->query('UPDATE oc_product SET minimum=1 WHERE product_id=40');
}
