<?php
// Order lines with a fixed tax rate. Disposable stand only: the test changes settings, taxes and prices and adds orders.
// php ocn/re/install-test.php --vanilla --package=ocn/quick_order/dist/ocn_quick_order.ocmod.zip --name=qo-tax --port=4490 --keep
// php ocn/quick_order/tests/fixed-tax.php qo-tax 4490
error_reporting(E_ALL);
set_error_handler(static function ($type, $message, $file, $line) { throw new ErrorException($message, 0, $type, $file, $line); });
if ($argc < 3 || !preg_match('/^qo-tax[a-z0-9-]*$/D', $argv[1])) exit("php fixed-tax.php qo-tax[-<name>] <port>\n");

[, $project, $port] = $argv;
$base = "http://localhost:$port/";
$db = new mysqli('127.0.0.1', 'root', 'opencart', 'opencart', $port + 1);
$db->set_charset('utf8mb4');
$db->query("SET SESSION sql_mode=''");
$failed = $passed = 0;

function one(string $sql) { global $db; return $db->query($sql)->fetch_row()[0] ?? null; }
function check(bool $ok, string $label, $detail): void {
	global $failed, $passed;
	$ok ? $passed++ : $failed++;
	echo $ok ? 'OK   ' : 'FAIL ', $label, ' | ', json_encode($detail, JSON_UNESCAPED_UNICODE), "\n";
}
function http($curl, string $path, ?array $post = null): string {
	global $base;
	curl_setopt_array($curl, [CURLOPT_URL => $base . $path, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_COOKIEFILE => '', CURLOPT_TIMEOUT => 60, CURLOPT_USERAGENT => 'Mozilla/5.0 QA'] + ($post === null ? [CURLOPT_HTTPGET => true] : [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]));
	$body = curl_exec($curl);
	if ($body === false) throw new RuntimeException(curl_error($curl));
	return $body;
}
function amount(string $text): float { return (float)preg_replace('/[^\d.]/', '', rtrim(str_replace(',', '', html_entity_decode($text)), " ₽\u{a0}.")); }
function setting(string $code, string $key, string $value): void {
	global $db;
	$db->query("DELETE FROM oc_setting WHERE store_id=0 AND `key`='$key'");
	$db->query("INSERT INTO oc_setting SET store_id=0,code='$code',`key`='$key',value='" . $db->real_escape_string($value) . "',serialized=0");
}

if (!one("SELECT COUNT(*) FROM oc_extension WHERE type='module' AND code='quick_order' AND extension='ocn_quick_order'")) exit("Install the module on the stand first\n");
if (!one("SELECT COUNT(*) FROM oc_tax_class WHERE title='QO mixed'")) {
	$db->query("INSERT INTO oc_geo_zone SET name='QO UK',description='QO'"); $zone = $db->insert_id;
	$db->query("INSERT INTO oc_zone_to_geo_zone SET country_id=222,zone_id=0,geo_zone_id=$zone");
	$rates = [];
	foreach (['P' => 20, 'F' => 2] as $type => $rate) {
		$db->query("INSERT INTO oc_tax_rate SET geo_zone_id=$zone,name='QO $type',rate=$rate,type='$type'"); $rates[$type] = $db->insert_id;
		$db->query("INSERT INTO oc_tax_rate_to_customer_group SELECT {$rates[$type]},customer_group_id FROM oc_customer_group");
	}
	foreach (['mixed' => 'PF', 'percent' => 'P', 'fixed' => 'F'] as $title => $types) {
		$db->query("INSERT INTO oc_tax_class SET title='QO $title',description='QO'"); $class = $db->insert_id;
		foreach (str_split($types) as $i => $type) $db->query("INSERT INTO oc_tax_rule SET tax_class_id=$class,tax_rate_id={$rates[$type]},based='shipping',priority=$i");
	}
}
$products = [40 => 'mixed', 33 => 'percent', 36 => 'fixed'];
foreach ($products as $id => $title) {
	$db->query("UPDATE oc_product SET price=101,quantity=1000,minimum=1,status=1,tax_class_id=(SELECT tax_class_id FROM oc_tax_class WHERE title='QO $title') WHERE product_id=$id");
	foreach (['product_discount', 'product_option', 'product_option_value', 'product_subscription'] as $table) $db->query("DELETE FROM oc_$table WHERE product_id=$id");
}
foreach (['config_country_id' => 222, 'config_zone_id' => 3563, 'config_tax' => 1, 'config_tax_default' => 'shipping', 'config_checkout_guest' => 1, 'config_customer_price' => 0] as $key => $value) setting('config', $key, (string)$value);
$db->query('UPDATE oc_currency SET decimal_place=2');
$status = (int)one("SELECT value FROM oc_setting WHERE `key`='ocn_quick_order_callback_status_id'");
foreach (['status' => 1, 'order_status_id' => $status, 'information_id' => one("SELECT i.information_id FROM oc_information i JOIN oc_information_description d USING(information_id) JOIN oc_information_to_store s USING(information_id) WHERE i.status=1 AND d.description<>'' LIMIT 1")] as $key => $value) setting('module_quick_order', "module_quick_order_$key", (string)$value);
shell_exec("docker exec $project-web-1 sh -c \"rm -rf /var/www/html/system/storage/cache/*; : > /var/www/html/system/storage/logs/error.log\"");
$language = one("SELECT value FROM oc_setting WHERE `key`='config_language_catalog' AND store_id=0") ?: one("SELECT value FROM oc_setting WHERE `key`='config_language' AND store_id=0");

