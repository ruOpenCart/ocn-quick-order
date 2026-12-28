<?php
namespace Opencart\Catalog\Controller\Extension\OcnQuickOrder\Module;

use DomainException;
use Opencart\System\Library\Extension\OcnQuickOrder\ProductError;
use Throwable;

/**
 * Class QuickOrder
 *
 * Quote and submit of the "Buy in one click" dialog. The button and the dialog reach the product page
 * through the event controller (event/button).
 *
 * @package Opencart\Catalog\Controller\Extension\OcnQuickOrder\Module
 */
class QuickOrder extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'extension/ocn_quick_order/module/quick_order';

	public function form(): void {
		$this->load->language(self::ROUTE);
		try {
			$id = $this->request->post['product_id'] ?? '';
			if (!is_string($id) || !ctype_digit($id)) throw new DomainException('checkout');
			$this->load->model(self::ROUTE);
			$form = $this->model_extension_ocn_quick_order_module_quick_order->form((int)$id, true);
			$params = ['language' => $form['appearance_locale']];
			$form['quote'] = $this->url->link(self::ROUTE . '.quote', $params);
			$form['submit'] = $this->url->link(self::ROUTE . '.submit', $params);
			$form['policy'] = $this->url->link('information/information', $params + ['information_id' => $form['information_id']]);
			$json = ['html' => $this->load->view(self::ROUTE, $form + $this->language->all())];
		} catch (DomainException $error) {
			$key = in_array($error->getMessage(), ['unsupported', 'unavailable'], true) ? $error->getMessage() : 'checkout';
			$json = ['error' => $this->language->get('error_' . $key)];
		}
		$this->respond($json);
	}

	public function quote(): void {
		$this->handle(false);
	}

	public function submit(): void {
		$this->handle(true);
	}

	private function handle(bool $submit): void {
		$this->load->language(self::ROUTE);
		try {
			if (($this->request->server['REQUEST_METHOD'] ?? '') !== 'POST') throw new DomainException('warning');
			$this->load->model(self::ROUTE);
			$json = $this->model_extension_ocn_quick_order_module_quick_order->process($this->request->post, $submit);
			if (!empty($json['retryable'])) $json['error']['warning'] = $this->language->get('text_retry');
			if (isset($json['order_id'])) $json['success'] = $this->language->get('text_success');
		} catch (ProductError $e) {
			$field = isset($e->details['option_id']) ? 'option' : 'quantity';
			$json = ['error' => [$field => sprintf($this->language->get('error_' . $e->getMessage()), $e->argument)]] + $e->details;
		} catch (DomainException $e) {
			$key = $e->getMessage();
			$field = in_array($key, ['quantity', 'option'], true) ? $key : 'warning';
			$json = ['error' => [$field => $this->language->get('error_' . $key)]];
			if ($key === 'form_changed') $json['form_changed'] = true;
		} catch (Throwable $error) {
			// SQL exceptions can contain contact details and session credentials.
			$this->log->write('Quick order failed: ' . $error::class);
			$json = ['error' => ['warning' => $this->language->get('error_warning')]];
			if ($submit) $json['retryable'] = true;
		}
		$this->respond($json);
	}

	private function respond(array $json): void {
		$this->response->addHeader('Content-Type: application/json; charset=utf-8');
		$this->response->addHeader('Cache-Control: private, no-store');
		$this->response->setOutput(json_encode($json, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
	}
}
