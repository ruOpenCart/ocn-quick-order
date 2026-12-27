<?php
// Run after reliability.php on a disposable store with default module settings.
if (!isset($admin, $shop, $db, $token, $status, $language)) exit(1);
$db->query('DELETE FROM oc_ocn_quick_order');
$module = 'extension/ocn_quick_order/module/quick_order';
$editor = "admin/index.php?route=$module&user_token=$token&store_id=0";
$productPage = "index.php?route=product/product&language=$language&product_id=40";
$history = static function (string $action, int $record = 0) use ($admin, $module, $token): array {
	$post = ['kind' => 'quick_order', 'id' => 0, 'action' => $action, 'record' => $record, 'ocn_risk_ack' => 1];
	return json_decode(http($admin, "admin/index.php?route=$module.settingsHistory&user_token=$token&store_id=0", $post), true, 512, JSON_THROW_ON_ERROR);
};
$saveFields = static function (array $fields) use ($admin, $module, $token, $status): array {
	$post = [
		'module_quick_order_status' => 1,
		'module_quick_order_order_status_id' => $status,
		'module_quick_order_information_id' => one("SELECT value FROM oc_setting WHERE store_id=0 AND `key`='module_quick_order_information_id'"),
		'module_quick_order_fields' => $fields
	];
	return json_decode(http($admin, "admin/index.php?route=$module.save&user_token=$token&store_id=0", $post), true, 512, JSON_THROW_ON_ERROR);
};
$defaults = $configured = [];
foreach (['email', 'comment', 'callback_time'] as $i => $key) {
	$defaults[$key] = ['enabled' => 0, 'required' => 0, 'sort_order' => 10 * ($i + 1)];
	$configured[$key] = ['enabled' => 1, 'required' => $key === 'comment' ? 0 : 1, 'sort_order' => 30 - 10 * $i];
}
check(str_contains(http($admin, $editor), 'quick_order-tab-fields'), 'admin fields tab', []);
check(!str_contains(http($shop, $productPage), 'id="input-qo-email"'), 'optional fields off by default', []);
$old = signedOrder(40, '2025550130');
$invalid = $defaults;
$invalid['email']['required'] = 1;
check(isset($saveFields($invalid)['error']['fields']), 'disabled required field rejected', []);
$invalid = $defaults;
$invalid['email']['sort_order'] = 1000;
check(isset($saveFields($invalid)['error']['fields']), 'invalid field order rejected', []);
try {
	check(isset($saveFields($configured)['success']), 'save additional fields', []);
	$backup = $history('backup');
	$record = $backup['backups'][0]['id'];
	$labels = array_column($backup['history'][0]['changes'], 'field');
	check(!str_contains(implode(' ', $labels), 'callback_time'), 'translated fields in history', $labels);
	$saveFields($defaults);
	check(isset($history('restore', $record)['success']), 'restore field configuration from backup', []);
	$page = http($shop, $productPage);
	preg_match_all('/id="input-qo-([a-z_]+)"/', $page, $matches);
	check($matches[1] === ['quantity','name','telephone','callback_time','comment','email','agree'], 'configured order', $matches[1]);
	$before = counts();
	check(isset(sendOrder($old)['error']['warning']) && counts() === $before, 'stale form rejected', []);
	$order = signedOrder(40, '2025550131');
	$errors = sendOrder($order)['error'] ?? [];
	check(isset($errors['email'], $errors['callback_time']) && !isset($errors['comment']), 'required fields only', array_keys($errors));
	$errors = sendOrder($order + ['email' => 'bad', 'callback_time' => str_repeat('x', 65), 'comment' => str_repeat('Я', 501)])['error'] ?? [];
	check(isset($errors['email'], $errors['callback_time'], $errors['comment']) && counts() === $before, 'invalid inputs create no order', array_keys($errors));
	$order += ['email' => 'qa@example.test', 'callback_time' => '14–16', 'comment' => "A & B\r\nТест"];
	$id = (int)(sendOrder($order)['order_id'] ?? 0);
	$row = $db->query("SELECT email, comment FROM oc_order WHERE order_id=$id")->fetch_assoc();
	check($id && $row['email'] === $order['email'] && str_contains($row['comment'], '14–16')
		&& str_contains($row['comment'], "A &amp; B\nТест"), 'additional fields stored in order', $id);
	check($id && (sendOrder($order)['order_id'] ?? 0) === $id, 'retry with additional fields', []);

	$account = curl_init();
	$email = 'qo-' . bin2hex(random_bytes(5)) . '@example.test';
	$password = bin2hex(random_bytes(12));
	$hash = $db->real_escape_string(password_hash($password, PASSWORD_DEFAULT));
	$db->query("INSERT INTO oc_customer SET firstname='QuickTest', lastname='QA', telephone='2025550141', email='$email', password='$hash', customer_group_id=1, status=1, date_added=NOW()");
	$customerId = $db->insert_id;
	try {
		preg_match('/login_token=([a-zA-Z0-9]+)/', http($account, "index.php?route=account/login&language=$language"), $loginMatch);
		http($account, "index.php?route=account/login.login&language=$language&login_token=" . $loginMatch[1], compact('email', 'password'));
		$loggedPage = http($account, $productPage);
		check(str_contains($loggedPage, 'value="QuickTest"') && str_contains($loggedPage, 'value="2025550141"')
			&& str_contains($loggedPage, 'value="' . $email . '"'), 'customer contact details prefilled', []);
	} finally {
		$db->query("DELETE FROM oc_customer WHERE customer_id=$customerId");
	}
} finally {
	check(isset($saveFields($defaults)['success']), 'restore default fields', []);
}
$id = (int)(sendOrder(signedOrder(40, '2025550132') + ['email' => 'hidden@example.test', 'comment' => 'ignored', 'callback_time' => 'ignored'])['order_id'] ?? 0);
$row = $db->query("SELECT email, comment FROM oc_order WHERE order_id=$id")->fetch_assoc();
check($id && $row['email'] === '' && !str_contains($row['comment'], 'ignored'), 'ignore disabled fields', $id);
