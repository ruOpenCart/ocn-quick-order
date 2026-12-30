<?php
namespace Opencart\Admin\Controller\Extension\OcnQuickOrder\Module;
use Opencart\System\Library\Extension\OcnQuickOrder\Commerce;

use Opencart\System\Library\Extension\OcnQuickOrder\{Workflow, Sales};
require_once dirname(__DIR__, 3) . '/system/library/workflow.php';

use Opencart\System\Library\Extension\OcnQuickOrder\Visibility;
use Opencart\System\Library\Extension\OcnQuickOrder\Appearance;
use Opencart\System\Library\Extension\OcnQuickOrder\Fields;
use Opencart\System\Library\Extension\OcnQuickOrder\Schedule;
use Opencart\System\Library\Extension\OcnQuickOrder\Journal;
use Opencart\System\Library\Extension\OcnQuickOrder\Manager;
use Opencart\System\Library\Extension\OcnQuickOrder\Protection;

/**
 * Class QuickOrder
 *
 * Settings of the "Buy in one click" button (Extensions > Extensions > Modules). One group of settings per store.
 *
 * @package Opencart\Admin\Controller\Extension\OcnQuickOrder\Module
 */
class QuickOrder extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'extension/ocn_quick_order/module/quick_order';
	// AI Simple 4.1.6.0 kept this module's history under "quick_order:<store_id>"; the package adopts those rows.
	private const HISTORY_KIND = 'quick_order';
	private const HISTORY_SOURCE = ['type' => 'setting', 'group' => 'module_quick_order', 'stores' => true];
	private const SETUP = ['legacy_kinds' => [self::HISTORY_KIND]];
	// Install and editor setup share this list so existing stores acquire new events after a file update.
	private const EVENTS = [
		'ocn_quick_order_account' => ['catalog/view/account/order_list/before','extension/ocn_quick_order/event/service.account'],
		'ocn_quick_order_completed' => ['catalog/model/checkout/order.addHistory/after','extension/ocn_quick_order/event/service.completed'],
		'ocn_quick_order_handoff' => ['catalog/model/checkout/order.addOrder/after','extension/ocn_quick_order/event/service.link'],
		'ocn_quick_order_desk' => ['admin/view/common/column_left/before','extension/ocn_quick_order/event/order.menu'],
		'ocn_quick_order_lists' => ['catalog/controller/common/header/after', 'extension/ocn_quick_order/event/button.listing'],
		'ocn_quick_order_assets' => ['catalog/controller/product/product/before', 'extension/ocn_quick_order/event/button.assets'],
		'ocn_quick_order_product' => ['catalog/view/product/product/after', 'extension/ocn_quick_order/event/button.inject'],
		'ocn_quick_order_badge' => ['admin/view/sale/order_list/before', 'extension/ocn_quick_order/event/order.badge'],
		'ocn_quick_order_login' => ['admin/view/common/login/before', 'extension/ocn_quick_order/event/link.remember'],
		'ocn_quick_order_dashboard' => ['admin/controller/common/dashboard/before', 'extension/ocn_quick_order/event/link.open']
	];

	private function storeId(): int {
		$id = filter_var($this->request->get['store_id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2147483647]]);

		if ($id === false) {
			return -1;
		}

		if ($id === 0) {
			return 0;
		}

		$this->load->model('setting/store');

		return $this->model_setting_store->getStore($id) ? $id : -1;
	}

	/** Called by Extensions > Modules after OpenCart registered the module and granted the route to the user's group. */
	public function install(): void {
		if (!$this->user->hasPermission('modify', 'extension/module')) {
			return;
		}

		$this->load->model('extension/ocn_quick_order/kit/setup');
		$this->model_extension_ocn_quick_order_kit_setup->install(self::SETUP);
		$this->setup();
		$this->registerEvent();
		$this->load->model('extension/ocn_quick_order/migrate');
		$this->model_extension_ocn_quick_order_migrate->run();
	}

	/**
	 * OpenCart has already removed the extension record and the settings "module_quick_order".
	 *
	 * The log of requests (table ocn_quick_order: hashes of phones and IP addresses, numbers of orders) and the orders
	 * themselves stay. The log is dropped only if the owner ticked "Delete the request log when the module is removed"
	 * in the editor beforehand; that flag lives outside "module_quick_order", which OpenCart wipes.
	 */
	public function uninstall(): void {
		if (!$this->user->hasPermission('modify', 'extension/module')) {
			return;
		}

		Commerce::drain($this->db);
		$this->load->model('setting/event');

		$this->load->model('setting/cron');
		$this->model_setting_cron->deleteCronByCode('ocn_quick_order');
		foreach (array_keys(self::EVENTS) as $code) {
			$this->model_setting_event->deleteEventByCode($code);
		}

		$this->load->model('extension/ocn_quick_order/kit/setup');
		$this->model_extension_ocn_quick_order_kit_setup->uninstall();
		$this->load->model('extension/ocn_quick_order/quick_order');
		$this->model_extension_ocn_quick_order_quick_order->uninstall();
	}

	public function index(): void {
		$this->load->language(self::ROUTE);
		$this->load->language('extension/ocn_quick_order/kit/preview_panel');
		$this->load->language('extension/ocn_quick_order/kit/settings_history');
		$this->document->setTitle($this->language->get('heading_title'));

		$id = $this->storeId();
		$token = 'user_token=' . $this->session->data['user_token'];
		$query = $token . '&store_id=' . $id;
		$data['back'] = $this->url->link('marketplace/extension', $token . '&type=module');

		if ($id < 0) {
			$this->session->data['error'] = $this->language->get('error_store');
			$this->response->redirect($data['back']);

			return;
		}

		if ($this->user->hasPermission('modify', self::ROUTE)) {
			// Moves the data of the Quick Order built into AI Simple, then finishes the setup after files were replaced in place.
			$this->load->model('extension/ocn_quick_order/migrate');
			$this->model_extension_ocn_quick_order_migrate->run();
			$this->load->model('extension/ocn_quick_order/kit/setup');
			$this->model_extension_ocn_quick_order_kit_setup->ensure(self::SETUP);
			$this->setup();
			$this->registerEvent();
		}

		$view = dirname(__DIR__, 2) . '/view/';
		$this->document->addStyle('../extension/ocn_quick_order/admin/view/stylesheet/quick_order.css?v=' . filemtime($view . 'stylesheet/quick_order.css'));
		$data['editor_version'] = filemtime($view . 'javascript/quick_order.js');
		$this->document->addStyle('../extension/ocn_quick_order/admin/view/stylesheet/kit/preview-panel.css?v=' . filemtime($view . 'stylesheet/kit/preview-panel.css'));
		$data['preview_version'] = filemtime($view . 'javascript/kit/preview-panel.js');
		$this->document->addStyle('../extension/ocn_quick_order/admin/view/stylesheet/kit/settings-history.css?v=' . filemtime($view . 'stylesheet/kit/settings-history.css'));
		$data['settings_history_version'] = filemtime($view . 'javascript/kit/settings-history.js');

		$data['breadcrumbs'] = [
			['text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', $token)],
			['text' => $this->language->get('text_extension'), 'href' => $data['back']],
			['text' => $this->language->get('heading_title'), 'href' => $this->url->link(self::ROUTE, $query)]
		];
		$data['manager_preview_url'] = $this->user->hasPermission('modify', self::ROUTE)
			? $this->url->link(self::ROUTE . '.previewMail', $query, true) : '';
		$data['save'] = $this->url->link(self::ROUTE . '.save', $query);
		$data['settings_history_url'] = $this->url->link(self::ROUTE . '.settingsHistory', $query);

		$this->load->model('setting/store');
		$data['store_id'] = $id;
		$stores = array_merge([['store_id' => 0, 'name' => $this->language->get('text_default')]], $this->model_setting_store->getStores());

		foreach ($stores as $store) {
			$data['stores'][] = [
				'store_id' => (int)$store['store_id'],
				'name' => html_entity_decode($store['name'], ENT_QUOTES, 'UTF-8'),
				'href' => $this->url->link(self::ROUTE, $token . '&store_id=' . (int)$store['store_id'])
			];
		}

		$this->load->model('setting/setting');
		$settings = $this->model_setting_setting->getSetting('module_quick_order', $id);
		$this->load->model('extension/ocn_quick_order/quick_order');
		$data['choices'] = $this->model_extension_ocn_quick_order_quick_order->choices($id);
		$data['status'] = !empty($settings['module_quick_order_status']);
		$data['appearance'] = Appearance::read($settings) ?? Appearance::read([]);
		$data['can_edit_appearance'] = $this->user->hasPermission('modify', self::ROUTE);
		$data['appearance_language'] = $this->config->get('config_language_admin');
		$data['appearance_options'] = Appearance::OPTIONS;
		$data['layout_options'] = Appearance::LAYOUT;
		$data['layout'] = Appearance::layout($settings) ?? Appearance::layout([]);
		foreach (Appearance::LOCALES as $locale) {
			$catalog = $this->catalogLanguage($locale);
			foreach (Appearance::COPY as $field => $key) $data['appearance_defaults'][$locale][$field] = $catalog[$key];
		}
		$data['visibility'] = Visibility::read($settings) ?? Visibility::defaults();
		$data['visibility_sections'] = Visibility::SECTIONS;
		$data['schedule'] = Schedule::read($settings) ?? Schedule::defaults();
		$data['schedule_steps'] = Schedule::STEPS;
		$data['flow'] = Workflow::read($settings);
		$data['pool'] = ($this->user->hasPermission('access', 'sale/order') && $this->user->hasPermission('modify', self::ROUTE)) ? Workflow::managers($this->db) : [];
		$data['probe'] = $this->url->link(self::ROUTE . '.probe', $query, true);
		$data['desk'] = $this->user->hasPermission('access', 'sale/order') ? $this->url->link(self::ROUTE . '.desk', $query, true) : '';
		$data['custom_fields'] = Fields::custom($settings) ?? Fields::custom([]);
		$data['fields'] = Fields::read($settings) ?? Fields::defaults();
		$data['protection'] = Protection::read($settings) ?? Protection::DEFAULTS;
		// The Kit requires explicit risk acknowledgement on both restore paths.
		$labels = json_decode($this->language->get('history_labels'), true, 32, JSON_THROW_ON_ERROR);
		foreach (['confirmRestore', 'confirmImport'] as $prompt) {
			$labels[$prompt] .= "\n\n" . $this->language->get('confirm_restore_retention');
		}
		$data['quick_order_history_labels'] = json_encode($labels, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
		$data['customer_status'] = !empty($settings['module_quick_order_customer_status']);
		$data['order_preview_url'] = $this->user->hasPermission('access', 'sale/order')
			? $this->url->link(self::ROUTE . '.orderPreview', $query, true) : '';
		$data['resend_url'] = $this->user->hasPermission('modify', self::ROUTE) && $this->user->hasPermission('access', 'sale/order')
			? $this->url->link(self::ROUTE . '.resend', $query, true) : '';
		$data['manager_status'] = !empty($settings['module_quick_order_manager_status']);
		$data['manager_emails'] = $settings['module_quick_order_manager_emails'] ?? '';
		$data['manager_url'] = $settings['module_quick_order_manager_url'] ?? '';
		$data['journal_url'] = $this->url->link(self::ROUTE . '.journal', $query, true);
		$data['journal_clear_url'] = $this->user->hasPermission('modify', self::ROUTE)
			? $this->url->link(self::ROUTE . '.clearJournal', $query, true) : '';
		$data['journal_results'] = $this->journalResults();
		$data['calls_url'] = $this->user->hasPermission('access', 'sale/order') && $this->user->hasPermission('modify', self::ROUTE)
			? $this->url->link(self::ROUTE . '.calls', $query, true) : '';
		$data['journal_days'] = Journal::days($settings) ?? Journal::DAYS;
		$data['manager_templates'] = $settings['module_quick_order_manager_templates'] ?? [];
		if ($data['manager_preview_url']) {
			foreach (['ru-ru', 'en-gb'] as $code) {
				$data['manager_defaults'][$code] = $this->catalogLanguage($code)['text_manager_body'];
			}
		}
		$data['manager_tags'] = \Opencart\Admin\Model\Extension\OcnQuickOrder\QuickOrder::MANAGER_TAGS;
		$data['order_status_id'] = (int)($settings['module_quick_order_order_status_id'] ?? $data['choices']['default_status']);
		$data['information_id'] = (int)($settings['module_quick_order_information_id'] ?? 0);
		$data['privacy'] = $data['choices']['privacy'];
		$data['purge'] = $this->model_extension_ocn_quick_order_quick_order->purge();
		$data['log_total'] = $this->model_extension_ocn_quick_order_quick_order->logTotal();
		$data['consent_failures'] = $this->model_extension_ocn_quick_order_quick_order->consentFailures($id);

		$this->load->model('extension/ocn_quick_order/kit/version');
		$data['version_panel'] = $this->model_extension_ocn_quick_order_kit_version->panel(self::ROUTE);

		$data['ocn_notice'] = (require DIR_EXTENSION . 'ocn_quick_order/system/library/kit/notice.php')((string)$this->config->get('config_language_admin'));
		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view(self::ROUTE, $data));
	}


	private function journalResults(): array {
		$labels = [];
		foreach (Journal::RESULTS as $code) $labels[$code] = $this->language->get('text_attempt_' . $code);
		return $labels;
	}

	public function journal(): void {
		$this->journalRequest(false);
	}

	public function orderPreview(): void {
		if (!$this->allowed(true, false)) return;
		$json = ['error' => $this->language->get('error_order_preview')];
		try {
			$store = $this->storeId();
			$event = $this->request->post['event'] ?? '';
			if ($this->user->hasPermission('access', 'sale/order') && $store >= 0 && isset($this->request->get['store_id'])
				&& is_string($event) && preg_match('/^[1-9]\\d{0,9}$/D', $event) && (int)$event <= 4294967295) {
				$this->load->model('extension/ocn_quick_order/quick_order');
				$details = $this->model_extension_ocn_quick_order_quick_order->orderPreview($store, (int)$event);
				if ($details) $json = ['details' => $details];
			}
		} catch (\Throwable $e) {
			// Never include the query or customer data in an error response.
			$this->log->write('Quick order preview failed: ' . $e::class);
		}
		$this->response->setOutput(json_encode($json, JSON_INVALID_UTF8_SUBSTITUTE));
	}

	public function resend(): void {
		if (!$this->allowed(true)) return;
		try {
			$store = $this->storeId();
			$post = $this->request->post;
			$event = $post['event'] ?? '';
			if (!$this->user->hasPermission('access', 'sale/order') || $store < 0 || !isset($this->request->get['store_id'])
				|| ($post['ack'] ?? '') !== '1' || !is_string($event) || !preg_match('/^[1-9]\d{0,9}$/D', $event)
				|| (int)$event > 4294967295) throw new \InvalidArgumentException();
			$this->load->model('extension/ocn_quick_order/quick_order');
			$status = $this->model_extension_ocn_quick_order_quick_order->resend($store, (int)$event);
			$json = match ($status) {
				'sent' => ['success' => $this->language->get('text_attempt_mail_sent')],
				'busy' => ['error' => $this->language->get('error_resend_busy')],
				'partial', 'failed' => ['error' => $this->language->get('text_attempt_mail_' . $status)],
				default => ['error' => $this->language->get('error_resend_unavailable')]
			};
		} catch (\InvalidArgumentException $e) {
			$json = ['error' => $this->language->get('error_permission')];
		} catch (\Throwable $e) {
			$json = ['error' => $this->language->get('error_resend_unknown')];
		}
		$this->response->setOutput(json_encode($json, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
	}

	public function desk(): void {
		$this->load->language(self::ROUTE);
		$id = $this->storeId();
		$token = $this->session->data['user_token'] ?? '';
		if ($id < 0 || !$token || ($this->request->get['user_token'] ?? '') !== $token
			|| !$this->user->hasPermission('access', self::ROUTE)
			|| !$this->user->hasPermission('access','sale/order')) {
			$this->response->setOutput($this->language->get('error_permission'));
			return;
		}
		$this->response->addHeader('Cache-Control: no-store');
		$this->document->setTitle($this->language->get('text_desk'));
		$this->load->model('setting/setting');
		$this->load->model('setting/store');
		$this->load->model('extension/ocn_quick_order/desk');
		$settings = $this->model_setting_setting->getSetting('config', $id);
		$zone = new \DateTimeZone($settings['config_timezone'] ?? $this->config->get('config_timezone') ?: 'UTC');
		$completed = (array)($settings['config_complete_status'] ?? $this->config->get('config_complete_status'));
		$base = 'user_token=' . $token . '&store_id=' . $id;
		$url = fn($query) => $this->url->link(self::ROUTE . '.desk', $query);
		try {
			$flow = $this->workflow($id);
			$sales = $flow['sales'];
			$sales['callback'] = (int)$this->model_setting_setting->getValue('module_quick_order_order_status_id',$id);
			$sales['outbound'] = $flow['crm'] && $sales['api'];
			$data = $this->model_extension_ocn_quick_order_desk->listing($id, $this->request->get, $completed, $zone,$sales);
			$sales['checkout'] = $sales['checkout'] || $sales['payment'];
			$data['sales'] = $sales;
			if ($sales['economy'] && $this->user->hasPermission('access','report/report')) {
				$desk = $this->model_extension_ocn_quick_order_desk;
				$data['economics'] = $desk->economics($id,$sales,$completed);
				$data['money'] = $settings['config_currency'] ?? $this->config->get('config_currency');
				$columns = \Opencart\Admin\Model\Extension\OcnQuickOrder\Desk::COLUMNS;
				foreach ($columns as $name) $data['titles'][$name] = $this->language->get('desk_'.$name);
				if ($this->user->hasPermission('modify','report/report')) {
					$data['download'] = $url($base.'&export=csv');
					if (($this->request->get['export'] ?? '')==='csv') {
						$this->response->addHeader('Content-Type: text/csv; charset=utf-8');
						$this->response->addHeader('Content-Disposition: attachment; filename="quick-order-'.$id.'.csv"');
						$this->response->setOutput($desk->csv($data['economics'],array_values($data['titles'])));
						return;
					}
				}
			}
			$data['no_export'] = !$this->user->hasPermission('modify','report/report') || !$this->user->hasPermission('access','report/report');
			$data['readonly'] = !$this->user->hasPermission('modify',self::ROUTE);
			$data['no_mail'] = $data['readonly'] || !$this->user->hasPermission('modify','marketing/contact') || !$this->user->hasPermission('modify','sale/order');
			$data['can_edit_order'] = !$data['readonly'] && ($sales['editor'] || $sales['inline']) && $this->user->hasPermission('modify','sale/order');
			if ($sales['monitor']) {
				$this->load->model('setting/cron');
				$data['timer'] = $this->model_setting_cron->getCronByCode('ocn_quick_order');
				$data['delayed'] = empty($data['timer']['status']) || strtotime($data['timer']['date_modified'] ?? '') < time()-300;
			}
		} catch (\Throwable) {
			$this->response->setOutput($this->language->get('error_call'));
			return;
		}
		$data['stores'] = [['store_id'=>0,'name'=>$this->config->get('config_name')]];
		foreach ($this->model_setting_store->getStores() as $store) $data['stores'][] = $store;
		$data['store_id'] = $id;
		$data['token'] = $token;
		$data['route'] = self::ROUTE . '.desk';
		$data['pool'] = Workflow::managers($this->db);
		$data['zone'] = $zone->getName();
		$data['back'] = $this->url->link(self::ROUTE,$base);
		$data['work'] = $this->url->link(self::ROUTE . '.work',$base,true);
		$data['calls'] = $this->url->link(self::ROUTE . '.calls',$base,true);
		$data['order_url'] = $this->url->link('sale/order.info','user_token=' . $token . '&order_id=',true);
		$shop = $id ? $this->model_setting_store->getStore($id)['url'] : HTTP_CATALOG;
		$data['customer_url'] = rtrim($shop,'/') . '/index.php?route=' . self::ROUTE . '.customer';
		$data['actor'] = (int)$this->user->getId();
		$data['script'] = filemtime(dirname(__DIR__, 2) . '/view/javascript/desk.js');
		$base .= '&priority=' . $data['priority'] . '&state=' . $data['state'] . '&manager=' . $data['manager'];
		$data['previous'] = $url($base . '&page=' . ($data['page'] - 1));
		$data['next'] = $url($base . '&page=' . ($data['page'] + 1));
		foreach ($data['stats'] as &$stat) {
			$stat['revenue'] = number_format((float)$stat['revenue'], $this->currency->getDecimalPlace($stat['currency_code']), '.', ' ');
		}
		unset($stat);
		foreach ($data['rows'] as &$row) {
			$row['amount'] = number_format((float)$row['amount'], $this->currency->getDecimalPlace($row['currency_code']), '.', ' ');
			$row['href'] = $this->url->link('sale/order.info','user_token=' . $token . '&order_id=' . (int)$row['order_id']);
		}
		unset($row);
		$data['ocn_notice'] = (require DIR_EXTENSION . 'ocn_quick_order/system/library/kit/notice.php')((string)$this->config->get('config_language_admin'));
		foreach (['header','column_left','footer'] as $name) $data[$name] = $this->load->controller('common/' . $name);
		$this->response->setOutput($this->load->view('extension/ocn_quick_order/module/desk', $data));
	}

	private function workflow(int $id): array {
		$this->load->model('setting/setting');
		return Workflow::read($this->model_setting_setting->getSetting('module_quick_order',$id));
	}

	public function probe(): void {
		if (!$this->allowed(true)) return;
		$reply = ['error'=>$this->language->get('probe_failed')];
		try {
			$id = $this->storeId();
			$channel = $this->request->post['channel'] ?? '';
			if ($id < 0 || !isset($this->request->get['store_id']) || !$this->user->hasPermission('access','sale/order')
				|| !in_array($channel,['status','smtp','telegram','crm'],true)) throw new \InvalidArgumentException();
			$this->load->model('setting/setting');
			$model = $this->model_setting_setting;
			$config = $model->getSetting('config',$id) + $model->getSetting('config',0);
			$flow = Workflow::read($model->getSetting('module_quick_order',$id));
			if ($channel === 'status') {
				$this->load->model('setting/cron');
				$cron = $this->model_setting_cron->getCronByCode('ocn_quick_order');
				$lines = ['Cron · ' . $this->language->get(empty($cron['status']) ? 'probe_off' : 'probe_on') . ' · ' . ($cron['date_modified'] ?? '—')];
				foreach (['smtp'=>($config['config_mail_engine'] ?? '') === 'smtp' && !empty($config['config_mail_smtp_hostname']),
					'telegram'=>$flow['telegram'],'crm'=>$flow['crm'] && Workflow::endpoint($id) && getenv('OCN_QO_CRM_TOKEN_'.$id,true)] as $name=>$on) {
					$lines[] = strtoupper($name) . ' · ' . $this->language->get($on ? 'probe_on' : 'probe_off');
				}
				$table = DB_PREFIX . 'ocn_quick_order_job';
				foreach ($this->db->query("SELECT channel,state,COUNT(*) AS n FROM $table WHERE store_id=$id GROUP BY channel,state ORDER BY channel,state")->rows as $job) {
					$lines[] = $job['channel'] . ' · ' . $this->language->get('job_' . $job['state']) . ' · ' . $job['n'];
				}
				foreach (['hold'=>'reserve','wait'=>'waitlist','dispatch'=>'chains'] as $suffix=>$label) {
					$source = DB_PREFIX.'ocn_quick_order_'.$suffix;
					$count = $suffix==='hold' ? 'COUNT(DISTINCT order_id)' : 'COUNT(*)';
					$state = $suffix==='hold' ? "'active'" : 'state';
					foreach ($this->db->query("SELECT $state AS stage,$count AS n FROM $source WHERE store_id=$id GROUP BY stage")->rows as $stat) {
						$lines[] = $this->language->get('service_'.$label).' · '.$stat['stage'].' · '.$stat['n'];
					}
				}
				$reply = ['success'=>implode("\n",$lines)];
			} else {
				$key = 'qo_probe_'.$id.'_'.$channel;
				if (($this->request->post['confirm'] ?? '') !== '1' || ($this->session->data[$key] ?? 0) > time()-60) throw new \InvalidArgumentException();
				$this->session->data[$key] = time();
				$sent = false;
				if ($channel === 'smtp' && ($config['config_mail_engine'] ?? '') === 'smtp') {
					$this->load->model('user/user');
					$user = $this->model_user_user->getUser($this->user->getId());
					$sent = (new Manager($this->registry))->probe((string)$user['email'],$config);
				} elseif ($channel === 'crm' && $flow['crm']) {
					$sent = \Opencart\System\Library\Extension\OcnQuickOrder\Jobs::webhook($id,['event'=>'quick_order.test','store_id'=>$id])[0] === 'accepted';
				} elseif ($channel === 'telegram' && $flow['telegram'] && $this->user->hasPermission('access','extension/ocn_notifications/module/ocn_notifications')) {
					$this->load->model('setting/extension');
					if (!$this->model_setting_extension->getExtensionByCode('module','ocn_notifications')) throw new \InvalidArgumentException();
					$queue = new \Opencart\System\Library\Extension\OcnNotifications\Queue($this->db);
					$target = $queue->settings($id);
					if (!empty($target['enabled'])) {
						$sent = (new \Opencart\System\Library\Extension\OcnNotifications\Telegram())->send($id,$target['chat'],$target['identity_hash'],'OCN Quick Order · Telegram test')[0] === 'accepted';
					}
				}
				if ($sent) $reply = ['success'=>$this->language->get('probe_sent')];
			}
		} catch (\Throwable) {
			// Never include an exception containing the recipient, endpoint or credentials.
		}
		$this->response->setOutput(json_encode($reply,JSON_INVALID_UTF8_SUBSTITUTE));
	}

	public function simulate(): void {
		if (!$this->allowed(true)) return;
		try {
			$post = $this->request->post;
			if (!$this->user->hasPermission('access','sale/order') || !is_numeric($post['sum'] ?? '')) throw new \InvalidArgumentException();
			$json = Sales::trace(Sales::tree($post[Sales::KEY]['tree'] ?? []),$post['event'],(float)$post['sum']);
		} catch (\Throwable) {
			$json = ['error'=>true];
		}
		$this->response->setOutput(json_encode($json));
	}

	public function work(): void {
		if (!$this->allowed(true)) return;
		try {
			$id = $this->storeId();
			if ($id < 0 || !isset($this->request->get['store_id']) || !$this->user->hasPermission('access','sale/order')) throw new \InvalidArgumentException();
			$this->load->model('extension/ocn_quick_order/desk');
			$flow = $this->workflow($id);
			$flow['sales']['outbound'] = $flow['crm'] && $flow['sales']['api'];
			$flow['sales']['contacts'] = $flow['contacts'];
			$flow['sales']['callback'] = (int)$this->model_setting_setting->getValue('module_quick_order_order_status_id',$id);
			$flow['sales']['zone'] = $this->model_setting_setting->getValue('config_timezone',$id) ?: $this->config->get('config_timezone') ?: 'UTC';
			$this->model_extension_ocn_quick_order_desk->change($id,$this->request->post,(int)$this->user->getId(),$flow['repeat'],$flow['sales']);
			$json = ['success'=>true];
		} catch (\Throwable) {
			$json = ['error'=>$this->language->get('error_call')];
		}
		$this->response->setOutput(json_encode($json));
	}

	public function revise(): void {
		if (!$this->allowed(true)) return;
		$this->db->query('START TRANSACTION');
		try {
			$id = $this->storeId();
			$order = (int)($this->request->post['order_id'] ?? 0);
			$this->load->model('setting/setting');
			$this->load->model('extension/ocn_quick_order/calls');
			$calls = $this->model_extension_ocn_quick_order_calls;
			if ($id < 0 || !$order || ($this->request->get['call'] ?? '') !== 'confirm'
				|| !$this->user->hasPermission('access','sale/order') || !$this->user->hasPermission('modify','sale/order')
				|| !$this->model_setting_setting->getValue('module_quick_order_status',$id)
				|| !$this->workflow($id)['sales']['inline']) throw new \DomainException();
			$status = (int)$this->model_setting_setting->getValue('module_quick_order_order_status_id',$id);
			$row = \Opencart\System\Library\Extension\OcnQuickOrder\Service::pending($this->db,$id,$order,$status);
			$key = "store_id=$id AND order_id=$order";
			$t = DB_PREFIX . 'ocn_quick_order';
			if ($this->db->query("SELECT 1 FROM ".DB_PREFIX."ocn_quick_order_hold WHERE store_id=$id AND order_id=$order LIMIT 1")->num_rows) throw new \DomainException();
			$before = $calls->review($id,$order);
			if (!hash_equals($before['snapshot'],$this->request->post['qo_snapshot'] ?? '')
				|| (string)(int)$row['revision'] !== ($this->request->post['qo_revision'] ?? '')
				|| $this->db->query("SELECT 1 FROM {$t}_link WHERE $key AND purpose IN ('attempt','draft') AND expires>UTC_TIMESTAMP() FOR UPDATE")->num_rows) throw new \DomainException();
			unset($this->request->post['qo_snapshot'],$this->request->post['qo_revision']);
			$this->load->controller('sale/order.call');
			$result = json_decode($this->response->getOutput(),true);
			if (!empty($result['error'])) {
				$this->db->query('ROLLBACK');
				return;
			}
			if (empty($result['success']) || (int)$result['order_id'] !== $order) throw new \DomainException();
			\Opencart\System\Library\Extension\OcnQuickOrder\Service::pending($this->db,$id,$order,$status,(int)$row['customer_id']);
			$calls->verifyItems($order,$this->request->post['product'] ?? []);
			$this->db->query("DELETE FROM {$t}_link WHERE $key");
			(new \Opencart\System\Library\Extension\OcnQuickOrder\Outreach($this->db,$id))->stop($order,(int)$this->user->getId());
			$calls->recordEdit($id,$order,(int)$this->user->getId(),$before);
			$this->db->query('COMMIT');
		} catch (\Throwable) {
			$this->db->query('ROLLBACK');
			$this->response->setOutput(json_encode(['error'=>$this->language->get('service_conflict')]));
		}
	}

	public function calls(): void {
		$write = array_diff(array_keys($this->request->post),['order','desk','page','phone']);
		if (!$this->allowed(true,(bool)$write)) return;
		try {
			$id = $this->storeId();
			if ($id < 0 || !isset($this->request->get['store_id']) || !$this->user->hasPermission('access', 'sale/order')) {
				throw new \InvalidArgumentException();
			}
			$this->load->model('setting/setting');
			$zone = $this->model_setting_setting->getValue('config_timezone', $id) ?: $this->config->get('config_timezone') ?: 'UTC';
			$this->load->model('extension/ocn_quick_order/calls');
			$flow = $this->workflow($id);
			if (($this->request->post['issue'] ?? '') === 'checkout' && !$this->user->hasPermission('modify','sale/order')) throw new \InvalidArgumentException();
			$can_modify = $this->user->hasPermission('modify','sale/order');
			$flow['sales']['completed'] = (array)($this->model_setting_setting->getSetting('config',$id)['config_complete_status'] ?? $this->config->get('config_complete_status'));
			$flow['sales']['checkout'] = $flow['sales']['checkout'] || $flow['sales']['payment'];
			$flow['sales']['language_id'] = (int)$this->config->get('config_language_id');
			if (isset($this->request->post['dispatch']) && (!$can_modify || !$this->user->hasPermission('modify','marketing/contact'))) throw new \InvalidArgumentException();
			$flow['sales']['inline'] = $flow['sales']['inline'] && $can_modify;
			$flow['sales']['editor'] = ($flow['sales']['editor'] || $flow['sales']['inline']) && $can_modify;
			$flow['sales']['callback'] = (int)$this->model_setting_setting->getValue('module_quick_order_order_status_id',$id);
			$json = $this->model_extension_ocn_quick_order_calls->agenda($id, $this->request->post, new \DateTimeZone($zone), (int)$this->user->getId(),$flow['repeat'],$flow['sales']);
		} catch (\DomainException $e) {
			$json = ['error' => $this->language->get('service_blocked')];
		} catch (\InvalidArgumentException $e) {
			$json = ['error' => $this->language->get('error_call')];
		} catch (\Throwable $e) {
			$json = ['error' => $this->language->get('error_attempt_storage')];
		}
		$this->response->setOutput(json_encode($json, JSON_INVALID_UTF8_SUBSTITUTE));
	}

	public function clearJournal(): void {
		$this->journalRequest(true);
	}

	private function notificationService(): ?object {
		if (!$this->user->hasPermission('modify', self::ROUTE) || !$this->user->hasPermission('access', 'sale/order')
			|| !$this->user->hasPermission('access', 'extension/ocn_notifications/module/ocn_notifications')) return null;
		try {
			$this->load->model('setting/extension');
			if (!$this->model_setting_extension->getExtensionByCode('module', 'ocn_notifications')) return null;
			$this->load->model('extension/ocn_notifications/dispatch');
			return $this->model_extension_ocn_notifications_dispatch;
		} catch (\Throwable) {
			return null;
		}
	}

	private function journalRequest(bool $clear): void {
		if (!$this->allowed(true, $clear)) return;
		try {
			$id = $this->storeId();
			if ($id < 0 || !isset($this->request->get['store_id'])) throw new \InvalidArgumentException();
			$this->load->model('extension/ocn_quick_order/quick_order');
			$model = $this->model_extension_ocn_quick_order_quick_order;
			$post = $this->request->post;
			if ($clear) {
				$through = $post['through'] ?? '';
				if (($post['ack'] ?? '') !== '1' || !is_string($through) || !preg_match('/^[1-9]\d{0,9}$/D', $through)
					|| (int)$through > 4294967295) throw new \InvalidArgumentException();
				$model->clearJournal($id, (int)$through);
				$json = ['success' => true];
			} elseif (isset($post['watch'])) {
				$events = $post['watch'];
				$service = $this->notificationService();
				if (!$service || !is_array($events) || !$events || count($events) > 20) throw new \InvalidArgumentException();
				$json = ['updates' => []];
				foreach ($events as $event) {
					if (!is_string($event) || !preg_match('/^[1-9]\d{0,9}$/D', $event) || (int)$event > 4294967295) {
						throw new \InvalidArgumentException();
					}
					try {
						$order = $model->notificationOrder($id, (int)$event);
						$json['updates'][$event] = ['order_id' => $order, 'channels' => $service->channels($id, $order)];
					} catch (\InvalidArgumentException) {
						$json['updates'][$event] = null;
					}
				}
			} else {
				$json = $model->journal($id, $post, $this->user->hasPermission('access', 'sale/order'));
				if (isset($json['events']) || isset($json['overflow'])) {
					$this->response->setOutput(json_encode($json, JSON_INVALID_UTF8_SUBSTITUTE));
					return;
				}
				$this->load->model('setting/setting');
				$settings = $this->model_setting_setting->getSetting('module_quick_order', $id);
				$json['days'] = Journal::days($settings) ?? Journal::DAYS;
				$labels = $this->journalResults();
				$service = !empty($settings['module_quick_order_status']) ? $this->notificationService() : null;
				foreach ($json['rows'] as &$row) {
					$target = match ($row['result']) { 'created' => 'manager', 'customer' => 'customer', default => '' };
					if ($service && $target === 'manager' && $row['order_id']) {
						try {
							$row['channels'] = $service->channels($id, (int)$row['order_id']);
							$row['notify_url'] = $this->url->link('extension/ocn_notifications/send',
								'user_token=' . $this->session->data['user_token'] . '&store_id=' . $id, true);
						} catch (\Throwable) {
							$service = null;
						}
					}
					$row['manual'] = $target === 'manager' && $row['mail'] === 'disabled';
					$row['resend'] = $target && $row['order_id'] && $this->user->hasPermission('modify', self::ROUTE)
						&& !empty($settings['module_quick_order_status']) && !empty($settings['module_quick_order_' . $target . '_status'])
						&& ($row['manual'] || in_array($row['mail'], ['sent','partial','failed'], true)) ? $target : '';
					$row['result'] = $labels[$row['result']] ?? $labels['error'];
					$mail = in_array($row['mail'], Journal::MAIL, true) ? $row['mail'] : 'none';
					$row['mail'] = $this->language->get('text_attempt_mail_' . $mail);
					foreach (['id', 'product_id', 'order_id'] as $key) $row[$key] = (int)$row[$key];
					$row['order_url'] = $row['order_id'] ? $this->url->link('sale/order.info',
						'user_token=' . $this->session->data['user_token'] . '&order_id=' . $row['order_id'], true) : '';
				}
				unset($row);
			}
		} catch (\InvalidArgumentException $e) {
			$json = ['error' => $this->language->get('error_attempt_input')];
		} catch (\Throwable $e) {
			$json = ['error' => $this->language->get('error_attempt_storage')];
		}
		$this->response->setOutput(json_encode($json, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
	}

	private function allowed(bool $plainError = false, bool $modify = true): bool {
		$this->load->language(self::ROUTE);
		$this->response->addHeader('Content-Type: application/json');
		$this->response->addHeader('Cache-Control: no-store');
		$token = $this->request->get['user_token'] ?? '';

		if (($this->request->server['REQUEST_METHOD'] ?? '') !== 'POST' || !is_string($token) || !$token
			|| !hash_equals($this->session->data['user_token'] ?? '', $token)
			|| !$this->user->hasPermission('access', self::ROUTE) || ($modify && !$this->user->hasPermission('modify', self::ROUTE))) {
			$this->response->setOutput(json_encode(['error' => $plainError ? $this->language->get('error_permission') : ['warning' => $this->language->get('error_permission')]]));

			return false;
		}

		return true;
	}

	/** Use the same normalization for unsaved drafts and the stored template. */
	private function templateText(string $body): string {
		$text = html_entity_decode($body, ENT_QUOTES, 'UTF-8');
		return trim(str_replace(["\r\n", "\r"], "\n", $text));
	}

	public function previewMail(): void {
		if (!$this->allowed(true)) return;

		$post = $this->request->post;
		$code = $post['code'] ?? '';
		$template = $post['template'] ?? null;
		$url = $post['url'] ?? '';
		if ($this->storeId() < 0) {
			$result = ['error' => $this->language->get('error_store')];
		} elseif (!in_array($code, ['ru-ru', 'en-gb'], true) || !is_string($template)) {
			$result = ['error' => $this->language->get('error_manager_template')];
		} else {
			$settings = [
				'module_quick_order_manager_templates' => [$code => $this->templateText($template)],
				'module_quick_order_manager_url' => is_string($url) ? trim($url) : $url
			];
			$this->load->model('extension/ocn_quick_order/quick_order');
			$errors = $this->model_extension_ocn_quick_order_quick_order->validateManager($settings);
			$result = $errors ? ['error' => reset($errors)] : $this->sampleMail($code, $settings);
		}
		$this->response->setOutput(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
	}

	private function catalogLanguage(string $code): array {
		// Only the two allowed language files of this package. Never load a customer or a real order.
		$_ = [];
		require dirname(__DIR__, 3) . '/catalog/language/' . $code . '/module/quick_order.php';
		return $_;
	}

	private function sampleMail(string $code, array $settings): array {
		$_ = $this->catalogLanguage($code);
		$ru = $code === 'ru-ru';
		$preview = [
			'name' => $ru ? 'Футболка' : 'T-shirt', 'quantity' => 2, 'total' => $ru ? '2 400 ₽' : '$30.00',
			'options' => [['name' => $ru ? 'Размер' : 'Size', 'value' => 'M']]
		];
		$values = ['email' => 'demo@example.test', 'callback_time' => '15:00–17:00',
			'comment' => $ru ? 'Самовывоз' : 'Store pickup'];
		return Manager::render($_['text_manager_subject'], $_['text_manager_body'], $ru ? 'Демо-магазин' : 'Demo store',
			123, $settings, $code, $preview, $ru ? 'Анна' : 'Anna', '+1 202 555 0142', $values);
	}

	public function settingsHistory(): void {
		if (!$this->allowed()) {
			return;
		}

		$id = $this->storeId();

		if ($id < 0 || (string)$id !== ($this->request->post['id'] ?? null)) {
			$this->response->setOutput(json_encode(['error' => $this->language->get('error_store')]));

			return;
		}

		$this->load->model('extension/ocn_quick_order/kit/settings_history');
		$this->load->model('extension/ocn_quick_order/quick_order');
		$this->model_extension_ocn_quick_order_kit_settings_history->handle(self::HISTORY_KIND, self::HISTORY_SOURCE + [
			// A restored copy must pass the same checks as the form.
			'validate' => fn(array $data, int $store_id): array => $this->model_extension_ocn_quick_order_quick_order->validate($data, $store_id) ? [$this->language->get('error_save')] : []
		]);
	}

	public function release(): void {
		$this->load->model('extension/ocn_quick_order/kit/version');
		$this->model_extension_ocn_quick_order_kit_version->endpoint(self::ROUTE);
	}

	public function save(): void {
		if (!$this->allowed()) {
			return;
		}

		$id = $this->storeId();
		$post = $this->request->post;

		if ($id < 0) {
			$this->response->setOutput(json_encode(['error' => ['warning' => $this->language->get('error_store')]]));

			return;
		}

		// OpenCart escapes request values. Keep plain text for the mailer and escape on display.
		$templates = $post['module_quick_order_manager_templates'] ?? [];
		if (is_array($templates)) {
			foreach ($templates as $code => $body) {
				if (is_string($body)) {
					$templates[$code] = $this->templateText($body);
				}
			}
		}
		$emails = $post['module_quick_order_manager_emails'] ?? '';
		$url = $post['module_quick_order_manager_url'] ?? '';
		$settings = [
			'module_quick_order_manager_status' => $post['module_quick_order_manager_status'] ?? '0',
			'module_quick_order_manager_emails' => is_string($emails) ? trim(html_entity_decode($emails, ENT_QUOTES, 'UTF-8')) : $emails,
			'module_quick_order_manager_url' => is_string($url) ? trim($url) : $url,
			'module_quick_order_manager_templates' => $templates,
			'module_quick_order_fields' => $post['module_quick_order_fields'] ?? null,
			'module_quick_order_status' => $post['module_quick_order_status'] ?? null,
			'module_quick_order_order_status_id' => $post['module_quick_order_order_status_id'] ?? 0,
			'module_quick_order_information_id' => $post['module_quick_order_information_id'] ?? 0
		];

		$this->load->model('setting/setting');
		$current = $this->model_setting_setting->getSetting('module_quick_order', $id);
		$settings['module_quick_order_customer_status'] = $post['module_quick_order_customer_status']
			?? $current['module_quick_order_customer_status'] ?? '0';
		$custom = array_key_exists(Fields::CUSTOM, $post) ? [Fields::CUSTOM=>$post[Fields::CUSTOM]] : $current;
		if (isset($post[Fields::CUSTOM]) && is_array($post[Fields::CUSTOM])) {
			foreach ($post[Fields::CUSTOM] as $key => $row) {
				foreach (['ru-ru','en-gb','options_ru','options_en'] as $lang) {
					if (is_string($row[$lang] ?? null)) $custom[Fields::CUSTOM][$key][$lang] = htmlspecialchars_decode($row[$lang], ENT_COMPAT);
				}
			}
		}
		$settings[Fields::CUSTOM] = Fields::custom($custom);
		try {
			$baseFlow = Workflow::read($current);
			$settings[Sales::KEY] = $baseFlow['sales'];
			$settings[Workflow::KEY] = array_intersect_key($baseFlow, Workflow::DEFAULTS);
			$settings[Workflow::RULES] = array_intersect_key($baseFlow, Workflow::EXTENDED);
			if (isset($post[Workflow::KEY])) {
				if (!$this->user->hasPermission('access','sale/order')) throw new \InvalidArgumentException();
				$draft = $post[Workflow::KEY];
				foreach (['ru-ru','en-gb'] as $lang) {
					if (is_string($draft[$lang] ?? null)) $draft[$lang] = htmlspecialchars_decode($draft[$lang], ENT_COMPAT);
				}
				$flow = Workflow::settings($draft);
				if (array_diff($flow['pool'], array_keys(Workflow::managers($this->db)))) throw new \InvalidArgumentException();
				$settings[Workflow::KEY] = $flow;
				if (isset($post[Sales::KEY])) {
					$draftSales = $post[Sales::KEY];
					if (is_array($draftSales['templates'] ?? null)) {
						foreach ($draftSales['templates'] as $key=>$text) {
							if (is_string($text)) $draftSales['templates'][$key] = htmlspecialchars_decode($text,ENT_QUOTES);
						}
					}
					$sales = Sales::settings($draftSales);
					if (($sales['branches'] || $sales['chains'] || $sales['waitlist']) && !$this->user->hasPermission('modify','marketing/contact')
						&& $sales !== $baseFlow['sales']) throw new \InvalidArgumentException();
					if ($sales['redistribute'] && (!$flow['assign'] || count(array_unique($flow['pool'])) < 2)) throw new \InvalidArgumentException();
					if ($sales['sequence'] && !isset(Workflow::managers($this->db)[$sales['supervisor']])) throw new \InvalidArgumentException();
					if ($sales['shifts']) {
						if (!$flow['assign'] || !$sales['roster']) throw new \InvalidArgumentException();
						$roster = array_column($sales['roster'],'id');
						if (array_diff($roster,$flow['pool']) || array_diff(array_filter(array_column($sales['roster'],'backup')),$roster)) throw new \InvalidArgumentException();
					}
					$settings[Sales::KEY] = $sales;
				}
				if (isset($post[Workflow::RULES])) $settings[Workflow::RULES] = Workflow::rules($post[Workflow::RULES]);
			}
		} catch (\InvalidArgumentException) {
			$this->response->setOutput(json_encode(['error'=>['warning'=>$this->language->get('error_flow')]]));
			return;
		}
		$settings[Visibility::KEY] = Visibility::read(array_key_exists(Visibility::KEY, $post) ? $post : $current);
		$settings[Schedule::KEY] = Schedule::read(array_key_exists(Schedule::KEY, $post) ? $post : $current);
		$settings[Appearance::LAYOUT_KEY] = Appearance::layout(array_key_exists(Appearance::LAYOUT_KEY, $post) ? $post : $current);
		$appearance = 'module_quick_order_appearance';
		$settings[$appearance] = array_key_exists($appearance, $post) ? Appearance::read($post, true) : Appearance::read($current);
		$settings['module_quick_order_journal_days'] = $post['module_quick_order_journal_days']
			?? $current['module_quick_order_journal_days'] ?? Journal::DAYS;
		foreach (Protection::DEFAULTS as $key => $default) {
			$field = 'module_quick_order_' . $key;
			$settings[$field] = $post[$field] ?? $current[$field] ?? $default;
		}

		$this->load->model('extension/ocn_quick_order/quick_order');
		$model = $this->model_extension_ocn_quick_order_quick_order;
		$errors = $model->validate($settings, $id);
		$journalDays = Journal::days($settings);
		if ($journalDays !== null && $journalDays < (Journal::days($current) ?? Journal::DAYS)
			&& ($post['journal_ack'] ?? '') !== '1') {
			$errors['journal_days'] = $this->language->get('confirm_journal_days');
		}
		$protection = Protection::read($settings);
		$days = $protection['retention_days'] ?? 0;
		$previous = Protection::read($current)['retention_days'] ?? 0;
		if ($days && (!$previous || $days < $previous) && ($post['retention_ack'] ?? '') !== '1') {
			$errors['retention_days'] = $this->language->get('confirm_retention') . ' ' . $this->language->get('error_retention_ack');
		}
		if (!empty($post['purge']) && ($post['ocn_risk_ack'] ?? '') !== '1') {
			$errors['warning'] = $this->language->get('confirm_purge');
		}

		if ($errors) {
			$this->response->setOutput(json_encode(['error' => $errors]));

			return;
		}

		$settings['module_quick_order_fields'] = Fields::read($settings);
		$settings[Fields::VARIANTS] = $settings[Fields::CUSTOM];
		$settings[Fields::CUSTOM] = Fields::legacy($settings[Fields::VARIANTS]);
		$addresses = array_map('trim', explode(',', $settings['module_quick_order_manager_emails']));
		$settings['module_quick_order_manager_emails'] = implode(', ', array_unique($addresses));
		$model->ensureTable();
		$this->load->model('extension/ocn_quick_order/kit/settings_history');
		$history = $this->model_extension_ocn_quick_order_kit_settings_history;
		$before = $history->read(self::HISTORY_KIND, $id, self::HISTORY_SOURCE);
		if (empty($settings['module_quick_order_status']) || empty($settings[Sales::KEY]['reserve'])) Commerce::drain($this->db,$id);
		$this->model_setting_setting->editSetting('module_quick_order', $settings, $id);
		$history->record(self::HISTORY_KIND, $id, $before, self::HISTORY_SOURCE);
		// One flag for the whole shop, kept outside "module_quick_order" (OpenCart wipes that group on removal).
		$model->setPurge(!empty($post['purge']));

		$json = ['success' => $this->language->get('text_success')];

		if (!empty($post['close'])) {
			$json['redirect'] = $this->url->link('marketplace/extension', 'user_token=' . $this->session->data['user_token'] . '&type=module', true);
		}

		$this->response->setOutput(json_encode($json));
	}

	/** Table and the "Awaiting callback" status. Both are idempotent: install() and every open of the editor run them. */
	private function setup(): void {
		$this->load->model('extension/ocn_quick_order/quick_order');
		$this->model_extension_ocn_quick_order_quick_order->ensureTable();
		$this->load->model('setting/cron');
		if (!$this->model_setting_cron->getCronByCode('ocn_quick_order')) {
			$this->model_setting_cron->addCron('ocn_quick_order','OCN Quick Order','minute','extension/ocn_quick_order/cron/quick_order',true);
		}
		$this->model_extension_ocn_quick_order_quick_order->ensureCallbackStatus();
	}

	/** Idempotent: install() and every open of the editor run it. */
	private function registerEvent(): void {
		$this->load->model('setting/event');

		foreach (self::EVENTS as $code => [$trigger, $action]) {
			if (!$this->model_setting_event->getEventByCode($code)) {
				$this->model_setting_event->addEvent([
					'code'        => $code,
					'description' => 'OCN Quick Order: ' . $trigger,
					'trigger'     => $trigger,
					'action'      => $action,
					'status'      => 1,
					'sort_order'  => 10
				]);
			}
		}
	}
}
