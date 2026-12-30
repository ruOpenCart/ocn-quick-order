<?php
namespace Opencart\Admin\Model\Extension\OcnQuickOrder;
use Opencart\System\Library\Extension\OcnQuickOrder\Commerce;

use Opencart\System\Library\Extension\OcnQuickOrder\{Workflow, Sales};

class Desk extends \Opencart\System\Engine\Model {
	private function number(mixed $value): int {
		if (!is_string($value) || !preg_match('/^(0|[1-9]\d{0,9})$/D', $value) || (int)$value > 4294967295) throw new \InvalidArgumentException();
		return (int)$value;
	}

	/** Use the order as the unique source of totals, never the event count. */
	private function source(int $store): string {
		$t = DB_PREFIX . 'ocn_quick_order';
		$order = DB_PREFIX . 'order';
		return " FROM `$order` o INNER JOIN (
			SELECT order_id FROM $t WHERE store_id=$store AND order_id>0
			UNION SELECT order_id FROM {$t}_call WHERE store_id=$store
			UNION SELECT order_id FROM {$t}_flow WHERE store_id=$store
		) q ON q.order_id=o.order_id
		LEFT JOIN {$t}_call c ON c.order_id=o.order_id AND c.store_id=o.store_id
		LEFT JOIN {$t}_flow f ON f.order_id=o.order_id AND f.store_id=o.store_id
		LEFT JOIN {$t}_handoff link ON link.store_id=o.store_id AND link.order_id=o.order_id
		LEFT JOIN `$order` dest ON dest.order_id=link.checkout_id AND dest.store_id=o.store_id
		LEFT JOIN {$t}_activity a ON a.id=(SELECT MAX(h.id) FROM {$t}_activity h
			WHERE h.store_id=o.store_id AND h.order_id=o.order_id AND h.action IN ('urgent','normal'))
		WHERE o.store_id=$store";
	}

	public function listing(int $store, array $filters, array $completed, \DateTimeZone $zone, array $sales = []): array {
		$manager = $filters['manager'] ?? '';
		$state = $filters['state'] ?? '';
		$page = max(1, min(100000, $this->number($filters['page'] ?? '1')));
		$priority = $filters['priority'] ?? '';
		if (!in_array($priority, ['', 'urgent', 'normal'], true)) throw new \InvalidArgumentException();
		$sql = $this->source($store);
		if ($priority !== '') $sql .= " AND COALESCE(a.action,'normal')='$priority'";
		if ($manager !== '') $sql .= ' AND COALESCE(c.manager_id,0)=' . $this->number($manager);
		$responseStats = [];
		$clock = 'NULL';
		$waiting = $expired = '0';
		if (!empty($sales['response'])) {
			$minutes = (int)$sales['response_minutes'];
			$waiting = Sales::awaiting((int)($sales['callback'] ?? 0));
			$expired = "f.created<=UTC_TIMESTAMP()-INTERVAL $minutes MINUTE";
			$clock = "IF($waiting,TIMESTAMPDIFF(SECOND,UTC_TIMESTAMP(),DATE_ADD(f.created,INTERVAL $minutes MINUTE)),NULL)";
			$responseStats = $this->db->query("SELECT COUNT(*) AS waiting,COALESCE(SUM($expired),0) AS expired,
				COALESCE(SUM(COALESCE(c.manager_id,0)=0),0) AS unassigned $sql AND $waiting")->row;
		} elseif (in_array($state,['unanswered','expired'],true)) {
			$state = '';
		}
		$sql .= match ($state) {
			'' => '',
			'unanswered' => " AND $waiting",
			'expired' => " AND $waiting AND $expired",
			'new' => " AND (c.order_id IS NULL OR (c.outcome='open' AND f.first_action IS NULL AND c.note='' AND c.due_utc IS NULL))",
			'late' => ' AND c.due_utc < UTC_TIMESTAMP()',
			'next' => ' AND c.due_utc >= UTC_TIMESTAMP()',
			'done' => " AND c.outcome IN ('done','declined')",
			default => throw new \InvalidArgumentException()
		};
		$paid = implode(',', array_filter(array_map('intval', $completed))) ?: '-1';
		$extra = '';
		$reasons = [];
		$t = DB_PREFIX . 'ocn_quick_order_activity';
		if (!empty($sales['report'])) {
			$extra = "SUM(c.manager_id>0) AS assigned,COUNT(f.first_action) AS handled,
				SUM(c.outcome='done') AS finished,SUM(c.outcome='declined') AS declined,
				SUM(EXISTS(SELECT 1 FROM $t h WHERE h.store_id=o.store_id AND h.order_id=o.order_id AND h.action='confirmed')) AS confirmed,
				ROUND(AVG(TIMESTAMPDIFF(SECOND,f.created,(SELECT MIN(h.created) FROM $t h
					WHERE h.store_id=o.store_id AND h.order_id=o.order_id AND h.action IN ('tel','sip','wa','tg'))))/60,1) AS contact,";
			// Only a reason recorded after the latest decline belongs to the current outcome.
			$reasons = $this->db->query("SELECT COALESCE((SELECT r.action FROM $t r
				WHERE r.store_id=o.store_id AND r.order_id=o.order_id AND r.action IN ('price','delivery','changed','other')
				AND r.id>(SELECT MAX(h.id) FROM $t h WHERE h.store_id=o.store_id AND h.order_id=o.order_id AND h.action='declined')
				ORDER BY r.id DESC LIMIT 1),'unspecified') AS reason,COUNT(*) AS n
				$sql AND c.outcome='declined' GROUP BY reason")->rows;
		}
		$currency = 'COALESCE(dest.currency_code,o.currency_code)';
		$status = 'COALESCE(dest.order_status_id,o.order_status_id)';
		$amount = 'IF(dest.order_id IS NULL,o.total*o.currency_value,dest.total*dest.currency_value)';
		$metrics = "$currency AS currency_code,COUNT(*) AS orders,SUM($status IN ($paid)) AS paid,
			SUM(IF($status IN ($paid),ROUND($amount,4),0)) AS revenue,
			ROUND(AVG(TIMESTAMPDIFF(SECOND,f.created,f.first_action))/60,1) AS minutes";
		$stats = $this->db->query("SELECT COALESCE(c.manager_id,0) AS owner,$extra $metrics
			$sql GROUP BY COALESCE(c.manager_id,0),$currency ORDER BY orders DESC")->rows;
		$comparison = [];
		if (!empty($sales['insights'])) {
			$today = new \DateTimeImmutable('today',$zone);
			$start = $today->modify('-60 days')->format('Y-m-d');
			$middle = $today->modify('-30 days')->format('Y-m-d');
			$end = $today->format('Y-m-d');
			$period = "IF(o.date_added>='$middle',1,0)";
			$channel = "COALESCE(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(f.utm),f.utm,'{}'),'$.source')),''),'')";
			foreach (['overall'=>'0+0','channel'=>$channel,'owner'=>'COALESCE(c.manager_id,0)'] as $dimension=>$group) {
				$comparison[$dimension] = $this->db->query("SELECT $period AS recent,$group AS segment,$metrics,
					COUNT(f.first_action) AS handled,COUNT(dest.order_id) AS linked,
					ROUND(100*AVG($status IN ($paid)),1) AS rate,
					ROUND(AVG(IF($status IN ($paid),$amount,NULL)),2) AS average
					$sql AND o.date_added>='$start' AND o.date_added<'$end'
					GROUP BY recent,segment,$currency ORDER BY segment,currency_code,recent DESC")->rows;
			}
		}
		$trend = [];
		if (!empty($sales['dashboard'])) {
			$today = new \DateTimeImmutable('today',$zone);
			$from = $today->modify('-29 days')->format('Y-m-d');
			$until = $today->modify('+1 day')->format('Y-m-d');
			$trend = $this->db->query("SELECT DATE(o.date_added) AS day,$metrics,
				ROUND(100*AVG($status IN ($paid)),1) AS rate
				$sql AND o.date_added>='$from' AND o.date_added<'$until'
				GROUP BY DATE(o.date_added),$currency ORDER BY day DESC,currency_code")->rows;
		}
		$total = 0;
		foreach ($stats as &$stat) {
			$total += (int)$stat['orders'];
			$stat['rate'] = round(100 * $stat['paid'] / $stat['orders'], 1);
		}
		$pages = max(1, (int)ceil($total / 25));
		$page = min($page, $pages);
		$offset = ($page - 1) * 25;
		$rows = $this->db->query("SELECT o.order_id,o.date_added,o.currency_code,ROUND(o.total*o.currency_value,4) AS amount,
			COALESCE(a.action,'normal') AS priority,c.manager_id,c.outcome,c.revision,c.due_utc,c.due_utc<UTC_TIMESTAMP() AS late,f.utm,$clock AS remaining
			$sql ORDER BY late DESC,priority DESC,c.due_utc IS NULL,c.due_utc,o.order_id DESC LIMIT $offset,25")->rows;
		foreach ($rows as &$row) {
			if ($row['remaining'] !== null) {
				$row['expired'] = (int)$row['remaining'] <= 0;
				$row['minutes'] = (int)ceil(abs((int)$row['remaining']) / 60);
			}
			if ($row['due_utc']) $row['due'] = (new \DateTimeImmutable($row['due_utc'], new \DateTimeZone('UTC')))->setTimezone($zone)->format('Y-m-d H:i');
			$row['tags'] = json_decode($row['utm'] ?? '', true) ?: [];
		}
		$table = DB_PREFIX . 'ocn_quick_order_job';
		$health = [];
		if (!empty($sales['monitor'])) {
			$health = $this->db->query("SELECT COUNT(*) AS queued,
				COALESCE(SUM(state='sending' AND updated<UTC_TIMESTAMP()-INTERVAL 30 MINUTE),0) AS stuck,
				COALESCE(SUM(state='pending' AND available<UTC_TIMESTAMP()-INTERVAL 5 MINUTE),0) AS waiting,
				COALESCE(SUM(state IN ('failed','unknown')),0) AS review
				FROM $table WHERE store_id=$store AND state IN ('sending','pending','failed','unknown')")->row;
		}
		$jobs = $this->db->query("SELECT id,order_id,channel,kind,state,code,attempts,updated FROM $table
			WHERE store_id=$store ORDER BY state IN ('failed','unknown') DESC,id DESC LIMIT 50")->rows;
		return compact('responseStats','comparison','priority','manager','state','page','pages','rows','stats','trend','jobs','total','reasons','health');
	}

	public const COLUMNS = ['source_name','sales_count','again_count','returns','income','costs','ads','margin','roas'];

	public function economics(int $store,array $sales,array $completed): array {
		if (empty($sales['economy'])) throw new \DomainException();
		$p = DB_PREFIX;
		$t = $p.'ocn_quick_order';
		$paid = implode(',',array_filter(array_map('intval',$completed))) ?: '-1';
		$costs = Sales::amounts($sales['costs'],true);
		$ads = Sales::amounts($sales['ads'],false);
		$unit = 'NULL';
		if ($costs) {
			$unit = 'CASE product_id';
			foreach ($costs as $id=>$value) $unit .= " WHEN $id THEN $value";
			$unit .= ' END';
		}
		// OpenCart stores totals in the base currency. Only display amounts use currency_value.
		$sql = "WITH purchases AS (
			SELECT o.order_id,o.customer_id,o.total,o.date_added,
			COALESCE(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(f.utm),f.utm,'{}'),'$.source')),''),'*') AS channel,
			EXISTS(SELECT 1 FROM `{$p}return` r WHERE r.order_id=o.order_id) AS returned
			FROM {$t}_flow f LEFT JOIN {$t}_handoff h USING(store_id,order_id)
			JOIN `{$p}order` o ON o.store_id=f.store_id AND o.order_id=COALESCE(h.checkout_id,f.order_id)
			WHERE f.store_id=$store AND o.order_status_id IN ($paid)
			AND NOT EXISTS(SELECT 1 FROM {$t}_handoff d WHERE d.store_id=f.store_id AND d.checkout_id=f.order_id)
		), ranked AS (
			SELECT *,ROW_NUMBER() OVER(PARTITION BY customer_id,returned ORDER BY date_added,order_id) AS seq FROM purchases
		), amounts AS (
			SELECT op.order_id,IF(COUNT($unit)=COUNT(*),SUM(quantity*($unit)),NULL) AS cost
			FROM {$p}order_product op JOIN purchases USING(order_id) GROUP BY op.order_id
		)
		SELECT BINARY channel AS source_name,SUM(returned=0) AS sales_count,SUM(returned=0 AND customer_id>0 AND seq>1) AS again_count,
			SUM(returned) AS returns,SUM(IF(returned,0,total)) AS income,
			IF(SUM(returned=0 AND cost IS NULL)>0,NULL,SUM(IF(returned,0,cost))) AS costs
		FROM ranked LEFT JOIN amounts USING(order_id) GROUP BY BINARY channel ORDER BY income DESC";
		$rows = $this->db->query($sql)->rows;
		foreach (array_diff_key($ads,array_flip(array_column($rows,'source_name'))) as $key=>$value) {
			$rows[] = ['source_name'=>(string)$key,'sales_count'=>0,'again_count'=>0,'returns'=>0,'income'=>0,'costs'=>0];
		}
		foreach ($rows as &$row) {
			$spend = $ads[$row['source_name']] ?? null;
			$row['ads'] = $spend;
			$row['margin'] = $spend===null || $row['costs']===null ? null : round($row['income']-$row['costs']-$spend,4);
			$row['roas'] = (float)$spend>0 ? round(100*$row['income']/$spend,2) : null;
			foreach (['income','costs','ads','margin'] as $field) if ($row[$field]!==null) $row[$field] = number_format((float)$row[$field],4,'.','');
		}
		return $rows;
	}

	public function csv(array $rows,array $titles): string {
		$fp = fopen('php://temp','w+');
		fputcsv($fp,$titles,';', '"','');
		foreach ($rows as $row) {
			$source = $row['source_name'];
			if (preg_match('/^[\s\pZ]*[=+\-@\t\r\n]/u',$source)) $row['source_name'] = "'".$source;
			fputcsv($fp,array_map(fn($key)=>$row[$key] ?? '',self::COLUMNS),';','"','');
		}
		rewind($fp);
		$content = stream_get_contents($fp);
		fclose($fp);
		return "\xEF\xBB\xBF".$content;
	}

	public function change(int $store, array $post, int $actor = 0, int $repeat = 0, array $sales = []): void {
		$t = DB_PREFIX . 'ocn_quick_order';
		if (isset($post['sync'])) {
			if (empty($sales['outbound']) || !Workflow::endpoint($store)) throw new \InvalidArgumentException();
			$order = $this->number($post['sync']);
			$target = hash('sha256',Workflow::endpoint($store).':'.$sales['contacts']);
			$key = "store_id=$store AND order_id=$order";
			$this->db->query('START TRANSACTION');
			try {
				if (!$this->db->query("SELECT order_id FROM {$t}_flow WHERE $key FOR UPDATE")->num_rows) throw new \InvalidArgumentException();
				$last = $this->db->query("SELECT revision,state IN ('pending','sending','unknown') OR updated>UTC_TIMESTAMP()-INTERVAL 1 MINUTE AS busy
					FROM {$t}_job WHERE $key AND channel='crm' AND kind='sync' ORDER BY revision DESC LIMIT 1")->row;
				if (!empty($last['busy'])) throw new \InvalidArgumentException();
				$revision = 1+(int)($last['revision'] ?? 0);
				$this->db->query("INSERT INTO {$t}_job SET store_id=$store,order_id=$order,channel='crm',kind='sync',
					target='$target',revision=$revision,available=UTC_TIMESTAMP(),updated=UTC_TIMESTAMP()");
				Workflow::record($this->db,$store,$order,$actor,'crm_sync');
				$this->db->query('COMMIT');
			} catch (\Throwable $e) {
				$this->db->query('ROLLBACK');
				throw $e;
			}
			return;
		}
		if (isset($post['recover'])) {
			if (empty($sales['monitor']) || $post['recover'] !== '1') throw new \InvalidArgumentException();
			$this->db->query("UPDATE {$t}_job SET state='unknown',updated=UTC_TIMESTAMP()
				WHERE store_id=$store AND state='sending' AND updated<UTC_TIMESTAMP()-INTERVAL 30 MINUTE ORDER BY id LIMIT 50");
			return;
		}
		if (isset($post['retry'])) {
			$id = $this->number($post['retry']);
			$this->db->query("UPDATE {$t}_job SET state='pending',available=UTC_TIMESTAMP(),updated=UTC_TIMESTAMP()
				WHERE store_id=$store AND id=$id AND state IN ('failed','unknown') AND attempts<8");
			if ($this->db->countAffected() !== 1) throw new \InvalidArgumentException();
			return;
		}
		$action = $post['action'] ?? '';
		$items = $post['items'] ?? [];
		if (!is_array($items) || !$items || count($items)>25 || !in_array($action, ['owner','done','declined','open','missed','urgent','normal'], true)) throw new \InvalidArgumentException();
		$owner = $this->number($post['owner'] ?? '0');
		if ($owner && !isset(Workflow::managers($this->db)[$owner])) throw new \InvalidArgumentException();
		$this->db->query('START TRANSACTION');
		try {
			ksort($items, SORT_NUMERIC);
			foreach ($items as $id => $version) {
				$order = $this->number((string)$id);
				$revision = $this->number($version);
				$key = "store_id=$store AND order_id=$order";
				$current = $this->db->query("SELECT c.revision " . $this->source($store) . " AND o.order_id=$order FOR UPDATE")->row;
				if (!$current || (int)$current['revision'] !== $revision) throw new \InvalidArgumentException();
				$flag = in_array($action,['urgent','normal'],true);
				$values = $action === 'owner' ? "manager_id=$owner" : "outcome='$action',due_utc=NULL";
				if ($action === 'missed' && $repeat) $values = "outcome='missed',due_utc=UTC_TIMESTAMP()+INTERVAL $repeat MINUTE";
				if ($flag) $values = 'outcome=outcome';
				if ($revision) {
					$this->db->query("UPDATE {$t}_call SET $values, revision=revision+1 WHERE $key AND revision=$revision");
				} else {
					$status = ($flag || $action === 'owner') ? 'open' : $action;
					$due = $action === 'missed' && $repeat ? "UTC_TIMESTAMP()+INTERVAL $repeat MINUTE" : 'NULL';
					$id = $action === 'owner' ? $owner : 0;
					$this->db->query("INSERT INTO {$t}_call SET store_id=$store,order_id=$order,manager_id=$id,outcome='$status',due_utc=$due,note='',revision=1");
				}
				if ($this->db->countAffected() !== 1) throw new \InvalidArgumentException();
				if ($action==='declined') (new Commerce($this->db,$store))->release($order,false);
				Workflow::record($this->db,$store,$order,$actor,$action);
				if (!$flag && $action !== 'owner') Sales::apply($this->db,$store,$order,$sales,$action,new \DateTimeImmutable('now',new \DateTimeZone($sales['zone'] ?? 'UTC')));
				if (!$flag && $action !== 'owner') $this->db->query("UPDATE {$t}_flow SET first_action=UTC_TIMESTAMP() WHERE $key AND first_action IS NULL");
			}
			$this->db->query('COMMIT');
		} catch (\Throwable $e) {
			$this->db->query('ROLLBACK');
			throw $e;
		}
	}
}
