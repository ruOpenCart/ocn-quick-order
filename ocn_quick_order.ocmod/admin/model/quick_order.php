<?php
namespace Opencart\Admin\Model\Extension\OcnQuickOrder;

use Opencart\System\Library\Extension\OcnQuickOrder\Appearance;
use Opencart\System\Library\Extension\OcnQuickOrder\Fields;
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
		foreach (['from', 'to', 'product_id', 'result', 'page'] as $key) {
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
		if ($from) $where[] = "j.date_added >= '$from 00:00:00'";
		if ($to) $where[] = "j.date_added <= '$to 23:59:59'";
		$product = $filters['product_id'] ?? '';
		if ($product !== '') {
			if (!preg_match('/^[1-9]\d{0,9}$/D', $product) || (int)$product > 2147483647) throw new \InvalidArgumentException();
			$where[] = "j.product_id=" . (int)$product;
		}
		$result = $filters['result'] ?? '';
		if ($result !== '') {
			if (!in_array($result, Journal::RESULTS, true)) throw new \InvalidArgumentException();
			$where[] = "j.result='$result'";
		}
		$page = $filters['page'] ?? '1';
		if (!preg_match('/^[1-9]\d{0,8}$/D', $page)) throw new \InvalidArgumentException();
		$through = (int)$this->db->query("SELECT MAX(id) AS last_id FROM $table WHERE store_id=$store")->row['last_id'];
		$where[] = "j.id <= $through";
		$sql = implode(' AND ', $where);
		$total = (int)$this->db->query("SELECT COUNT(*) AS total FROM $table j WHERE $sql")->row['total'];
		$pages = max(1, (int)ceil($total / 20));
		$page = min($pages, (int)$page);
		$offset = 20 * ($page - 1);
		$join = $orders ? ' LEFT JOIN ' . DB_PREFIX . 'order o ON o.order_id=j.order_id AND o.store_id=j.store_id' : '';
		$order = $orders ? 'COALESCE(o.order_id,0)' : '0';
		$rows = $this->db->query("SELECT j.id,j.date_added,j.product_id,$order AS order_id,j.result,j.mail
			FROM $table j$join WHERE $sql ORDER BY j.id DESC LIMIT $offset,20")->rows;
		return compact('rows', 'page', 'pages', 'total', 'through');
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
			$this->db->query("DROP TABLE IF EXISTS " . DB_PREFIX . "ocn_quick_order_consent");
			$this->db->query("DROP TABLE IF EXISTS `" . DB_PREFIX . "ocn_quick_order`");
			$this->model_setting_setting->deleteSettingsByCode('ocn_quick_order_data');
		}
	}

	public function ensureTable(): void {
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
		if (Appearance::read($settings) === null) $errors['appearance'] = $this->language->get('error_appearance');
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
		if (Fields::read($settings) === null) $errors['fields'] = $this->language->get('error_fields');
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
