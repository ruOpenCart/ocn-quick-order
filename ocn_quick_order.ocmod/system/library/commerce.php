<?php
namespace Opencart\System\Library\Extension\OcnQuickOrder;

final class Commerce {
	private string $t;
	public function __construct(private object $db,private int $store) {
		$this->t = DB_PREFIX.'ocn_quick_order';
	}

	public static function install(object $db): void {
		$t = DB_PREFIX.'ocn_quick_order';
		$db->query("CREATE TABLE IF NOT EXISTS {$t}_client (
			store_id INT UNSIGNED NOT NULL,person BIGINT NOT NULL,revision INT UNSIGNED NOT NULL,
			tags VARCHAR(255) NOT NULL,memo VARCHAR(1000) NOT NULL,updated DATETIME NOT NULL,
			PRIMARY KEY(store_id,person),KEY cleanup(store_id,updated)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		$db->query("CREATE TABLE IF NOT EXISTS {$t}_hold (
			store_id INT UNSIGNED NOT NULL,order_id INT UNSIGNED NOT NULL,variant TINYINT NOT NULL,
			item INT UNSIGNED NOT NULL,qty INT UNSIGNED NOT NULL,expires DATETIME NOT NULL,
			PRIMARY KEY(store_id,order_id,variant,item),KEY expiry(store_id,expires)
		) ENGINE=InnoDB");
		$db->query("CREATE TABLE IF NOT EXISTS {$t}_wait (
			store_id INT UNSIGNED NOT NULL,customer_id INT UNSIGNED NOT NULL,product_id INT UNSIGNED NOT NULL,
			recipient CHAR(64) NOT NULL,created DATETIME NOT NULL,state VARCHAR(12) NOT NULL,
			PRIMARY KEY(store_id,customer_id,product_id),KEY due(store_id,state,created)
		) ENGINE=InnoDB");
	}

	// Part of the order transaction, in a fixed lock order across stores.
	// OpenCart wraps the connection. A savepoint survives only inside a
	// transaction. Never start or commit a caller's transaction to probe it.
	private function inTransaction(): bool {
		$name = 'ocn_qo_' . bin2hex(random_bytes(8));
		$this->db->query("SAVEPOINT $name");
		try {
			$this->db->query("RELEASE SAVEPOINT $name");
			return true;
		} catch (\Throwable $e) {
			// ER_SP_DOES_NOT_EXIST. Propagate permission and connection errors.
			if ((int)$e->getCode() === 1305 || str_contains($e->getMessage(), 'Error No: 1305<')) return false;
			throw $e;
		}
	}

	public function reserve(int $order,array $lines): void {
		if (!$this->inTransaction()) throw new \LogicException('Stock requires an order transaction');
		$items = [[],[]];
		foreach ($lines as $line) {
			$ids = [[$line['product_id'],$line['master_id'] ?? 0],array_column($line['option'],'product_option_value_id')];
			foreach ($ids as $variant=>$list) foreach (array_filter($list) as $id) {
				$id = (int)$id;
				$items[$variant][$id] = ($items[$variant][$id] ?? 0)+(int)$line['quantity'];
			}
		}
		foreach ($items as $variant=>$amounts) {
			$table = $variant ? 'product_option_value' : 'product';
			ksort($amounts,SORT_NUMERIC);
			foreach ($amounts as $id=>$qty) {
				$where = DB_PREFIX."$table WHERE {$table}_id=$id";
				$row = $this->db->query("SELECT subtract FROM $where FOR UPDATE")->row;
				if (!$row || $qty<1) throw new \DomainException('changed');
				if (!$row['subtract']) continue;
				$this->db->query('UPDATE '.DB_PREFIX."$table SET quantity=quantity-$qty WHERE {$table}_id=$id AND quantity>=$qty");
				if (!$this->db->countAffected()) throw new \DomainException('quantity');
				$this->db->query("INSERT INTO {$this->t}_hold VALUES($this->store,$order,$variant,$id,$qty,UTC_TIMESTAMP()+INTERVAL 30 MINUTE)");
			}
		}
	}

	public function release(int $order,bool $own=true): void {
		$db = $this->db;
		$where = "store_id=$this->store AND order_id=$order";
		if ($own) {
			if (!$db->query("SELECT 1 FROM {$this->t}_hold WHERE $where LIMIT 1")->num_rows) return;
			// Do not commit a caller's transaction from a nested order-history listener.
			$own = !$this->inTransaction();
		}
		if ($own) $db->query('START TRANSACTION');
		try {
			foreach ($db->query("SELECT * FROM {$this->t}_hold WHERE $where ORDER BY variant,item FOR UPDATE")->rows as $row) {
				$table = $row['variant'] ? 'product_option_value' : 'product';
				$db->query('UPDATE '.DB_PREFIX."$table SET quantity=quantity+{$row['qty']} WHERE {$table}_id={$row['item']}");
				if (!$db->countAffected()) throw new \RuntimeException('Missing reserved item');
			}
			$db->query("DELETE FROM {$this->t}_hold WHERE $where");
			if ($own) $db->query('COMMIT');
		} catch (\Throwable $e) {
			if ($own) $db->query('ROLLBACK');
			throw $e;
		}
	}

	public static function drain(object $db,?int $store=null): void {
		$t = DB_PREFIX.'ocn_quick_order_hold';
		if (!$db->query("SHOW TABLES LIKE '$t'")->num_rows) return;
		$where = $store===null ? '' : " WHERE store_id=$store";
		foreach ($db->query("SELECT DISTINCT store_id,order_id FROM $t$where")->rows as $row) {
			(new self($db,(int)$row['store_id']))->release((int)$row['order_id']);
		}
	}

	public function client(int $order,array $completed,array $post): array {
		$db = $this->db;
		$o = DB_PREFIX.'order';
		$t = $this->t.'_client';
		$store = $this->store;
		$identity = $db->query("SELECT customer_id,telephone FROM `$o` WHERE store_id=$store AND order_id=$order")->row;
		if (!$identity) throw new \DomainException();
		$customer = (int)$identity['customer_id'];
		$person = $customer ?: -$order;
		$key = "store_id=$store AND person=$person";
		$filter = $customer ? "customer_id=$customer" : "order_id=$order";
		if (isset($post['memo'])) {
			$memo = trim($post['memo']);
			$tags = implode(', ',array_unique(array_filter(array_map('trim',explode(',',$post['tags'])),'strlen')));
			if (mb_strlen($memo)>1000 || mb_strlen($tags)>255 || preg_match('/[\x00<>]/',$memo.$tags)
				|| !ctype_digit($post['client_rev'] ?? '') || (string)$person!==($post['person'] ?? '')) throw new \DomainException();
			$rev = (int)$post['client_rev'];
			$set = "memo='".$db->escape($memo)."',tags='".$db->escape($tags)."',updated=UTC_TIMESTAMP()";
			if ($rev) $db->query("UPDATE $t SET $set,revision=revision+1 WHERE $key AND revision=$rev AND updated>UTC_TIMESTAMP()-INTERVAL 90 DAY");
			else {
				$db->query("DELETE FROM $t WHERE $key AND updated<=UTC_TIMESTAMP()-INTERVAL 90 DAY");
				$db->query("INSERT INTO $t SET store_id=$store,person=$person,revision=1,$set");
			}
			if ($db->countAffected()!==1) throw new \DomainException();
		}
		$card = $db->query("SELECT memo,tags,revision FROM $t WHERE $key AND updated>UTC_TIMESTAMP()-INTERVAL 90 DAY")->row;
		$paid = implode(',',array_filter(array_map('intval',$completed))) ?: '-1';
		$where = "FROM `$o` o WHERE store_id=$store AND $filter AND order_status_id>0 AND NOT EXISTS
			(SELECT 1 FROM {$this->t}_handoff h WHERE h.store_id=o.store_id AND h.order_id=o.order_id)";
		$count = (int)$db->query("SELECT COUNT(*) AS n $where AND order_status_id IN ($paid)")->row['n'];
		$history = $db->query("SELECT order_id,date_added,ROUND(total*currency_value,4) AS amount,currency_code $where ORDER BY order_id DESC LIMIT 50")->rows;
		$digits = preg_replace('/\D/','',$identity['telephone'] ?? '');
		$matches = strlen($digits)<7 ? [] : array_column($db->query("SELECT order_id FROM `$o` WHERE store_id=$store AND order_id<>$order
			AND (customer_id<>$customer OR customer_id=0) AND REGEXP_REPLACE(telephone,'[^0-9]','')='$digits' ORDER BY order_id DESC LIMIT 10")->rows,'order_id');
		return $card + compact('person','count','history','matches');
	}

	public function expire(int $status): void {
		$this->db->query("DELETE FROM {$this->t}_wait WHERE store_id=$this->store AND created<=UTC_TIMESTAMP()-INTERVAL 30 DAY");
		$this->db->query("DELETE FROM {$this->t}_client WHERE store_id=$this->store AND updated<=UTC_TIMESTAMP()-INTERVAL 90 DAY");
		$o = DB_PREFIX.'order';
		foreach ($this->db->query("SELECT DISTINCT h.order_id FROM {$this->t}_hold h LEFT JOIN `$o` o USING(store_id,order_id)
			WHERE h.store_id=$this->store AND (h.expires<=UTC_TIMESTAMP() OR o.order_id IS NULL OR o.order_status_id<>$status) LIMIT 100")->rows as $row) {
			$this->release((int)$row['order_id']);
		}
	}

	public function watch(int $customer,int $product,string $email,bool $allow): void {
		$t = $this->t.'_wait';
		if (!$customer || !$product) throw new \DomainException();
		if (!$allow) {
			$this->db->query("DELETE FROM $t WHERE store_id=$this->store AND customer_id=$customer AND product_id=$product");
			return;
		}
		if (!filter_var($email,FILTER_VALIDATE_EMAIL)) throw new \DomainException();
		$hash = hash('sha256',$email);
		$this->db->query("INSERT INTO $t VALUES($this->store,$customer,$product,'$hash',UTC_TIMESTAMP(),'waiting')
			ON DUPLICATE KEY UPDATE recipient='$hash',created=UTC_TIMESTAMP(),state='waiting'");
	}

	public function notify(callable $send): void {
		$p = DB_PREFIX;
		$t = $this->t.'_wait';
		$from = "$t w JOIN {$p}customer c USING(customer_id) JOIN {$p}product p USING(product_id)
			JOIN {$p}product_to_store s ON s.product_id=p.product_id AND s.store_id=w.store_id";
		$ready = "w.store_id=$this->store AND w.state='waiting' AND w.created>UTC_TIMESTAMP()-INTERVAL 30 DAY AND c.status=1 AND w.recipient=SHA2(c.email,256)
			AND p.status=1 AND p.date_available<=NOW() AND p.quantity>=GREATEST(p.minimum,1)
			AND NOT EXISTS(SELECT 1 FROM {$p}product_option a WHERE a.product_id=p.product_id AND a.required=1
			AND EXISTS(SELECT 1 FROM {$p}product_option_value v WHERE v.product_option_id=a.product_option_id)
			AND NOT EXISTS(SELECT 1 FROM {$p}product_option_value v WHERE v.product_option_id=a.product_option_id AND (v.subtract=0 OR v.quantity>=GREATEST(p.minimum,1))))";
		foreach ($this->db->query("SELECT w.customer_id,w.product_id,c.email FROM $from WHERE $ready LIMIT 50")->rows as $row) {
			$id = (int)$row['product_id'];
			$key = "w.customer_id={$row['customer_id']} AND w.product_id=$id";
			$this->db->query("UPDATE $from SET w.state='claimed' WHERE $ready AND $key AND c.email='".$this->db->escape($row['email'])."'");
			if (!$this->db->countAffected()) continue;
			$state = $send($id,$row['email']) ? 'sent' : 'failed';
			$this->db->query("UPDATE $t w SET state='$state' WHERE w.store_id=$this->store AND $key AND state='claimed'");
		}
	}
}
