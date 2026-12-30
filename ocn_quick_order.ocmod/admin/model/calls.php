<?php
namespace Opencart\Admin\Model\Extension\OcnQuickOrder;
use Opencart\System\Library\Extension\OcnQuickOrder\Commerce;

use Opencart\System\Library\Extension\OcnQuickOrder\{Workflow, Sales};
require_once dirname(__DIR__, 2) . '/system/library/workflow.php';

class Calls extends \Opencart\System\Engine\Model {
	private function number(mixed $value): int {
		if (!is_string($value) || !preg_match('/^(0|[1-9]\d{0,9})$/D', $value) || (int)$value > 4294967295) {
			throw new \InvalidArgumentException();
		}
		return (int)$value;
	}

	// Read the stored order, without applying current catalogue prices or exposing upload codes.
	public function review(int $store, int $order): array {
		$prefix = DB_PREFIX;
		$info = $this->db->query("SELECT customer_id,currency_code,currency_value,total,date_modified,order_status_id,invoice_no FROM `{$prefix}order` WHERE store_id=$store AND order_id=$order")->row;
		if (!$info) throw new \InvalidArgumentException();
		$items = $this->db->query("SELECT order_product_id,product_id,name,quantity,price,total,tax FROM {$prefix}order_product WHERE order_id=$order ORDER BY order_product_id")->rows;
		$options = $this->db->query("SELECT order_product_id,product_option_id,product_option_value_id,name,value,type FROM {$prefix}order_option WHERE order_id=$order ORDER BY order_option_id")->rows;
		$choices = $ids = [];
		foreach ($options as $option) {
			if (in_array($option['type'], ['select','radio','checkbox'], true)) {
				$ids[$option['order_product_id']][] = (int)$option['product_option_value_id'];
				$choices[$option['order_product_id']][] = $option['name'] . ' — ' . $option['value'];
			}
		}
		$money = fn($value) => $this->currency->format((float)$value, $info['currency_code'], (float)$info['currency_value']);
		$lines = [];
		foreach ($items as $item) {
			$lines[] = [
				'product' => (int)$item['product_id'], 'values' => $ids[$item['order_product_id']] ?? [],
				'name' => $item['name'], 'quantity' => $item['quantity'],
				'price' => $money($item['price']), 'options' => $choices[$item['order_product_id']] ?? []
			];
		}
		$last = $this->db->query("SELECT MAX(activity_id) AS last_edit FROM {$prefix}ocn_quick_order_edit WHERE store_id=$store AND order_id=$order")->row;
		return ['lines' => $lines, 'order_total' => $money($info['total']), 'snapshot' => hash('sha256', serialize([$info, $items, $options, $last]))];
	}

