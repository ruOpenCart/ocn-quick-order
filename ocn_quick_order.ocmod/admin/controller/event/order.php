<?php
namespace Opencart\Admin\Controller\Extension\OcnQuickOrder\Event;

class Order extends \Opencart\System\Engine\Controller {
	/** The same order list template serves initial loads, filters and AJAX pagination. */
	public function badge(string &$route, array &$data): void {
		if (empty($data['orders'])) return;

		$ids = array_filter(array_map('intval', array_column($data['orders'], 'order_id')), static fn($id) => $id > 0);
		if (!$ids) return;

		// The receipt survives a change of status or comment. Read only the IDs on this page.
		try {
			$table = DB_PREFIX . 'ocn_quick_order';
			$rows = $this->db->query("SELECT r.order_id,c.consent_id FROM $table r
				LEFT JOIN {$table}_consent c ON c.order_id=r.order_id AND c.store_id=r.store_id
				WHERE r.order_id IN (" . implode(',', $ids) . ")")->rows;
		} catch (\Exception $error) {
			// A missing receipt table must not block access to the shop's orders.
			$this->log->write('Quick order badges unavailable: ' . $error::class);
			return;
		}
		if (!$rows) return;

		$quick = array_column($rows, 'consent_id', 'order_id');
		$this->load->language('extension/ocn_quick_order/module/quick_order', 'ocn_quick_order');
		$label = htmlspecialchars($this->language->get('ocn_quick_order_text_order_badge'), ENT_QUOTES, 'UTF-8');
		foreach ($data['orders'] as $index => $order) {
			$id = (int)($order['order_id'] ?? 0);
			if (array_key_exists($id, $quick)) {
				$data['orders'][$index]['order_status'] .= ' <span class="badge text-bg-primary">' . $label . '</span>';
				if ($quick[$id] !== null) {
					$consent = (int)$quick[$id];
					$text = $consent ? sprintf($this->language->get('ocn_quick_order_text_consent_badge'), $consent)
						: $this->language->get('ocn_quick_order_text_consent_failed');
					$style = $consent ? 'secondary' : 'warning';
					$data['orders'][$index]['order_status'] .= ' <span class="badge text-bg-' . $style . '">' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</span>';
				}
			}
		}
	}
}
