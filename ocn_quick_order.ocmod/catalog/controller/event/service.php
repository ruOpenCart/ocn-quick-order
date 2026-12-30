<?php
namespace Opencart\Catalog\Controller\Extension\OcnQuickOrder\Event;
use Opencart\System\Library\Extension\OcnQuickOrder\Commerce;

use Opencart\System\Library\Extension\OcnQuickOrder\{Service as Operations,Workflow};
require_once dirname(__DIR__,3) . '/system/library/workflow.php';

class Service extends \Opencart\System\Engine\Controller {
	public function link(string &$route,array &$args,mixed &$output): void {
		$session = $this->session->data['qo_handoff'] ?? [];
		if (!$session) return;
		$store = (int)$this->config->get('config_store_id');
		$dest = (int)$output;
		if ($session['store']!==$store || !$dest || (int)($args[0]['store_id'] ?? -1)!==$store) return;
		unset($this->session->data['qo_handoff']);
		$items = array_map('intval',array_column($args[0]['products'] ?? [],'cart_id'));
		sort($items);
		sort($session['items']);
		if (!$items || $items!==$session['items'] || $session['until']<time()) return;
		$id = (int)$session['order'];
		$attempt = $session['attempt'] ?? '';
		if (!preg_match('/^[a-f0-9]{64}$/D',$attempt)) return;
		$digest = Operations::draft($store,$dest);
		$this->db->query("UPDATE " . DB_PREFIX . "ocn_quick_order_link SET purpose='draft',digest='$digest'
			WHERE store_id=$store AND order_id=$id AND purpose='attempt' AND digest='$attempt' AND expires>UTC_TIMESTAMP()");
	}

	public function completed(string &$route,array &$args,mixed &$output): void {
		$dest = (int)($args[0] ?? 0);
		$store = (int)$this->config->get('config_store_id');
		if ($dest && $output && (int)($args[1] ?? 0)!==(int)$this->config->get('module_quick_order_order_status_id')
			&& !empty($this->config->get('module_quick_order_sales')['reserve'])) {
			try {
				(new Commerce($this->db,$store))->release($dest);
			} catch (\Throwable) {
				$this->log->write("Quick Order: stock release pending for #$dest, store #$store");
			}
		}
		if (!$this->config->get('module_quick_order_status') || !$dest || !$output || empty($args[1]) || (int)$args[1]===(int)$this->config->get('config_void_status_id')) return;
		try {
			$sales = $this->config->get('module_quick_order_sales');
			if (empty($sales['checkout']) && empty($sales['payment'])) return;
			$this->load->model('checkout/order');
			Operations::complete($this->db,$this->config,$this->model_checkout_order,$store,$dest,
				(int)$this->config->get('module_quick_order_order_status_id'));
		} catch (\Throwable) {
			$this->log->write("Quick Order: unable to finalize checkout #$dest, store #$store");
		}
	}

	public function account(string &$route,array &$data): void {
		$customer = (int)$this->customer->getId();
		if (!$customer || !$this->customer->isLogged() || empty($data['orders'])) return;
		$store = (int)$this->config->get('config_store_id');
		$this->load->model('setting/setting');
		$settings = $this->model_setting_setting->getSetting('module_quick_order',$store);
		if (empty($settings['module_quick_order_status'])) return;
		$sales = Workflow::read($settings)['sales'];
		$mail = $sales['payment'] || $sales['mailbox'] || $sales['chains'] || $sales['retention'];
		if (!$sales['account'] && !$mail) return;
		$permissions = $mail ? (new \Opencart\System\Library\Extension\OcnQuickOrder\Outreach($this->db,$store))->permissions($customer) : [];
		$ids = [];
		foreach ($data['orders'] as $item) {
			if (preg_match('/[?&]order_id=(\d+)/',html_entity_decode($item['view'] ?? ''),$m)) $ids[] = (int)$m[1];
		}
		if (!$ids) return;
		$p = DB_PREFIX;
		$list = implode(',',$ids);
		$rows = $this->db->query("SELECT o.order_id,o.order_status_id,o.invoice_no,c.outcome,c.revision,c.due_utc
			FROM `{$p}order` o JOIN {$p}ocn_quick_order_flow f USING(store_id,order_id) LEFT JOIN {$p}ocn_quick_order_call c USING(store_id,order_id)
			WHERE o.store_id=$store AND o.customer_id=$customer AND o.order_id IN ($list) ORDER BY o.order_id DESC")->rows;
		if (!$rows) return;
		$routeName = 'extension/ocn_quick_order/module/quick_order';
		$this->load->language($routeName,'qo');
		$zone = new \DateTimeZone($this->config->get('config_timezone') ?: 'UTC');
		foreach ($rows as &$row) {
			$row['editable'] = $sales['account'] && (int)$row['order_status_id']===(int)$settings['module_quick_order_order_status_id'] && !$row['invoice_no']
				&& !in_array($row['outcome'],['done','declined'],true);
			if ($row['due_utc']) $row['due'] = (new \DateTimeImmutable($row['due_utc'],new \DateTimeZone('UTC')))->setTimezone($zone)->format('d.m.Y H:i T');
		}
		unset($row);
		$labels = [];
		foreach (['title','open','later','missed','done','declined','cancel','move','ack','saved','error','preferences','offers','letters','apply'] as $key) $labels[$key]=$this->language->get('qo_service_'.$key);
		$view = ['marketing'=>$sales['retention'],'mail'=>$mail,'permissions'=>$permissions,'rows'=>$rows,'labels'=>$labels,'slots'=>Operations::slots($settings,new \DateTimeImmutable('now',$zone)),
			'csrf'=>$this->session->data['qo_account'] ??= bin2hex(random_bytes(24)),
			'url'=>$this->url->link($routeName.'.manage','language='.$this->config->get('config_language')),
			'flash'=>$this->session->data['qo_flash'] ?? ''];
		unset($this->session->data['qo_flash']);
		$data['content_top'] = ($data['content_top'] ?? '') . $this->load->view($routeName.'_account',$view);
	}
}