	// Keep only item IDs, selected value IDs and monetary amounts. Never copy free text or files.
	public function recordEdit(int $store, int $order, int $actor, array $before): void {
		$describe = static function(array $review): string {
			$lines = [];
			foreach ($review['lines'] as $line) {
				$variants = $line['values'] ? ' ['.implode(', ', $line['values']).']' : '';
				$lines[] = '#'.$line['product'].$variants.' × '.(int)$line['quantity'].' @ '.$line['price'];
			}
			return implode(', ', $lines).' · '.$review['order_total'];
		};
		$previous = $this->db->escape($describe($before));
		$updated = $this->db->escape($describe($this->review($store,$order)));
		Workflow::record($this->db,$store,$order,$actor,'edited');
		$activity = (int)$this->db->getLastId();
		$this->db->query("INSERT INTO ".DB_PREFIX."ocn_quick_order_edit SET activity_id=$activity,store_id=$store,order_id=$order,
			previous='$previous',updated='$updated'");
	}

	// Validate the actual lines produced by OpenCart, including aggregate stock across options.
	public function verifyItems(int $order, array $posted): void {
		$p = DB_PREFIX;
		$expected = [];
		foreach ($posted as $line) {
			$id = $this->number($line['product_id'] ?? '');
			$n = $this->number($line['quantity'] ?? '');
			if (!$id || !$n) throw new \DomainException();
			$expected[$id] = ($expected[$id] ?? 0) + $n;
		}
		$rows = $this->db->query("SELECT l.product_id,SUM(l.quantity) AS units,p.minimum,p.quantity,p.subtract,p.status
			FROM {$p}order_product l LEFT JOIN {$p}product p USING(product_id) WHERE l.order_id=$order
			GROUP BY l.product_id,p.minimum,p.quantity,p.subtract,p.status FOR UPDATE")->rows;
		if (!$rows || count($expected) !== count($rows)) throw new \DomainException();
		foreach ($rows as $line) {
			$n = (int)$line['units'];
			if (!$line['status'] || $n !== ($expected[$line['product_id']] ?? 0) || $n < $line['minimum']
				|| ($line['subtract'] && $n > $line['quantity'])) throw new \DomainException();
		}
		$bad = $this->db->query("SELECT v.product_option_value_id FROM {$p}order_option o
			JOIN {$p}order_product l USING(order_id,order_product_id)
			LEFT JOIN {$p}product_option_value v USING(product_option_value_id)
			WHERE o.order_id=$order AND o.type IN ('select','radio','checkbox')
			GROUP BY v.product_option_value_id,v.quantity,v.subtract
			HAVING v.product_option_value_id IS NULL OR (v.subtract=1 AND SUM(l.quantity)>v.quantity) FOR UPDATE");
		if ($bad->num_rows) throw new \DomainException();
	}

	public function agenda(int $store, array $post, \DateTimeZone $zone, int $actor = 0, int $repeat = 0, array $sales = []): array {
		$table = DB_PREFIX . 'ocn_quick_order_call';
		$orders = DB_PREFIX . 'order';
		$marks = DB_PREFIX . 'ocn_quick_order';
		$journal = $marks . '_journal';
		$managers = Workflow::managers($this->db);
		$order = $this->number($post['order'] ?? '0');
		$utc = new \DateTimeZone('UTC');
		$current = null;
		if ($order) {
			$key = "store_id=$store AND order_id=$order";
			if (!$this->db->query("SELECT order_id FROM `$orders` WHERE $key AND (
				EXISTS(SELECT 1 FROM $table WHERE $key) OR EXISTS(SELECT 1 FROM $journal WHERE $key AND result='created')
				OR EXISTS(SELECT 1 FROM $marks WHERE $key)
				OR EXISTS(SELECT 1 FROM {$marks}_flow WHERE $key))")->num_rows) throw new \InvalidArgumentException();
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
				$date = $outcome === 'missed' && $repeat ? "UTC_TIMESTAMP()+INTERVAL $repeat MINUTE" : 'NULL';
				if ($due !== '') {
					$time = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $due, $zone);
					if (!$time || $time->format('Y-m-d\TH:i') !== $due || $due < '1001' || $due >= '9999') throw new \InvalidArgumentException();
					$date = "'" . $time->setTimezone($utc)->format('Y-m-d H:i:s') . "'";
				}
				$values = "manager_id=$manager, outcome='$outcome', note='" . $this->db->escape($note) . "', due_utc=$date";
				$this->db->query('START TRANSACTION');
				try {
					if (!$revision) {
						$this->db->query("INSERT INTO $table SET store_id=$store,order_id=$order,$values,revision=1 ON DUPLICATE KEY UPDATE revision=revision");
					} else {
						$this->db->query("UPDATE $table SET $values,revision=revision+1 WHERE $key AND revision=$revision");
					}
					if ($this->db->countAffected() !== 1) throw new \InvalidArgumentException();
					$this->db->query("UPDATE {$marks}_flow SET first_action=UTC_TIMESTAMP() WHERE $key AND first_action IS NULL");
					if ($outcome==='declined') (new Commerce($this->db,$store))->release($order,false);
					Workflow::record($this->db,$store,$order,$actor,$outcome);
					if ($outcome === 'declined' && !empty($sales['report']) && in_array($post['reason'] ?? '',Sales::REASONS,true)) {
						Workflow::record($this->db,$store,$order,$actor,$post['reason']);
					}
					Sales::apply($this->db,$store,$order,$sales,$outcome,new \DateTimeImmutable('now',$zone));
					$this->db->query('COMMIT');
				} catch (\Throwable $e) {
					$this->db->query('ROLLBACK');
					throw $e;
				}
			}
			$current = $this->db->query("SELECT * FROM $table WHERE $key")->row;
			if (isset($post['desk'])) {
				if (!empty($sales['editor']) || !empty($sales['checkout'])) {
					try {
						\Opencart\System\Library\Extension\OcnQuickOrder\Service::pending($this->db,$store,$order,$sales['callback']);
						$current['editable'] = true;
					} catch (\DomainException) {
						$current['editable'] = false;
					}
				}
				if (!empty($sales['inline'])) {
					$current += $this->review($store, $order);
				} elseif (!empty($sales['editor'])) {
					$current['lines'] = $this->db->query("SELECT name,quantity FROM " . DB_PREFIX . "order_product WHERE order_id=$order ORDER BY order_product_id LIMIT 50")->rows;
				}
				if (!empty($sales['checkout'])) {
					$current['in_checkout'] = (bool)$this->db->query("SELECT order_id FROM {$marks}_link WHERE $key
						AND purpose IN ('attempt','draft') AND expires>UTC_TIMESTAMP()")->num_rows;
					$current['checkout_id'] = (int)($this->db->query("SELECT checkout_id FROM {$marks}_handoff WHERE $key")->row['checkout_id'] ?? 0);
				}
				$number = (string)($this->db->query("SELECT telephone FROM `$orders` WHERE $key")->row['telephone'] ?? '');
				$number = preg_replace('/[ ().-]/', '', $number);
				$domain = (string)getenv('OCN_QO_SIP_DOMAIN_' . $store, true);
				if (preg_match('/^\+?[0-9]{3,15}$/D', $number)) {
					$current['tel'] = 'tel:' . $number;
					if (filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) $current['sip'] = 'sip:' . $number . '@' . $domain;
				}
				if (!empty($sales['client'])) {
					$current['client'] = (new Commerce($this->db,$store))->client($order,$sales['completed'] ?? [],$post);
				}
				if (!empty($sales['profile'])) {
					$digits = ltrim($number,'+');
					if (isset($post['phone'])) {
						if (!is_string($post['phone'])) throw new \InvalidArgumentException();
						$digits = preg_replace('/[+ ().-]/','',$post['phone']);
						if (!preg_match('/^[0-9]{7,15}$/D',$digits)) throw new \InvalidArgumentException();
					}
					if (preg_match('/^[0-9]{7,15}$/D',$digits)) {
						$current['related'] = $this->db->query("SELECT o.order_id,o.date_added,c.outcome FROM `$orders` o
							LEFT JOIN $table c USING(store_id,order_id) WHERE o.store_id=$store
							AND REGEXP_REPLACE(o.telephone,'[^0-9]','')='$digits' ORDER BY o.order_id DESC LIMIT 20")->rows;
					}
				}
				if (!empty($sales['message']) && preg_match('/^\+[1-9][0-9]{6,14}$/D',$number)) {
					$current['wa'] = 'https://wa.me/' . substr($number,1);
					$current['tg'] = 'https://t.me/' . $number;
				}
				if (!empty($sales['payment'])) {
					$lang = (int)$sales['language_id'];
					$destination = (int)($current['checkout_id'] ?? 0);
					$current['payment_status'] = $this->db->query("SELECT s.name FROM `$orders` o JOIN ".DB_PREFIX."order_status s USING(order_status_id)
						WHERE o.store_id=$store AND o.order_id=$destination AND s.language_id=$lang")->row['name'] ?? '';
				}
				if (!empty($sales['payment']) || !empty($sales['mailbox']) || !empty($sales['chains']) || !empty($sales['retention'])) {
					$queue = new \Opencart\System\Library\Extension\OcnQuickOrder\Outreach($this->db,$store);
					if (isset($post['dispatch'])) {
						$kind = $post['dispatch'];
						if ($kind==='stop') {
							$id = $this->number($post['job'] ?? '');
							if (!$id) throw new \InvalidArgumentException();
							$queue->stop($order,$actor,$id);
						} elseif (in_array($kind,['payment','offer','note','remind'],true)) {
							$queue->schedule($order,$actor,$sales,$kind,$this->number($post['slot'] ?? '0'),$this->number($post['delay'] ?? '0'));
						} else throw new \InvalidArgumentException();
					}
					$current['dispatches'] = $queue->history($order);
				}
				if (isset($post['issue'])) {
					if ($post['issue'] === 'checkout') {
						\Opencart\System\Library\Extension\OcnQuickOrder\Service::pending($this->db,$store,$order,$sales['callback']);
					}
					$current['ticket'] = Sales::issue($this->db,$store,$order,$actor,$post['issue'],$sales);
				}
				if (isset($post['dial'])) {
					$mode = $post['dial'];
					if (!in_array($mode, ['tel','sip','wa','tg'], true) || empty($current[$mode])) throw new \InvalidArgumentException();
					Workflow::record($this->db,$store,$order,$actor,$mode);
				}
				if (!empty($sales['report']) && ($current['outcome'] ?? '') === 'declined') {
					$reason = $this->db->query("SELECT action FROM {$marks}_activity WHERE $key AND action IN ('price','delivery','changed','other','declined') ORDER BY id DESC LIMIT 1")->row;
					$current['reason'] = in_array($reason['action'] ?? '',Sales::REASONS,true) ? $reason['action'] : '';
				}
				$details = !empty($sales['inline']) ? ',e.previous,e.updated' : '';
				$edits = $details ? " LEFT JOIN {$marks}_edit e ON e.activity_id=a.id AND e.store_id=a.store_id AND e.order_id=a.order_id" : '';
				$current['activity'] = $this->db->query("SELECT a.actor,a.action,a.created$details FROM {$marks}_activity a$edits
					WHERE a.store_id=$store AND a.order_id=$order ORDER BY a.id DESC LIMIT 50")->rows;
				if (!empty($sales['mailbox'])) {
					$mail = $this->db->query("SELECT 0 AS actor,IF(result='created','initial',result) AS action,mail,
						TIMESTAMPADD(SECOND,TIMESTAMPDIFF(SECOND,NOW(),UTC_TIMESTAMP()),date_added) AS created
						FROM $journal WHERE $key AND result IN ('created','customer','resend_customer','resend_manager')
						ORDER BY id DESC LIMIT 50")->rows;
					$timeline = array_merge($current['activity'],$mail);
					usort($timeline,static fn($a,$b)=>strcmp($b['created'],$a['created']));
					$current['activity'] = array_slice($timeline,0,50);
				}
			}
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
