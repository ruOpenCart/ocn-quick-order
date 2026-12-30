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

	/** Reuse the existing expiring link table. Neither purpose is a redeemable customer ticket. */
	public static function begin(object $db,int $store,int $order): string {
		$table = DB_PREFIX . 'ocn_quick_order_link';
		$attempt = bin2hex(random_bytes(32));
		$db->query("DELETE FROM $table WHERE store_id=$store AND order_id=$order AND purpose IN ('attempt','draft')");
		$db->query("INSERT INTO $table SET store_id=$store,order_id=$order,purpose='attempt',digest='$attempt',expires=UTC_TIMESTAMP()+INTERVAL 1 HOUR");
		return $attempt;
	}

	public static function draft(int $store,int $order): string {
		return hash('sha256',"qo-draft:$store:$order");
	}

	/** Compare the multiset of lines including selected option IDs. Prices may have changed. */
	private static function lines(object $db,int $order): array {
		$p = DB_PREFIX;
		$lines = [];
		$rows = $db->query("SELECT p.order_product_id,p.product_id,p.quantity,v.product_option_id,v.product_option_value_id
			FROM {$p}order_product p LEFT JOIN {$p}order_option v ON v.order_product_id=p.order_product_id AND v.order_id=p.order_id
			WHERE p.order_id=$order ORDER BY p.order_product_id,v.product_option_id,v.product_option_value_id")->rows;
		foreach ($rows as $row) {
			$id = (int)$row['order_product_id'];
			$lines[$id] ??= $row['product_id'].':'.$row['quantity'];
			if ($row['product_option_id']!==null) $lines[$id] .= '/'.$row['product_option_id'].':'.$row['product_option_value_id'];
		}
		sort($lines,SORT_STRING);
		return $lines;
	}

	public static function complete(object $db,object $config,object $orders,int $store,int $dest,int $callback): bool {
		$t = DB_PREFIX . 'ocn_quick_order';
		$o = DB_PREFIX . 'order';
		$digest = self::draft($store,$dest);
		$where = "store_id=$store AND purpose='draft' AND digest='$digest' AND expires>UTC_TIMESTAMP()";
		// Ordinary history writes (including the nested void) must not start a transaction.
		if (!$db->query("SELECT order_id FROM {$t}_link WHERE $where")->num_rows) return false;
		$db->query('START TRANSACTION');
		try {
			$source = (int)($db->query("SELECT order_id FROM {$t}_link WHERE $where FOR UPDATE")->row['order_id'] ?? 0);
			$row = self::pending($db,$store,$source,$callback);
			$target = $db->query("SELECT customer_id,order_status_id FROM `$o` WHERE store_id=$store AND order_id=$dest FOR UPDATE")->row;
			$accepted = array_merge([(int)$config->get('config_order_status_id'),(int)$config->get('payment_cod_order_status_id')],
				(array)$config->get('config_processing_status'),(array)$config->get('config_complete_status'));
			if (!$target || !in_array((int)$target['order_status_id'],$accepted) || $source===$dest || !(int)$target['order_status_id'] || (int)$target['order_status_id']===(int)$config->get('config_void_status_id')
				|| ($row['customer_id'] && (int)$row['customer_id']!==(int)$target['customer_id'])
				|| !($lines=self::lines($db,$source)) || $lines!==self::lines($db,$dest)) throw new \DomainException();
			self::close($db,$config,$orders,$store,$source,(int)$row['revision'],$dest);
			Workflow::record($db,$store,$source,0,'converted');
			$db->query('COMMIT');
			return true;
		} catch (\DomainException) {
			$db->query('ROLLBACK');
			return false;
		} catch (\Throwable $error) {
			$db->query('ROLLBACK');
			throw $error;
		}
	}

	public static function close(object $db,object $config,object $orders,int $store,int $order,int $revision,int $checkout = 0): void {
		$void = (int)$config->get('config_void_status_id');
		$paid = array_merge((array)$config->get('config_processing_status'),(array)$config->get('config_complete_status'));
		$o = DB_PREFIX . 'order';
		$t = DB_PREFIX . 'ocn_quick_order';
		$current = (int)$db->query("SELECT order_status_id FROM `$o` WHERE store_id=$store AND order_id=$order")->row['order_status_id'];
		if (!$void || !$current || $void===$current || in_array($void,$paid) || in_array($current,$paid)) throw new \DomainException();
		self::change($db,$store,$order,$revision,$checkout?'done':'declined');
		if ($checkout) $db->query("INSERT INTO {$t}_handoff SET store_id=$store,order_id=$order,checkout_id=$checkout,created=UTC_TIMESTAMP()");
		$orders->addHistory($order,$void,'',false);
		if ((int)$db->query("SELECT order_status_id FROM `$o` WHERE store_id=$store AND order_id=$order")->row['order_status_id']!==$void) throw new \DomainException();
		$db->query("DELETE FROM {$t}_link WHERE store_id=$store AND order_id=$order");
	}
}
