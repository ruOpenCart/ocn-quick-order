<?php
namespace Opencart\System\Library\Extension\OcnQuickOrder;

/** A separate, disposable record of signed submissions. No request or contact data. */
final class Journal {
	public const DAYS = 30;
	public const RESULTS = ['created', 'customer', 'resend_customer', 'resend_manager', 'replay', 'conflict', 'limit_ip', 'limit_phone', 'limit_product',
		'captcha', 'trap', 'fields', 'stock', 'minimum', 'quantity', 'option', 'quote', 'form', 'busy', 'checkout', 'error'];
	public const NON_SUBMISSIONS = ['customer', 'resend_customer', 'resend_manager', 'replay'];
	public const MAIL = ['none', 'disabled', 'sent', 'partial', 'failed', 'missing', 'pending'];

	/** Count outcomes of submitted forms, independently of notification and replay events. */
	public static function statistics(array $counts): array {
		$created = $counts['created'] ?? 0;
		$replay = $counts['replay'] ?? 0;
		$resends = ($counts['resend_customer'] ?? 0) + ($counts['resend_manager'] ?? 0);
		$reasons = [];
		foreach (self::RESULTS as $code) {
			if ($code === 'created' || in_array($code, self::NON_SUBMISSIONS, true)) continue;
			if (!empty($counts[$code])) $reasons[$code] = $counts[$code];
		}
		arsort($reasons, SORT_NUMERIC);
		$rejected = array_sum($reasons);
		$attempts = $created + $rejected;
		$conversion = $attempts ? round(100 * $created / $attempts, 2) : null;
		return compact('attempts', 'created', 'rejected', 'conversion', 'replay', 'resends', 'reasons');
	}

	public static function days(array $settings): ?int {
		$value = $settings['module_quick_order_journal_days'] ?? self::DAYS;
		if ((!is_string($value) && !is_int($value)) || !preg_match('/^[1-9][0-9]{0,3}$/D', (string)$value)) return null;
		return (int)$value <= 3650 ? (int)$value : null;
	}

	public static function install(object $db): void {
		$db->query("CREATE TABLE IF NOT EXISTS " . DB_PREFIX . "ocn_quick_order_journal (
			id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
			store_id INT NULL DEFAULT NULL, product_id INT NULL DEFAULT NULL, order_id INT NULL DEFAULT NULL,
			result VARCHAR(191) NULL DEFAULT NULL, mail VARCHAR(191) NULL DEFAULT NULL, date_added DATETIME NULL DEFAULT NULL,
			source VARCHAR(191) NULL DEFAULT NULL,
			INDEX by_date (store_id,date_added), INDEX by_product (store_id,product_id), INDEX by_store (store_id)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		if (!$db->query("SHOW COLUMNS FROM " . DB_PREFIX . "ocn_quick_order_journal LIKE 'source'")->num_rows) {
			$db->query("ALTER TABLE " . DB_PREFIX . "ocn_quick_order_journal ADD source VARCHAR(191) NULL DEFAULT NULL");
		}
	}

	public static function record(object $db, int $store, int $product, int $order, string $result, string $mail, int $days, ?string $source = null): void {
		if (($source !== null && !in_array($source, Visibility::SECTIONS, true)) || !in_array($result, self::RESULTS, true) || !in_array($mail, self::MAIL, true) || $days < 1 || $days > 3650) {
			throw new \InvalidArgumentException('Invalid journal event');
		}
		$table = DB_PREFIX . 'ocn_quick_order_journal';
		$origin = $source === null ? 'NULL' : "'$source'";
		$db->query("INSERT INTO $table (store_id,product_id,order_id,result,mail,date_added,source)
			VALUES ($store,$product,$order,'$result','$mail',NOW(),$origin)");
		// Bound work per request, including the first one after the retention window is shortened.
		$db->query("DELETE FROM $table WHERE store_id=$store AND date_added < NOW() - INTERVAL $days DAY
			ORDER BY date_added LIMIT 500");
	}
}
