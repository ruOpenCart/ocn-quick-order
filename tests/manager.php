<?php
// php tests/manager.php [path-to-upload]. No network, real OpenCart Mail wrapper.
namespace Opencart\System\Library\Mail {
	class Capture {
		public static array $messages = [];
		public static array $events = [];
		public function __construct(private array $options) {}
		public function send(): bool {
			self::$events[] = 'send';
			self::$messages[] = $this->options;
			return match ($this->options['to']) {
				'fail@example.test' => false,
				'throw@example.test' => throw new \Exception('private response'),
				'warn@example.test' => trigger_error('private warning', E_USER_WARNING),
				default => true
			};
		}
	}
}

namespace {
	use Opencart\System\Library\Mail\Capture;
	use Opencart\System\Engine\Registry;
	use Opencart\System\Engine\Config;
	use Opencart\Catalog\Model\Extension\OcnQuickOrder\Module\QuickOrder;
	use Opencart\Admin\Controller\Extension\OcnQuickOrder\Event\Link;

	const DB_DATABASE = 'test';
	const DB_PREFIX = 'oc_';
	$core = $argv[1] ?? dirname(__DIR__, 3) . '/upload';
	$package = dirname(__DIR__) . '/ocn_quick_order.ocmod';
	foreach (['engine/registry','engine/config','engine/model','engine/controller','library/mail'] as $file) require "$core/system/$file.php";
	foreach (['system/library/visibility','system/library/appearance','system/library/fields','system/library/schedule','system/library/product_error','system/library/journal','system/library/manager','system/library/protection','catalog/model/module/quick_order','admin/controller/event/link'] as $file) require "$package/$file.php";
	set_error_handler(static function ($level, $message) { throw new ErrorException($message); });
	function verify(bool $ok, string $label): void {
		if (!$ok) throw new RuntimeException($label);
		echo "OK $label\n";
	}

