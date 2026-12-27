<?php
namespace Opencart\System\Library\Extension\OcnQuickOrder;

/** One per-store field definition for the editor, history and storefront. */
final class Fields {
	public const LIMITS = ['email' => 96, 'comment' => 500, 'callback_time' => 64];

	public static function defaults(): array {
		$fields = [];
		foreach (array_keys(self::LIMITS) as $index => $key) {
			$fields[$key] = ['enabled' => 0, 'required' => 0, 'sort_order' => ($index + 1) * 10];
		}
		return $fields;
	}

	/** A missing setting is a pre-1.1 installation. Reject partial or malformed saves. */
	public static function read(array $settings): ?array {
		if (!array_key_exists('module_quick_order_fields', $settings)) return self::defaults();
		$input = $settings['module_quick_order_fields'];
		if (!is_array($input) || count($input) !== count(self::LIMITS)) return null;
		$fields = [];
		foreach (self::LIMITS as $key => $limit) {
			$row = $input[$key] ?? null;
			if (!is_array($row) || count($row) !== 3) return null;
			foreach (['enabled', 'required'] as $flag) {
				if (!in_array($row[$flag] ?? null, [0, 1, '0', '1'], true)) return null;
			}
			$order = $row['sort_order'] ?? null;
			if ((!is_int($order) && !is_string($order)) || !preg_match('/^[0-9]{1,3}$/D', (string)$order)) return null;
			if (!$row['enabled'] && $row['required']) return null;
			$fields[$key] = ['enabled' => (int)$row['enabled'], 'required' => (int)$row['required'], 'sort_order' => (int)$order];
		}
		// Stable ties follow the canonical order above, independent of POST order.
		uasort($fields, static fn($a, $b) => $a['sort_order'] <=> $b['sort_order']);
		return $fields;
	}
}
