<?php
namespace Opencart\Catalog\Controller\Extension\OcnQuickOrder\Module;
use Opencart\System\Library\Extension\OcnQuickOrder\Commerce;

use Opencart\System\Library\Extension\OcnQuickOrder\Visibility;
use DomainException;
use Opencart\System\Library\Extension\OcnQuickOrder\{Service, Workflow};
require_once dirname(__DIR__, 3) . '/system/library/workflow.php';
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
	public function exchange(): void {
		$store = (int)$this->config->get('config_store_id');
		$code = 403;
		$this->response->addHeader('Content-Type: application/json');
		$this->response->addHeader('Cache-Control: no-store');
		try {
			if (Service::authorized($store,$this->request->server)) {
				$this->load->model('setting/setting');
				$settings = $this->model_setting_setting->getSetting('module_quick_order',$store);
				if (!empty($settings['module_quick_order_status']) && Workflow::read($settings)['sales']['api']) {
					$result = Service::exchange($this->db,$store,(int)($settings['module_quick_order_order_status_id'] ?? 0),$this->request->post);
					$code = 200;
				}
			}
		} catch (\InvalidArgumentException) {
			$code = 400;
		} catch (DomainException) {
			$code = 409;
		} catch (Throwable) {
			$code = 500;
		}
		$reason = [400=>'Bad Request',403=>'Forbidden',409=>'Conflict',500=>'Internal Server Error'];
		if ($code!==200) $this->response->addHeader('HTTP/1.1 '.$code.' '.$reason[$code]);
		$this->response->setOutput(json_encode($result ?? ['error'=>$code]));
	}

	private const ROUTE = 'extension/ocn_quick_order/module/quick_order';

	public function manage(): void {
		$this->response->addHeader('Cache-Control: no-store');
		$post = $this->request->post;
		$id = (int)$this->customer->getId();
		if (!$id || !$this->customer->isLogged() || $this->request->server['REQUEST_METHOD']!=='POST'
			|| empty($this->session->data['qo_account']) || !is_string($post['csrf'] ?? null)
			|| !hash_equals($this->session->data['qo_account'],$post['csrf'])) {
			$this->response->addHeader('HTTP/1.1 403 Forbidden');
			$this->response->setOutput('Forbidden');
			return;
		}
		unset($this->session->data['qo_account']);
		$store = (int)$this->config->get('config_store_id');
		$this->load->model('setting/setting');
		$settings = $this->model_setting_setting->getSetting('module_quick_order',$store);
		$this->db->query('START TRANSACTION');
		try {
			if (empty($settings['module_quick_order_status'])) throw new DomainException();
			$sales = Workflow::read($settings)['sales'];
			$order = (int)($post['order'] ?? 0);
			if (($post['action'] ?? '')==='preferences') {
				$service = ($post['service_mail'] ?? '')==='1';
				$marketing = ($post['marketing'] ?? '')==='1';
				if (($marketing && !$sales['retention']) || ($service && !$sales['payment'] && !$sales['chains'] && !$sales['mailbox'] && !$sales['retention'])) throw new DomainException();
				(new \Opencart\System\Library\Extension\OcnQuickOrder\Outreach($this->db,$store))->consent($id,$order,$service,$marketing);
			} else {
				if (!$sales['account']) throw new DomainException();
				$row = Service::pending($this->db,$store,$order,(int)$settings['module_quick_order_order_status_id'],$id);
				$revision = (int)$row['revision'];
				if ((string)$revision!==($post['revision'] ?? null)) throw new DomainException();
				if (($post['action'] ?? '')==='cancel' && ($post['ack'] ?? '')==='1') {
					$this->load->model('checkout/order');
					Service::close($this->db,$this->config,$this->model_checkout_order,$store,$order,$revision);
					$action = 'cancelled';
				} elseif (($post['action'] ?? '')==='move') {
					$now = new \DateTimeImmutable('now',new \DateTimeZone($this->config->get('config_timezone') ?: 'UTC'));
					$slot = $post['slot'] ?? '';
					if (!is_string($slot) || !isset(Service::slots($settings,$now)[$slot])) throw new DomainException();
					Service::change($this->db,$store,$order,$revision,'later',(int)$slot);
					$action = 'rescheduled';
				} else throw new DomainException();
				Workflow::record($this->db,$store,$order,0,$action);
			}
			$this->db->query('COMMIT');
			$this->session->data['qo_flash']='saved';
		} catch (Throwable) {
			$this->db->query('ROLLBACK');
			$this->session->data['qo_flash']='error';
		}
		$this->response->redirect($this->url->link('account/order','language='.$this->config->get('config_language').'&customer_token='.$this->session->data['customer_token'],true));
	}

	public function customer(): void {
		$this->response->addHeader('Cache-Control: no-store');
		$this->response->addHeader('Referrer-Policy: no-referrer');
		$this->response->addHeader('X-Frame-Options: DENY');
		$this->response->addHeader("Content-Security-Policy: default-src 'none'; script-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
		$route = 'extension/ocn_quick_order/module/quick_order';
		$this->load->language($route);
		$purpose = $this->request->get['purpose'] ?? '';
		$orderId = (int)($this->request->get['order'] ?? 0);
		$data = ['order_id'=>$orderId,'code'=>$this->config->get('config_language'),'purpose'=>in_array($purpose,['checkout','reorder'],true) ? $purpose : 'confirm'];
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
				$sales['checkout'] = $sales['checkout'] || $sales['payment'];
				$attempt = '';
				\Opencart\System\Library\Extension\OcnQuickOrder\Sales::redeem($this->db,$store,$post['ticket'] ?? '',$purpose,$sales,
					function(int $order) use ($purpose,$post,$store,$settings,&$attempt) {
						if ($purpose==='checkout') {
							if (($post['accept'] ?? '')!=='1' || !empty($this->session->data['order_id'])) throw new DomainException();
							$row = Service::pending($this->db,$store,$order,(int)$settings['module_quick_order_order_status_id']);
							if ($row['customer_id'] && (int)$row['customer_id']!==(int)$this->customer->getId()) throw new DomainException();
						}
						if ($purpose==='checkout') (new Commerce($this->db,$store))->release($order,false);
						$this->model_extension_ocn_quick_order_module_quick_order->restoreCart($order);
						if ($purpose==='checkout') {
							$attempt = Service::begin($this->db,$store,$order);
						}
					},$orderId);
				unset($this->session->data['qo_customer']);
				if ($purpose==='checkout') {
					if ($sales['retention'] && !empty($sales['templates'])) {
						try {
							$sales['callback'] = (int)$settings['module_quick_order_order_status_id'];
							(new \Opencart\System\Library\Extension\OcnQuickOrder\Outreach($this->db,$store))
								->schedule($orderId,0,$sales,'remind',0,120,'checkout-reminder');
						} catch (DomainException) {
							// No opt-in. The checkout must remain available.
						} catch (Throwable) {
							$this->log->write('Quick Order: reminder unavailable for store #'.$store);
						}
					}
					$this->session->data['qo_handoff'] = ['store'=>$store,'order'=>$orderId,'attempt'=>$attempt,'until'=>time()+3600,
						'items'=>array_map('intval',array_column($this->cart->getProducts(),'cart_id'))];
					unset($this->session->data['payment_methods'],$this->session->data['shipping_methods']);
					$this->response->redirect($this->url->link('checkout/checkout','language='.$this->config->get('config_language'),true));
					return;
				}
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

	public function waitlist(): void {
		$this->load->language(self::ROUTE);
		$post = $this->request->post;
		$id = (int)($post['product_id'] ?? 0);
		$store = (int)$this->config->get('config_store_id');
		try {
			if (!$this->customer->isLogged() || !$this->config->get('module_quick_order_status')
				|| empty($this->config->get('module_quick_order_sales')['waitlist']) || empty($this->session->data['qo_wait'])
				|| !hash_equals($this->session->data['qo_wait'],$post['csrf'] ?? '') || !in_array($post['allow'] ?? '',['0','1'],true)) throw new DomainException();
			$this->load->model(self::ROUTE);
			$this->load->model('catalog/product');
			$product = $this->model_catalog_product->getProduct($id);
			if ($post['allow']==='1' && (!$product || $product['quantity']>=max(1,$product['minimum']))) throw new DomainException();
			(new Commerce($this->db,$store))->watch((int)$this->customer->getId(),$id,$this->customer->getEmail(),$post['allow']==='1');
			$this->respond(['success'=>$this->language->get('qo_ok')]);
		} catch (Throwable) {
			$this->respond(['error'=>$this->language->get('error_warning')]);
		}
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
