<?php
namespace Opencart\System\Library\Extension\OcnQuickOrder;

/** Store-specific presentation. Never accept arbitrary CSS, class names or HTML. */
final class Appearance {
	public const OPTIONS = [
		'style' => ['outline', 'solid', 'teal', 'navy'],
		'icon' => ['bolt', 'phone', 'none'],
		'width' => ['normal', 'wide'],
		'corners' => ['default', 'small', 'square']
	];
	// Keep layout separate so 1.13 can still read the original colours and labels after rollback.
	public const LAYOUT_KEY = 'module_quick_order_layout';
	public const LAYOUT = [
		'size' => ['standard', 'compact', 'large'],
		'align' => ['stretch', 'start', 'center', 'end'],
		'product' => ['below', 'above'],
		'listing' => ['usual', 'heading']
	];
	public const COPY = ['button' => 'button_quick_order', 'title' => 'heading_title'];
	public const LOCALES = ['ru-ru', 'en-gb'];

	public static function layout(array $settings): ?array {
		$data = array_key_exists(self::LAYOUT_KEY, $settings) ? $settings[self::LAYOUT_KEY] : [];
		if (!is_array($data) || array_diff_key($data, self::LAYOUT)) return null;
		$out = [];
		foreach (self::LAYOUT as $key => $options) {
			$value = array_key_exists($key, $data) ? $data[$key] : $options[0];
			if (!in_array($value, $options, true)) return null;
			$out[$key] = $value;
		}
		return $out;
	}

	public static function read(array $settings, bool $request = false): ?array {
		$key = 'module_quick_order_appearance';
		$values = array_key_exists($key, $settings) ? $settings[$key] : [];
		if (!is_array($values) || array_diff_key($values, self::OPTIONS + self::COPY)) return null;

		$out = [];
		foreach (self::OPTIONS as $field => $options) {
			$value = array_key_exists($field, $values) ? $values[$field] : $options[0];
			if (!in_array($value, $options, true)) return null;
			$out[$field] = $value;
		}
		foreach (self::COPY as $field => $_) {
			$labels = array_key_exists($field, $values) ? $values[$field] : [];
			if (!is_array($labels) || array_diff(array_keys($labels), self::LOCALES)) return null;
			foreach (self::LOCALES as $code) {
				$text = array_key_exists($code, $labels) ? $labels[$code] : '';
				if (!is_string($text)) return null;
				if ($request) $text = html_entity_decode($text, ENT_QUOTES, 'UTF-8');
				if (preg_match('/[\p{Cc}\x{2028}\x{2029}<>]/u', $text) !== 0 || mb_strlen($text, 'UTF-8') > 60) return null;
				$out[$field][$code] = preg_replace('/^[\p{Z}\p{Cf}]+|[\p{Z}\p{Cf}]+$/u', '', $text);
			}
		}
		return $out;
	}
}