	// Deterministic dependencies for the actual form, quote, submit and replay paths.
	class Store {
		public array $data = ['currency' => 'USD'];
		public array $settings = ['module_quick_order_status'=>1, 'module_quick_order_order_status_id'=>1, 'module_quick_order_information_id'=>1];
		public array $server = [], $get = [], $log = [], $receipt = [], $redirects = [];
		public bool $access = true, $history = true;
		public string $locale = 'en-gb';
		public function model($route) { return $this; }
		public function getSetting($group, $store) { return $this->settings; }
		public bool $privacyInstalled = false;
		public function getExtensionByCode($type, $code) {
			if ($code === 'privacy' && !$this->privacyInstalled) return [];
			return ['extension'=>'ocn_' . $code];
		}
		public function getExtensionsByType($type) { return [['extension'=>'opencart','code'=>'sub_total'],['extension'=>'opencart','code'=>'total']]; }
		public string $policy = 'Text';
		public function getInformation($id) { return ['title'=>'Policy','description'=>$this->policy]; }
		public function getOrderStatus($id) { return true; }
		public function getLanguage($id) { return ['code'=>$this->locale,'status'=>1]; }
		public function getCurrencyByCode($code) { return ['currency_id'=>1,'code'=>$code,'value'=>1,'decimal_place'=>2]; }
		public function has($key) { return true; }
		public function isLogged() { return true; }
		public function getId() { return 1; }
		public function getFirstName() { return 'QA'; }
		public function getTelephone() { return '2025550101'; }
		public function getEmail() { return 'buyer@example.test'; }
		public function getProduct($id) { return ['product_id'=>$id,'master_id'=>0,'name'=>'Cup','model'=>'C','quantity'=>5,'minimum'=>1,'tax_class_id'=>0,'reward'=>0]; }
		public function getSubscriptions($id) { return []; }
		public function getOptions($id) { return []; }
		public function calculate($price) { return $price; }
		public function format($price) { return '$' . $price; }
		public function write($message) { $this->log[] = $message; }
		public function addOrder($order) { return 42; }
		public function addHistory($id, $status, $comment, $notify) {
			if ($notify) throw new RuntimeException('Customer notification');
			return $this->history;
		}
		public function countAffected() { return 1; }
		public function query($sql) {
			$row = match (true) {
				str_contains($sql, 'GET_LOCK') => ['acquired'=>1],
				str_contains($sql, 'SELECT order_id,phone_hash') => $this->receipt,
				str_contains($sql, 'SELECT master_id') => ['master_id'=>0],
				str_contains($sql, 'p.price AS base') => ['base'=>10,'type'=>null,'price'=>null],
				default => []
			};
			if ($sql === 'COMMIT') {
				Capture::$events[] = 'commit';
				$this->receipt = ['order_id'=>42,'phone_hash'=>hash_hmac('sha256', $this->getTelephone(), 'test')];
			}
			if (str_contains($sql, 'RELEASE_LOCK')) Capture::$events[] = 'release';
			return (object)['row'=>$row,'num_rows'=>count($row)];
		}
		public function hasPermission($type, $route) { return $route === 'sale/order' && $this->access; }
		public function link($route, $args) { return "$route?$args"; }
		public function redirect($url) { $this->redirects[] = $url; }
	}
	$r = new Registry();
	$s = new Store();
	foreach (['session','load','request','customer','model_setting_extension','model_setting_setting','model_catalog_information',
		'model_localisation_order_status','model_localisation_language','model_localisation_currency','model_catalog_product',
		'currency','db','tax','model_checkout_order','factory','log','user','response','url'] as $key) $r->set($key, $s);
	$r->set('config', $config = new Config());
	$r->set('language', $lang = new Config());
	foreach (['module_quick_order_status'=>1,'total_sub_total_status'=>1,'total_total_status'=>1,'config_encryption'=>'test',
		'config_email'=>'shop@example.test','config_name'=>'Shop','config_mail_engine'=>'Capture'] as $key=>$value) $config->set($key, $value);
	$model = new QuickOrder($r);
	if (($argv[2] ?? '')==='--delivery') {
		require __DIR__.'/delivery.php';
		exit;
	}
	if (isset($argv[2]) && $argv[2] === '--protection') {
		require __DIR__ . '/protection.php';
		exit;
	}
	function submitTest(string $email = ''): array {
		global $model, $s, $config, $lang, $package;
		$s->receipt = Capture::$messages = Capture::$events = $s->log = [];
		$config->set('config_language', $s->locale);
		require "$package/catalog/language/$s->locale/module/quick_order.php";
		foreach ($_ as $key=>$value) $lang->set($key, $value);
		$post = ['email'=>$email,'quick_order_token'=>$model->form(1)['token'],'name'=>'QA','telephone'=>$s->getTelephone(),'agree'=>'1','product_id'=>1,'quantity'=>2];
		$post['signature'] = $model->process($post, false)['signature'];
		$first = $model->process($post, true);
		if ($first !== ['order_id'=>42] || $first !== $model->process($post, true)) throw new RuntimeException('Receipt mismatch');
		return Capture::$messages;
	}
	verify(!submitTest(), 'old settings keep notifications disabled');
	$restock = new \Opencart\System\Library\Extension\OcnQuickOrder\Manager($r);
	verify(!$restock->restock('buyer@example.test','https://shop.example.test/index.php?token=hidden',40,[]),'restock rejects query parameters from store URL');
	verify($restock->restock('buyer@example.test','https://shop.example.test/index.php',40,[]) &&
		str_contains(Capture::$messages[0]['text'],'https://shop.example.test/index.php?route=product/product&product_id=40'),'captured restock contains direct product link');
	Capture::$messages = Capture::$events = [];
	$s->receipt = [];
	$s->settings['module_quick_order_fields'] = \Opencart\System\Library\Extension\OcnQuickOrder\Fields::defaults();
	$s->settings['module_quick_order_fields']['callback_time'] = ['enabled'=>1, 'required'=>1, 'sort_order'=>30];
	$s->settings['module_quick_order_schedule'] = ['enabled'=>1] + \Opencart\System\Library\Extension\OcnQuickOrder\Schedule::defaults();
	$form = $model->form(1);
	$slots = $form['fields']['callback_time']['slots'];
	$date = array_key_last($slots);
	$post = ['quick_order_token'=>$form['token'],'name'=>'QA','telephone'=>$s->getTelephone(),'agree'=>'1','product_id'=>1,'quantity'=>2];
	$post['signature'] = $model->process($post, false)['signature'];
	foreach (['', '01.01.2001 09:00', $date . ' 01:00–02:00 UTC+00:00'] as $bad) {
		verify(isset($model->process($post + ['callback_time'=>$bad], true)['error']['callback_time']) && !$s->receipt, 'required, expired or forged slot refused');
	}
	$post['callback_time'] = $date . ' ' . $slots[$date][0];
	$s->settings['module_quick_order_schedule']['step'] = 30;
	try {
		$model->process($post, true);
		throw new RuntimeException('Stale schedule accepted');
	} catch (DomainException $error) {
		verify($error->getMessage() === 'form_changed', 'schedule change invalidates an open form');
	}
	$s->settings['module_quick_order_schedule']['step'] = 60;
	verify($model->process($post, true) === ['order_id'=>42], 'listed interval accepted');
	$s->settings['module_quick_order_schedule']['enabled'] = 0;
	verify($model->process($post, true) === ['order_id'=>42], 'confirmed order replay survives schedule change');
	unset($s->settings['module_quick_order_fields'], $s->settings['module_quick_order_schedule']);
	$s->settings['module_quick_order_customer_status'] = '1';
	verify(!submitTest('buyer@example.test'), 'hidden email ignored');
	$s->settings['module_quick_order_fields'] = \Opencart\System\Library\Extension\OcnQuickOrder\Fields::defaults();
	$s->settings['module_quick_order_fields']['email']['enabled'] = 1;
	verify(!submitTest(), 'optional blank email skipped');
	foreach (['en-gb'=>'quick order #42', 'ru-ru'=>'заявку №42'] as $locale=>$expected) {
		$s->locale = $locale;
		$m = submitTest('buyer@example.test');
		verify(count($m) === 1 && $m[0]['to'] === 'buyer@example.test' && str_contains($m[0]['text'], $expected)
			&& !preg_match('/@|admin|token|QA/', $m[0]['text']), "$locale customer receipt without personal details on replay");
	}
	$s->locale = 'en-gb';
	submitTest('throw@example.test');
	verify(count($s->log) === 1 && !str_contains(implode('', $s->log), 'private'), 'customer failure redacted');
	unset($s->settings['module_quick_order_customer_status'], $s->settings['module_quick_order_fields']);
	$s->settings += ['module_quick_order_manager_status'=>1, 'module_quick_order_manager_emails'=>'one@example.test, ONE@example.test',
		'module_quick_order_manager_url'=>'https://shop.example.test/admin/index.php'];
	$m = submitTest();
	verify(Capture::$events === ['commit','release','send','release'], 'only after commit and unlock, never on retry');
	verify(count($m) === 1 && $m[0]['to'] === 'one@example.test' && str_contains($m[0]['text'], 'Quick order #42'), 'one manager message, no buyer');
	verify(str_contains($m[0]['text'], 'common/login&quick_order_id=42') && !str_contains($m[0]['text'], 'token'), 'token-free link');
	$s->locale = 'ru-ru';
	verify(str_contains(submitTest()[0]['text'], 'Быстрый заказ №42'), 'Russian default');
	$s->settings['module_quick_order_manager_templates'] = ['ru-ru'=>'{store} {quantity} {product} {total} {link}'];
	$s->settings['module_quick_order_manager_url'] .= '?user_token=invalid';
	verify(submitTest()[0]['text'] === 'Shop 2 Cup $20', 'custom template, unsafe link omitted');
	$s->settings['module_quick_order_manager_emails'] = 'throw@example.test,fail@example.test,warn@example.test,ok@example.test';
	$m = submitTest();
	verify(count($m) === 4 && $m[3]['to'] === 'ok@example.test' && count($s->log) === 3, 'exception, false and warning do not cancel order or skip next recipient');
	verify(!preg_match('/private|@|202555/', implode('', $s->log)), 'no contacts or raw transport messages in log');
	$s->history = false;
	try {
		submitTest();
		throw new RuntimeException('Missing rollback');
	} catch (RuntimeException $e) {
		verify($e->getMessage() === 'Order history creation failed' && !Capture::$messages, 'no mail after rollback');
	}
	$link = new Link($r);
	$route = '';
	$args = [];
	$s->data['user_token'] = 'session';
	foreach ([false, true] as $s->access) {
		$s->get = ['route'=>'common/login','quick_order_id'=>'42'];
		$link->remember($route, $args);
		$s->get = ['user_token'=>'session'];
		$link->open($route, $args);
		$link->open($route, $args);
		verify(count($s->redirects) === (int)$s->access, $s->access ? 'one-time redirect' : 'permission check');
	}
	verify($s->redirects[0] === 'sale/order.info?user_token=session&order_id=42', 'fixed destination after login');

