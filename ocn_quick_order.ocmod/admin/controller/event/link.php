<?php
namespace Opencart\Admin\Controller\Extension\OcnQuickOrder\Event;

class Link extends \Opencart\System\Engine\Controller {
	private const KEY = 'ocn_quick_order_destination';

	// Store only a numeric destination. Core login and any additional
	// authentication steps must complete before the dashboard is reached.
	public function remember(string &$route, array &$data): void {
		$query = $this->request->get;
		unset($this->session->data[self::KEY]);
		if (($query['route'] ?? '') !== 'common/login') return;
		$id = filter_var($query['quick_order_id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		if ($id) $this->session->data[self::KEY] = [$id, time() + 600];
	}

	public function open(string &$route, array &$args): void {
		if (!isset($this->session->data[self::KEY])) return;
		[$id, $expires] = $this->session->data[self::KEY];
		unset($this->session->data[self::KEY]);
		$token = $this->session->data['user_token'] ?? '';
		if ($expires < time() || !$token || ($this->request->get['user_token'] ?? '') !== $token
			|| !$this->user->isLogged() || !$this->user->hasPermission('access', 'sale/order')) return;

		$this->response->redirect($this->url->link('sale/order.info', 'user_token=' . $token . '&order_id=' . (int)$id, true));
	}
}
