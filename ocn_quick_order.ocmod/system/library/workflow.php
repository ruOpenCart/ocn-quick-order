<?php
namespace Opencart\System\Library\Extension\OcnQuickOrder;

require_once __DIR__ . '/commerce.php';
require_once __DIR__ . '/sales.php';
require_once __DIR__ . '/service.php';
require_once __DIR__ . '/outreach.php';

final class Workflow {
	public const KEY = 'module_quick_order_flow';
	public const RULES = 'module_quick_order_rules';
	public const EXTENDED = ['balanced'=>0,'initial'=>0,'repeat'=>0,'steps'=>0,'cart'=>0];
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

	public static function rules(mixed $values): array {
		if (!is_array($values) || array_diff_key($values,self::EXTENDED)) throw new \InvalidArgumentException();
		$rules = $values + self::EXTENDED;
		foreach ($rules as $key => $value) {
			$max = in_array($key,['initial','repeat'],true) ? 10080 : 1;
			if ((!is_string($value) && !is_int($value)) || !ctype_digit((string)$value) || (int)$value > $max) throw new \InvalidArgumentException();
			$rules[$key] = (int)$value;
		}
		return $rules;
	}

	public static function read(array $settings): array {
		try {
			$sales = Sales::settings($settings[Sales::KEY] ?? []);
		} catch (\InvalidArgumentException) {
			$sales = Sales::settings([]);
		}
		try {
			return ['sales'=>$sales] + self::settings($settings[self::KEY] ?? []) + self::rules($settings[self::RULES] ?? []);
		} catch (\InvalidArgumentException) {
			return ['sales'=>Sales::settings([])] + self::DEFAULTS + self::EXTENDED;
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
		Outreach::install($db);
		Commerce::install($db);
		$db->query("CREATE TABLE IF NOT EXISTS {$t}_edit (
			activity_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,store_id INT UNSIGNED NOT NULL,order_id INT UNSIGNED NOT NULL,
			previous MEDIUMTEXT NOT NULL, updated MEDIUMTEXT NOT NULL, KEY by_order(store_id,order_id)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		$db->query("CREATE TABLE IF NOT EXISTS {$t}_handoff (
			store_id INT UNSIGNED NOT NULL,order_id INT UNSIGNED NOT NULL,checkout_id INT UNSIGNED NULL,
			created DATETIME NOT NULL,PRIMARY KEY(store_id,order_id),UNIQUE KEY destination(store_id,checkout_id)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		$db->query("CREATE TABLE IF NOT EXISTS {$t}_link (
			store_id INT UNSIGNED NOT NULL,order_id INT UNSIGNED NOT NULL,purpose VARCHAR(8) NOT NULL,
			digest CHAR(64) NOT NULL,expires DATETIME NOT NULL,PRIMARY KEY(store_id,order_id,purpose),UNIQUE KEY token(digest),KEY expiry(expires)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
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
		if (!in_array($action, ['edited','preferences','queued','stopped','accepted','failed','unknown','owner','open','done','declined','later','missed','urgent','normal','tel','sip','transfer','wa','tg','confirmed','reorder','invite','price','delivery','changed','other','checkout','cancelled','rescheduled','synced','crm_sync','converted','escalate','follow'], true)) {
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

	public static function created(object $db, int $store, int $order, array $flow, array $post, ?\DateTimeZone $zone = null): void {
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
		$now = new \DateTimeImmutable('now',$zone);
		if (isset($flow['sales'])) Sales::apply($db,$store,$order,$flow['sales'],'created',$now);
		$minutes = (int)($flow['initial'] ?? 0);
		if (!$flow['assign'] && !$minutes) return;
		$ids = $flow['assign'] ? array_values(array_intersect($flow['pool'], array_keys(self::managers($db)))) : [];
		if (isset($flow['sales'])) $ids = Sales::available($flow['sales'],$ids,$now);
		if (!$ids && !$minutes && empty($flow['sales']['shifts'])) return;
		$lock = hash('sha256',DB_DATABASE . ":$t:owners:$store");
		$balance = !empty($flow['balanced']) && count($ids) > 1;
		if ($balance && !$db->query("SELECT GET_LOCK('$lock',3) AS acquired")->row['acquired']) throw new \RuntimeException();
		try {
			$owner = $ids ? $ids[($order - 1) % count($ids)] : 0;
			if ($balance) {
				$counts = array_fill_keys($ids,0);
				$users = implode(',',$ids);
				$orders = DB_PREFIX . 'order';
				foreach ($db->query("SELECT c.manager_id,COUNT(*) AS active FROM {$t}_call c
					JOIN `$orders` o USING(store_id,order_id) WHERE c.store_id=$store AND c.manager_id IN ($users)
					AND c.outcome NOT IN ('done','declined') GROUP BY c.manager_id")->rows as $row) {
					$counts[(int)$row['manager_id']] = (int)$row['active'];
				}
				$owner = array_search(min($counts),$counts,true);
			}
			$due = $minutes ? "UTC_TIMESTAMP()+INTERVAL $minutes MINUTE" : 'NULL';
			$db->query("INSERT INTO {$t}_call SET store_id=$store,order_id=$order,manager_id=$owner,outcome='open',due_utc=$due,note='',revision=1
				ON DUPLICATE KEY UPDATE order_id=order_id");
		} finally {
			if ($balance) $db->query("SELECT RELEASE_LOCK('$lock')");
		}
	}
}