	require "$package/admin/model/quick_order.php";
	$editor = new class($r) extends \Opencart\Admin\Model\Extension\OcnQuickOrder\QuickOrder {
		public array $attempts = [];
		public function orderPreview(int $store, int $event): array {
			return $store === 0 && $event === 9 ? ['items' => 'Demo × 2'] : [];
		}
		public function resend(int $store, int $event): string {
			$this->attempts[] = [$store, $event];
			return count($this->attempts) === 1 ? 'sent' : 'busy';
		}
		public function choices(int $storeId): array { return ['order_status_id'=>[1=>'Call'],'information_id'=>[1=>'Policy'],'privacy'=>0]; }
	};
	$r->set('model_setting_setting', new class {
		private array $flags = ['ocn_quick_order_data_purge_on_uninstall' => 1];
		public function getValue(string $key) { return $this->flags[$key] ?? null; }
		public function editSetting(string $group, array $flags): void { $this->flags = $flags; }
	});
	verify(!$editor->purge(), 'legacy purge cannot delete new consent links');
	$editor->setPurge(true);
	verify($editor->purge(), 'new purge confirmation accepted');
	$editor->setPurge(false);
	verify(!$editor->purge(), 'purge can be revoked');
	$_ = [];
	require "$package/admin/language/en-gb/module/quick_order.php";
	foreach ($_ as $key=>$value) $lang->set($key, $value);
	$valid = ['module_quick_order_manager_url'=>'https://example.test/desk/index.php'] + $s->settings;
	verify(isset($editor->validate(['module_quick_order_customer_status'=>'1'] + $valid, 0)['warning']), 'reject receipts without an email field');
	verify(!$editor->validate($valid, 0), 'valid manager settings');
	foreach ([
		['emails',''], ['emails',"qa@example.test\r\nBcc: a@example.test"], ['emails',str_repeat('qa@example.test,', 10) . 'last@example.test'],
		['url','https://example.test/admin/index.php?user_token=invalid'], ['url','https://example.test/../index.php'],
		['url','http://example.test/admin/index.php'], ['templates',['ru-ru'=>'{unknown}']], ['templates',['en-gb'=>str_repeat('x',4001)]]
	] as [$key,$bad]) {
		verify((bool)$editor->validate(['module_quick_order_manager_' . $key=>$bad] + $valid, 0), "reject invalid $key");
	}

