<?php
namespace Opencart\Catalog\Model\Extension\OcnQuickOrder\Module;
use Opencart\System\Library\Extension\OcnQuickOrder\Commerce;

use Opencart\System\Library\Extension\OcnQuickOrder\Workflow;
require_once dirname(__DIR__, 3) . '/system/library/workflow.php';

use Opencart\System\Library\Extension\OcnQuickOrder\Visibility;
use Opencart\System\Library\Extension\OcnQuickOrder\Appearance;
use DomainException;
use Opencart\System\Library\Extension\OcnQuickOrder\Fields;
use Opencart\System\Library\Extension\OcnQuickOrder\Schedule;
use Opencart\System\Library\Extension\OcnQuickOrder\Journal;
use Opencart\System\Library\Extension\OcnQuickOrder\Manager;
use Opencart\System\Library\Extension\OcnQuickOrder\Protection;
use Opencart\System\Library\Extension\OcnQuickOrder\ProductError;
use RuntimeException;
use Throwable;

class QuickOrder extends \Opencart\System\Engine\Model {
	private const TABLE = DB_PREFIX . 'ocn_quick_order';

	/** Consent page of the OCN Privacy package, 0 if it is not installed or its consent is off. */
	private function privacy(): int {
		$this->load->model('setting/extension');
		$extension = $this->model_setting_extension->getExtensionByCode('other', 'privacy');

		return ($extension['extension'] ?? '') === 'ocn_privacy' && $this->config->get('other_privacy_status') && $this->config->get('other_privacy_consent_status')
			? (int)$this->config->get('other_privacy_consent_information_id') : 0;
	}

