<?php
namespace Opencart\System\Library\Extension\OcnQuickOrder;

final class Jobs {
	public function __construct(private object $db) {}

	/** Enqueue once for a call revision. Never include notes, addresses or tokens. */
	public function tick(int $store, array $flow, callable $deliver): void {
		$t = DB_PREFIX . 'ocn_quick_order';
		$jobs = $t . '_job';
		$orders = DB_PREFIX . 'order';
		$lead = (int)$flow['lead'];
		$this->db->query("UPDATE $jobs SET state='unknown',updated=UTC_TIMESTAMP() WHERE store_id=$store
			AND state='sending' AND updated < UTC_TIMESTAMP() - INTERVAL 30 MINUTE");
		$status = (int)($flow['callback'] ?? 0);
		$sales = $flow['sales'] ?? [];
		if ($status && !empty($sales['sequence'])) {
			foreach (['follow','escalate'] as $kind) {
				$minutes = (int)$sales[$kind];
				$this->db->query("INSERT INTO $jobs (store_id,order_id,channel,kind,available,updated)
					SELECT f.store_id,f.order_id,'email','$kind',UTC_TIMESTAMP(),UTC_TIMESTAMP()
					FROM {$t}_flow f JOIN {$t}_call c USING(store_id,order_id) JOIN `$orders` o USING(store_id,order_id)
					WHERE f.store_id=$store AND f.first_action IS NULL AND o.order_status_id=$status
					AND c.manager_id>0 AND c.outcome NOT IN ('done','declined')
					AND f.created<=UTC_TIMESTAMP()-INTERVAL $minutes MINUTE
					AND NOT EXISTS (SELECT 1 FROM $jobs j WHERE j.store_id=f.store_id AND j.order_id=f.order_id AND j.channel='email' AND j.kind='$kind')
					ORDER BY f.created LIMIT 40 ON DUPLICATE KEY UPDATE id=id");
			}
		}
		foreach (['email','telegram'] as $channel) {
			if (!$flow[$channel]) continue;
			$this->db->query("INSERT INTO $jobs (store_id,order_id,channel,kind,revision,available,updated,target)
				SELECT c.store_id,c.order_id,'$channel',IF(c.due_utc<=UTC_TIMESTAMP(),'late','before'),c.revision,
					UTC_TIMESTAMP(),UTC_TIMESTAMP(),CONCAT(c.manager_id,'/',c.due_utc)
				FROM {$t}_call c JOIN `$orders` o ON o.order_id=c.order_id AND o.store_id=c.store_id
				WHERE c.store_id=$store AND c.due_utc<=UTC_TIMESTAMP() + INTERVAL $lead MINUTE
				AND c.outcome NOT IN ('done','declined') AND (c.manager_id>0 OR '$channel'='telegram')
				AND NOT EXISTS (SELECT 1 FROM $jobs j WHERE j.store_id=c.store_id AND j.order_id=c.order_id
					AND j.channel='$channel' AND j.kind=IF(c.due_utc<=UTC_TIMESTAMP(),'late','before')
					AND (j.revision=c.revision OR (j.target=CONCAT(c.manager_id,'/',c.due_utc) AND j.state IN ('accepted','unknown','sending'))))
				ORDER BY c.due_utc LIMIT 40 ON DUPLICATE KEY UPDATE id=id");
		}
		$list = $this->db->query("SELECT * FROM $jobs WHERE store_id=$store AND state='pending' AND available<=UTC_TIMESTAMP()
			ORDER BY available,id LIMIT 20")->rows;
		foreach ($list as $job) {
			$id = (int)$job['id'];
			$key = "id=$id AND store_id=$store";
			$this->db->query("UPDATE $jobs SET state='sending',attempts=attempts+1,updated=UTC_TIMESTAMP()
				WHERE $key AND state='pending' AND available<=UTC_TIMESTAMP() AND attempts<8");
			if (!$this->db->countAffected()) continue;
			$channel = $job['channel'];
			$attempt = (int)$job['attempts'] + 1;
			$order = (int)$job['order_id'];
			$state = 'cancelled';
			$code = 0;
			try {
				$current = $this->db->query("SELECT o.order_id,o.total,o.currency_value,o.currency_code,o.firstname,o.lastname,o.telephone,o.email,
					o.order_status_id,c.revision,c.outcome,c.manager_id,c.due_utc,c.due_utc<=UTC_TIMESTAMP() AS late,
					c.due_utc<=UTC_TIMESTAMP()+INTERVAL $lead MINUTE AS soon,f.utm,f.first_action,f.created,TIMESTAMPDIFF(MINUTE,f.created,UTC_TIMESTAMP()) AS age
					FROM `$orders` o LEFT JOIN {$t}_call c ON o.order_id=c.order_id AND o.store_id=c.store_id
					LEFT JOIN {$t}_flow f ON o.order_id=f.order_id AND o.store_id=f.store_id WHERE o.order_id=$order AND o.store_id=$store")->row;
				$kind = $job['kind'];
				if ($current && in_array($kind,['follow','escalate'],true)) {
					if (!empty($sales['sequence']) && $status && (int)$current['order_status_id']===$status
						&& !$current['first_action'] && $current['created'] && $current['manager_id']
						&& !in_array($current['outcome'],['done','declined'],true)) {
						if ((int)$current['age'] < $sales[$kind]) {
							$this->db->query("UPDATE $jobs SET state='pending',attempts=attempts-1,available=UTC_TIMESTAMP()+INTERVAL 1 MINUTE WHERE $key AND state='sending'");
							continue;
						}
						if ($kind==='escalate') $current['manager_id'] = $sales['supervisor'];
						$current['due_utc'] = gmdate('Y-m-d H:i:s',strtotime($current['created'].' UTC')+60*$sales[$kind]);
						[$state,$code] = $deliver($job,$current);
					}
				} elseif ($current && !empty($flow[$channel]) && ($kind!=='sync' || !empty($sales['api']))) {
					$valid = $channel === 'crm'
						? hash_equals($job['target'], hash('sha256', Workflow::endpoint($store) . ':' . $flow['contacts']))
						: ($current['soon'] && $current['revision'] == $job['revision'] && !in_array($current['outcome'], ['done','declined'], true)
							&& $job['kind'] === ($current['late'] ? 'late' : 'before'));
					if ($valid) [$state,$code] = $deliver($job, $current);
				}
			} catch (\Throwable) {
				$state = 'unknown';
			}
			if (!in_array($state,['accepted','failed','unknown','cancelled','retry'], true)) $state = 'unknown';
			if ($state === 'retry') $state = $attempt < 3 ? 'pending' : 'failed';
			$delay = $attempt === 1 ? 2 : 10;
			$code = (int)$code;
			$this->db->query("UPDATE $jobs SET state='$state',code=$code,updated=UTC_TIMESTAMP(),
				available=UTC_TIMESTAMP()+INTERVAL $delay MINUTE WHERE $key AND state='sending' AND attempts=$attempt");
			if ($state==='accepted' && $this->db->countAffected() && in_array($job['kind'],['follow','escalate'],true)) {
				Workflow::record($this->db,$store,$order,0,$job['kind']);
			}
		}
	}

	public static function payload(int $store, array $row, bool $contacts): array {
		$payload = ['event'=>'quick_order.created','store_id'=>$store,'order_id'=>(int)$row['order_id'],
			'status_id'=>(int)$row['order_status_id'],'currency'=>$row['currency_code'],
			'total'=>round((float)$row['total']*(float)$row['currency_value'],4),'utm'=>json_decode($row['utm'] ?? '',true) ?: []];
		$payload['products'] = $row['products'] ?? [];
		if ($contacts) $payload['customer'] = array_intersect_key($row, array_flip(['firstname','lastname','telephone','email']));
		return $payload;
	}

	/** The recipient is provisioned by the operator, never from a form or settings backup. */
	public static function webhook(int $store, array $payload): array {
		$url = Workflow::endpoint($store);
		$token = (string)getenv('OCN_QO_CRM_TOKEN_' . $store, true);
		if (!preg_match('~^https://([a-zA-Z0-9.-]+)(?:/[a-zA-Z0-9._/-]*)?$~D',$url,$match)
			|| !filter_var($match[1], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
			|| !preg_match('/^[a-zA-Z0-9._=-]{16,512}$/D',$token)) return ['failed',0];
		$host = $match[1];
		$ip = gethostbyname($host);
		if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)
			|| $ip === $host || !preg_match('/\.[a-zA-Z]{2,}$/D',$host)) return ['failed',0];
		$handle = curl_init($url);
		curl_setopt_array($handle, [
			CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>json_encode($payload, JSON_THROW_ON_ERROR),
			CURLOPT_HTTPHEADER=>['Content-Type: application/json','Authorization: Bearer ' . $token,
				'Idempotency-Key: qo-' . $store . '-' . ($payload['event'] === 'quick_order.test' ? 'test-' . bin2hex(random_bytes(8)) : (int)$payload['order_id'])
					. (isset($payload['sync_id']) ? '-sync-'.(int)$payload['sync_id'] : '')],
			CURLOPT_RESOLVE=>[$host . ':443:' . $ip], CURLOPT_FOLLOWLOCATION=>false, CURLOPT_PROXY=>'',
			CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2, CURLOPT_CONNECTTIMEOUT=>3, CURLOPT_TIMEOUT=>6,
			CURLOPT_WRITEFUNCTION=>static fn($handle,$bytes)=>strlen($bytes)
		]);
		$ok = curl_exec($handle);
		$code = (int)curl_getinfo($handle, CURLINFO_HTTP_CODE);
		if (!$ok) return ['unknown',$code];
		if ($code >= 200 && $code < 300) return ['accepted',$code];
		return [($code === 429 || $code >= 500) ? 'retry' : 'failed',$code];
	}
}
