<?php
namespace Opencart\System\Library\Extension\OcnQuickOrder;

final class Outreach {
	private string $t;
	public function __construct(private object $db, private int $store) {
		$this->t = DB_PREFIX . 'ocn_quick_order';
	}

	public static function install(object $db): void {
		$t = DB_PREFIX . 'ocn_quick_order';
		$db->query("CREATE TABLE IF NOT EXISTS {$t}_permission (
			store_id INT UNSIGNED NOT NULL, customer_id INT UNSIGNED NOT NULL, recipient CHAR(64) NOT NULL,
			service_mail TINYINT NOT NULL, marketing TINYINT NOT NULL, updated DATETIME NOT NULL, last_sent DATETIME NULL,
			PRIMARY KEY(store_id,customer_id)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		$db->query("CREATE TABLE IF NOT EXISTS {$t}_dispatch (
			id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,store_id INT UNSIGNED NOT NULL, order_id INT UNSIGNED NOT NULL,
			customer_id INT UNSIGNED NOT NULL, actor INT UNSIGNED NOT NULL,kind VARCHAR(12) NOT NULL,
			slot TINYINT NOT NULL, fingerprint CHAR(64) NOT NULL, dedupe CHAR(64) NOT NULL,
			state VARCHAR(12) NOT NULL, available DATETIME NOT NULL, updated DATETIME NOT NULL,
			UNIQUE KEY once_only(store_id,order_id,dedupe), KEY due(store_id,state,available),KEY recipient(store_id,customer_id,state)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
	}

	// Only registered customers control their own address. Never use the address typed by a guest.
	private function recipient(int $customer): string {
		$p = DB_PREFIX;
		$email = trim($this->db->query("SELECT email FROM {$p}customer WHERE customer_id=$customer AND status=1")->row['email'] ?? '');
		return filter_var($email,FILTER_VALIDATE_EMAIL) ? $email : '';
	}

	public function permissions(int $customer): array {
		$row = $this->db->query("SELECT * FROM {$this->t}_permission WHERE store_id=$this->store AND customer_id=$customer")->row;
		if (!$row || !hash_equals($row['recipient'],hash('sha256',$this->recipient($customer)))) return [];
		return $row;
	}

	public function consent(int $customer,int $order,bool $service,bool $marketing): void {
		$p = DB_PREFIX;
		$t = $this->t;
		$key = "store_id=$this->store AND customer_id=$customer";
		if (!$customer || !$this->db->query("SELECT 1 FROM `{$p}order` JOIN {$t}_flow USING(store_id,order_id) WHERE $key AND order_id=$order FOR UPDATE")->num_rows) throw new \DomainException();
		$email = $this->recipient($customer);
		if (!$email && ($service || $marketing)) throw new \DomainException();
		$digest = hash('sha256',$email);
		$this->db->query("INSERT INTO {$t}_permission SET store_id=$this->store,customer_id=$customer,recipient='$digest',service_mail=".(int)$service.",marketing=".(int)$marketing.",updated=UTC_TIMESTAMP()
			ON DUPLICATE KEY UPDATE recipient=VALUES(recipient),service_mail=VALUES(service_mail),marketing=VALUES(marketing),updated=VALUES(updated)");
		$this->db->query("UPDATE {$t}_dispatch SET state='stopped',updated=UTC_TIMESTAMP() WHERE $key AND state='queued'
			AND IF(kind='offer',".(int)$marketing.",".(int)$service.")=0");
		Workflow::record($this->db,$this->store,$order,0,'preferences');
	}

	public function history(int $order): array {
		return $this->db->query("SELECT id,kind,slot,state,available,updated FROM {$this->t}_dispatch
			WHERE store_id=$this->store AND order_id=$order ORDER BY id DESC LIMIT 30")->rows;
	}

	public function stop(int $order,int $actor,int $id=0): void {
		$filter = '';
		if ($id) {
			$job = $this->db->query("SELECT kind FROM {$this->t}_dispatch WHERE store_id=$this->store AND order_id=$order AND id=$id AND state='queued'")->row;
			$filter = ($job['kind'] ?? '')==='step' ? " AND kind='step'" : " AND id=$id";
		}
		$this->db->query("UPDATE {$this->t}_dispatch SET state='stopped',updated=UTC_TIMESTAMP()
			WHERE store_id=$this->store AND order_id=$order AND state='queued'$filter");
		if ($this->db->countAffected()) Workflow::record($this->db,$this->store,$order,$actor,'stopped');
	}

	private function target(int $order,string $kind,array $sales): array {
		$t = $this->t;
		$p = DB_PREFIX;
		$enabled = match($kind) {
			'payment' => !empty($sales['payment']),
			'note' => !empty($sales['mailbox']),
			'step' => !empty($sales['chains']) && !empty($sales['automation']),
			'remind' => !empty($sales['retention']) && (!empty($sales['checkout']) || !empty($sales['payment'])),
			'offer' => !empty($sales['retention']) && !empty($sales['profile']),
			default => false
		};
		if (!$enabled) throw new \DomainException();
		$key = "store_id=$this->store AND order_id=$order";
		$row = $this->db->query("SELECT o.customer_id,o.order_status_id,o.invoice_no,o.total,o.date_modified,o.firstname,c.outcome,
			h.checkout_id,d.order_status_id AS destination_status
			FROM `{$p}order` o JOIN {$t}_flow f USING(store_id,order_id)
			LEFT JOIN {$t}_call c USING(store_id,order_id) LEFT JOIN {$t}_handoff h USING(store_id,order_id)
			LEFT JOIN `{$p}order` d ON d.store_id=o.store_id AND d.order_id=h.checkout_id
			WHERE o.store_id=$this->store AND o.order_id=$order")->row;
		$row['outcome'] = $row['outcome'] ?? 'open';
		$customer = (int)($row['customer_id'] ?? 0);
		if (!$customer || $row['outcome']==='declined') throw new \DomainException();
		if ($kind==='offer') {
			$status = (int)($row['checkout_id'] ? $row['destination_status'] : $row['order_status_id']);
			if (!$status || !in_array($status,array_map('intval',$sales['completed'] ?? []),true)) throw new \DomainException();
		} else {
			if (empty($sales['callback']) || (int)$row['order_status_id']!==(int)$sales['callback'] || $row['invoice_no'] || $row['checkout_id'] || $row['outcome']==='done') throw new \DomainException();
			if ($kind==='remind' && !$this->db->query("SELECT 1 FROM {$t}_activity WHERE $key AND action='checkout' LIMIT 1")->num_rows) throw new \DomainException();
		}
		$permit = $this->permissions($customer);
		if (empty($permit[$kind==='offer'?'marketing':'service_mail'])) throw new \DomainException();
		return [$customer,$permit,$row];
	}

	private function signature(array $row,array $permit,array $sales,string $kind,int $slot): string {
		$template = $kind==='payment' ? '' : ($sales['templates'][$slot] ?? '');
		if ($kind!=='payment' && $template==='') throw new \DomainException();
		return hash('sha256',serialize([$row,$permit['recipient'],$template,$kind==='step' ? array_merge([$sales['rules'],$sales['delays'],$sales['templates']],empty($sales['branches']) ? [] : [$sales['tree']]) : []]));
	}

	public function schedule(int $order,int $actor,array $sales,string $kind,int $slot,int $delay,string $once=''): void {
		if ($slot<0 || $slot>2 || $delay<0 || $delay>43200) throw new \DomainException();
		[$customer,$permit,$row] = $this->target($order,$kind,$sales);
		$fingerprint = $this->signature($row,$permit,$sales,$kind,$slot);
		$dedupe = hash('sha256',$once ?: "manual:$kind:$slot:".intdiv(time(),300));
		$this->db->query("INSERT INTO {$this->t}_dispatch SET store_id=$this->store,order_id=$order,actor=$actor,customer_id=$customer,
			kind='$kind',slot=$slot,fingerprint='$fingerprint',dedupe='$dedupe',state='queued',
			available=UTC_TIMESTAMP()+INTERVAL $delay MINUTE,updated=UTC_TIMESTAMP() ON DUPLICATE KEY UPDATE id=id");
		if ($this->db->countAffected()) Workflow::record($this->db,$this->store,$order,$actor,'queued');
	}

	// Claim before SMTP. A lost response is never a reason to retry automatically.
	public function run(array $sales,callable $deliver): void {
		$t = $this->t;
		$store = $this->store;
		$this->db->query("UPDATE {$t}_dispatch SET state='stopped',updated=UTC_TIMESTAMP()
			WHERE store_id=$store AND state='queued' AND available<UTC_TIMESTAMP()-INTERVAL 1 DAY");
		$this->db->query("UPDATE {$t}_dispatch SET state='unknown',updated=UTC_TIMESTAMP()
			WHERE store_id=$store AND state='sending' AND updated<UTC_TIMESTAMP()-INTERVAL 15 MINUTE");
		$jobs = $this->db->query("SELECT id,order_id,customer_id FROM {$t}_dispatch WHERE store_id=$store
			AND state='queued' AND available<=UTC_TIMESTAMP() ORDER BY available,id LIMIT 20")->rows;
		foreach ($jobs as $job) {
			$order = (int)$job['order_id'];
			$id = (int)$job['id'];
			$customer = (int)$job['customer_id'];
			$key = "store_id=$store AND id=$id";
			$this->db->query('START TRANSACTION');
			try {
				$p = DB_PREFIX;
				$this->db->query("SELECT order_id FROM `{$p}order` WHERE store_id=$store AND order_id=$order FOR UPDATE");
				$this->db->query("SELECT customer_id FROM {$t}_permission WHERE store_id=$store AND customer_id=$customer FOR UPDATE");
				$item = $this->db->query("SELECT * FROM {$t}_dispatch WHERE $key AND state='queued' AND available<=UTC_TIMESTAMP() FOR UPDATE")->row;
				if (!$item) {
					$this->db->query('ROLLBACK');
					continue;
				}
				$kind = $item['kind'];
				$slot = (int)$item['slot'];
				[$owner,$permit,$row] = $this->target($order,$kind,$sales);
				if ($owner!==$customer || !hash_equals($item['fingerprint'],$this->signature($row,$permit,$sales,$kind,$slot))) throw new \DomainException();
				if ($kind==='remind' && $this->db->query("SELECT 1 FROM {$t}_link WHERE store_id=$store AND order_id=$order
					AND purpose IN ('attempt','draft','checkout') AND expires>UTC_TIMESTAMP()")->num_rows) throw new \DomainException();
				$wait = in_array($kind,['offer','remind','step'],true) ? 1440 : 30;
				if ($permit['last_sent'] && strtotime($permit['last_sent'].' UTC')>time()-60*$wait) {
					if ($kind!=='step') throw new \DomainException();
					$this->db->query("UPDATE {$t}_dispatch SET available=UTC_TIMESTAMP()+INTERVAL 1 DAY WHERE $key");
					$this->db->query('COMMIT');
					continue;
				}
				if ($kind==='step' && $slot>0 && !$this->db->query("SELECT 1 FROM {$t}_dispatch WHERE store_id=$store
					AND order_id=$order AND kind='step' AND slot=".($slot-1)." AND state='accepted'")->num_rows) throw new \DomainException();
				$email = $this->recipient($customer);
				if (!$email || !hash_equals($permit['recipient'],hash('sha256',$email))) throw new \DomainException();
				$purpose = match ($kind) {'offer'=>'reorder','remind','payment'=>'checkout',default=>''};
				$token = '';
				if ($purpose) {
					$sales['checkout'] = !empty($sales['checkout']) || !empty($sales['payment']);
					$token = Sales::issue($this->db,$store,$order,(int)$item['actor'],$purpose,$sales);
				}
				$text = $kind==='payment' ? '' : strtr($sales['templates'][$slot],['{order}'=>(string)$order,'{name}'=>strip_tags($row['firstname'])]);
				$this->db->query("UPDATE {$t}_permission SET last_sent=UTC_TIMESTAMP() WHERE store_id=$store AND customer_id=$customer");
				$this->db->query("UPDATE {$t}_dispatch SET state='sending',updated=UTC_TIMESTAMP() WHERE $key");
				$this->db->query('COMMIT');
			} catch (\DomainException) {
				$this->db->query('ROLLBACK');
				$this->stop($order,0,$id);
				continue;
			} catch (\Throwable $e) {
				$this->db->query('ROLLBACK');
				throw $e;
			}
			try {
				$state = $deliver($order,$email,$text,$purpose,$token) ? 'accepted' : 'failed';
			} catch (\Throwable) {
				$state = 'unknown';
			}
			$this->db->query("UPDATE {$t}_dispatch SET state='$state',updated=UTC_TIMESTAMP() WHERE $key AND state='sending'");
			Workflow::record($this->db,$store,$order,0,$state);
		}
	}
}
