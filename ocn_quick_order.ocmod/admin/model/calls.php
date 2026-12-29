<?php
namespace Opencart\Admin\Model\Extension\OcnQuickOrder;

class Calls extends \Opencart\System\Engine\Model {
	private function number(mixed $value): int {
		if (!is_string($value) || !preg_match('/^(0|[1-9]\d{0,9})$/D', $value) || (int)$value > 4294967295) {
			throw new \InvalidArgumentException();
		}
		return (int)$value;
	}

	public function agenda(int $store, array $post, \DateTimeZone $zone): array {
		$table = DB_PREFIX . 'ocn_quick_order_call';
		$orders = DB_PREFIX . 'order';
		$marks = DB_PREFIX . 'ocn_quick_order';
		$journal = $marks . '_journal';
		$users = DB_PREFIX . 'user';
		$managers = [];
		foreach ($this->db->query("SELECT u.user_id,u.username,g.permission FROM $users u JOIN {$users}_group g USING(user_group_id)
			WHERE u.status=1 ORDER BY u.username")->rows as $user) {
			$p = json_decode($user['permission'], true);
			$route = 'extension/ocn_quick_order/module/quick_order';
			if (in_array('sale/order', $p['access'] ?? [], true) && in_array($route, $p['access'] ?? [], true)
				&& in_array($route, $p['modify'] ?? [], true)) $managers[(int)$user['user_id']] = $user['username'];
		}
		$order = $this->number($post['order'] ?? '0');
		$utc = new \DateTimeZone('UTC');
		$current = null;
		if ($order) {
			$key = "store_id=$store AND order_id=$order";
			if (!$this->db->query("SELECT order_id FROM `$orders` WHERE $key AND (
				EXISTS(SELECT 1 FROM $table WHERE $key) OR EXISTS(SELECT 1 FROM $journal WHERE $key AND result='created')
				OR EXISTS(SELECT 1 FROM $marks WHERE $key))")->num_rows) throw new \InvalidArgumentException();
			if (isset($post['save'])) {
				$manager = $this->number($post['manager'] ?? '');
				$revision = $this->number($post['revision'] ?? '');
				$note = $post['note'] ?? null;
				$outcome = $post['outcome'] ?? '';
				$due = $post['due'] ?? '';
				if (($manager && !isset($managers[$manager])) || !is_string($note) || !is_string($due)
					|| !in_array($outcome, ['open','missed','later','done','declined'], true)) throw new \InvalidArgumentException();
				$note = trim(html_entity_decode($note, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
				if (mb_strlen($note) > 1000 || str_contains($note, "\0")) throw new \InvalidArgumentException();
				if (in_array($outcome, ['done','declined'], true)) $due = '';
				if ($outcome === 'later' && !$due) throw new \InvalidArgumentException();
				$date = 'NULL';
				if ($due !== '') {
					$time = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $due, $zone);
					if (!$time || $time->format('Y-m-d\TH:i') !== $due || $due < '1001' || $due >= '9999') throw new \InvalidArgumentException();
					$date = "'" . $time->setTimezone($utc)->format('Y-m-d H:i:s') . "'";
				}
				$values = "manager_id=$manager, outcome='$outcome', note='" . $this->db->escape($note) . "', due_utc=$date";
				if (!$revision) {
					$this->db->query("INSERT INTO $table SET store_id=$store,order_id=$order,$values,revision=1 ON DUPLICATE KEY UPDATE revision=revision");
				} else {
					$this->db->query("UPDATE $table SET $values,revision=revision+1 WHERE $key AND revision=$revision");
				}
				if ($this->db->countAffected() !== 1) throw new \InvalidArgumentException();
			}
			$current = $this->db->query("SELECT * FROM $table WHERE $key")->row;
			if (!empty($current['due_utc'])) $current['due'] = (new \DateTimeImmutable($current['due_utc'], $utc))->setTimezone($zone)->format('Y-m-d\TH:i');
		}
		$page = max(1, min(1000000, $this->number($post['page'] ?? '1')));
		$offset = ($page - 1) * 20;
		$rows = $this->db->query("SELECT c.order_id,c.manager_id,c.outcome,c.due_utc FROM $table c JOIN `$orders` o
			ON o.store_id=c.store_id AND o.order_id=c.order_id WHERE c.store_id=$store
			ORDER BY c.due_utc IS NULL,c.due_utc,c.order_id DESC LIMIT $offset,21")->rows;
		$overdue = (int)$this->db->query("SELECT COUNT(*) AS total FROM $table c JOIN `$orders` o
			ON o.store_id=c.store_id AND o.order_id=c.order_id WHERE c.store_id=$store AND c.due_utc < UTC_TIMESTAMP()")->row['total'];
		$more = count($rows) > 20;
		if ($more) array_pop($rows);
		foreach ($rows as &$row) {
			if ($row['due_utc']) {
				$time = new \DateTimeImmutable($row['due_utc'], $utc);
				$row['late'] = $time->getTimestamp() < time();
				$row['when'] = $time->setTimezone($zone)->format('Y-m-d H:i');
			}
		}
		return ['zone' => $zone->getName()] + compact('overdue','managers','rows','current','more','page');
	}
}
