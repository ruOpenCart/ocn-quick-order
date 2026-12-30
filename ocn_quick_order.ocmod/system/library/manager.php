<?php
namespace Opencart\System\Library\Extension\OcnQuickOrder;

use Opencart\System\Library\Mail;
use Throwable;

class Manager extends \Opencart\System\Engine\Model {
	public static function validUrl(string $url): bool {
		return filter_var($url, FILTER_VALIDATE_URL)
			&& preg_match('~^https://[a-zA-Z0-9.-]+(?::[0-9]+)?/(?:[a-zA-Z0-9._-]+/)*index\.php$~D', $url)
			&& !preg_match('~/\.{1,2}/~', $url);
	}

	/** Log the slot, never the address, message, SMTP response or credentials. */
	public static function failure(object $log, int $orderId, int $slot, bool $customer = false): void {
		try {
			$log->write($customer ? "Quick order #$orderId: customer mail failed" : "Quick order #$orderId: manager mail failed (recipient $slot)");
		} catch (Throwable $ignored) {
			// A broken log must not change the response for a committed order.
		}
	}

	/** Format plain text only. Neither the transport nor the order database is accessed here. */
	public static function render(string $subjectFormat, string $defaultBody, string $store, int $orderId,
		array $settings, string $code, array $preview, string $name, string $telephone, array $values): array {
		$url = $settings['module_quick_order_manager_url'] ?? '';
		$link = '';
		if (self::validUrl($url)) {
			$link = $url . '?route=common/login&quick_order_id=' . $orderId;
		}
		$options = [];
		foreach ($preview['options'] as $option) $options[] = $option['name'] . ' — ' . $option['value'];
		$tokens = [
			'{order_id}' => (string)$orderId, '{store}' => $store, '{name}' => $name,
			'{telephone}' => $telephone, '{product}' => $preview['name'], '{quantity}' => (string)$preview['quantity'],
			'{total}' => $preview['total'], '{options}' => implode("\n", $options), '{link}' => $link
		];
		foreach (['comment', 'callback_time', 'email'] as $key) {
			$tokens['{' . $key . '}'] = html_entity_decode($values[$key] ?? '', ENT_QUOTES, 'UTF-8');
		}
		$locale = $code === 'ru-ru' ? 'ru-ru' : 'en-gb';
		$template = $settings['module_quick_order_manager_templates'][$locale] ?? '';
		$subject = strtr($subjectFormat, $tokens);
		$body = trim(strtr($template !== '' ? $template : $defaultBody, $tokens));
		if ($body === '' || $body === '0') $body = $subject . "\n" . $body;
		return compact('subject', 'body');
	}

	public function notify(int $orderId, array $settings, string $code, array $preview, string $name, string $telephone, array $values, array $language = [], array $config = []): string {
		$emails = explode(',', $settings['module_quick_order_manager_emails'] ?? '');
		$store = $this->storeName($config);
		$message = self::render($language['text_manager_subject'] ?? $this->language->get('text_manager_subject'),
			$language['text_manager_body'] ?? $this->language->get('text_manager_body'),
			$store, $orderId, $settings, $code, $preview, $name, $telephone, $values);
		return $this->deliver($orderId, $emails, $store, $message, $config, false);
	}

	private function storeName(array $config): string {
		return str_replace(["\r", "\n"], '', html_entity_decode((string)($config['config_name'] ?? $this->config->get('config_name')), ENT_QUOTES, 'UTF-8'));
	}

	/** A receipt is deliberately independent of manager templates and internal links. */
	public function confirm(int $orderId, string $email, array $language = [], array $config = []): string {
		$address = trim(htmlspecialchars_decode($email, ENT_COMPAT));
		if (!filter_var($address, FILTER_VALIDATE_EMAIL)) return 'missing';
		$store = $this->storeName($config);
		$tokens = ['{store}' => $store, '{order_id}' => (string)$orderId];
		$message = [
			'subject' => strtr($language['text_customer_subject'] ?? $this->language->get('text_customer_subject'), $tokens),
			'body' => strtr($language['text_customer_body'] ?? $this->language->get('text_customer_body'), $tokens)
		];
		return $this->deliver($orderId, [$address], $store, $message, $config, true);
	}

	public function probe(string $email, array $config): bool {
		$message = ['subject'=>'OCN Quick Order SMTP test','body'=>'OCN Quick Order · SMTP test'];
		return $this->deliver(0, [$email], $this->storeName($config), $message, $config, false) === 'sent';
	}

	public function reminder(int $order, string $email, string $text, array $config): bool {
		return $this->deliver($order, [$email], $this->storeName($config), ['subject'=>'Quick Order #' . $order,'body'=>$text], $config, false) === 'sent';
	}

	public function restock(string $email,string $url,int $product,array $config): bool {
		if (!self::validUrl($url) || $product<1) return false;
		$url .= '?route=product/product&product_id='.$product;
		$subject = ($config['config_language'] ?? '')==='ru-ru' ? 'Товар снова в наличии' : 'Back in stock';
		return $this->deliver(0,[$email],$this->storeName($config),['subject'=>$subject,'body'=>$subject."\n".$url],$config,true)==='sent';
	}

	public function customerMessage(int $order, string $email, string $text, array $config): bool {
		$subject = (($config['config_language'] ?? '') === 'ru-ru' ? 'Быстрый заказ №' : 'Quick order #') . $order;
		return $this->deliver($order, [$email], $this->storeName($config), ['subject'=>$subject,'body'=>$text], $config, true) === 'sent';
	}

	private function deliver(int $orderId, array $emails, string $store, array $message, array $config, bool $customer): string {
		$get = fn(string $key) => $config[$key] ?? $this->config->get($key);
		$engine = (string)$get('config_mail_engine');
		$transport = ['parameter' => $get('config_mail_parameter')];
		foreach (['hostname', 'username', 'password', 'port', 'timeout'] as $key) {
			$value = $get('config_mail_smtp_' . $key);
			$transport['smtp_' . $key] = $key === 'password' ? html_entity_decode((string)$value, ENT_QUOTES, 'UTF-8') : $value;
		}
		$seen = [];
		$accepted = 0;
		foreach (array_slice($emails, 0, 10) as $index => $address) {
			$address = trim($address);
			$key = strtolower($address);
			if (isset($seen[$key])) continue;
			$seen[$key] = true;
			if (!$engine || !filter_var($address, FILTER_VALIDATE_EMAIL)) {
				self::failure($this->log, $orderId, $index + 1, $customer);
				continue;
			}
			// Keep transport warnings out of the storefront JSON and logs.
			set_error_handler(static function (int $level): bool {
				if (!(error_reporting() & $level)) return true;
				throw new \RuntimeException('Mail transport warning');
			}, E_WARNING | E_USER_WARNING);
			try {
				$mail = new Mail($engine, $transport);
				$mail->setTo($address);
				$mail->setFrom($get('config_email'));
				$mail->setSender($store);
				$mail->setSubject($message['subject']);
				$mail->setText($message['body']);
				$sent = $mail->send();
			} catch (Throwable $error) {
				$sent = false;
			} finally {
				restore_error_handler();
			}
			if ($sent) $accepted++;
			else self::failure($this->log, $orderId, $index + 1, $customer);
		}
		return !$accepted ? 'failed' : ($accepted === count($seen) ? 'sent' : 'partial');
	}
}
