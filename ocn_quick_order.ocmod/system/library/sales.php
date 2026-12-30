<?php
namespace Opencart\System\Library\Extension\OcnQuickOrder;

final class Sales {
	public const KEY = 'module_quick_order_sales';
	public const FLAGS = ['shifts','profile','message','confirm','automation','report','monitor','editor','inline','checkout','account','sequence','api','dashboard','insights','payment','mailbox','chains','retention','response','redistribute','delivery','reserve','waitlist','client','branches','economy'];
	public const REASONS = ['price','delivery','changed','other'];
	public const CONDITIONS = ['total','product','category','time','outcome'];
	public const EVENTS = ['created','open','later','missed','done','declined'];

	public static function settings(mixed $raw): array {
		if (!is_array($raw)) throw new \InvalidArgumentException();
		$data = [];
		foreach (self::FLAGS as $key) {
			$value = $raw[$key] ?? 0;
			if (!in_array($value,[0,1,'0','1'],true)) throw new \InvalidArgumentException();
			$data[$key] = (int)$value;
		}
		$data['response_minutes'] = self::number($raw['response_minutes'] ?? 30,10080);
		if (!$data['response_minutes'] || ($data['redistribute'] && !$data['response'])) throw new \InvalidArgumentException();
		$data['late'] = self::number($raw['late'] ?? 0,10080);
		foreach (['follow'=>30,'escalate'=>120,'supervisor'=>0] as $key=>$default) {
			$data[$key] = self::number($raw[$key] ?? $default,$key === 'supervisor' ? 999999999 : 10080);
		}
		if ($data['sequence'] && (!$data['supervisor'] || !$data['follow'] || $data['escalate'] <= $data['follow'])) throw new \InvalidArgumentException();
		foreach (['roster','rules','templates'] as $name) {
			$rows = $raw[$name] ?? [];
			if (!is_array($rows) || count($rows)>($name==='templates' ? 3 : 12)) throw new \InvalidArgumentException();
			$data[$name] = [];
			foreach ($rows as $row) {
				if ($name === 'templates') {
					if (!is_string($row) || !preg_match('/^[^<>\x00-\x1f]{0,400}$/uD',$row)) throw new \InvalidArgumentException();
					if (trim($row) !== '') $data[$name][] = trim($row);
					continue;
				}
				if (!is_array($row)) throw new \InvalidArgumentException();
				if ($name === 'roster') {
					$id = self::number($row['id'] ?? 0);
					if (!$id) continue;
					$backup = self::number($row['backup'] ?? 0);
					$days = $row['days'] ?? '';
					$time = $row['time'] ?? '';
					if ($id === $backup || !is_string($days) || !preg_match('/^[1-7]{1,7}$/D',$days) || !self::period($time)) throw new \InvalidArgumentException();
					$data[$name][] = compact('id','backup','days','time');
				} else {
					$type = $row['type'] ?? '';
					if ($type === '') continue;
					$value = $row['value'] ?? '';
					$action = $row['action'] ?? '';
					if (!is_string($value) || !in_array($action,['urgent','normal','chain'],true) || !match ($type) {
						'total' => preg_match('/^\d{1,10}(\.\d{1,4})?$/D',$value),
						'product','category' => preg_match('/^[1-9]\d{0,8}$/D',$value),
						'time' => self::period($value),
						'outcome' => in_array($value,self::EVENTS,true),
						default => false
					}) throw new \InvalidArgumentException();
					$data[$name][] = compact('type','value','action');
				}
			}
		}
		$delays = $raw['delays'] ?? [60,1500,2940];
		if (!is_array($delays) || count($delays)!==3) throw new \InvalidArgumentException();
		$data['delays'] = [];
		foreach (array_values($delays) as $i=>$value) {
			$delay = self::number($value,43200);
			if ($i && $delay<$data['delays'][$i-1]+1440) throw new \InvalidArgumentException();
			$data['delays'][] = $delay;
		}
		if ($data['chains'] && (!$data['automation'] || !$data['templates'])) throw new \InvalidArgumentException();
		foreach (['costs','ads'] as $field) {
			$data[$field] = trim($raw[$field] ?? '');
			self::amounts($data[$field],$field==='costs');
		}
		$data['tree'] = self::tree($raw['tree'] ?? []);
		if ($data['branches']) {
			if (!$data['automation'] || !$data['tree']) throw new \InvalidArgumentException();
			foreach ($data['tree'] as $node) foreach (['yes','no'] as $side) {
				$target = $node[$side];
				if (str_starts_with($target,'mail') && (!$data['chains'] || empty($data['templates'][(int)substr($target,4)]))) throw new \InvalidArgumentException();
			}
		}
		return $data;
	}

