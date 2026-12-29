<?php
namespace Opencart\System\Library\Extension\OcnQuickOrder;

/** One per-store field definition for the editor, history and storefront. */
final class Fields {
	public const LIMITS = ['email' => 96, 'comment' => 500, 'callback_time' => 64];

	public const VARIANTS = 'module_quick_order_variants';
	public const CUSTOM = 'module_quick_order_custom';

	public static function choices(array $row, string $locale): array {
		$list = $row[$locale === 'ru-ru' ? 'options_ru' : 'options_en'] ?? '';
		return $list === '' ? [] : array_combine(range(1, count(explode("\n", $list))), explode("\n", $list));
	}

	/** Literal separators and # digits only. No user-defined regular expressions. */
	public static function accepts(array $field, string $value): bool {
		if ($value === '') return empty($field['required']);
		$type = $field['kind'] ?? 'text';
		if ($type === 'checkbox') return $value === '1';
		if ($type !== 'text') return isset(self::choices($field, 'en-gb')[$value]);
		$mask = $field['mask'] ?? '';
		if (!$mask) return true;
		if (strlen($mask) !== strlen($value)) return false;
		foreach (str_split($mask) as $i => $character) {
			if ($character === '#' ? !ctype_digit($value[$i]) : $value[$i] !== $character) return false;
		}
		return true;
	}

	public static function custom(array $settings): ?array {
		$input = $settings[self::VARIANTS] ?? (array_key_exists(self::CUSTOM, $settings) ? $settings[self::CUSTOM] : []);
		if (!is_array($input)) return null;
		$rows = [];
		for ($i = 1; $i <= 5; $i++) {
			$key = 'extra_' . $i;
			$row = $input[$key] ?? ['enabled'=>0, 'required'=>0, 'sort_order'=>30 + 10 * $i, 'ru-ru'=>'', 'en-gb'=>''];
			$defaults = ['kind'=>'text', 'options_ru'=>'', 'options_en'=>'', 'mask'=>'', 'depends'=>'', 'equals'=>''];
			if (!is_array($row) || count(array_diff_key($row, $defaults)) !== 5) return null;
			$row += $defaults;
			foreach ($defaults as $k => $_) {
				if (!is_string($row[$k])) return null;
				$row[$k] = trim($row[$k]);
			}
			if (!in_array($row['kind'], ['text','select','radio','checkbox'], true)) return null;
			if ($row['mask'] !== '' && ($row['kind'] !== 'text' || !str_contains($row['mask'], '#')
				|| !preg_match('/^[# +().\/-]{1,40}$/D', $row['mask']))) return null;
			foreach (['options_ru','options_en'] as $item) {
				if (strlen($row[$item]) > 6000) return null;
				if ($row[$item] === '') continue;
				$options = array_map('trim', explode("\n", str_replace("\r", '', $row[$item])));
				if (count($options) > 20) return null;
				foreach ($options as $option) {
					if (!preg_match('/^[^<>\x00-\x1f\x7f]{1,64}$/uD', $option)) return null;
				}
				$row[$item] = implode("\n", $options);
			}
			$size = count(self::choices($row, 'ru-ru'));
			if ($size !== count(self::choices($row, 'en-gb')) || (in_array($row['kind'], ['select','radio'], true) && !$size)) return null;
			foreach (['enabled','required'] as $flag) {
				if (!in_array($row[$flag] ?? null, [0,1,'0','1'], true)) return null;
				$row[$flag] = (int)$row[$flag];
			}
			$sort = $row['sort_order'] ?? null;
			if ((!is_int($sort) && !is_string($sort)) || !preg_match('/^[0-9]{1,3}$/D', (string)$sort)) return null;
			$row['sort_order'] = (int)$sort;
			foreach (['ru-ru','en-gb'] as $lang) {
				if (!is_string($row[$lang] ?? null)) return null;
				$label = trim($row[$lang]);
				if (!mb_check_encoding($label, 'UTF-8') || mb_strlen($label) > 64 || preg_match('/[<>\x00-\x1f\x7f]/', $label)
					|| ($row['enabled'] && !preg_match('/\S/u', $label))) return null;
				$row[$lang] = $label;
			}
			if (!$row['enabled'] && $row['required']) return null;
			if ($row['depends'] !== '') {
				$parent = $rows[$row['depends']] ?? null;
				if (!$parent || !$parent['enabled'] || $parent['sort_order'] > $row['sort_order']
					|| $parent['kind'] === 'text' || $row['equals'] === '' || !self::accepts($parent, $row['equals'])) return null;
			} elseif ($row['equals'] !== '') return null;
			$rows[$key] = $row;
		}
		return $input && (count($input) !== 5 || array_diff_key($input, $rows)) ? null : $rows;
	}

	/** 1.16 rejects new properties. Never show a conditional question as an unconditional one after rollback. */
	public static function legacy(array $rows): array {
		foreach ($rows as &$row) {
			if ($row['kind'] !== 'text' || $row['mask'] !== '' || $row['depends'] !== '') {
				$row['enabled'] = $row['required'] = 0;
			}
			$row = array_intersect_key($row, array_flip(['enabled','required','sort_order','ru-ru','en-gb']));
		}
		return $rows;
	}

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
