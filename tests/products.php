<?php
// Disposable OpenCart 4.1.0.4 demo store, after fixed-tax.php and reliability.php.
if (!isset($db, $shop, $language) || !function_exists('preview')) exit(1);

function addGroup(int $option, int $required = 1): int {
	global $db;
	$db->query("INSERT INTO oc_product_option SET product_id=40, option_id=$option, required=$required");
	return $db->insert_id;
}
function addValue(int $group, int $option, int $value, int $price, int $quantity, int $subtract = 1): int {
	global $db;
	$prefix = $price < 0 ? '-' : '+';
	$db->query("INSERT INTO oc_product_option_value SET product_id=40, product_option_id=$group, option_id=$option,
		option_value_id=$value, quantity=$quantity, subtract=$subtract, price_prefix='$prefix', price=" . abs($price));
	return $db->insert_id;
}
function compareCart(int $id, int $qty, array $options, float $expected, string $currency = 'USD'): int {
	global $shop, $language, $db;
	$shop = curl_init();
	$db->query("DELETE FROM oc_ocn_quick_order");
	http($shop, "index.php?route=common/currency.save&language=$language", ['code' => $currency]);
	$request = requestData($id, '2025550171');
	$request['quantity'] = $qty;
	$request['option'] = $options;
	$cart = json_decode(http($shop, "index.php?route=checkout/cart.add&language=$language",
		['product_id' => $id, 'quantity' => $qty, 'option' => $options]), true);
	if (empty($cart['success'])) throw new RuntimeException('Cart rejected fixture: ' . json_encode($cart['error'] ?? []));
	$html = http($shop, "index.php?route=checkout/cart.list&language=$language");
	preg_match('#<tfoot id="checkout-total">(.*?)</tfoot>#s', $html, $footer);
	// AI Simple adds colspan and data-ocn-price to the value cell.
	preg_match_all('#<td\b[^>]*\bclass="text-end"[^>]*>([^<]+)</td>#', $footer[1], $rows);
	if (!$rows[1]) throw new RuntimeException('Could not read the total from the native cart');
	$native = html_entity_decode(trim(end($rows[1])), ENT_QUOTES, 'UTF-8');
	$snapshot = static fn() => $db->query('SELECT cart_id,product_id,quantity,`option` FROM oc_cart ORDER BY cart_id')->fetch_all();
	$before = $snapshot();
	$quote = preview($request);
	$reply = sendOrder($request + ['signature' => $quote['signature']]);
	$order = (int)($reply['order_id'] ?? 0);
	if (!$order) throw new RuntimeException('Quick order rejected fixture: ' . json_encode($reply));
	$row = $db->query("SELECT total,currency_code,currency_value FROM oc_order WHERE order_id=$order")->fetch_assoc();
	$line = (float)one("SELECT total+quantity*tax FROM oc_order_product WHERE order_id=$order");
	check($native === $quote['total'] && $row['currency_code'] === $currency
		&& abs($row['total'] - $expected) < .001 && abs($line - $expected) < .001
		&& abs(amount($native) - round($row['total'] * $row['currency_value'], 2)) < .001,
		"native cart, quote and order $id x$qty $currency", [$native, $quote['total'], $row['total'], $line]);
	check($before && $before === $snapshot(), 'cart unchanged', []);
	return $order;
}

$validation = one('SELECT validation FROM oc_option WHERE option_id=4');
$variant = $db->query('SELECT master_id,variant,`override`,minimum,quantity FROM oc_product WHERE product_id=33')->fetch_assoc();
$originalTax = one("SELECT value FROM oc_setting WHERE store_id=0 AND `key`='total_tax_status'");
$oldSubtract = (int)one('SELECT subtract FROM oc_product WHERE product_id=40');
try {
	$text = addGroup(4);
	$area = addGroup(6, 0);
	$date = addGroup(8);
	$time = addGroup(9);
	$when = addGroup(10);
	$db->query("UPDATE oc_option SET validation='/^[A-Z]{2}[0-9]+$/' WHERE option_id=4");
	$options = [$text => 'QA12', $area => "A & B\nТест", $date => '2028-02-29', $time => '13:25', $when => '2028-02-29T10:20'];
	$data = requestData(40, '2025550170');
	foreach ([[$text,''], [$text,'bad'], [$area, str_repeat('Я',501)], [$area,['QA']], [$date,'2027-02-29'],
		[$time,'24:00'], [$when,'2028-02-29T12:60'], [$when,'2027-02-29T13:25']] as [$key, $bad]) {
		$reply = preview($data + ['option' => [$key => $bad] + $options]);
		check(isset($reply['error']['option']) && $reply['option_id'] === $key, 'specific option error', $key);
	}
	$quoted = preview($data + ['option' => $options]);
	check(in_array($options[$area], array_column($quoted['options'], 'value'), true), 'multiline option preview', []);
	$before = counts();
	$reply = sendOrder($data + ['option' => [$text => 'QA99'] + $options, 'signature' => $quoted['signature']]);
	check(isset($reply['error']['warning']) && counts() === $before, 'changed text requires a new quote', []);
	$optional = $options;
	unset($optional[$area]);
	check(count(preview($data + ['option' => $optional])['options']) === 4, 'optional textarea omitted', []);
	$optional[$area] = str_repeat('Я', 500);
	check(isset(preview($data + ['option' => $optional])['signature']), '500 Unicode characters accepted', []);
	$order = compareCart(40, 2, $options, 244.4);
	$saved = $db->query("SELECT product_option_id,value FROM oc_order_option WHERE order_id=$order")->fetch_all(MYSQLI_ASSOC);
	$actual = array_map('htmlspecialchars_decode', array_column($saved, 'value', 'product_option_id'));
	check($actual == $options, 'all free-form options stored once', count($actual));
	$db->query("DELETE FROM oc_product_option WHERE product_id=40");
	$radio = addGroup(1);
	$box = addGroup(2);
	$red = addValue($radio, 1, 32, 5, 12);
	$blue = addValue($radio, 1, 43, 100, 1);
	$one = addValue($box, 2, 23, -2, 6);
	$two = addValue($box, 2, 24, 1, 0, 0);
	$options = [$radio => $red, $box => [$one, $two]];
	$data = requestData(40, '2025550172');
	$data['option'] = $options;
	check(preview($data)['maximum'] === 6, 'lowest tracked stock, ignore non-subtracting value', []);
	$bad = $data;
	$bad['option'][$box] = [$one, $one];
	check(isset(preview($bad)['error']['option']), 'duplicate checkbox value rejected', []);
	$db->query("UPDATE oc_product SET minimum=2 WHERE product_id=40");
	$bad['option'] = [$radio => $blue] + $options;
	$bad['quantity'] = 2;
	check(preview($bad)['option_id'] === $radio, 'option below minimum', []);
	check(preview($data)['minimum'] === 2, 'changed minimum returned', []);
	$db->query("UPDATE oc_product SET minimum=1 WHERE product_id=40");
	// Regular price 101, net option surcharge 4. One tier wins, discounts never stack.
	foreach ([[1,1,'F',90,1],[1,2,'F',60,1],[3,1,'P',10,0],[4,1,'S',15,0]] as [$qty,$priority,$type,$price,$special]) {
		$db->query("INSERT INTO oc_product_discount SET product_id=40,customer_group_id=1,quantity=$qty,priority=$priority,type='$type',price=$price,special=$special,date_start='0000-00-00',date_end='0000-00-00'");
	}
	$db->query("INSERT INTO oc_product_discount SET product_id=40,customer_group_id=1,quantity=4,priority=0,type='F',price=1,date_start='2000-01-01',date_end='2001-01-01'");
	$db->query("INSERT INTO oc_product_discount SET product_id=40,customer_group_id=99,quantity=4,priority=0,type='F',price=1,date_start='0000-00-00',date_end='0000-00-00'");
	compareCart(40, 2, $options, 227.6);
	compareCart(40, 3, $options, 342.2, 'EUR');
	compareCart(40, 4, $options, 434);
	$db->query("UPDATE oc_product SET quantity=4,subtract=1 WHERE product_id=40");
	$fixed = json_encode([$radio => (string)$red]);
	$override = json_encode(['variant' => [$radio => 1]]);
	$db->query("UPDATE oc_product SET master_id=40,quantity=9,minimum=2,variant='$fixed',`override`='$override' WHERE product_id=33");
	$data = requestData(33, '2025550173');
	$data['quantity'] = 2;
	$data['option'] = [$radio => $blue] + $options;
	$quote = preview($data);
	check($quote['maximum'] === 4, 'master stock limits variant', []);
	$db->query('UPDATE oc_product SET quantity=1 WHERE product_id=40');
	$before = counts();
	check(isset(sendOrder($data + ['signature' => $quote['signature']])['error']) && counts() === $before, 'master stock rechecked', []);
	$page = http($shop, "index.php?route=product/product&language=$language&product_id=33");
	check(str_contains($page, 'id="ocn-quick-order-note"') && !str_contains($page, 'id="ocn-quick-order-open"'), 'insufficient master stock explained', []);
	$db->query('UPDATE oc_product SET subtract=0 WHERE product_id=40');
	check(preview($data)['maximum'] === 6, 'master stock not tracked', []);
	$order = compareCart(33, 2, $data['option'], 252);
	check((int)one("SELECT product_option_value_id FROM oc_order_option WHERE order_id=$order AND product_option_id=$radio") === $red, 'variant overrides posted option', []);
	check((int)one('SELECT quantity FROM oc_product WHERE product_id=33') === 9
		&& (int)one("SELECT quantity FROM oc_product_option_value WHERE product_option_value_id=$one") === 6, 'pending order reserves nothing', []);
	setting('total_tax', 'total_tax_status', '0');
	compareCart(33, 2, $options, 210);
	addGroup(7);
	$page = http($shop, "index.php?route=product/product&language=$language&product_id=40");
	check(str_contains($page, 'id="ocn-quick-order-note"') && !str_contains($page, 'id="ocn-quick-order-open"'), 'file requires normal checkout', []);
} finally {
	setting('total_tax', 'total_tax_status', (string)$originalTax);
	$db->query("UPDATE oc_option SET validation='" . $db->real_escape_string((string)$validation) . "' WHERE option_id=4");
	foreach ($variant as $column => $value) {
		$db->query("UPDATE oc_product SET `$column`='" . $db->real_escape_string((string)$value) . "' WHERE product_id=33");
	}
	$db->query("UPDATE oc_product SET quantity=1000, minimum=1, subtract=$oldSubtract WHERE product_id=40");
	foreach (['product_discount','product_option_value','product_option'] as $table) $db->query("DELETE FROM oc_$table WHERE product_id=40");
}
