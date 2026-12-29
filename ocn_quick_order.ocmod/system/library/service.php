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