$admin = curl_init();
preg_match('/login_token=([A-Za-z0-9]+)/', http($admin, 'admin/index.php?route=common/login'), $match);
$login = json_decode(http($admin, 'admin/index.php?route=common/login.login&login_token=' . $match[1], ['username' => 'admin', 'password' => 'admin']), true);
preg_match('/user_token=([A-Za-z0-9]+)/', $login['redirect'], $match); $token = $match[1];
echo "=== $project, quick order " . one("SELECT version FROM oc_extension_install WHERE code='ocn_quick_order'") . ', theme ' . one("SELECT value FROM oc_setting WHERE `key`='config_theme' AND store_id=0") . ', ' . one("SELECT value FROM oc_setting WHERE `key`='config_currency' AND store_id=0") . "\n";

// 20% of the line plus 2 once per line.
foreach ([[40, 1, 123.2], [40, 2, 244.4], [40, 3, 365.6], [40, 7, 850.4], [33, 3, 363.6], [36, 3, 305.0], [36, 4, 406.0]] as [$id, $quantity, $expected]) {
	$db->query('DELETE FROM oc_ocn_quick_order');
	$shop = curl_init();
	$page = http($shop, "index.php?route=product/product&language=$language&product_id=$id");
	if (!preg_match('/ data-token="([^"]+)"/', $page, $match)) { check(false, "{$products[$id]} x$quantity", 'no quick order form'); continue; }
	$post = ['product_id' => $id, 'quantity' => $quantity, 'quick_order_token' => html_entity_decode($match[1])];
	$quote = json_decode($raw = http($shop, "index.php?route=extension/ocn_quick_order/module/quick_order.quote&language=$language", $post), true) ?? ['raw' => substr($raw, 0, 200)];
	$reply = json_decode($raw = http($shop, "index.php?route=extension/ocn_quick_order/module/quick_order.submit&language=$language", $post + ['signature' => $quote['signature'] ?? '', 'name' => 'QA', 'telephone' => '+44 20 7946 0' . random_int(100, 999), 'agree' => '1']), true) ?? ['raw' => substr($raw, 0, 200)];
	$order = (int)($reply['order_id'] ?? 0);
	if (!$order) { check(false, "{$products[$id]} x$quantity", ['quote' => $quote, 'reply' => $reply]); continue; }
	$row = $db->query("SELECT total+tax*quantity line,(SELECT total FROM oc_order WHERE order_id=$order) total FROM oc_order_product WHERE order_id=$order")->fetch_assoc();
	$got = ['preview' => amount($quote['total']), 'order' => (float)$row['total'], 'line' => round((float)$row['line'], 2)];
	foreach (['info', 'invoice'] as $view) {
		$html = http($admin, "admin/index.php?route=sale/order.$view&user_token=$token&order_id=$order");
		$got[$view] = preg_match('#<td class="text-end">' . $quantity . '</td>\s*<td class="text-end">[^<]+</td>\s*<td class="text-end">([^<]+)</td>#', $html, $match) ? amount($match[1]) : null;
	}
	check(!array_filter($got, static fn($value) => $value === null || abs($value - $expected) > .001), "{$products[$id]} x$quantity, expected $expected", $got);
}
$log = trim((string)shell_exec("docker exec $project-web-1 cat /var/www/html/system/storage/logs/error.log"));
// A quick order has no payment method yet, and the OpenCart invoice reads its name without a check.
$log = array_values(array_filter(explode("\n", $log), static fn($row) => $row !== '' && !preg_match('#Undefined array key "name" in .+/admin/controller/sale/order\.php\b#', str_replace('\\', '/', $row))));
check(!$log, 'no other errors in error.log', array_slice($log, 0, 3));
// Optional second HTTP worker on the same disposable database for simultaneous requests.
if (!$failed && isset($argv[3])) {
	require __DIR__ . '/reliability.php';
	require __DIR__ . '/fields.php';
	require __DIR__ . '/products.php';
}
echo "=== OK $passed, FAIL $failed\n";
exit($failed ? 1 : 0);
