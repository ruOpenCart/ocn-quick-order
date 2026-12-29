<?php
namespace Opencart\System\Library\Extension\OcnQuickOrder;

final class Workflow {
	public const KEY = 'module_quick_order_flow';
	public const FLAGS = ['assign','email','telegram','crm','contacts','utm','ga4'];
	public const DEFAULTS = [
		'assign'=>0,'email'=>0,'telegram'=>0,'crm'=>0,'contacts'=>0,'utm'=>0,'ga4'=>0,
		'pool'=>[], 'lead'=>30, 'counter'=>'', 'ru-ru'=>'', 'en-gb'=>''
	];

	public static function settings(mixed $input): array {
		if (!is_array($input) || array_diff_key($input, self::DEFAULTS)) throw new \InvalidArgumentException();
		$row = $input + self::DEFAULTS;
		foreach (self::FLAGS as $flag) {
			if (!in_array($row[$flag], [0,1,'0','1'], true)) throw new \InvalidArgumentException();
			$row[$flag] = (int)$row[$flag];
		}
		if (!is_array($row['pool']) || count($row['pool']) > 100) throw new \InvalidArgumentException();
		$users = [];
		foreach ($row['pool'] as $id) {
			if ((!is_string($id) && !is_int($id)) || !preg_match('/^[1-9]\d{0,8}$/D', (string)$id)) throw new \InvalidArgumentException();
			$users[(int)$id] = (int)$id;
		}
		$row['pool'] = array_values($users);
		if ($row['assign'] && !$users) throw new \InvalidArgumentException();
		if (!is_string($row['counter']) || !preg_match('/^(?:[1-9]\d{0,10})?$/D', $row['counter'])) throw new \InvalidArgumentException();
		if (!is_int($row['lead']) && !is_string($row['lead'])) throw new \InvalidArgumentException();
		if (!preg_match('/^[1-9]\d{0,3}$/D', (string)$row['lead']) || (int)$row['lead'] > 1440) throw new \InvalidArgumentException();
		$row['lead'] = (int)$row['lead'];
		foreach (['ru-ru','en-gb'] as $locale) {
			if (!is_string($row[$locale]) || !preg_match('/^[^<>\x00-\x1f\x7f]{0,250}$/uD', $row[$locale])) throw new \InvalidArgumentException();
			$row[$locale] = trim($row[$locale]);
		}
		if (!$row['crm']) $row['contacts'] = 0;
		return $row;
	}

	public static function read(array $settings): array {
		try {
			return self::settings($settings[self::KEY] ?? []);
		} catch (\InvalidArgumentException) {
			return self::DEFAULTS;
		}
	}

	public static function managers(object $db): array {
		$table = DB_PREFIX . 'user';
		$users = [];
		foreach ($db->query("SELECT u.user_id,u.username,g.permission FROM $table u JOIN {$table}_group g USING(user_group_id)
			WHERE u.status=1 ORDER BY u.username")->rows as $user) {
			$p = json_decode($user['permission'], true);
			$route = 'extension/ocn_quick_order/module/quick_order';
			if (is_array($p['access'] ?? null) && is_array($p['modify'] ?? null) && in_array('sale/order', $p['access'], true)
				&& in_array($route, $p['access'], true) && in_array($route, $p['modify'], true)) {
				$users[(int)$user['user_id']] = $user['username'];
			}
		}
		return $users;
	}

	public static function install(object $db): void {
		$t = DB_PREFIX . 'ocn_quick_order';
		$db->query("CREATE TABLE IF NOT EXISTS {$t}_activity (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
			store_id INT UNSIGNED NOT NULL,order_id INT UNSIGNED NOT NULL,actor INT UNSIGNED NOT NULL,
			action VARCHAR(20) NOT NULL,created DATETIME NOT NULL,
			KEY history(store_id,order_id,id)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		$db->query("CREATE TABLE IF NOT EXISTS {$t}_flow (
			store_id INT UNSIGNED NOT NULL,order_id INT UNSIGNED NOT NULL,
			created DATETIME NOT NULL,first_action DATETIME NULL,utm VARCHAR(1024) NOT NULL DEFAULT '',
			PRIMARY KEY(store_id,order_id)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		$db->query("CREATE TABLE IF NOT EXISTS {$t}_job (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,store_id INT UNSIGNED NOT NULL,order_id INT UNSIGNED NOT NULL,
			channel VARCHAR(12) NOT NULL,kind VARCHAR(12) NOT NULL,revision INT UNSIGNED NOT NULL DEFAULT 0,
			attempts INT NOT NULL DEFAULT 0,state VARCHAR(12) NOT NULL DEFAULT 'pending',available DATETIME NOT NULL,
			updated DATETIME NOT NULL,code INT NOT NULL DEFAULT 0,target CHAR(64) NOT NULL DEFAULT '',
			UNIQUE KEY delivery(store_id,order_id,channel,kind,revision),KEY schedule(state,available)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
	}

	public static function record(object $db, int $store, int $order, int $actor, string $action): void {
		if (!in_array($action, ['owner','open','done','declined','later','missed','urgent','normal','tel','sip'], true)) {
			throw new \InvalidArgumentException();
		}
		$table = DB_PREFIX . 'ocn_quick_order_activity';
		$db->query("INSERT INTO $table SET store_id=$store,order_id=$order,actor=$actor,action='$action',created=UTC_TIMESTAMP()");
	}

	public static function attribution(array $post): array {
		$tags = [];
		foreach (['source','medium','campaign','content','term'] as $key) {
			$value = $post['utm_' . $key] ?? '';
			if (is_string($value) && preg_match('/^[\pL\pN _.-]{1,80}$/uD', $value) && !preg_match('/\d{7}/', $value)) {
				$tags[$key] = trim($value);
			}
		}
		return $tags;
	}

	public static function endpoint(int $store): string {
		return (string)getenv('OCN_QO_CRM_URL_' . $store, true);
	}

	public static function created(object $db, int $store, int $order, array $flow, array $post): void {
		$t = DB_PREFIX . 'ocn_quick_order';
		$tags = $flow['utm'] && ($post['analytics'] ?? '') === '1' ? self::attribution($post) : [];
		$utm = $tags ? $db->escape(json_encode($tags, JSON_UNESCAPED_UNICODE)) : '';
		$db->query("INSERT INTO {$t}_flow SET store_id=$store,order_id=$order,created=UTC_TIMESTAMP(),utm='$utm'
			ON DUPLICATE KEY UPDATE order_id=order_id");
		if ($flow['crm']) {
			$target = hash('sha256', self::endpoint($store) . ':' . $flow['contacts']);
			$db->query("INSERT INTO {$t}_job SET store_id=$store,order_id=$order,kind='created',channel='crm',
				target='$target',available=UTC_TIMESTAMP(),updated=UTC_TIMESTAMP() ON DUPLICATE KEY UPDATE id=id");
		}
		if ($flow['assign']) {
			$ids = array_values(array_intersect($flow['pool'], array_keys(self::managers($db))));
			if (!$ids) return;
			$owner = $ids[($order - 1) % count($ids)];
			$db->query("INSERT INTO {$t}_call SET store_id=$store,order_id=$order,manager_id=$owner,outcome='open',note='',revision=1
				ON DUPLICATE KEY UPDATE order_id=order_id");
		}
	}
}