	public function storefront(): array {
		if (!$this->config->get('module_quick_order_status')
			|| (!$this->customer->isLogged() && (!$this->config->get('config_checkout_guest') || $this->config->get('config_customer_price')))) {
			throw new DomainException('checkout');
		}

		$this->load->model('setting/extension');
		$extension = $this->model_setting_extension->getExtensionByCode('module', 'quick_order');

		if (($extension['extension'] ?? '') !== 'ocn_quick_order') {
			throw new DomainException('checkout');
		}

		// Store 0 settings are inherited by default; consent and status must
		// belong to the store actually placing this order.
		$store = (int)$this->config->get('config_store_id');
		$this->load->model('setting/setting');
		$settings = $this->model_setting_setting->getSetting('module_quick_order', $store);
		$protection = Protection::read($settings);
		if ($protection === null) throw new DomainException('checkout');
		$status = (int)($settings['module_quick_order_order_status_id'] ?? 0);
		// The consent page of OCN Privacy stands in until the module has its own.
		$info = (int)($settings['module_quick_order_information_id'] ?? 0) ?: $this->privacy();
		$paid = array_merge((array)$this->config->get('config_processing_status'), (array)$this->config->get('config_complete_status'));

		if (empty($settings['module_quick_order_status']) || !$info || $status < 1 || in_array($status, $paid)) {
			throw new DomainException('checkout');
		}

		$this->load->model('localisation/order_status');
		$this->load->model('catalog/information');
		$policy = $this->model_catalog_information->getInformation($info);
		// Information articles store escaped HTML. A placeholder such as <p><br></p> is not consent text.
		$title = html_entity_decode($policy['title'] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$body = html_entity_decode(strip_tags(html_entity_decode($policy['description'] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		if (preg_match('/[^\s\p{Z}\p{C}]/u', $title) !== 1
			|| preg_match('/[^\s\p{Z}\p{C}]/u', $body) !== 1
			|| !$this->model_localisation_order_status->getOrderStatus($status)) throw new DomainException('checkout');

		$code = (string)$this->config->get('config_language');
		$this->load->model('localisation/language');
		$language = $this->model_localisation_language->getLanguage((int)$this->config->get('config_language_id'));
		if (empty($language['status']) || $language['code'] !== $code || ($this->request->get['language'] ?? $code) !== $code) throw new DomainException('changed');
		$this->load->model('localisation/currency');
		$currency = $this->model_localisation_currency->getCurrencyByCode($this->session->data['currency'] ?? '');
		if (!$currency || $currency['value'] <= 0 || !$this->currency->has($currency['code'])) throw new DomainException('changed');

		// Do not silently skip an enabled third-party total, fee or surcharge.
		$totals = [];
		foreach ($this->model_setting_extension->getExtensionsByType('total') as $row) {
			$key = $row['code'];
			if (!$this->config->get('total_' . $key . '_status')) continue;
			if ($row['extension'] !== 'opencart' || !in_array($key, ['sub_total','tax','total','shipping','coupon','reward','credit'], true)) {
				throw new DomainException('checkout');
			}
			$totals[$key] = true;
		}
		if (!isset($totals['sub_total'], $totals['total'])) throw new DomainException('checkout');

		$fields = Fields::read($settings);
		$custom = Fields::custom($settings);
		if ($fields === null || $custom === null) throw new DomainException('checkout');
		$fields += $custom;
		uasort($fields, static fn($a, $b) => $a['sort_order'] <=> $b['sort_order']);
		$fields = array_filter($fields, static fn($field) => $field['enabled']);
		$schedule = Schedule::read($settings);
		if (!$schedule) throw new DomainException('checkout');
		if (!isset($fields['callback_time']) || !$schedule['enabled']) $schedule = null;
		return compact('schedule', 'store', 'status', 'info', 'policy', 'code', 'currency', 'totals', 'fields', 'settings', 'protection');
	}

	public function visibleProducts(array $settings, array $ids, ?string $section = null): array {
		$rules = Visibility::read($settings);
		if (!$rules || ($section !== null && !in_array($section, $rules['sections'], true))) return [];
		return Visibility::filter($rules, $ids, function (array $products, string $categories): array {
			$list = implode(',', array_map('intval', $products));
			$rows = $this->db->query("SELECT DISTINCT product_id FROM " . DB_PREFIX . "product_to_category WHERE product_id IN ($list) AND category_id IN ($categories)")->rows;
			return array_column($rows, 'product_id');
		});
	}

	private function context(int $id, ?string $section = null): array {
		if ($id < 1) throw new DomainException('checkout');
		$context = $this->storefront();
		if (!$this->visibleProducts($context['settings'], [$id], $section)) throw new DomainException('form_changed');
		$this->load->model('catalog/product');
		$product = $this->model_catalog_product->getProduct($id);
		if (!$product) throw new DomainException('quantity');
		if ($product['master_id']) {
			// Processing the order also subtracts the master stock when enabled.
			$master = $this->db->query("SELECT quantity, subtract FROM " . DB_PREFIX . "product WHERE product_id=" . (int)$product['master_id'])->row;
			if (!$master) throw new DomainException('checkout');
			if ($master['subtract']) $product['quantity'] = min((int)$product['quantity'], (int)$master['quantity']);
		}
		if ($product['quantity'] < max(1, (int)$product['minimum'])) throw new DomainException('unavailable');
		if ($this->model_catalog_product->getSubscriptions($id)
			|| $this->db->query("SELECT 1 FROM " . DB_PREFIX . "product_to_download WHERE product_id=$id LIMIT 1")->num_rows) {
			throw new DomainException('unsupported');
		}
		$groups = $this->model_catalog_product->getOptions((int)($product['master_id'] ?: $id));
		foreach ($groups as $group) {
			if (!in_array($group['type'], ['select','radio','checkbox','text','textarea','date','time','datetime'], true)) {
				throw new DomainException('unsupported');
			}
		}
		return $context + compact('product', 'groups');
	}

	private function sign(array $fields): string {
		$this->session->data['ocn_quick_secret'] ??= bin2hex(random_bytes(32));
		return hash_hmac('sha256', json_encode($fields, JSON_THROW_ON_ERROR), $this->session->data['ocn_quick_secret']);
	}

	private function formMac(int $id, string $nonce, array $context): string {
		$data = [$id, $nonce, $context['store'], $this->customer->getId(), $context['info'],
			$context['policy']['title'], $context['policy']['description'] ?? ''];
		// Preserve existing 1.0.2 forms until the visible fields actually change.
		if ($context['fields']) $data[] = array_map(static fn($field) => isset($field['ru-ru']) ? $field : $field['required'], $context['fields']);
		if ($context['schedule']) $data[] = [$context['schedule'], date_default_timezone_get()];
		$rules = Visibility::read($context['settings']);
		if ($rules !== Visibility::defaults()) $data[] = $rules;
		if ($context['protection']['captcha']) $data[] = 'captcha';
		return $this->sign($data);
	}

	private function challenge(string $nonce): array {
		// Derive a separate question per signed form without overwriting other tabs.
		$seed = $this->sign(['captcha', $nonce]);
		return [1 + hexdec(substr($seed, 0, 4)) % 20, 1 + hexdec(substr($seed, 4, 4)) % 20];
	}

	public function form(int $id, bool $listing = false, string $section = 'other'): array {
		$basket = $section === 'cart';
		$context = $this->context($id, $basket ? 'product' : ($listing ? $section : 'product'));
		if ($basket && !Workflow::read($context['settings'])['cart']) throw new DomainException('checkout');
		[, , $maximum] = $this->options($context, [], max(1, (int)$context['product']['minimum']), true);
		$nonce = time() . '-' . bin2hex(random_bytes(16)) . '-' . ($listing ? $section : 'product');
		$logged = $this->customer->isLogged();
		$fields = [
			'name' => ['required' => true, 'value' => $logged ? html_entity_decode($this->customer->getFirstName(), ENT_QUOTES, 'UTF-8') : ''],
			'telephone' => ['required' => true, 'value' => $logged ? $this->customer->getTelephone() : '']
		];
		foreach ($context['fields'] as $key => $field) {
			$fields[$key] = [
				'required' => (bool)$field['required'],
				'kind' => $field['kind'] ?? 'text', 'mask' => $field['mask'] ?? '',
				'depends' => $field['depends'] ?? '', 'equals' => $field['equals'] ?? '',
				'options' => Fields::choices($field, $context['code']),
				'label' => $field[$context['code']] ?? $field['en-gb'] ?? '',
				'value' => $key === 'email' && $logged ? html_entity_decode($this->customer->getEmail(), ENT_QUOTES, 'UTF-8') : ''
			];
		}
		if ($context['schedule']) {
			$fields['callback_time']['slots'] = Schedule::slots($context['schedule'], new \DateTimeImmutable());
		}
		$token = $nonce . '.' . $this->formMac($id, $nonce, $context);
		return [
			'product_id' => $id,
			'listing_name' => $listing ? html_entity_decode($context['product']['name'], ENT_QUOTES, 'UTF-8') : '',
			'basket' => $basket,
			'choices' => $listing && !$basket ? $this->choices($context) : [],
			'captcha' => $context['protection']['captcha'] ? implode(' + ', $this->challenge($nonce)) : '',
			'token' => $token . '.' . $this->sign([$token, $id, $context['store'], $this->customer->getId()]),
			'minimum' => $basket ? 1 : max(1, (int)$context['product']['minimum']),
			'maximum' => $maximum,
			'information_id' => $context['info'],
			'policy_title' => html_entity_decode($context['policy']['title'], ENT_QUOTES, 'UTF-8'),
			'layout' => Appearance::layout($context['settings']) ?? Appearance::layout([]),
			'appearance' => Appearance::read($context['settings']) ?? Appearance::read([]),
			'appearance_locale' => $context['code'],
			'countries' => !empty($context['settings'][Workflow::KEY]) || !empty($context['settings']['module_quick_order_sales']) ? $this->countries($context) : [],
			'flow' => Workflow::read($context['settings']),
			'fields' => $fields
		];
	}

	private function locked(array $product, int $key): bool {
		return isset($product['override']['variant'][$key])
			|| (!empty($product['override'][$key]) && !empty($product['variant'][$key]));
	}

	private function choices(array $context): array {
		$groups = [];
		$minimum = max(1, (int)$context['product']['minimum']);
		foreach ($context['groups'] as $group) {
			if ($this->locked($context['product'], (int)$group['product_option_id'])) continue;
			$group['name'] = html_entity_decode($group['name'], ENT_QUOTES, 'UTF-8');
			$values = [];
			foreach ($group['product_option_value'] ?? [] as $value) {
				if ($value['subtract'] && $value['quantity'] < $minimum) continue;
				$values[(int)$value['product_option_value_id']] = html_entity_decode($value['name'], ENT_QUOTES, 'UTF-8');
			}
			$groups[] = ['choices' => $values] + $group;
		}
		return $groups;
	}

	private function optionInput(array $group, mixed $choice): string {
		if (!is_string($choice)) throw ProductError::option($group);
		$type = $group['type'];
		if ($type === 'text' || $type === 'textarea') {
			// Request::clean already escaped the text. Keep the same value as the
			// native cart for validation and storage; decode once for display.
			$text = htmlspecialchars_decode($choice, ENT_COMPAT);
			if (mb_strlen($text, 'UTF-8') > 500) throw ProductError::option($group, 'text_option');
			if (!mb_check_encoding($text, 'UTF-8') || preg_match('/[<>\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $text)
				|| ($type === 'text' && (strpbrk($text, "\r\n") !== false
					|| (!empty($group['validation']) && !oc_validate_regex($choice, $group['validation']))))) {
				throw ProductError::option($group);
			}
			return $choice;
		}

		$time = $choice;
		if ($type !== 'time') {
			$parts = explode('T', $choice, 2);
			if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $parts[0], $m)
				|| !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) throw ProductError::option($group);
			if ($type === 'date' && count($parts) === 1) return $choice;
			if ($type !== 'datetime') throw ProductError::option($group);
			$time = $parts[1] ?? '';
		}
		if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D', $time)) throw ProductError::option($group);
		return $choice;
	}

	private function options(array $context, array $input, int $quantity, bool $preview = false): array {
		$extra = 0.0;
		$options = [];
		$product = $context['product'];
		$maximum = (int)$product['quantity'];
		$minimum = max(1, (int)$product['minimum']);
		foreach ($context['groups'] as $group) {
			$key = (int)$group['product_option_id'];
			$type = $group['type'];
			$locked = $this->locked($product, $key);
			$choice = $locked ? ($product['variant'][$key] ?? '') : ($input[$key] ?? '');
			unset($input[$key]);
			$base = ['product_option_id' => $key, 'name' => $group['name'], 'type' => $type];
			$enumerated = in_array($type, ['select', 'radio', 'checkbox'], true);
			if ($choice === '' || ($type === 'checkbox' && $choice === []) || ($enumerated && $choice === '0')) {
				if (($locked || !$preview) && $group['required']) throw ProductError::option($group, 'required_option');
				if ($preview && $group['required'] && $enumerated) {
					$available = array_filter($group['product_option_value'], static fn($value) => !$value['subtract'] || $value['quantity'] >= $quantity);
					if (!$available) throw new DomainException('unavailable');
				}
				continue;
			}
			if (!$enumerated) {
				// The native add-to-cart route filters out a lone zero. Never
				// silently discard a customer's nonempty customisation.
				if ($choice === '0') throw ProductError::option($group);
				$options[] = ['product_option_value_id' => 0, 'value' => $this->optionInput($group, $choice)] + $base;
				continue;
			}
			if (($type === 'checkbox') !== is_array($choice)) throw ProductError::option($group);
			$values = array_column($group['product_option_value'], null, 'product_option_value_id');
			foreach ((array)$choice as $valueId) {
				if ((!is_int($valueId) && !is_string($valueId)) || !isset($values[$valueId])) throw ProductError::option($group);
				$value = $values[$valueId];
				unset($values[$valueId]);
				if ($value['subtract']) $maximum = min($maximum, (int)$value['quantity']);
				if ($maximum < $minimum) throw ProductError::option($group, 'stock_option');
				$options[] = ['product_option_value_id' => (int)$valueId, 'value' => $value['name']] + $base;
				$extra += match ($value['price_prefix']) {
					'+' => (float)$value['price'],
					'-' => -(float)$value['price'],
					default => 0.0
				};
			}
		}
		if ($input) throw new DomainException('option');
		if ($quantity > $maximum) throw ProductError::quantity($minimum, $maximum, false);
		return [$options, $extra, $maximum];
	}

	/** Only the current store, session and customer may supply cart lines. */
	/** Only restore catalogue choices. Never copy personal text, files or old prices. */
	public function restoreCart(int $order): void {
		$p = DB_PREFIX;
		$store = (int)$this->config->get('config_store_id');
		$customer = (int)$this->customer->getId();
		$session = $this->db->escape($this->session->getId());
		if ($this->db->query("SELECT cart_id FROM {$p}cart WHERE store_id=$store AND customer_id=$customer AND session_id='$session' FOR UPDATE")->num_rows) throw new DomainException();
		$products = $this->db->query("SELECT order_product_id,product_id,quantity FROM {$p}order_product WHERE order_id=$order LIMIT 51")->rows;
		if (!$products || count($products)>50) throw new DomainException();
		foreach ($products as $row) {
			$id = (int)$row['product_id'];
			$line = (int)$row['order_product_id'];
			$options = [];
			foreach ($this->db->query("SELECT product_option_id,product_option_value_id,type FROM {$p}order_option WHERE order_id=$order AND order_product_id=$line")->rows as $option) {
				$key = (int)$option['product_option_id'];
				$value = (int)$option['product_option_value_id'];
				if (!$value || !in_array($option['type'],['select','radio','checkbox'],true)) throw new DomainException();
				if ($option['type']==='checkbox') $options[$key][] = $value;
				else $options[$key] = $value;
			}
			$this->cart->add($id,(int)$row['quantity'],$options);
		}
		$rows = $this->basket(true);
		if (count($rows)!==count($products)) throw new DomainException();
		$context = $this->context((int)$rows[0]['product_id'],'product');
		$context['settings'][Workflow::RULES]['cart'] = 1;
		$this->basketQuote($context,'reorder',$rows);
	}

	private function basket(bool $lock = false): array {
		$store = (int)$this->config->get('config_store_id');
		$customer = (int)$this->customer->getId();
		$session = $this->db->escape($this->session->getId());
		$rows = $this->db->query("SELECT cart_id,product_id,quantity,`option`,subscription_plan_id FROM " . DB_PREFIX . "cart
			WHERE store_id=$store AND customer_id=$customer AND session_id='$session'
			ORDER BY product_id,cart_id LIMIT 51" . ($lock ? ' FOR UPDATE' : ''))->rows;
		if (!$rows || count($rows)>50) throw new DomainException('checkout');
		foreach (['coupon','reward','voucher','vouchers','shipping_method','payment_method'] as $key) {
			if (!empty($this->session->data[$key])) throw new DomainException('checkout');
		}
		if ($customer && $this->customer->getBalance() > 0 && $this->config->get('total_credit_status')) throw new DomainException('checkout');
		return $rows;
	}

	public function cartForm(): array {
		$rows = $this->basket();
		return $this->form((int)$rows[0]['product_id'],true,'cart');
	}

	private function lockProduct(int $id): void {
		$product = $this->db->query("SELECT master_id FROM " . DB_PREFIX . "product WHERE product_id=$id FOR UPDATE")->row;
		if (!$product) throw new DomainException('quantity');
		$master = (int)($product['master_id'] ?: $id);
		if ($master !== $id) $this->db->query("SELECT product_id FROM " . DB_PREFIX . "product WHERE product_id=$master FOR UPDATE");
		$this->db->query("SELECT product_option_value_id FROM " . DB_PREFIX . "product_option_value WHERE product_id=$master FOR UPDATE");
	}

	private function basketQuote(array $context, string $token, array $rows): array {
		if (!Workflow::read($context['settings'])['cart']) throw new DomainException('form_changed');
		if ((int)$rows[0]['product_id'] !== (int)$context['product']['product_id']) throw new DomainException('changed');
		$counts = $masterCounts = $optionCounts = $lines = $taxes = $options = [];
		$subtotal = $total = 0.0;
		$quantity = 0;
		foreach ($rows as $row) {
			$id = (int)$row['product_id'];
			$counts[$id] = ($counts[$id] ?? 0) + (int)$row['quantity'];
		}
		$native = $this->cart->getProducts();
		if (count($native) !== count($rows)) throw new DomainException('changed');
		foreach ($rows as $row) {
			$id = (int)$row['product_id'];
			$qty = (int)$row['quantity'];
			if ($row['subscription_plan_id'] || $qty < 1) throw new DomainException('checkout');
			$item = $this->context($id,'product');
			$product = $item['product'];
			if ($counts[$id] > (int)$product['quantity']) throw new DomainException('quantity');
			$master = (int)$product['master_id'] ?: $id;
			$masterCounts[$master] = ($masterCounts[$master] ?? 0) + $qty;
			$values = json_decode($row['option'],true);
			if (!is_array($values)) throw new DomainException('checkout');
			$part = $this->calculate($item,['quantity'=>$qty,'option'=>$values],$token,$counts[$id]);
			$line = $part['line'];
			$current = $native[$row['cart_id']] ?? [];
			if (empty($current['stock']) || (int)$current['quantity'] !== $qty || abs($current['total']-$line['total']) > 0.0001) throw new DomainException('checkout');
			foreach ($line['option'] as $option) {
				$key = $option['product_option_value_id'];
				if ($key) $optionCounts[$key] = ($optionCounts[$key] ?? 0) + $qty;
			}
			$lines[] = $line;
			$subtotal += $line['total'];
			$total += $part['total'];
			$quantity += $qty;
			foreach ($part['totals'] as $amount) {
				if ($amount['code'] === 'tax') $taxes[$amount['title']] = ($taxes[$amount['title']] ?? 0) + $amount['value'];
			}
			$options[] = ['name'=>$part['preview']['name'] . ' × ' . $qty,'value'=>$part['preview']['total']];
			array_push($options,...$part['preview']['options']);
		}
		foreach (['product'=>$masterCounts,'product_option_value'=>$optionCounts] as $table=>$required) {
			if (!$required) continue;
			$ids = implode(',',array_map('intval',array_keys($required)));
			foreach ($this->db->query("SELECT {$table}_id AS id, quantity FROM " . DB_PREFIX . "$table WHERE subtract=1 AND {$table}_id IN ($ids)")->rows as $stock) {
				if ($required[$stock['id']] > (int)$stock['quantity']) throw new DomainException('quantity');
			}
		}
		if ($total >= 100000000000) throw new DomainException('checkout');
		$totals = [$this->totalRow('sub_total',$this->language->get('text_quick_subtotal'),$subtotal)];
		foreach ($taxes as $title=>$value) $totals[] = $this->totalRow('tax',(string)$title,$value);
		$totals[] = $this->totalRow('total',$this->language->get('text_quick_total'),$total);
		$currency = $context['currency'];
		$ids = array_map('intval',array_column($rows,'cart_id'));
		$preview = ['name'=>$this->language->get('text_basket'),'minimum'=>1,'maximum'=>1,'quantity'=>$quantity,'price'=>'',
			'options'=>$options,'total'=>html_entity_decode($this->currency->format($total,$currency['code']),ENT_QUOTES,'UTF-8'),
			'signature'=>$this->sign([$token,$context['status'],$this->config->get('config_customer_group_id'),$ids,$lines,$totals,$currency['code'],$currency['value']])];
		return compact('ids','lines','totals','total','preview');
	}

	private function calculate(array $context, array $post, string $token, int $tier = 0): array {
		$product = $context['product'];
		$id = (int)$product['product_id'];
		$quantity = filter_var($post['quantity'] ?? null, FILTER_VALIDATE_INT);
		$minimum = max(1, (int)$product['minimum']);
		if ($quantity === false) throw new DomainException('quantity');
		if (($tier ?: $quantity) < $minimum) throw ProductError::quantity($minimum, (int)$product['quantity'], true);
		if (!is_array($post['option'] ?? []) || !empty($post['subscription_plan_id'])) throw new DomainException('option');
		[$options, $extra, $maximum] = $this->options($context, $post['option'] ?? [], $quantity);

		$tier = $tier ?: $quantity;
		// Cart lines of the same product share a tier. A single-product order remains independent.
		$group = (int)$this->config->get('config_customer_group_id');
		$row = $this->db->query("SELECT p.price AS base,d.type,d.price FROM " . DB_PREFIX . "product p
			LEFT JOIN " . DB_PREFIX . "product_discount d ON d.product_id=p.product_id AND d.customer_group_id=$group
				AND d.quantity<=$tier AND (d.date_start='0000-00-00' OR d.date_start<NOW())
				AND (d.date_end='0000-00-00' OR d.date_end>NOW())
			WHERE p.product_id=$id ORDER BY d.quantity DESC,d.priority ASC,d.price ASC LIMIT 1")->row;
		if (!$row) throw new DomainException('changed');
		$base = (float)$row['base'] + $extra;
		$amount = (float)$row['price'];
		$price = match ($row['type']) {
			'P' => $base - $base * ($amount / 100),
			'F' => $amount + $extra,
			'S' => $base - $amount,
			default => $base
		};
		if (!is_finite($price) || $price < 0) throw new DomainException('checkout');
		$taxId = (int)$product['tax_class_id'];
		$subtotal = $price * $quantity;
		$total = $subtotal;
		$lineTax = 0.0;
		$totals = [$this->totalRow('sub_total', $this->language->get('text_quick_subtotal'), $subtotal)];
		if (isset($context['totals']['tax'])) {
			foreach ($this->tax->getRates($price, $taxId) as $rate) {
				$tax = $rate['amount'] * ($rate['type'] === 'P' ? $quantity : 1);
				if ($tax <= 0) continue;
				$totals[] = $this->totalRow('tax', $rate['name'], $tax);
				$total += $tax;
				$lineTax += $tax;
			}
		}
		if ($total <= 0 || $total >= 100000000000) throw new DomainException('checkout');
		$totals[] = $this->totalRow('total', $this->language->get('text_quick_total'), $total);
		// OpenCart multiplies the saved tax by the quantity. A fixed rate applies
		// once per line, so save the tax of the line divided by the quantity.
		$line = [
			'product_id' => $id, 'master_id' => (int)$product['master_id'], 'name' => $product['name'], 'model' => $product['model'],
			'quantity' => $quantity, 'option' => $options, 'price' => $price, 'total' => $subtotal,
			'tax' => $lineTax / $quantity, 'reward' => (int)$product['reward'] * $quantity
		];
		$currency = $context['currency'];
		$signature = $this->sign([$token, $context['status'], $group, $line, $totals, $context['code'], $currency['code'], $currency['value']]);
		$unit = $this->tax->calculate($price, $taxId, (bool)$this->config->get('config_tax') && isset($context['totals']['tax']));
		// A fixed tax applies once per line. Only show a unit price if it
		// reproduces the total after conversion and currency rounding.
		$precision = (int)$currency['decimal_place'];
		$roundedUnit = round($unit * $currency['value'], $precision);
		$showUnit = round($roundedUnit * $quantity, $precision) === round($total * $currency['value'], $precision);
		$preview = [
			'minimum' => $minimum,
			'maximum' => $maximum,
			'name' => html_entity_decode($line['name'], ENT_QUOTES, 'UTF-8'), 'quantity' => $quantity,
			'options' => array_map(static fn($item) => [
				'name' => html_entity_decode($item['name'], ENT_QUOTES, 'UTF-8'),
				'value' => html_entity_decode($item['value'], ENT_QUOTES, 'UTF-8')
			], $options),
			'price' => $showUnit ? html_entity_decode($this->currency->format($unit, $currency['code']), ENT_QUOTES, 'UTF-8') : '',
			'total' => html_entity_decode($this->currency->format($total, $currency['code']), ENT_QUOTES, 'UTF-8'),
			'signature' => $signature
		];
		return compact('line', 'totals', 'total', 'preview');
	}

	private function countries(array $context): array {
		if (!Workflow::read($context['settings'])['sales']['delivery']) return [];
		$this->load->model('localisation/country');
		return array_column($this->model_localisation_country->getCountries(),'name','country_id');
	}

	private function estimate(array $context,array $post,string $token,?array $cart,bool $submit): array {
		$calculate = fn() => $cart===null ? $this->calculate($context,$post,$token) : $this->basketQuote($context,$token,$cart);
		if (empty($post['delivery'])) return $calculate();
		$input = $post['delivery'];
		if (!is_array($input) || !$this->countries($context)) throw new DomainException('changed');
		foreach ($input as $value) if (!is_string($value) || preg_match('/[<>\x00-\x1f]/',$value)) throw new DomainException('changed');
		$country = $this->model_localisation_country->getCountry((int)($input['country_id'] ?? 0));
		$zones = $shipping = $payment = [];
		$pending = static function() use (&$zones,&$shipping,&$payment,$submit) {
			if ($submit) throw new DomainException('changed');
			return ['preview'=>['methods'=>compact('zones','shipping','payment')]];
		};
		if (!$country || empty($country['status'])) return $pending();
		$country_id = (int)$country['country_id'];
		$this->load->model('localisation/zone');
		$zones = array_column($this->model_localisation_zone->getZonesByCountryId($country_id),'name','zone_id');
		$zone_id = $zones ? (int)($input['zone_id'] ?? 0) : 0;
		if ($zones && !isset($zones[$zone_id])) return $pending();
		$address = compact('country_id','zone_id') + ['country'=>$country['name'],'zone'=>$zones[$zone_id] ?? '','address_format'=>$country['address_format'] ?? ''];
		foreach (['city'=>128,'address_1'=>128,'postcode'=>10] as $key=>$max) {
			$value = trim($input[$key] ?? '');
			if ((!$value && ($key!=='postcode' || $country['postcode_required'])) || mb_strlen($value)>$max) return $pending();
			$address[$key] = $value;
		}
		$old = [$this->cart,$this->tax,$this->session->data];
		try {
			$tax = clone $this->tax;
			$tax->clear();
			$tax->setShippingAddress($country_id,$zone_id);
			$tax->setPaymentAddress($country_id,$zone_id);
			$tax->setStoreAddress((int)$this->config->get('config_country_id'),(int)$this->config->get('config_zone_id'));
			$this->registry->set('tax',$tax);
			$quote = $calculate();
			$lines = $quote['lines'] ?? [$quote['line']];
			$weight = 0;
			$ships = false;
			foreach ($lines as &$line) {
				$product = $this->model_catalog_product->getProduct($line['product_id']);
				$line += $product;
				if (!$product['shipping']) continue;
				$ships = true;
				$mass = (float)$product['weight'];
				foreach ($line['option'] as $option) {
					$oid = (int)($option['product_option_value_id'] ?? 0);
					if (!$oid) continue;
					$opt = $this->db->query('SELECT weight,weight_prefix FROM '.DB_PREFIX."product_option_value WHERE product_option_value_id=$oid")->row;
					if ($opt) $mass += ($opt['weight_prefix']==='-' ? -1 : 1)*$opt['weight'];
				}
				$weight += $this->weight->convert($mass*$line['quantity'],$product['weight_class_id'],$this->config->get('config_weight_class_id'));
			}
			unset($line);
			$this->registry->set('cart', new class($lines,$weight,$ships,$quote['total']) {
				public function __construct(private array $lines,private float $weight,private bool $ships,private float $total) {}
				public function getProducts(): array { return $this->lines; }
				public function getWeight(): float { return $this->weight; }
				public function getSubTotal(): float { return array_sum(array_column($this->lines,'total')); }
				public function getTotal(): float { return $this->total; }
				public function countProducts(): int { return array_sum(array_column($this->lines,'quantity')); }
				public function hasShipping(): bool { return $this->ships; }
				public function hasSubscription(): bool { return false; }
				public function hasProducts(): bool { return true; }
			});
			unset($this->session->data['shipping_method'],$this->session->data['payment_method']);
			$this->session->data['shipping_address'] = $this->session->data['payment_address'] = $address;
			$delivery = ['address'=>$address,'shipping'=>[]];
			foreach (['shipping','payment'] as $type) {
				if ($type==='shipping' && !$ships) continue;
				$choices = [];
				foreach ($this->model_setting_extension->getExtensionsByType($type) as $ext) {
					$code = $ext['code'];
					if (!$this->config->get($type.'_'.$code.'_status')) continue;
					try {
						$model = $this->factory->model("extension/{$ext['extension']}/$type/$code");
						$result = $type==='shipping' ? $model->getQuote($address) : $model->getMethods($address);
						if (!empty($result['error'])) continue;
						foreach ($result[$type==='shipping'?'quote':'option'] ?? [] as $method) {
							if (empty($method['code']) || empty($method['name'])) continue;
							$key = $method['code'];
							$choices[$key] = $method;
							${$type}[$key] = html_entity_decode(strip_tags($method['name'].' '.($method['text'] ?? '')),ENT_QUOTES,'UTF-8');
						}
					} catch (Throwable) { continue; }
				}
				$method = $choices[$input[$type] ?? ''] ?? null;
				if (!$method) return $pending();
				$delivery[$type] = $this->session->data[$type.'_method'] = $method;
				if ($type==='shipping') {
					if (!isset($context['totals']['shipping']) || !is_numeric($method['cost'] ?? null) || $method['cost']<0) return $pending();
					$cost = (float)$method['cost'];
					$last = array_pop($quote['totals']);
					$quote['totals'][] = $this->totalRow('shipping',$method['name'],$cost);
					$quote['total'] += $cost;
					if (isset($context['totals']['tax'])) foreach ($tax->getRates($cost,(int)($method['tax_class_id'] ?? 0)) as $rate) {
						$quote['totals'][] = $this->totalRow('tax',$rate['name'],$rate['amount']);
						$quote['total'] += $rate['amount'];
					}
					if (!is_finite($quote['total']) || $quote['total']>=100000000000) throw new DomainException('changed');
					$last['value'] = $quote['total'];
					$quote['totals'][] = $last;
				}
			}
			$quote['delivery'] = $delivery;
			$quote['preview']['methods'] = compact('zones','shipping','payment');
			$quote['preview']['signature'] = $this->sign([$quote['preview']['signature'],$delivery,$quote['totals']]);
			$quote['preview']['total'] = $this->currency->format($quote['total'],$context['currency']['code']);
			return $quote;
		} finally {
			$this->registry->set('cart',$old[0]);
			$this->registry->set('tax',$old[1]);
			$this->session->data = $old[2];
		}
	}

	private function totalRow(string $code, string $title, float $value): array {
		return ['extension' => 'opencart', 'code' => $code, 'title' => $title, 'value' => $value,
			'sort_order' => (int)$this->config->get('total_' . $code . '_sort_order')];
	}

	/** Ignore unconfigured inputs. OpenCart has already HTML-escaped request values. */
	private function additionalFields(array $fields, array $post): array {
		$errors = [];
		$values = ['email' => $this->customer->isLogged() ? $this->customer->getEmail() : ''];
		foreach ($fields as $key => $field) {
			if (!empty($field['depends']) && ($values[$field['depends']] ?? '') !== $field['equals']) continue;
			$raw = $post[$key] ?? '';
			$value = is_string($raw) ? trim(htmlspecialchars_decode($raw, ENT_COMPAT)) : '';
			$value = str_replace(["\r\n", "\r"], "\n", $value);
			$invalid = !is_string($raw) || ($field['required'] && !preg_match('/\S/u', $value))
				|| !mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > (Fields::LIMITS[$key] ?? 120)
				|| preg_match('/[<>\x00-\x09\x0b-\x1f\x7f]/', $value)
				|| ($key !== 'comment' && str_contains($value, "\n"));
			if ($key === 'email' && $value !== '') {
				$invalid = $invalid || !filter_var($value, FILTER_VALIDATE_EMAIL)
					|| strlen(htmlspecialchars($value, ENT_COMPAT, 'UTF-8')) > Fields::LIMITS[$key];
			}
			if (isset($field['kind']) && !Fields::accepts($field, $value)) $invalid = true;
			if ($invalid) $errors[$key] = $this->language->get(isset(Fields::LIMITS[$key]) ? 'error_' . $key : 'error_extra');
			$values[$key] = htmlspecialchars($value, ENT_COMPAT, 'UTF-8');
		}
		return [$values, $errors];
	}

	public function process(array $post, bool $submit): array {
		$result = null;
		$mail = 'none';
		$customerMail = null;
		$order = 0;
		try {
			$source = null;
			$reply = $this->evaluate($post, $submit, $result, $mail, $customerMail, $source);
			$order = (int)($reply['order_id'] ?? 0);
			if ($result !== null) {
				if ($order) $result = $result === 'replay' ? 'replay' : 'created';
				elseif (isset($reply['error']['captcha'])) $result = 'captcha';
				elseif (!empty($reply['retryable'])) $result = 'busy';
				else $result = 'fields';
			}
			return $reply;
		} catch (DomainException $e) {
			if ($result === 'error') {
				$result = match ($e->getMessage()) {
					'unavailable', 'maximum', 'stock_option' => 'stock',
					'minimum', 'quantity' => $e->getMessage(),
					'option', 'invalid_option', 'required_option', 'text_option' => 'option',
					'form_changed' => 'form',
					'changed' => 'quote',
					default => 'checkout'
				};
			}
			throw $e;
		} finally {
			// After rollback/commit and lock release. Diagnostics must never replace the real response.
			if ($result !== null) {
				try {
					$store = (int)$this->config->get('config_store_id');
					$this->load->model('setting/setting');
					$days = Journal::days($this->model_setting_setting->getSetting('module_quick_order', $store));
					Journal::record($this->db, $store, (int)$post['product_id'], $order, $result, $mail, $days ?? Journal::DAYS, $source);
					if ($order && $customerMail !== null) {
						Journal::record($this->db, $store, (int)$post['product_id'], $order, 'customer', $customerMail, $days ?? Journal::DAYS, $source);
					}
				} catch (Throwable $error) {
					$this->report('Quick order diagnostics unavailable');
				}
			}
		}
	}

	private function evaluate(array $post, bool $submit, ?string &$result, string &$mail, ?string &$customerMail, ?string &$source): array {
		$id = filter_var($post['product_id'] ?? null, FILTER_VALIDATE_INT);
		$token = $post['quick_order_token'] ?? null;
		if ($id < 1 || !is_string($token) || !preg_match('/^((\d{10})-[a-f0-9]{32}(?:-[a-z]{1,16})?)\.([a-f0-9]{64})(?:\.([a-f0-9]{64}))?$/D', $token, $parts)
			|| (int)$parts[2] < time() - 3600 || (int)$parts[2] > time()) throw new DomainException('warning');

		$store = (int)$this->config->get('config_store_id');
		$base = $parts[1] . '.' . $parts[3];
		if (isset($parts[4]) && !hash_equals($this->sign([$base, $id, $store, $this->customer->getId()]), $parts[4])) {
			throw new DomainException('changed');
		}
		// The optional section is part of the signed nonce. Pre-1.15 forms have no attribution.
		$source = explode('-', $parts[1], 3)[2] ?? null;
		$basket = $source === 'cart';
		if ($source !== null && !$basket && !in_array($source, Visibility::SECTIONS, true)) throw new DomainException('warning');
		// Ignore quotes and unauthenticated garbage. Older tokens are checked against the full context below.
		if ($submit) {
			if (isset($parts[4])) $result = 'error';
			if (($post['website'] ?? '') !== '') {
				if ($result !== null) $result = 'trap';
				throw new DomainException('warning');
			}
			$name = is_string($post['name'] ?? null) ? trim(html_entity_decode($post['name'], ENT_QUOTES, 'UTF-8')) : '';
			$telephone = is_string($post['telephone'] ?? null) ? trim($post['telephone']) : '';
			$digits = preg_replace('/\D/', '', $telephone);
			$errors = [];
			if (!preg_match('/\p{L}/u', $name) || preg_match('/[<>\x00-\x1f\x7f]/', $name)
				|| mb_strlen(htmlspecialchars($name, ENT_COMPAT, 'UTF-8'), 'UTF-8') > 32) $errors['name'] = $this->language->get('error_name');
			if (!preg_match('/^\+?[0-9 ()-]{1,32}$/D', $telephone) || strlen($telephone) > 32
				|| strlen($digits) < 7 || strlen($digits) > 15) $errors['telephone'] = $this->language->get('error_telephone');
			if (($post['agree'] ?? '') !== '1') $errors['agree'] = $this->language->get('error_agree');
			if ($errors) return ['error' => $errors];
		}
		// A receipt belongs to this session even if stock or consent has changed
		// since commit. Older forms still need the original full context check.
		if (!$submit || !isset($parts[4])) {
			$context = $this->context($id);
			if (!hash_equals($this->formMac($id, $parts[1], $context), $parts[3])) throw new DomainException('form_changed');
			if (!$submit) return $this->estimate($context,$post,$token,$basket ? $this->basket() : null,false)['preview'];
			$result = 'error';
		}

		$table = self::TABLE;
		$key = hash('sha256', $base);
		$secret = (string)$this->config->get('config_encryption');
		$phone = hash_hmac('sha256', $digits, $secret);
		$ip = hash_hmac('sha256', $this->request->server['REMOTE_ADDR'] ?? '', $secret);
		$lock = hash('sha256', DB_DATABASE . ':' . $table . ':' . $store);
		if (!$this->db->query("SELECT GET_LOCK('$lock', 3) AS acquired")->row['acquired']) return ['retryable' => true];
		try {
			$old = $this->db->query("SELECT order_id,phone_hash FROM $table WHERE request_key='$key' AND store_id=$store")->row;
			if ($old) {
				if (!$old['order_id'] || !hash_equals($old['phone_hash'], $phone)) {
					$result = 'conflict';
					throw new DomainException('limit');
				}
				$result = 'replay';
				return ['order_id' => (int)$old['order_id']];
			}
			$this->db->query('START TRANSACTION');
			try {
				// Validate again under the lock, including variant stock and the
				// quote signed for the current currency and consent document.
				$cartRows = $basket ? $this->basket(true) : [];
				$ids = $basket ? array_unique(array_map('intval',array_column($cartRows,'product_id'))) : [$id];
				foreach ($ids as $lockedId) {
					$this->lockProduct($lockedId);
				}
				$context = $this->context($id);
				if (!hash_equals($this->formMac($id, $parts[1], $context), $parts[3])) throw new DomainException('form_changed');
				[$values, $errors] = $this->additionalFields($context['fields'], $post);
				if ($context['schedule'] && !isset($errors['callback_time']) && $values['callback_time'] !== '') {
					[$date, $time] = array_pad(explode(' ', $values['callback_time'], 2), 2, '');
					$slots = Schedule::slots($context['schedule'], new \DateTimeImmutable());
					if (!in_array($time, $slots[$date] ?? [], true)) $errors['callback_time'] = $this->language->get('error_slot');
				}
				$rules = $context['protection'];
				if ($rules['captcha'] && ($post['captcha'] ?? '') !== (string)array_sum($this->challenge($parts[1]))) {
					$errors['captcha'] = $this->language->get('error_captcha');
				}
				if ($errors) {
					$this->db->query('ROLLBACK');
					return ['error' => $errors];
				}
				$filters = ['ip' => "ip_hash='$ip'", 'phone' => "phone_hash='$phone'", 'product' => "phone_hash='$phone' AND product_id=$id"];
				foreach ($filters as $type => $filter) {
					$offset = $rules['limit_' . $type] - 1;
					$minutes = $rules['minutes_' . $type];
					if ($this->db->query("SELECT 1 FROM $table WHERE store_id=$store AND $filter
						AND date_added>DATE_SUB(NOW(), INTERVAL $minutes MINUTE) LIMIT $offset,1")->num_rows) {
						$result = 'limit_' . $type;
						throw new DomainException('limit');
					}
				}
				$quote = $this->estimate($context,$post,$token,$basket ? $cartRows : null,true);
				if (!is_string($post['signature'] ?? null) || !hash_equals($quote['preview']['signature'], $post['signature'])) throw new DomainException('changed');

				$info = $context['info'];
				$this->db->query("INSERT INTO $table (request_key,store_id,product_id,information_id,ip_hash,phone_hash,date_added)
					VALUES ('$key',$store,$id,$info,'$ip','$phone',NOW())");
				$orderId = $this->createOrder($context, $quote, htmlspecialchars($name, ENT_COMPAT, 'UTF-8'), $telephone, $values);
				if (!empty($context['settings']['module_quick_order_sales']['reserve'])) {
					(new Commerce($this->db,$store))->reserve($orderId,$quote['lines'] ?? [$quote['line']]);
				}
				$this->db->query("UPDATE $table SET order_id=$orderId WHERE request_key='$key' AND store_id=$store");
				if ($this->db->countAffected() !== 1) throw new RuntimeException('Quick order receipt unavailable');
				if ($basket) {
					$ids = implode(',', $quote['ids']);
					$this->db->query("DELETE FROM " . DB_PREFIX . "cart WHERE cart_id IN ($ids) AND store_id=$store AND customer_id=" . (int)$this->customer->getId()
						. " AND session_id='" . $this->db->escape($this->session->getId()) . "'");
					if ($this->db->countAffected() !== count($quote['ids'])) throw new DomainException('changed');
				}
				$this->db->query('COMMIT');
			} catch (Throwable $error) {
				$this->db->query('ROLLBACK');
				throw $error;
			}
		} finally {
			$this->db->query("SELECT RELEASE_LOCK('$lock')");
		}

		// Only the creator reaches this point. Retries return the saved receipt
		// above, even while a slow mail server is still handling the first request.
		if ($basket) unset($this->session->data['shipping_methods'], $this->session->data['payment_methods'], $this->session->data['order_id']);
		$flow = Workflow::read($context['settings']);
		$flow['sales']['callback'] = (int)($context['settings']['module_quick_order_order_status_id'] ?? 0);
		try {
			Workflow::created($this->db, $store, $orderId, $flow, $post, new \DateTimeZone($this->config->get('config_timezone') ?: 'UTC'));
		} catch (Throwable) {
			$this->log->write('Quick Order: workflow unavailable for order #' . $orderId);
		}
		$this->logConsent($orderId, $context, $name, $telephone, htmlspecialchars_decode($values['email'], ENT_COMPAT));
		if ($rules['retention_days']) {
			$days = $rules['retention_days'];
			try {
				$this->db->query("DELETE r,c FROM $table r LEFT JOIN {$table}_consent c ON c.order_id=r.order_id AND c.store_id=r.store_id
					WHERE r.store_id=$store AND r.date_added<DATE_SUB(NOW(), INTERVAL $days DAY)");
			} catch (Throwable $error) {
				$this->report("Quick order cleanup failed for store $store");
			}
		}
		$mail = 'disabled';
		if (!empty($context['settings']['module_quick_order_manager_status'])) {
			$mail = 'failed';
			try {
				$mail = (new Manager($this->registry))->notify($orderId, $context['settings'], $context['code'], $quote['preview'], $name, $telephone, $values);
			} catch (Throwable $error) {
				Manager::failure($this->log, $orderId, 0);
			}
		}
		if (isset($context['fields']['email']) && in_array($context['settings']['module_quick_order_customer_status'] ?? 0, [1, '1'], true)) {
			try {
				$customerMail = (new Manager($this->registry))->confirm($orderId, $values['email']);
			} catch (Throwable $error) {
				$customerMail = 'failed';
				Manager::failure($this->log, $orderId, 0, true);
			}
		}
		$response = ['order_id' => $orderId];
		if (($post['analytics'] ?? '') === '1' && ($flow['ga4'] || $flow['counter'])) {
			$response['metrics'] = ['ga4'=>$flow['ga4'], 'counter'=>$flow['counter']];
		}
		return $response;
	}

	/** With OCN Privacy installed the consent joins its log with the text that was agreed to. A failure never undoes the order. */
	private function logConsent(int $orderId, array $context, string $name, string $telephone, string $email): void {
		$text = $consentId = 0;
		$store = $context['store'];
		$table = self::TABLE . '_consent';
		try {
			if (!$this->privacy()) return;
			// Create a pending link first. Privacy can run DDL and must only be
			// called after commit. Incomplete records remain visible to the admin.
			if (!$this->db->query("SHOW TABLES LIKE '$table'")->num_rows) Protection::install($this->db);
			$this->db->query("INSERT INTO $table (store_id,order_id,consent_id) VALUES ($store,$orderId,0)");
			$this->load->model('extension/ocn_privacy/other/consent');
			$policy = $context['policy'];
			$consent = $this->model_extension_ocn_privacy_other_consent;
			$text = $consent->getConsentTextId([
				'information_id' => $context['info'],
				'label' => $this->language->get('text_agree') . ' ' . html_entity_decode($policy['title'], ENT_QUOTES, 'UTF-8'),
				'title' => $policy['title'],
				'description' => $policy['description']
			]);
			if (!is_int($text) || $text < 1) throw new RuntimeException('Consent text missing');
			$consentId = $consent->addConsent([
				'consent_text_id' => $text,
				'form' => 'quick_order',
				'customer_id' => (int)$this->customer->getId(),
				'name' => $name,
				'email' => $email,
				'telephone' => $telephone,
				'ip' => $this->request->server['REMOTE_ADDR'] ?? '',
				'user_agent' => $this->request->server['HTTP_USER_AGENT'] ?? ''
			]);
			if (!is_int($consentId) || $consentId < 1) throw new RuntimeException('Consent missing');
			$this->db->query("UPDATE $table SET consent_id=$consentId,consent_text_id=$text WHERE store_id=$store AND order_id=$orderId");
			if ($this->db->countAffected() !== 1) throw new RuntimeException('Consent link missing');
		} catch (Throwable $error) {
			$this->report("Quick order #$orderId: consent log failed (" . $error::class . ')');
		}
	}

	private function report(string $message): void {
		try {
			$this->log->write($message);
		} catch (Throwable $ignored) {
			// The order was already committed.
		}
	}

	private function createOrder(array $context, array $quote, string $name, string $telephone, array $values): int {
		$currency = $context['currency'];
		$comment = $this->language->get('text_order_comment');
		$orderComment = $comment;
		foreach (['callback_time', 'comment'] as $key) {
			if (($values[$key] ?? '') !== '') $orderComment .= "\n" . $this->language->get('entry_' . $key) . ' — ' . $values[$key];
		}
		foreach ($context['fields'] as $key => $field) {
			if (isset($field['en-gb']) && ($values[$key] ?? '') !== '') {
				$label = $field[$context['code']] ?? $field['en-gb'];
				$orderComment .= "\n" . htmlspecialchars($label, ENT_COMPAT, 'UTF-8') . ' — ' . match ($field['kind']) {
					'checkbox' => $context['code'] === 'ru-ru' ? 'Да' : 'Yes',
					'select','radio' => htmlspecialchars(Fields::choices($field, $context['code'])[$values[$key]], ENT_COMPAT, 'UTF-8'),
					default => $values[$key]
				};
			}
		}
		$order = [
			'subscription_id' => 0, 'invoice_prefix' => $this->config->get('config_invoice_prefix'),
			'store_id' => $context['store'], 'store_name' => $this->config->get('config_name'), 'store_url' => $this->config->get('config_url'),
			'customer_id' => (int)$this->customer->getId(), 'customer_group_id' => (int)$this->config->get('config_customer_group_id'),
			'firstname' => $name, 'lastname' => '', 'telephone' => $telephone, 'custom_field' => [],
			'email' => $values['email'],
			'comment' => $orderComment, 'products' => $quote['lines'] ?? [$quote['line']], 'totals' => $quote['totals'], 'total' => $quote['total'],
			'affiliate_id' => 0, 'commission' => 0, 'marketing_id' => 0, 'tracking' => '',
			'language_id' => (int)$this->config->get('config_language_id'), 'language_code' => $context['code'],
			'currency_id' => (int)$currency['currency_id'], 'currency_code' => $currency['code'], 'currency_value' => (float)$currency['value'],
			'ip' => substr($this->request->server['REMOTE_ADDR'] ?? '', 0, 40), 'forwarded_ip' => '',
			'user_agent' => mb_substr($this->request->server['HTTP_USER_AGENT'] ?? '', 0, 255),
			'accept_language' => mb_substr($this->request->server['HTTP_ACCEPT_LANGUAGE'] ?? '', 0, 255)
		];
		foreach (['shipping', 'payment'] as $type) {
			foreach (['firstname','lastname','company','address_1','address_2','city','postcode','country','zone','address_format'] as $field) {
				$order[$type . '_' . $field] = '';
			}
			foreach (['address_id','country_id','zone_id'] as $field) $order[$type . '_' . $field] = 0;
			$order[$type . '_custom_field'] = [];
			// The 4.1 invoice reads payment_method.name even before a method
			// is selected. Leave both fields blank until the manager selects one.
			$order[$type . '_method'] = $type === 'payment' ? ['name' => '', 'code' => ''] : [];
		}

		if (isset($quote['delivery'])) {
			foreach (['shipping','payment'] as $type) {
				foreach ($quote['delivery']['address'] as $key=>$value) $order[$type.'_'.$key] = $value;
				$order[$type.'_firstname'] = $name;
				$order[$type.'_method'] = $quote['delivery'][$type];
			}
		}
		$this->load->model('checkout/order');
		$orderId = $this->model_checkout_order->addOrder($order);
		// OC 4.1's first-history mail listener ignores notify=false. Call the
		// native method directly for this pending, unpaid status only. Later
		// transitions to processing/complete use the normal checkout events.
		if (!$orderId || !$this->factory->model('checkout/order')->addHistory($orderId, $context['status'], $comment, false)) {
			throw new RuntimeException('Order history creation failed');
		}
		return $orderId;
	}
}