	public static function amounts(string $text,bool $product): array {
		$values = [];
		foreach (preg_split('/\R/u',$text,-1,PREG_SPLIT_NO_EMPTY) as $line) {
			$parts = array_map('trim',explode('=',$line));
			if (count($parts)!==2 || count($values)>=500) throw new \InvalidArgumentException();
			[$key,$value] = $parts;
			if (!preg_match($product ? '/^[1-9]\d{0,9}$/D' : '/^(?:\*|[\pL\pN _.-]{1,80})$/uD',$key)
				|| isset($values[$key]) || !preg_match('/^\d{1,9}(?:\.\d{1,4})?$/D',$value)) throw new \InvalidArgumentException();
			$values[$key] = $value;
		}
		return $values;
	}

	public static function tree(mixed $input): array {
		if (!is_array($input) || count($input)>6) throw new \InvalidArgumentException();
		$tree = [];
		foreach ($input as $id=>$node) {
			if (!is_int($id) || $id<1 || $id>6 || !is_array($node)) throw new \InvalidArgumentException();
			$type = $node['test'] ?? '';
			if ($type==='') continue;
			if (!in_array($type,['total',...self::EVENTS],true)) throw new \InvalidArgumentException();
			$tree[$id] = ['test'=>$type,'amount'=>self::number($node['amount'] ?? 0),
				'delay'=>self::number($node['delay'] ?? 0,43200)];
			foreach (['yes','no'] as $side) {
				$target = $node[$side] ?? 'stop';
				if (!in_array($target,['stop','urgent','normal','mail0','mail1','mail2'],true)
					&& (!is_string($target) || !preg_match('/^[1-6]$/D',$target) || (int)$target<=$id || empty($input[$target]['test']))) throw new \InvalidArgumentException();
				$tree[$id][$side] = $target;
			}
		}
		if ($tree && !isset($tree[1])) throw new \InvalidArgumentException();
		return $tree;
	}

	// Pure evaluator. Only a validated, strictly forward graph may be traversed.
	public static function trace(array $tree,string $event,float $total): array {
		$path = [];
		$action = 'stop';
		$delay = 0;
		if (!in_array($event,self::EVENTS,true) || $total<0 || !is_finite($total)) throw new \InvalidArgumentException();
		if (!in_array($event,['done','declined'],true)) {
			$id = 1;
			while (isset($tree[$id])) {
				if (count($path)>=6) throw new \InvalidArgumentException();
				$node = $tree[$id];
				$match = $node['test']==='total' ? $total>=$node['amount'] : $event===$node['test'];
				$path[] = $id.($match ? ' ✓' : ' ×');
				$action = $node[$match ? 'yes' : 'no'];
				if (!ctype_digit($action)) {
					if (str_starts_with($action,'mail')) $delay = $node['delay'];
					break;
				}
				$id = (int)$action;
			}
		}
		return compact('path','action','delay');
	}

	private static function number(mixed $input,int $max = 999999999): int {
		if ((!is_string($input) && !is_int($input)) || !ctype_digit((string)$input) || (int)$input>$max) throw new \InvalidArgumentException();
		return (int)$input;
	}

	private static function period(mixed $value): bool {
		return is_string($value) && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d-(?:(?:[01]\d|2[0-3]):[0-5]\d|24:00)$/D',$value)
			&& substr($value,0,5)<substr($value,6);
	}

	private static function active(string $period,\DateTimeImmutable $now): bool {
		return substr($period,0,5)<=$now->format('H:i') && $now->format('H:i')<substr($period,6);
	}

