<?php
namespace Opencart\Catalog\Controller\Extension\OcnQuickOrder\Event;

use Opencart\System\Library\Extension\OcnQuickOrder\Visibility;
use DomainException;
use Opencart\System\Library\Extension\OcnQuickOrder\Appearance;

/**
 * Class Button
 *
 * Puts the "Buy in one click" button and its dialog on the product page of any theme: the standard one and AI Simple.
 * Both templates keep the purchase form with the id "form-product"; the button is added right after it.
 *
 * @package Opencart\Catalog\Controller\Extension\OcnQuickOrder\Event
 */
class Button extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'extension/ocn_quick_order/module/quick_order';

	/**
	 * Event: before the product page controller. The header is built before the template, so the style and the script
	 * are registered here, while the document is still open.
	 *
	 * @param string            $route
	 * @param array<int, mixed> $args
	 *
	 * @return void
	 */
	public function assets(string &$route, array &$args): void {
		if (!$this->config->get('module_quick_order_status')) {
			return;
		}

		$path = 'extension/ocn_quick_order/catalog/view/';
		$this->document->addStyle($path . 'stylesheet/quick_order.css?v=' . $this->revision('stylesheet/quick_order.css'));
		$this->document->addScript($path . 'javascript/quick_order.js?v=' . $this->revision('javascript/quick_order.js'));
	}

	/**
	 * Event: after the template of the product page.
	 *
	 * @param string               $route
	 * @param array<string, mixed> $data
	 * @param string               $output
	 *
	 * @return void
	 */
	public function inject(string &$route, array &$data, string &$output): void {
		$id = (int)($data['product_id'] ?? 0);

		if ($id < 1 || !$this->config->get('module_quick_order_status') || str_contains($output, 'id="ocn-quick-order-open"')
			|| str_contains($output, 'id="ocn-quick-order-note"')
			|| !preg_match('~<form\b[^>]*\bid="form-product"[^>]*>.*?</form>~s', $output, $match, PREG_OFFSET_CAPTURE)) {
			return;
		}

		$this->load->model(self::ROUTE);

		try {
			$form = $this->model_extension_ocn_quick_order_module_quick_order->form($id);
		} catch (DomainException $error) {
			$key = $error->getMessage();
			if (in_array($key, ['unsupported', 'unavailable', 'stock_option'], true)) {
				$this->load->language(self::ROUTE, 'ocn_quick_order');
				$text = $this->language->all('ocn_quick_order');
				$reason = $text[$key === 'unsupported' ? 'error_unsupported' : 'error_unavailable'];
				$end = $match[0][1] + strlen($match[0][0]);
				$note = '<p class="form-text" id="ocn-quick-order-note">' . htmlspecialchars($reason, ENT_QUOTES, 'UTF-8') . '</p>';
				if ($key==='unavailable' && $this->customer->isLogged() && !empty($this->config->get('module_quick_order_sales')['waitlist'])) {
					$csrf = $this->session->data['qo_wait'] ??= bin2hex(random_bytes(24));
					$url = $this->url->link(self::ROUTE.'.waitlist',['language'=>$this->config->get('config_language')]);
					$note .= '<div data-wait="'.$url.'" data-id="'.$id.'" data-csrf="'.$csrf.'"><button type="button" class="btn btn-primary" value="1">'.htmlspecialchars($text['qo_wait']).'</button> <button class="btn btn-link" type="button" value="0">'.htmlspecialchars($text['qo_stop']).'</button><p role="status"></p></div>';
				}
				$output = substr_replace($output, $note, $end, 0);
			}
			return;
		}

		// Prefixed, so keys such as heading_title do not overwrite those of the page.
		$this->load->language(self::ROUTE, 'ocn_quick_order');
		$text = $this->language->all('ocn_quick_order');
		$params = ['language' => $this->config->get('config_language')];
		$form['quote'] = $this->url->link(self::ROUTE . '.quote', $params);
		$form['submit'] = $this->url->link(self::ROUTE . '.submit', $params);
		$form['policy'] = $this->url->link('information/information', $params + ['information_id' => $form['information_id']]);

		$text['layout'] = $form['layout'];
		$text['appearance'] = $form['appearance'];
		$text['appearance_locale'] = $form['appearance_locale'];
		$button = $this->load->view(self::ROUTE . '_button', $text);
		$dialog = $this->load->view(self::ROUTE, $form + $text);
		[$purchase, $start] = $match[0];
		// Neither the trigger nor the dialog may become part of the cart form.
		$block = $form['layout']['product'] === 'above' ? $button . $purchase : $purchase . $button;
		$output = substr_replace($output, $block . $dialog, $start, strlen($purchase));
	}

	// One inert button template per page. Product data is requested only on click.
	public function listing(string &$route, array &$args, mixed &$output): void {
		if (!is_string($output) || !$this->config->get('module_quick_order_status')
			|| ($this->request->get['route'] ?? '') === 'product/product'
			|| !str_contains($output, '</head>') || str_contains($output, 'ocn-quick-order-list')) return;

		$this->load->model(self::ROUTE);
		try {
			$context = $this->model_extension_ocn_quick_order_module_quick_order->storefront();
		} catch (DomainException) {
			return;
		}

		$this->load->language(self::ROUTE, 'ocn_quick_order');
		$text = $this->language->all('ocn_quick_order');
		$text['layout'] = Appearance::layout($context['settings']) ?? Appearance::layout([]);
		$text['appearance'] = Appearance::read($context['settings']) ?? Appearance::read([]);
		$text['appearance_locale'] = $context['code'];
		$section = Visibility::section((string)($this->request->get['route'] ?? ''));
		$basket = ($this->request->get['route'] ?? '') === 'checkout/cart'
			&& !empty(\Opencart\System\Library\Extension\OcnQuickOrder\Workflow::read($context['settings'])['cart']);
		if ($basket) {
			$section = 'cart';
			$text['basket'] = true;
		}
		$rules = Visibility::read($context['settings']);
		if (!$rules || (!$basket && !in_array($section, $rules['sections'], true))) return;
		$params = ['language' => $context['code'], 'section' => $section];
		$text['listing'] = $this->url->link(self::ROUTE . '.form', $params);
		if ($rules['mode'] !== 'all') $text['visibility_url'] = $this->url->link(self::ROUTE . '.visible', $params);
		$path = 'extension/ocn_quick_order/catalog/view/';
		$assets = '<link rel="stylesheet" href="' . $path . 'stylesheet/quick_order.css?v=' . $this->revision('stylesheet/quick_order.css') . '">'
			. '<script defer src="' . $path . 'javascript/quick_order.js?v=' . $this->revision('javascript/quick_order.js') . '"></script>';
		$output = str_replace('</head>', $assets . $this->load->view(self::ROUTE . '_button', $text) . '</head>', $output);
	}

	private function revision(string $file): int {
		return (int)@filemtime(DIR_EXTENSION . 'ocn_quick_order/catalog/view/' . $file);
	}
}
