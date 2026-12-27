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
			$rows = $this->db->query("SELECT order_id FROM " . DB_PREFIX . "ocn_quick_order WHERE order_id IN (" . implode(',', $ids) . ")")->rows;
		} catch (\Exception $error) {
			// A missing receipt table must not block access to the shop's orders.
			$this->log->write('Quick order badges unavailable: ' . $error::class);
			return;
		}
		if (!$rows) return;

		$quick = array_fill_keys(array_column($rows, 'order_id'), true);
		$this->load->language('extension/ocn_quick_order/module/quick_order', 'ocn_quick_order');
		$label = htmlspecialchars($this->language->get('ocn_quick_order_text_order_badge'), ENT_QUOTES, 'UTF-8');
		foreach ($data['orders'] as $index => $order) {
			if (isset($quick[(int)($order['order_id'] ?? 0)])) {
				$data['orders'][$index]['order_status'] .= ' <span class="badge text-bg-primary">' . $label . '</span>';
			}
		}
	}
}
