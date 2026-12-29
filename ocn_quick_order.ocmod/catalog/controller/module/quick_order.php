<?php
namespace Opencart\Catalog\Controller\Extension\OcnQuickOrder\Module;

use Opencart\System\Library\Extension\OcnQuickOrder\Visibility;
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

	public function customer(): void {
		$this->response->addHeader('Cache-Control: no-store');
		$this->response->addHeader('Referrer-Policy: no-referrer');
		$this->response->addHeader('X-Frame-Options: DENY');
		$this->response->addHeader("Content-Security-Policy: default-src 'none'; script-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
		$route = 'extension/ocn_quick_order/module/quick_order';
		$this->load->language($route);
		$purpose = $this->request->get['purpose'] ?? '';
		$orderId = (int)($this->request->get['order'] ?? 0);
		$data = ['order_id'=>$orderId,'code'=>$this->config->get('config_language'),'purpose'=>$purpose === 'reorder' ? 'reorder' : 'confirm'];
		if ($this->request->server['REQUEST_METHOD'] === 'POST') {
			try {
				$post = $this->request->post;
				if (empty($this->session->data['qo_customer']) || !is_string($post['csrf'] ?? null)
					|| !hash_equals($this->session->data['qo_customer'],$post['csrf'])) throw new DomainException();
				$this->load->model($route);
				$this->load->model('setting/setting');
				$store = (int)$this->config->get('config_store_id');
				$settings = $this->model_setting_setting->getSetting('module_quick_order',$store);
				if (empty($settings['module_quick_order_status'])) throw new DomainException();
				$sales = \Opencart\System\Library\Extension\OcnQuickOrder\Workflow::read($settings)['sales'];
				\Opencart\System\Library\Extension\OcnQuickOrder\Sales::redeem($this->db,$store,$post['ticket'] ?? '',$purpose,$sales,
					function(int $order) { $this->model_extension_ocn_quick_order_module_quick_order->restoreCart($order); },$orderId);
				unset($this->session->data['qo_customer']);
				if ($purpose === 'reorder') {
					$this->response->redirect($this->url->link('checkout/cart','language='.$this->config->get('config_language'),true));
					return;
				}
				$data['result'] = $this->language->get('sales_success');
			} catch (Throwable) {
				$data['result'] = $this->language->get('sales_error');
			}
		} else {
			$data['csrf'] = $this->session->data['qo_customer'] ??= bin2hex(random_bytes(24));
		}
		$data['base'] = $this->config->get('config_url');
		$this->response->setOutput($this->load->view($route . '_customer',$data));
	}

	private function listSection(): string {
		$section = $this->request->get['section'] ?? 'other';
		if ($section === 'product' || !in_array($section, Visibility::SECTIONS, true)) throw new DomainException('checkout');
		return $section;
	}

	public function visible(): void {
		$ids = $this->request->post['ids'] ?? '';
		if (!is_string($ids) || strlen($ids) > 1099 || !preg_match('/^[1-9][0-9]{0,9}(?:,[1-9][0-9]{0,9}){0,99}$/D', $ids)) {
			$this->respond(['ids' => []]);
			return;
		}
		try {
			$this->load->model(self::ROUTE);
			$model = $this->model_extension_ocn_quick_order_module_quick_order;
			$context = $model->storefront();
			$visible = $model->visibleProducts($context['settings'], array_map('intval', explode(',', $ids)), $this->listSection());
		} catch (DomainException) {
			$visible = [];
		}
		$this->respond(['ids' => $visible]);
	}

	public function form(): void {
		$this->load->language(self::ROUTE);
		try {
			$id = $this->request->post['product_id'] ?? '';
			if (!is_string($id) || !ctype_digit($id)) throw new DomainException('checkout');
			$this->load->model(self::ROUTE);
			$model = $this->model_extension_ocn_quick_order_module_quick_order;
			$form = ($this->request->get['section'] ?? '') === 'cart' ? $model->cartForm() : $model->form((int)$id, true, $this->listSection());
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
