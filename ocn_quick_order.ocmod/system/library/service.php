<?php
namespace Opencart\System\Library\Extension\OcnQuickOrder;

final class Service {
	public static function pending(object $db,int $store,int $order,int $status,?int $customer = null): array {
		if ($status<1 || $order<1) throw new \DomainException();
		$t = DB_PREFIX . 'ocn_quick_order';
		$o = DB_PREFIX . 'order';
		$row = $db->query("SELECT o.customer_id,c.revision,c.outcome FROM `$o` o
			JOIN {$t}_flow f USING(store_id,order_id) LEFT JOIN {$t}_call c USING(store_id,order_id)
			WHERE o.store_id=$store AND o.order_id=$order AND o.order_status_id=$status AND o.invoice_no=0
			AND NOT EXISTS(SELECT 1 FROM {$t}_handoff h WHERE h.store_id=o.store_id AND h.order_id=o.order_id) FOR UPDATE")->row;
		if (!$row || ($customer !== null && (int)$row['customer_id'] !== $customer)
			|| in_array($row['outcome'],['done','declined'],true)) throw new \DomainException();
		return $row;
	}

	/** Caller owns the transaction and has locked the order with pending(). */
	public static function change(object $db,int $store,int $order,int $revision,string $outcome,?int $due = null): void {
		if (!in_array($outcome,['done','declined','later','missed','open'],true) || ($outcome==='later') !== ($due!==null)) throw new \DomainException();
		$t = DB_PREFIX . 'ocn_quick_order_call';
		$key = "store_id=$store AND order_id=$order";
		$date = $due === null ? 'NULL' : "'" . gmdate('Y-m-d H:i:s',$due) . "'";
		$values = "outcome='$outcome',due_utc=$date";
		if ($revision) $db->query("UPDATE $t SET $values,revision=revision+1 WHERE $key AND revision=$revision");
		else $db->query("INSERT INTO $t SET store_id=$store,order_id=$order,manager_id=0,note='',revision=1,$values");
		if ($db->countAffected() !== 1) throw new \DomainException();
	}

	public static function authorized(int $store,array $server): bool {
		$key = (string)getenv('OCN_QO_API_TOKEN_'.$store,true);
		return ($server['REQUEST_METHOD'] ?? '')==='POST'
			&& in_array($server['HTTPS'] ?? '',['on','1',1],true)
			&& preg_match('/^[a-zA-Z0-9._=-]{32,512}$/D',$key)
			&& hash_equals('Bearer '.$key,$server['HTTP_AUTHORIZATION'] ?? '');
	}

	public static function exchange(object $db,int $store,int $status,array $post): array {
		$t = DB_PREFIX . 'ocn_quick_order';
		$o = DB_PREFIX . 'order';
		foreach (['after','order_id','revision'] as $field) {
			if (isset($post[$field]) && (!is_string($post[$field]) || !preg_match('/^\d{1,10}$/D',$post[$field]))) throw new \InvalidArgumentException();
		}
		if (($post['action'] ?? '')==='list') {
			$after = (int)($post['after'] ?? 0);
			return ['orders'=>$db->query("SELECT o.order_id,o.order_status_id,COALESCE(c.revision,0) revision,
				COALESCE(c.outcome,'open') outcome,c.due_utc,h.checkout_id FROM {$t}_flow f
				JOIN `$o` o USING(store_id,order_id) LEFT JOIN {$t}_call c USING(store_id,order_id)
				LEFT JOIN {$t}_handoff h USING(store_id,order_id)
				WHERE f.store_id=$store AND f.order_id>$after ORDER BY f.order_id LIMIT 50")->rows];
		}
		if (($post['action'] ?? '')!=='update' || !isset($post['order_id'],$post['revision'])
			|| !in_array($post['outcome'] ?? '',['done','declined','missed'],true)) throw new \InvalidArgumentException();
		$order = (int)$post['order_id'];
		$revision = (int)$post['revision'];
		$db->query('START TRANSACTION');
		try {
			$current = self::pending($db,$store,$order,$status);
			if ((int)$current['revision']!==$revision) throw new \DomainException();
			self::change($db,$store,$order,$revision,$post['outcome']);
			$revision++;
			$db->query("UPDATE {$t}_flow SET first_action=COALESCE(first_action,UTC_TIMESTAMP()) WHERE store_id=$store AND order_id=$order");
			$db->query("INSERT INTO {$t}_job SET store_id=$store,order_id=$order,channel='crm',kind='inbound',
				revision=$revision,attempts=1,state='accepted',code=200,available=UTC_TIMESTAMP(),updated=UTC_TIMESTAMP()");
			Workflow::record($db,$store,$order,0,'synced');
			$db->query('COMMIT');
			return ['revision'=>$revision];
		} catch (\Throwable $e) {
			$db->query('ROLLBACK');
			throw $e;
		}
	}

	public static function slots(array $settings,\DateTimeImmutable $now): array {
		require_once __DIR__ . '/schedule.php';
		$schedule = Schedule::read($settings);
		$slots = [];
		if (!$schedule) return [];
		foreach (Schedule::slots($schedule,$now) as $day=>$windows) {
			foreach ($windows as $window) {
				$date = \DateTimeImmutable::createFromFormat('!d.m.Y H:i',$day.' '.substr($window,0,5),$now->getTimezone());
				if ($date && $date>$now) $slots[$date->getTimestamp()] = $day.' '.$window;
			}
		}
		return $slots;
	}

	public static function close(object $db,object $config,object $orders,int $store,int $order,int $revision,bool $checkout): void {
		$void = (int)$config->get('config_void_status_id');
		$paid = array_merge((array)$config->get('config_processing_status'),(array)$config->get('config_complete_status'));
		$o = DB_PREFIX . 'order';
		$t = DB_PREFIX . 'ocn_quick_order';
		$current = (int)$db->query("SELECT order_status_id FROM `$o` WHERE store_id=$store AND order_id=$order")->row['order_status_id'];
		if (!$void || !$current || $void===$current || in_array($void,$paid) || in_array($current,$paid)) throw new \DomainException();
		self::change($db,$store,$order,$revision,$checkout?'done':'declined');
		if ($checkout) $db->query("INSERT INTO {$t}_handoff SET store_id=$store,order_id=$order,created=UTC_TIMESTAMP()");
		$orders->addHistory($order,$void,'',false);
		if ((int)$db->query("SELECT order_status_id FROM `$o` WHERE store_id=$store AND order_id=$order")->row['order_status_id']!==$void) throw new \DomainException();
		$db->query("DELETE FROM {$t}_link WHERE store_id=$store AND order_id=$order");
	}
}
