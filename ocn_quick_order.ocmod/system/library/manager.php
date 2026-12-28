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
	public static function failure(object $log, int $orderId, int $slot): void {
		try {
			$log->write("Quick order #$orderId: manager mail failed (recipient $slot)");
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

	public function notify(int $orderId, array $settings, string $code, array $preview, string $name, string $telephone, array $values): string {
		$emails = explode(',', $settings['module_quick_order_manager_emails'] ?? '');
		$store = html_entity_decode((string)$this->config->get('config_name'), ENT_QUOTES, 'UTF-8');
		$message = self::render($this->language->get('text_manager_subject'), $this->language->get('text_manager_body'),
			$store, $orderId, $settings, $code, $preview, $name, $telephone, $values);
		$config = $this->config;
		$engine = (string)$config->get('config_mail_engine');
		$transport = ['parameter' => $config->get('config_mail_parameter')];
		foreach (['hostname', 'username', 'password', 'port', 'timeout'] as $key) {
			$value = $config->get('config_mail_smtp_' . $key);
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
				self::failure($this->log, $orderId, $index + 1);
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
				$mail->setFrom($config->get('config_email'));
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
			else self::failure($this->log, $orderId, $index + 1);
		}
		return !$accepted ? 'failed' : ($accepted === count($seen) ? 'sent' : 'partial');
	}
}
