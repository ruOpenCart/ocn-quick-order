<?php
namespace Opencart\Catalog\Controller\Extension\OcnQuickOrder\Cron;
use Opencart\System\Library\Extension\OcnQuickOrder\Commerce;

use Opencart\System\Library\Extension\OcnQuickOrder\{Workflow, Jobs, Manager};
use Opencart\System\Library\Extension\OcnNotifications\{Queue, Telegram};

class QuickOrder extends \Opencart\System\Engine\Controller {
	public function index(int $cron_id = 0, string $code = ''): void {
		if ($cron_id <= 0 || $code !== 'ocn_quick_order') return;
		$dir = DIR_EXTENSION . 'ocn_quick_order/system/library/';
		foreach (['workflow','jobs','manager'] as $file) require_once $dir . $file . '.php';
		$this->load->model('setting/setting');
		$model = $this->model_setting_setting;
		$base = $model->getSetting('config',0);
		$stores = $this->db->query("SELECT 0 AS store_id UNION SELECT store_id FROM " . DB_PREFIX . "store")->rows;
		foreach ($stores as $row) {
			$store = (int)$row['store_id'];
			try {
				$settings = $model->getSetting('module_quick_order',$store);
				$commerce = new Commerce($this->db,$store);
				if ($this->db->query("SHOW TABLES LIKE '".DB_PREFIX."ocn_quick_order_hold'")->num_rows) {
					$commerce->expire((int)($settings['module_quick_order_order_status_id'] ?? 0));
				}
				if (empty($settings['module_quick_order_status'])) continue;
				$flow = Workflow::read($settings);
				$flow['callback'] = (int)($settings['module_quick_order_order_status_id'] ?? 0);
				$config = $model->getSetting('config',$store) + $base;
				$sales = $flow['sales'] + ['callback'=>$flow['callback'],'completed'=>(array)($config['config_complete_status'] ?? [])];
				try {
					$shop = $store ? ($this->db->query("SELECT url FROM ".DB_PREFIX."store WHERE store_id=$store")->row['url'] ?? '') : ($config['config_url'] ?? HTTP_SERVER);
					$shop = rtrim($shop,'/');
					if ($sales['waitlist'] && Manager::validUrl($shop.'/index.php')) $commerce->notify(function($product,$email) use ($config,$shop) {
						return (new Manager($this->registry))->restock($email,$shop.'/index.php',$product,$config);
					});
					$outreach = new \Opencart\System\Library\Extension\OcnQuickOrder\Outreach($this->db,$store);
					$outreach->run($sales,function($order,$email,$text,$purpose,$token) use ($shop,$config) {
						$ru = ($config['config_language'] ?? '')==='ru-ru';
						if ($purpose) {
							if (!Manager::validUrl($shop.'/index.php')) return false;
							if ($text==='') $text = $ru ? 'Выберите доставку и способ оплаты в магазине.' : 'Choose shipping and payment at checkout.';
							$text .= "\n\n".$shop."/index.php?route=extension/ocn_quick_order/module/quick_order.customer&purpose=$purpose&order=$order#$token";
							$text .= $ru ? "\nСсылка действует 30 минут." : "\nThis link expires in 30 minutes.";
						}
						$text .= $ru ? "\n\nУправление письмами — в истории заказов личного кабинета." : "\n\nManage emails in your account order history.";
						return (new Manager($this->registry))->customerMessage($order,$email,$text,$config);
					});
				} catch (\Throwable) {
					$this->log->write('Quick Order: customer email queue unavailable for store #' . $store);
				}
				\Opencart\System\Library\Extension\OcnQuickOrder\Sales::transfer($this->db,$store,$flow,new \DateTimeImmutable('now',new \DateTimeZone($config['config_timezone'] ?? 'UTC')));
				(new Jobs($this->db))->tick($store,$flow,function(array $job,array $row) use ($store,$flow,$config) {
					$order = (int)$row['order_id'];
					if ($job['channel'] === 'crm') {
						$row['products'] = $this->db->query("SELECT product_id,quantity FROM " . DB_PREFIX . "order_product WHERE order_id=$order")->rows;
						$payload = Jobs::payload($store,$row,(bool)$flow['contacts']);
						if ($job['kind']==='sync') {
							$payload += ['sync_id'=>(int)$job['id'],'revision'=>(int)$row['revision'],'outcome'=>$row['outcome'] ?? 'open'];
							$payload['event'] = 'quick_order.sync';
						}
						return Jobs::webhook($store,$payload);
					}
					$zone = new \DateTimeZone($config['config_timezone'] ?? 'UTC');
					$due = (new \DateTimeImmutable($row['due_utc'],new \DateTimeZone('UTC')))->setTimezone($zone);
					$ru = ($config['config_language'] ?? '') === 'ru-ru';
					$label = $job['kind'] === 'late' ? ($ru ? 'Звонок просрочен' : 'Overdue call') : ($ru ? 'Запланирован звонок' : 'Upcoming call');
					if ($job['kind']==='follow') $label = $ru ? 'Заявка без ответа' : 'Unanswered request';
					if ($job['kind']==='escalate') $label = $ru ? 'Превышен срок обработки заявки' : 'Response deadline exceeded';
					$text = "$label · #$order · " . $due->format('Y-m-d H:i e');
					if ($job['channel'] === 'email') {
						$id = (int)$row['manager_id'];
						if (!isset(Workflow::managers($this->db)[$id])) return ['cancelled',0];
						$email = $this->db->query("SELECT email FROM " . DB_PREFIX . "user WHERE user_id=$id AND status=1")->row['email'] ?? '';
						return [(new Manager($this->registry))->reminder($order,$email,$text,$config) ? 'accepted' : 'failed',0];
					}
					if (!$this->db->query("SELECT 1 FROM " . DB_PREFIX . "extension WHERE type='module' AND extension='ocn_notifications' AND code='ocn_notifications'")->num_rows
						|| !class_exists(Queue::class) || !class_exists(Telegram::class)) return ['failed',0];
					$queue = new Queue($this->db);
					$target = $queue->settings($store);
					if (empty($target['enabled']) || empty($target['chat']) || empty($target['identity_hash'])) return ['failed',0];
					$result = (new Telegram())->send($store,$target['chat'],$target['identity_hash'],$text);
					return [match ($result[0]) {'accepted'=>'accepted','unknown'=>'unknown',default=>'failed'},0];
				});
			} catch (\Throwable) {
				$this->log->write('Quick Order: background processing failed for store #' . $store);
			}
		}
	}
}
