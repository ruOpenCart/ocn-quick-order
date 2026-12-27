<?php
namespace Opencart\System\Library\Extension\OcnQuickOrder;

/** Only public labels and bounds belong in storefront validation feedback. */
final class ProductError extends \DomainException {
	private function __construct(string $key, public readonly array $details, public readonly string|int $argument) {
		parent::__construct($key);
	}

	public static function option(array $group, string $key = 'invalid_option'): self {
		return new self($key, ['option_id' => (int)$group['product_option_id']], html_entity_decode($group['name'], ENT_QUOTES, 'UTF-8'));
	}

	public static function quantity(int $minimum, int $maximum, bool $tooFew): self {
		return new self($tooFew ? 'minimum' : 'maximum', compact('minimum', 'maximum'), $tooFew ? $minimum : $maximum);
	}
}
