<?php
namespace Opencart\Admin\Model\Extension\OcnQuickOrder;

use Opencart\System\Library\Extension\OcnQuickOrder\Workflow;
require_once dirname(__DIR__, 2) . '/system/library/workflow.php';

use Opencart\System\Library\Extension\OcnQuickOrder\Visibility;
use Opencart\System\Library\Extension\OcnQuickOrder\Appearance;
use Opencart\System\Library\Extension\OcnQuickOrder\Fields;
use Opencart\System\Library\Extension\OcnQuickOrder\Schedule;
use Opencart\System\Library\Extension\OcnQuickOrder\Manager;
use Opencart\System\Library\Extension\OcnQuickOrder\Journal;
use Opencart\System\Library\Extension\OcnQuickOrder\Protection;

class QuickOrder extends \Opencart\System\Engine\Model {
	private const CALLBACK_EN = 'Awaiting callback';
	private const CALLBACK_RU = 'Ожидает звонка';

	// Store this global ID separately from per-store module backups. A merchant may rename the status.
	public function ensureCallbackStatus(): void {
		$this->load->model('setting/setting');
		$known = (int)$this->model_setting_setting->getValue('ocn_quick_order_callback_status_id');
		if ($known && $this->db->query("SELECT order_status_id FROM " . DB_PREFIX . "order_status WHERE order_status_id=$known LIMIT 1")->num_rows) return;

		$id = (int)($this->db->query("SELECT order_status_id FROM " . DB_PREFIX . "order_status
			WHERE name IN ('" . self::CALLBACK_EN . "', '" . self::CALLBACK_RU . "') ORDER BY order_status_id LIMIT 1")->row['order_status_id'] ?? 0);
		if (!$id) {
			$this->load->model('localisation/language');
			$this->load->model('localisation/order_status');
			$descriptions = [];
			foreach ($this->model_localisation_language->getLanguages() as $language) {
				$descriptions[(int)$language['language_id']] = ['name' => str_starts_with($language['code'], 'ru') ? self::CALLBACK_RU : self::CALLBACK_EN];
			}
			$id = (int)$this->model_localisation_order_status->addOrderStatus(['order_status' => $descriptions]);
		}
		if ($id) $this->model_setting_setting->editSetting('ocn_quick_order_callback', ['ocn_quick_order_callback_status_id' => $id]);
	}

	/** Flag "delete the request log when the module is removed". Outside "module_quick_order": OpenCart wipes that group on removal. */
	public function purge(): bool {
		$this->load->model('setting/setting');

		// Ignore the old purge flag until the administrator opts in with the new warning.
		return (bool)$this->model_setting_setting->getValue('ocn_quick_order_data_purge_with_consent');
	}

	public function setPurge(bool $purge): void {
		$this->load->model('setting/setting');
		$this->model_setting_setting->editSetting('ocn_quick_order_data', ['ocn_quick_order_data_purge_with_consent' => (int)$purge]);
	}


	public function journal(int $store, array $filters, bool $orders): array {
		$table = DB_PREFIX . 'ocn_quick_order_journal';
		$where = ["j.store_id=$store"];
		foreach (['from', 'to', 'product_id', 'source', 'result', 'page'] as $key) {
			if (isset($filters[$key]) && !is_string($filters[$key])) throw new \InvalidArgumentException();
		}
		$from = $filters['from'] ?? '';
		$to = $filters['to'] ?? '';
		foreach ([$from, $to] as $date) {
			if ($date !== '' && (!preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D', $date, $m)
				|| (int)$m[1] < 1000 || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]))) {
				throw new \InvalidArgumentException();
			}
		}
		if ($from && $to && $from > $to) throw new \InvalidArgumentException();
		$product = $filters['product_id'] ?? '';
		if ($product !== '') {
			if (!preg_match('/^[1-9]\d{0,9}$/D', $product) || (int)$product > 2147483647) throw new \InvalidArgumentException();
			$where[] = "j.product_id=" . (int)$product;
		}
		$source = $filters['source'] ?? '';
		if ($source === 'unknown') $where[] = 'j.source IS NULL';
		elseif ($source !== '') {
			if (!in_array($source, Visibility::SOURCES, true)) throw new \InvalidArgumentException();
			$where[] = "j.source='$source'";
		}
		$period = $where;
		if ($from) $where[] = "j.date_added >= '$from 00:00:00'";
		if ($to) $where[] = "j.date_added <= '$to 23:59:59'";
		$result = $filters['result'] ?? '';
		if ($result !== '' && !in_array($result, Journal::RESULTS, true)) throw new \InvalidArgumentException();
		$page = $filters['page'] ?? '1';
		if (!preg_match('/^[1-9]\d{0,8}$/D', $page)) throw new \InvalidArgumentException();
		$through = (int)$this->db->query("SELECT MAX(id) AS last_id FROM $table WHERE store_id=$store")->row['last_id'];
		$where[] = "j.id <= $through";
		$sql = implode(' AND ', $where);
		// Keep the same store, dates, product and upper id on every page. Filtering the
		// event list by a single outcome must not change the conversion denominator.
		$export = ($filters['export'] ?? '') === 'csv';
		if ($export) {
			if ($result !== '') $sql .= " AND j.result='$result'";
			$join = $orders ? ' LEFT JOIN ' . DB_PREFIX . 'order o ON o.order_id=j.order_id AND o.store_id=j.store_id' : '';
			$order = $orders ? 'COALESCE(o.order_id,0)' : '0';
			$events = $this->db->query("SELECT j.id,j.date_added,j.product_id,j.source,$order AS order_id,j.result,j.mail
				FROM $table j$join WHERE $sql ORDER BY j.id DESC LIMIT 10001")->rows;
			if (count($events) > 10000) return ['overflow' => true];
			return ['events' => $events];
		}
		$daily = [];
		foreach ($this->db->query("SELECT DATE(j.date_added) AS day_key,j.result,COUNT(*) AS total FROM $table j WHERE $sql
			GROUP BY DATE(j.date_added),j.result ORDER BY day_key DESC")->rows as $item) {
			$daily[$item['day_key']][$item['result']] = (int)$item['total'];
		}
		$trend = array_map([Journal::class, 'statistics'], $daily);
		$previous = null;
		if ($from && $to) {
			$start = new \DateTimeImmutable($from, new \DateTimeZone('UTC'));
			$end = new \DateTimeImmutable($to, new \DateTimeZone('UTC'));
			$days = $start->diff($end)->days + 1;
			$first = $start->modify("-$days days")->format('Y-m-d');
			$last = $start->modify('-1 day')->format('Y-m-d');
			if (strlen($first) === 10 && $first >= '1000-01-01') {
				$base = implode(' AND ', $period);
				$prior = [];
				foreach ($this->db->query("SELECT j.result,COUNT(*) AS total FROM $table j WHERE $base AND j.id <= $through
					AND j.date_added >= '$first 00:00:00' AND j.date_added < '$from 00:00:00' GROUP BY j.result")->rows as $g) {
					$prior[$g['result']] = (int)$g['total'];
				}
				$previous = compact('first','last') + Journal::statistics($prior);
			}
		}
		$counts = [];
		foreach ($daily as $values) {
			foreach ($values as $key => $value) $counts[$key] = ($counts[$key] ?? 0) + $value;
		}
		$statistics = Journal::statistics($counts);
		$sources = $this->breakdown($sql, 'source');
		$products = $this->breakdown($sql, 'product_id');
		$total = $result === '' ? array_sum($counts) : ($counts[$result] ?? 0);
		if ($result !== '') $sql .= " AND j.result='$result'";
		$pages = max(1, (int)ceil($total / 20));
		$page = min($pages, (int)$page);
		$offset = 20 * ($page - 1);
		$join = $orders ? ' LEFT JOIN ' . DB_PREFIX . 'order o ON o.order_id=j.order_id AND o.store_id=j.store_id' : '';
		$order = $orders ? 'COALESCE(o.order_id,0)' : '0';
		$rows = $this->db->query("SELECT j.id,j.date_added,j.product_id,j.source,$order AS order_id,j.result,j.mail
			FROM (SELECT j.id FROM $table j WHERE $sql ORDER BY j.id DESC LIMIT $offset,20) page_ids
			JOIN $table j ON j.id=page_ids.id$join ORDER BY j.id DESC")->rows;
		return compact('trend', 'previous', 'rows', 'page', 'pages', 'total', 'through', 'statistics', 'sources', 'products');
	}

	/** Only the original creation event may identify a manual notification target. */
	public function notificationOrder(int $store, int $event): int {
		$route = 'extension/ocn_quick_order/module/quick_order';
		if (!$this->user->hasPermission('access', $route) || !$this->user->hasPermission('modify', $route)
			|| !$this->user->hasPermission('access', 'sale/order')) throw new \InvalidArgumentException();
		$this->load->model('setting/setting');
		$settings = $this->model_setting_setting->getSetting('module_quick_order', $store);
		if (empty($settings['module_quick_order_status'])) throw new \InvalidArgumentException();
		$p = DB_PREFIX;
		$row = $this->db->query("SELECT o.order_id FROM {$p}ocn_quick_order_journal j
			JOIN {$p}order o ON o.order_id=j.order_id AND o.store_id=j.store_id
			WHERE j.id=$event AND j.store_id=$store AND j.result='created'")->row;
		if (!$row) throw new \InvalidArgumentException();
		return (int)$row['order_id'];
	}

	// Only signed submissions count. Bound the product ranking in SQL, before paging events.
	private function breakdown(string $sql, string $key): array {
		$codes = implode("','", array_diff(Journal::RESULTS, Journal::NON_SUBMISSIONS));
		$table = DB_PREFIX . 'ocn_quick_order_journal';
		$limit = $key === 'product_id' ? ' LIMIT 10' : '';
		$rows = $this->db->query("SELECT j.$key AS item, COUNT(*) AS attempts, SUM(j.result='created') AS created
			FROM $table j WHERE $sql AND j.result IN ('$codes') GROUP BY j.$key
			ORDER BY attempts DESC, created DESC, j.$key ASC$limit")->rows;
		$list = [];
		foreach ($rows as $row) {
			$item = $row['item'] ?? 'unknown';
			$attempts = (int)$row['attempts'];
			$created = (int)$row['created'];
			$rejected = $attempts - $created;
			$conversion = round(100 * $created / $attempts, 2);
			$list[] = compact('item', 'attempts', 'created', 'rejected', 'conversion');
		}
		return $list;
	}

	// Resolve the order from the selected store and journal entry, never from a posted order ID.
	public function orderPreview(int $store, int $event): array {
		$language = (int)$this->config->get('config_language_id');
		$prefix = DB_PREFIX;
		$order = $this->db->query("SELECT o.order_id,o.date_added,o.firstname,o.lastname,o.email,o.telephone,o.comment,
			o.currency_code,o.currency_value,o.total,s.name AS status
			FROM {$prefix}ocn_quick_order_journal j
			JOIN {$prefix}order o ON o.order_id=j.order_id AND o.store_id=j.store_id
			LEFT JOIN {$prefix}order_status s ON s.order_status_id=o.order_status_id AND s.language_id=$language
			WHERE j.id=$event AND j.store_id=$store LIMIT 1")->row;
		if (!$order) return [];

		$id = (int)$order['order_id'];
		$items = [];
		foreach ($this->db->query("SELECT order_product_id,name,quantity FROM {$prefix}order_product WHERE order_id=$id ORDER BY order_product_id")->rows as $item) {
			$items[$item['order_product_id']] = $item['name'] . ' × ' . $item['quantity'];
		}
		foreach ($this->db->query("SELECT order_product_id,name,value FROM {$prefix}order_option WHERE order_id=$id ORDER BY order_option_id")->rows as $option) {
			$key = $option['order_product_id'];
			if (isset($items[$key])) $items[$key] .= "\n  " . $option['name'] . ' — ' . $option['value'];
		}
		$details = [
			'status' => $order['status'] ?? '',
			'date' => $order['date_added'],
			'buyer' => trim($order['firstname'] . ' ' . $order['lastname']),
			'phone' => $order['telephone'],
			'email' => $order['email'],
			'items' => implode("\n", $items),
			'total' => $this->currency->format((float)$order['total'], $order['currency_code'], (float)$order['currency_value']),
			'comment' => $order['comment']
		];
		return array_map(static fn($value) => html_entity_decode((string)$value, ENT_QUOTES, 'UTF-8'), $details);
	}

	public function resend(int $store, int $event): string {
		$table = DB_PREFIX . 'ocn_quick_order_journal';
		$lock = hash('sha256', DB_DATABASE . ':' . DB_PREFIX . ":quick_order_mail:$store:$event");
		if (!(int)$this->db->query("SELECT GET_LOCK('$lock',0) AS acquired")->row['acquired']) return 'busy';
		try {
			$row = $this->db->query("SELECT j.result,j.product_id,j.source,o.order_id,o.email,o.language_code
				FROM $table j JOIN " . DB_PREFIX . "order o ON o.order_id=j.order_id AND o.store_id=j.store_id
				JOIN " . DB_PREFIX . "ocn_quick_order r ON r.order_id=o.order_id AND r.store_id=j.store_id AND r.product_id=j.product_id
				WHERE j.id=$event AND j.store_id=$store AND j.result IN ('created','customer')
				AND (j.mail IN ('sent','failed','partial') OR (j.result='created' AND j.mail='disabled')) AND o.order_status_id>0 LIMIT 1")->row;
			if (!$row) return 'unavailable';

			$this->load->model('setting/setting');
			$settings = $this->model_setting_setting->getSetting('module_quick_order', $store);
			$customer = $row['result'] === 'customer';
			$target = $customer ? 'customer' : 'manager';
			if (empty($settings['module_quick_order_status']) || empty($settings['module_quick_order_' . $target . '_status'])) return 'unavailable';
			if ($customer && (empty(Fields::read($settings)['email']['enabled']) || !filter_var(htmlspecialchars_decode($row['email'], ENT_COMPAT), FILTER_VALIDATE_EMAIL))) return 'unavailable';
			if (!$customer && $this->validateManager($settings)) return 'unavailable';
			$order = (int)$row['order_id'];
			$product = (int)$row['product_id'];
			$result = 'resend_' . $target;
			if ($this->db->query("SELECT id FROM $table WHERE store_id=$store AND order_id=$order AND result='$result'
				AND date_added > NOW() - INTERVAL 60 SECOND LIMIT 1")->num_rows) return 'busy';

			$locale = $row['language_code'] === 'ru-ru' ? 'ru-ru' : 'en-gb';
			$_ = [];
			require DIR_EXTENSION . "ocn_quick_order/catalog/language/$locale/module/quick_order.php";
			$config = $this->model_setting_setting->getSetting('config', $store);
			$sender = new Manager($this->registry);
			// Persist the attempt before SMTP. A timeout must not lead to an automatic retry.
			$origin = in_array($row['source'], Visibility::SOURCES, true) ? "'" . $row['source'] . "'" : 'NULL';
			$this->db->query("INSERT INTO $table (store_id,product_id,order_id,result,mail,date_added,source)
				VALUES ($store,$product,$order,'$result','pending',NOW(),$origin)");
			$id = $this->db->getLastId();
			try {
				$status = $customer ? $sender->confirm($order, $row['email'], $_, $config)
					: $this->repeatManager($sender, $store, $order, $product, $settings, $locale, $_, $config, $row['source'] === 'cart');
			} catch (\Throwable $e) {
				Manager::failure($this->log, $order, 0, $customer);
				$status = 'failed';
			}
			$this->db->query("UPDATE $table SET mail='$status' WHERE id=$id AND store_id=$store");
			return $status;
		} finally {
			$this->db->query("SELECT RELEASE_LOCK('$lock')");
		}
	}

	private function repeatManager(Manager $sender, int $store, int $order, int $product, array $settings,
		string $locale, array $language, array $config, bool $cart): string {
		$row = $this->db->query("SELECT o.firstname,o.telephone,o.email,o.comment,o.total,o.currency_code,o.currency_value,
			p.name,p.quantity,p.order_product_id FROM " . DB_PREFIX . "order o JOIN " . DB_PREFIX . "order_product p ON p.order_id=o.order_id
			WHERE o.order_id=$order AND o.store_id=$store AND p.product_id=$product LIMIT 1")->row;
		if (!$row) return 'failed';
		$line = (int)$row['order_product_id'];
		$decode = static fn(string $s): string => html_entity_decode($s, ENT_QUOTES, 'UTF-8');
		$options = [];
		foreach ($this->db->query("SELECT name,value FROM " . DB_PREFIX . "order_option WHERE order_id=$order AND order_product_id=$line ORDER BY order_option_id")->rows as $option) {
			$options[] = array_map($decode, $option);
		}
		$preview = ['name' => $decode($row['name']), 'quantity' => $row['quantity'], 'options' => $options,
			'total' => $decode($this->currency->format((float)$row['total'], $row['currency_code'], (float)$row['currency_value']))];
		if ($cart) {
			$preview['name'] = $language['text_basket'];
			$preview['quantity'] = 0;
			$preview['options'] = [];
			$lines = $this->db->query("SELECT order_product_id,name,quantity FROM " . DB_PREFIX . "order_product WHERE order_id=$order ORDER BY order_product_id")->rows;
			$details = [];
			foreach ($this->db->query("SELECT order_product_id,name,value FROM " . DB_PREFIX . "order_option WHERE order_id=$order ORDER BY order_option_id")->rows as $option) {
				$details[$option['order_product_id']][] = ['name'=>$decode($option['name']),'value'=>$decode($option['value'])];
			}
			foreach ($lines as $item) {
				$preview['quantity'] += (int)$item['quantity'];
				$preview['options'][] = ['name'=>$decode($item['name']),'value'=>'× ' . $item['quantity']];
				array_push($preview['options'],...($details[$item['order_product_id']] ?? []));
			}
		}
		$values = ['email' => $row['email']];
		// Only read the two fields from the module's own structured order comment.
		$comment = explode("\n", $row['comment'], 2);
		if ($comment[0] === $language['text_order_comment']) {
			$rest = $comment[1] ?? '';
			foreach (['callback_time', 'comment'] as $field) {
				$prefix = $language['entry_' . $field] . ' — ';
				if (!str_starts_with($rest, $prefix)) continue;
				$parts = explode("\n", substr($rest, strlen($prefix)), $field === 'comment' ? 1 : 2);
				$values[$field] = $parts[0];
				$rest = $parts[1] ?? '';
			}
		}
		return $sender->notify($order, $settings, $locale, $preview, $decode($row['firstname']), $row['telephone'], $values, $language, $config);
	}

	public function clearJournal(int $store, int $through): void {
		// Never delete newer submissions, including those made while the confirmation was open.
		$this->db->query("DELETE FROM " . DB_PREFIX . "ocn_quick_order_journal WHERE store_id=$store AND id <= $through");
	}

	public function logTotal(): int {
		return $this->db->query("SHOW TABLES LIKE '" . $this->db->escape(DB_PREFIX . 'ocn_quick_order') . "'")->num_rows
			? (int)$this->db->query("SELECT COUNT(*) AS total FROM `" . DB_PREFIX . "ocn_quick_order`")->row['total'] : 0;
	}

	/**
	 * The shop data stays on removal: orders, the "Awaiting callback" status and, unless the owner asked otherwise,
	 * the request log. Only an explicit flag drops the table; the flag itself goes with it.
	 */
	public function uninstall(): void {
		if ($this->purge()) {
			foreach (['hold','wait','client'] as $suffix) $this->db->query("DROP TABLE IF EXISTS " . DB_PREFIX . "ocn_quick_order_" . $suffix);
			$this->db->query("DROP TABLE IF EXISTS " . DB_PREFIX . "ocn_quick_order_edit");
			$this->db->query("DROP TABLE IF EXISTS " . DB_PREFIX . "ocn_quick_order_dispatch");
			$this->db->query("DROP TABLE IF EXISTS " . DB_PREFIX . "ocn_quick_order_permission");
			$this->db->query("DROP TABLE IF EXISTS " . DB_PREFIX . "ocn_quick_order_handoff");
			$this->db->query("DROP TABLE IF EXISTS " . DB_PREFIX . "ocn_quick_order_link");
			$this->db->query("DROP TABLE IF EXISTS " . DB_PREFIX . "ocn_quick_order_job");
			$this->db->query("DROP TABLE IF EXISTS " . DB_PREFIX . "ocn_quick_order_activity");
			$this->db->query("DROP TABLE IF EXISTS " . DB_PREFIX . "ocn_quick_order_flow");
			$this->db->query("DROP TABLE IF EXISTS " . DB_PREFIX . "ocn_quick_order_call");
			$this->db->query("DROP TABLE IF EXISTS " . DB_PREFIX . "ocn_quick_order_consent");
			$this->db->query("DROP TABLE IF EXISTS `" . DB_PREFIX . "ocn_quick_order`");
			$this->model_setting_setting->deleteSettingsByCode('ocn_quick_order_data');
		}
	}

	public function ensureTable(): void {
		$this->db->query("CREATE TABLE IF NOT EXISTS " . DB_PREFIX . "ocn_quick_order_call (
			store_id INT UNSIGNED NOT NULL, order_id INT UNSIGNED NOT NULL,
			manager_id INT UNSIGNED NOT NULL, outcome VARCHAR(16) NOT NULL,
			note TEXT NOT NULL, due_utc DATETIME NULL, revision INT UNSIGNED NOT NULL,
			PRIMARY KEY (store_id,order_id), KEY agenda (store_id,due_utc)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		Workflow::install($this->db);
		Protection::install($this->db);
		Journal::install($this->db);
		$this->db->query("CREATE TABLE IF NOT EXISTS " . DB_PREFIX . "ocn_quick_order (
			request_key CHAR(64) NOT NULL PRIMARY KEY,
			store_id INT UNSIGNED NOT NULL,
			product_id INT UNSIGNED NOT NULL,
			order_id INT UNSIGNED NOT NULL DEFAULT 0,
			information_id INT UNSIGNED NOT NULL,
			ip_hash CHAR(64) NOT NULL,
			phone_hash CHAR(64) NOT NULL,
			date_added DATETIME NOT NULL,
			KEY by_ip (store_id,ip_hash,date_added),
			KEY by_phone (store_id,phone_hash,date_added),
			KEY by_date (date_added)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
	}

	public function consentFailures(int $storeId): array {
		$table = DB_PREFIX . 'ocn_quick_order_consent';
		if (!$this->db->query("SHOW TABLES LIKE '$table'")->num_rows) return [];
		$rows = $this->db->query("SELECT order_id FROM $table WHERE store_id=$storeId AND consent_id=0 ORDER BY order_id DESC LIMIT 10")->rows;
		return array_map('intval', array_column($rows, 'order_id'));
	}

	public function choices(int $storeId): array {
		$this->load->model('setting/setting');
		$this->load->model('localisation/order_status');
		$config = $storeId ? $this->model_setting_setting->getSetting('config', $storeId) : [];
		// Match the effective processing and completion settings of the selected storefront.
		$excluded = array_map('intval', array_merge(
			(array)($config['config_processing_status'] ?? $this->config->get('config_processing_status')),
			(array)($config['config_complete_status'] ?? $this->config->get('config_complete_status'))
		));
		$statuses = [];
		foreach ($this->model_localisation_order_status->getOrderStatuses() as $row) {
			$id = (int)$row['order_status_id'];
			if ($id > 0 && !in_array($id, $excluded, true)) {
				$statuses[$id] = html_entity_decode($row['name'], ENT_QUOTES, 'UTF-8');
			}
		}
		$default = (int)$this->model_setting_setting->getValue('ocn_quick_order_callback_status_id');
		if (!isset($statuses[$default])) $default = (int)($config['config_order_status_id'] ?? $this->config->get('config_order_status_id'));
		$language = (int)$this->config->get('config_language_id');
		$rows = $this->db->query("SELECT i.information_id, d.title FROM " . DB_PREFIX . "information i
			JOIN " . DB_PREFIX . "information_to_store s ON s.information_id=i.information_id AND s.store_id=$storeId
			JOIN " . DB_PREFIX . "information_description d ON d.information_id=i.information_id AND d.language_id=$language
			WHERE i.status=1 AND TRIM(d.title)<>'' AND TRIM(d.description)<>'' ORDER BY d.title")->rows;
		$articles = [];
		foreach ($rows as $row) $articles[(int)$row['information_id']] = html_entity_decode($row['title'], ENT_QUOTES, 'UTF-8');

		$privacy = $this->privacy();

		return [
			'order_status_id' => $statuses,
			'information_id' => $articles,
			'default_status' => isset($statuses[$default]) ? $default : 0,
			// The consent page of ocn_privacy, used while no page is chosen here. Empty if the package is absent or the page is not published for the store.
			'privacy' => isset($articles[$privacy]) ? ['information_id' => $privacy, 'title' => $articles[$privacy]] : []
		];
	}

	/** Consent page of the OCN Privacy package, 0 if it is not installed or its consent is off. */
	public function privacy(): int {
		$this->load->model('setting/extension');
		$extension = $this->model_setting_extension->getExtensionByCode('other', 'privacy');

		if (($extension['extension'] ?? '') !== 'ocn_privacy') {
			return 0;
		}

		$this->load->model('setting/setting');
		$setting = $this->model_setting_setting->getSetting('other_privacy', 0);

		return !empty($setting['other_privacy_status']) && !empty($setting['other_privacy_consent_status']) ? (int)($setting['other_privacy_consent_information_id'] ?? 0) : 0;
	}

	public const MANAGER_TAGS = [
		'{order_id}', '{store}', '{name}', '{telephone}', '{email}', '{product}', '{options}',
		'{quantity}', '{total}', '{comment}', '{callback_time}', '{link}'
	];

	public function validateManager(array $settings): array {
		$errors = [];
		$enabled = $settings['module_quick_order_manager_status'] ?? '0';
		$emails = $settings['module_quick_order_manager_emails'] ?? '';
		$url = $settings['module_quick_order_manager_url'] ?? '';
		$templates = $settings['module_quick_order_manager_templates'] ?? [];
		if (!in_array($enabled, [0, 1, '0', '1'], true)) $errors['warning'] = $this->language->get('error_save');

		if (!is_string($emails) || ($enabled && $emails === '') || ($emails !== '' && (
			preg_match('/[\r\n\x00]/', $emails) || substr_count($emails, ',') >= 10
			|| array_filter(explode(',', $emails), static fn(string $email): bool => !filter_var(trim($email), FILTER_VALIDATE_EMAIL))
		))) {
			$errors['manager_emails'] = $this->language->get('error_manager_emails');
		}

		if (!is_string($url) || ($url !== '' && !\Opencart\System\Library\Extension\OcnQuickOrder\Manager::validUrl($url))) {
			$errors['manager_url'] = $this->language->get('error_manager_url');
		}

		if (!is_array($templates) || array_diff_key($templates, ['ru-ru' => 1, 'en-gb' => 1])) {
			$errors['warning'] = $this->language->get('error_save');
		} else {
			foreach ($templates as $code => $body) {
				if (!is_string($body) || mb_strlen($body, 'UTF-8') > 4000
					|| preg_match('/[{}\x00]/', str_replace(self::MANAGER_TAGS, '', $body))) {
					$errors['manager_template_' . $code] = $this->language->get('error_manager_template');
				}
			}
		}
		return $errors;
	}

	// Shared by the editor and the settings history when restoring a backup.
	public function validate(array $settings, int $storeId): array {
		if (!$settings) return [];
		$status = $settings['module_quick_order_status'] ?? null;
		if (!in_array($status, [0, 1, '0', '1'], true)) {
			return ['warning' => $this->language->get('error_save')];
		}
		$errors = $this->validateManager($settings);
		$customer = $settings['module_quick_order_customer_status'] ?? 0;
		if (!in_array($customer, [0, 1, '0', '1'], true) || ($customer && empty(Fields::read($settings)['email']['enabled']))) {
			$errors['warning'] = $this->language->get('error_customer_email');
		}
		if (Visibility::read($settings) === null) $errors['visibility'] = $this->language->get('error_visibility');
		if (Appearance::read($settings) === null || Appearance::layout($settings) === null) $errors['appearance'] = $this->language->get('error_appearance');
		if (Journal::days($settings) === null) $errors['journal_days'] = $this->language->get('error_journal_days');
		if (Protection::read($settings) === null) {
			foreach (Protection::DEFAULTS as $key => $default) {
				$field = 'module_quick_order_' . $key;
				if (array_key_exists($field, $settings) && Protection::read([$field => $settings[$field]]) === null) {
					$error = explode('_', $key)[0];
					$errors[$key] = $this->language->get('error_protection_' . $error);
				}
			}
			if (!$errors) $errors['warning'] = $this->language->get('error_save');
		}
		$schedule = Schedule::read($settings);
		if (!$schedule || ($schedule['enabled'] && empty(Fields::read($settings)['callback_time']['enabled']))) {
			$errors['fields'] = $this->language->get('error_schedule');
		}
		if (Fields::read($settings) === null || Fields::custom($settings) === null) $errors['fields'] = $this->language->get('error_fields');
		$choices = $this->choices($storeId);
		foreach (['order_status_id', 'information_id'] as $key) {
			$value = $settings['module_quick_order_' . $key] ?? 0;
			if (!$status && in_array($value, [0, '0'], true)) continue;
			if ($key === 'information_id' && in_array($value, [0, '0'], true) && $choices['privacy']) continue;
			if ((!is_int($value) && !is_string($value)) || !isset($choices[$key][$value])) {
				$errors[$key] = $this->language->get('error_' . $key);
			}
		}
		return $errors;
	}
}
