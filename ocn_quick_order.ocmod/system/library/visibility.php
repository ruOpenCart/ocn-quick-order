<?php
namespace Opencart\System\Library\Extension\OcnQuickOrder;

final class Visibility {
	public const KEY = 'module_quick_order_visibility';
	public const SOURCES = [...self::SECTIONS,'cart'];
	public const SECTIONS = ['product', 'home', 'category', 'search', 'special', 'manufacturer', 'wishlist', 'other'];

	public static function section(string $route): string {
		return match ($route) {
			'product/product' => 'product',
			'', 'common/home' => 'home',
			'product/category' => 'category',
			'product/search' => 'search',
			'product/special' => 'special',
			'product/manufacturer.info', 'product/manufacturer' => 'manufacturer',
			'account/wishlist' => 'wishlist',
			default => 'other'
		};
	}

	public static function defaults(): array {
		return ['sections' => self::SECTIONS, 'mode' => 'all', 'categories' => '', 'products' => ''];
	}

	public static function read(array $settings): ?array {
		if (!array_key_exists(self::KEY, $settings)) return self::defaults();
		$data = $settings[self::KEY];
		if (!is_array($data) || count($data) !== 4 || !in_array($data['mode'] ?? null, ['all', 'include', 'exclude'], true)
			|| !is_array($data['sections'] ?? null) || !$data['sections'] || count($data['sections']) > count(self::SECTIONS)) return null;
		foreach ($data['sections'] as $section) {
			if (!in_array($section, self::SECTIONS, true)) return null;
		}
		$sections = array_values(array_intersect(self::SECTIONS, $data['sections']));
		if (count($sections) !== count($data['sections'])) return null;
		$result = ['sections' => $sections, 'mode' => $data['mode']];
		foreach (['categories', 'products'] as $key) {
			$value = $data[$key] ?? null;
			if (!is_string($value) || strlen($value) > 2400) return null;
			$ids = [];
			foreach (preg_split('/[,\s]+/', $value, -1, PREG_SPLIT_NO_EMPTY) as $id) {
				if (!preg_match('/^[1-9][0-9]{0,9}$/D', $id) || (int)$id > 2147483647) return null;
				$ids[(int)$id] = true;
			}
			if (count($ids) > 200) return null;
			$result[$key] = implode(',', array_keys($ids));
		}
		if ($result['mode'] !== 'all' && !$result['categories'] && !$result['products']) return null;
		return $result;
	}

	/** One category lookup per batch, never one per tile. */
	public static function filter(array $rules, array $ids, callable $lookup): array {
		if ($rules['mode'] === 'all') return $ids;
		$matches = array_fill_keys(explode(',', $rules['products']), true);
		if ($rules['categories'] !== '' && $ids) {
			foreach ($lookup($ids, $rules['categories']) as $id) $matches[$id] = true;
		}
		return array_values(array_filter($ids, static fn(int $id): bool => isset($matches[$id]) === ($rules['mode'] === 'include')));
	}
}