	// With shift scheduling enabled, an unlisted manager is off duty.
	public static function available(array $sales,array $pool,\DateTimeImmutable $now,int $exclude = 0): array {
		$pool = array_values(array_diff($pool,[$exclude]));
		if (!$sales['shifts']) return $pool;
		$on = $alternates = [];
		foreach ($sales['roster'] as $row) {
			$id = $row['id'];
			if ($row['backup']) $alternates[$id] = $row['backup'];
			if (str_contains($row['days'],$now->format('N')) && self::active($row['time'],$now) && in_array($id,$pool,true)) $on[$id] = $id;
		}
		$backup = $alternates[$exclude] ?? 0;
		return $exclude && isset($on[$backup]) ? [$backup] : array_values($on);
	}

	/** Old checkout tokens must not trigger the 1.20 immediate-void path after rollback. */
	private static function ticketDigest(string $purpose,string $token): string {
		return hash('sha256',($purpose==='checkout' ? 'qo-checkout-v2:' : '').$token);
	}

	public static function issue(object $db,int $store,int $order,int $actor,string $purpose,array $settings): string {
		$t = DB_PREFIX . 'ocn_quick_order';
		if (!in_array($purpose,['confirm','reorder','checkout'],true) || empty($settings[$purpose === 'reorder' ? 'profile' : $purpose])) throw new \InvalidArgumentException();
		$token = bin2hex(random_bytes(32));
		$digest = self::ticketDigest($purpose,$token);
		$db->query("DELETE FROM {$t}_link WHERE expires<=UTC_TIMESTAMP() LIMIT 100");
		$db->query("INSERT INTO {$t}_link SET store_id=$store,order_id=$order,purpose='$purpose',digest='$digest',expires=UTC_TIMESTAMP()+INTERVAL 30 MINUTE
			ON DUPLICATE KEY UPDATE digest=VALUES(digest),expires=VALUES(expires)");
		Workflow::record($db,$store,$order,$actor,'invite');
		return $token;
	}

	public static function redeem(object $db,int $store,string $token,string $purpose,array $settings,callable $restore, int $expectedOrder): int {
		if (!in_array($purpose,['confirm','reorder','checkout'],true) || empty($settings[$purpose === 'reorder' ? 'profile' : $purpose])
			|| !preg_match('/^[a-f0-9]{64}$/D',$token)) throw new \InvalidArgumentException();
		$digest = self::ticketDigest($purpose,$token);
		$t = DB_PREFIX . 'ocn_quick_order';
		$o = DB_PREFIX . 'order';
		$db->query('START TRANSACTION');
		try {
			$row = $db->query("SELECT order_id FROM {$t}_link JOIN `$o` USING(store_id,order_id) WHERE store_id=$store AND digest='$digest'
				AND purpose='$purpose' AND expires>UTC_TIMESTAMP() AND order_status_id>0 FOR UPDATE")->row;
			if (!$row || (int)$row['order_id']!==$expectedOrder) throw new \InvalidArgumentException();
			$order = (int)$row['order_id'];
			if ($purpose !== 'confirm') $restore($order);
			$db->query("DELETE FROM {$t}_link WHERE digest='$digest'");
			Workflow::record($db,$store,$order,0,$purpose === 'confirm' ? 'confirmed' : $purpose);
			$db->query('COMMIT');
			return $order;
		} catch (\Throwable $e) {
			$db->query('ROLLBACK');
			throw $e;
		}
	}

	/** Desk and cron use the same order, call, flow and handoff aliases. */
	public static function awaiting(int $status): string {
		if ($status <= 0) return '0';
		return "o.order_status_id=$status AND o.invoice_no=0 AND link.order_id IS NULL
			AND f.created IS NOT NULL AND f.first_action IS NULL
			AND (c.outcome IS NULL OR c.outcome NOT IN ('done','declined'))";
	}

	public static function transfer(object $db,int $store,array $flow,\DateTimeImmutable $now): void {
		$s = $flow['sales'];
		$late = $s['late'];
		if (!$flow['assign']) return;
		$rules = [];
		if ($s['shifts'] && $late) $rules[] = "c.due_utc<=UTC_TIMESTAMP()-INTERVAL $late MINUTE";
		$join = '';
		$t = DB_PREFIX . 'ocn_quick_order';
		if (!empty($s['redistribute']) && !empty($s['response']) && !empty($flow['callback'])) {
			$minutes = (int)$s['response_minutes'];
			$join = " LEFT JOIN {$t}_flow f USING(store_id,order_id) LEFT JOIN {$t}_handoff link USING(store_id,order_id)";
			$rules[] = self::awaiting((int)$flow['callback']) . " AND f.created<=UTC_TIMESTAMP()-INTERVAL $minutes MINUTE";
		}
		if (!$rules) return;
		$condition = implode(' OR ', $rules);
		$pool = array_intersect($flow['pool'],array_keys(Workflow::managers($db)));
		if (!$pool) return;
		$o = DB_PREFIX . 'order';
		$on = self::available($s,$pool,$now);
		if (!$on) return;
		$skip = count($on) === 1 ? " AND c.manager_id<>$on[0]" : '';
		$tables = "{$t}_call c JOIN `$o` o USING(store_id,order_id) $join";
		$where = "c.store_id=$store $skip AND ($condition) AND c.outcome NOT IN ('done','declined')
			AND NOT EXISTS(SELECT 1 FROM {$t}_activity h WHERE h.store_id=c.store_id AND h.order_id=c.order_id AND h.action='transfer')";
		$rows = $db->query("SELECT c.order_id,c.manager_id,c.revision FROM $tables WHERE $where
			ORDER BY c.due_utc,c.order_id LIMIT 100")->rows;
		foreach ($rows as $row) {
			$order = (int)$row['order_id'];
			$rev = (int)$row['revision'];
			$ids = self::available($s,$pool,$now,(int)$row['manager_id']);
			if (!$ids) continue;
			$owner = $ids[$order % count($ids)];
			$db->query('START TRANSACTION');
			try {
				$db->query("UPDATE $tables SET c.manager_id=$owner,c.revision=c.revision+1 WHERE c.order_id=$order AND c.revision=$rev AND $where");
				if ($db->countAffected()) Workflow::record($db,$store,$order,0,'transfer');
				$db->query('COMMIT');
			} catch (\Throwable $e) {
				$db->query('ROLLBACK');
				throw $e;
			}
		}
	}

	public static function apply(object $db,int $store,int $order,array $sales,string $event,\DateTimeImmutable $now): void {
		if (empty($sales['automation'])) return;
		$p = DB_PREFIX;
		$key = "store_id=$store AND order_id=$order";
		if (!empty($sales['branches'])) {
			$row = $db->query("SELECT total FROM `{$p}order` WHERE $key")->row;
			if (!$row) return;
			$run = self::trace($sales['tree'],$event,(float)$row['total']);
			$action = $run['action'];
			if ($action==='stop') return;
			if (str_starts_with($action,'mail')) {
				$slot = (int)substr($action,4);
				try {
					(new Outreach($db,$store))->schedule($order,0,$sales,'step',$slot,$run['delay'],"branch:$slot");
				} catch (\DomainException) {
					// An ineligible recipient must not block order creation.
				}
				return;
			}
			$sales['rules'] = [['type'=>'outcome','value'=>$event,'action'=>$action]];
		}
		foreach ($sales['rules'] as $rule) {
			$v = $rule['value'];
			$match = match ($rule['type']) {
				'outcome' => $event === $v,
				'time' => self::active($v,$now),
				'total' => $db->query("SELECT 1 FROM `{$p}order` WHERE $key AND total >= $v")->num_rows,
				'product' => $db->query("SELECT 1 FROM {$p}order_product WHERE order_id=$order AND product_id=$v LIMIT 1")->num_rows,
				'category' => $db->query("SELECT 1 FROM {$p}order_product JOIN {$p}product_to_category USING(product_id)
					WHERE order_id=$order AND category_id=$v LIMIT 1")->num_rows
			};
			if (!$match) continue;
			if ($rule['action']==='chain') {
				if (empty($sales['chains']) || in_array($event,['done','declined'],true)) continue;
				$queue = new Outreach($db,$store);
				foreach ($sales['templates'] as $slot=>$template) {
					try {
						$queue->schedule($order,0,$sales,'step',$slot,$sales['delays'][$slot],"sequence:$slot");
					} catch (\DomainException) {
						break;
					}
				}
				break;
			}
			$last = $db->query("SELECT action FROM {$p}ocn_quick_order_activity WHERE $key AND action IN ('urgent','normal') ORDER BY id DESC LIMIT 1")->row;
			if (($last['action'] ?? 'normal') !== $rule['action']) Workflow::record($db,$store,$order,0,$rule['action']);
			break;
		}
	}
}
