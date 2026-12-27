<?php
namespace Opencart\System\Library\Extension\OcnQuickOrder;

final class Protection {
	public const DEFAULTS = [
		'limit_ip' => 5, 'minutes_ip' => 10, 'limit_phone' => 3, 'minutes_phone' => 60,
		'limit_product' => 1, 'minutes_product' => 2, 'captcha' => 0, 'retention_days' => 0
	];

	public static function read(array $settings): ?array {
		$result = [];
		foreach (self::DEFAULTS as $key => $default) {
			$field = 'module_quick_order_' . $key;
			$value = array_key_exists($field, $settings) ? $settings[$field] : $default;
			$max = match ($key) {
				'captcha' => 1, 'retention_days' => 3650,
				default => str_starts_with($key, 'minutes_') ? 1440 : 1000
			};
			if ((!is_int($value) && !is_string($value)) || !preg_match('/^(0|[1-9]\d{0,3})$/D', (string)$value)
				|| $value > $max || ($default && !$value)) return null;
			$result[$key] = (int)$value;
		}
		return $result;
	}

	public static function install(object $db): void {
		$db->query("CREATE TABLE IF NOT EXISTS " . DB_PREFIX . "ocn_quick_order_consent (
			id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
			store_id INT NULL DEFAULT NULL, order_id INT NULL DEFAULT NULL,
			consent_id INT NULL DEFAULT NULL, consent_text_id INT NULL DEFAULT NULL,
			INDEX by_order (order_id), INDEX by_failure (store_id, consent_id, order_id)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
	}
}