	require "$package/admin/controller/module/quick_order.php";
	$r->set('model_extension_ocn_quick_order_quick_order', $editor);
	$controller = new Opencart\Admin\Controller\Extension\OcnQuickOrder\Module\QuickOrder($r);
	$admin = new class {
		public array $get = ['store_id'=>'0','user_token'=>'test'];
		public array $post = [], $server = ['REQUEST_METHOD'=>'POST'], $headers = [];
		public bool $modify = true, $orders = true;
		public array $result = [];
		public function language($route) {}
		public function model($route) {}
		public function hasPermission($type, $route) { return $route === 'sale/order' ? $this->orders : ($type === 'access' || $this->modify); }
		public function addHeader($header) { $this->headers[] = $header; }
		public function setOutput($output) { $this->result = json_decode($output, true, 512, JSON_THROW_ON_ERROR); }
	};
	foreach (['user','request','response','load'] as $key) $r->set($key, $admin);
	$s->data['user_token'] = 'test';
	$resend = static function ($event = '9', $ack = '1') use ($admin, $controller) {
		$admin->post = compact('event', 'ack') + ['email'=>'ignored@example.test'];
		$admin->result = [];
		$controller->resend();
		return $admin->result;
	};
	$inspect = static function ($event) use ($admin, $controller) {
		$admin->post = ['event' => $event, 'order_id' => '123'];
		$admin->result = [];
		$controller->orderPreview();
		return $admin->result;
	};
	$admin->orders = false;
	verify(isset($inspect('9')['error']), 'order preview requires sale/order access');
	verify(isset($resend()['error']), 'resend requires access to orders');
	$admin->orders = true;
	$admin->modify = false;
	verify(isset($resend()['error']), 'resend requires modify permission');
	verify($inspect('9') === ['details' => ['items' => 'Demo × 2']], 'read-only preview by event');
	verify(isset($inspect('10')['error'], $inspect(['9'])['error'], $inspect('4294967296')['error']), 'missing or invalid preview event');
	unset($admin->get['store_id']);
	verify(isset($inspect('9')['error']), 'preview requires explicit store');
	$admin->get['store_id'] = '0';
	$admin->modify = true;
	verify(isset($resend('9','0')['error'], $resend('0')['error'], $resend(['9'])['error']) && !$editor->attempts, 'reject unconfirmed or invalid events');
	verify(isset($resend()['success']) && $editor->attempts === [[0,9]], 'resend by store and event only');
	verify($resend()['error'] === $lang->get('error_resend_busy'), 'resend cooldown shown');
	$draft = static function ($code, $template = '', $url = '') use ($admin, $controller) {
		$admin->post = compact('code','template','url');
		$admin->result = [];
		$controller->previewMail();
		return $admin->result;
	};
	$admin->modify = false;
	verify(is_string($draft('en-gb')['error']), 'read-only access rejected');
	$admin->modify = true;
	$admin->get['user_token'] = 'invalid';
	verify(isset($draft('en-gb')['error']), 'wrong session token rejected');
	$admin->get['user_token'] = 'test';
	$admin->server['REQUEST_METHOD'] = 'GET';
	verify(isset($draft('ru-ru')['error']), 'preview requires POST');
	$admin->server['REQUEST_METHOD'] = 'POST';
	verify(isset($draft('../en-gb')['error']) && isset($draft(['ru-ru'])['error']), 'only supported languages');
	verify(isset($draft('ru-ru', ['bad'])['error']) && isset($draft('ru-ru', '{bad}')['error']), 'validate draft type and placeholders');
	verify(isset($draft('en-gb',str_repeat('x',4001))['error']), 'reject too long draft');
	verify(isset($draft('en-gb','{link}','https://example.test/index.php?user_token=bad')['error']), 'reject unsafe URL');
	$en = $draft('en-gb');
	$ru = $draft('ru-ru');
	verify(str_contains($en['subject'],'Quick order #123') && str_contains($en['body'],'Store pickup'), 'default English preview');
	verify(str_contains($ru['subject'],'Быстрый заказ №123') && str_contains($ru['body'],'Самовывоз'), 'default Russian preview');
	$body = $draft('ru-ru', "  {name} &amp; {quantity}\r\n{options} {link} ")['body'];
	verify($body === "Анна & 2\nРазмер — M", 'same normalization as save, link omitted');
	$body = $draft('en-gb', implode(' ', $editor::MANAGER_TAGS), 'https://shop.example.test/admin/index.php')['body'];
	verify(!str_contains($body,'{') && str_contains($body,'quick_order_id=123') && !str_contains($body,'token'), 'all placeholders and link');
	verify(in_array('Cache-Control: no-store', $admin->headers) && !Capture::$messages, 'no cache or mail');
}
