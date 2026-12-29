<?php
// php tests/visibility.php
use Opencart\System\Library\Extension\OcnQuickOrder\Visibility;

require __DIR__ . '/../ocn_quick_order.ocmod/system/library/visibility.php';

$count = 0;
function check(bool $ok): void {
	global $count;
	$count++;
	if (!$ok) throw new RuntimeException("Visibility test $count failed");
}

check(Visibility::read([]) === Visibility::defaults());
foreach (['product/product' => 'product', '' => 'home', 'common/home' => 'home', 'product/category' => 'category',
	'product/search' => 'search', 'product/special' => 'special', 'product/manufacturer.info' => 'manufacturer',
	'account/wishlist' => 'wishlist', 'extension/example/page' => 'other'] as $route => $section) {
	check(Visibility::section($route) === $section);
}
$read = static fn(array $patch) => Visibility::read([Visibility::KEY => $patch + Visibility::defaults()]);
foreach ([['sections' => []], ['sections' => ['home', 'home']], ['sections' => ['fake']], ['sections' => [[]]],
	['mode' => 'invalid'], ['mode' => 'exclude'], ['mode' => 'include', 'products' => ', '], ['extra' => 1],
	['products' => ['1']], ['categories' => '1.5'], ['categories' => '1)'], ['products' => '-1'], ['products' => '0'],
	['products' => '2147483648'], ['products' => implode(',', range(1, 201))], ['categories' => str_repeat('1 ', 1201)]] as $patch) {
	check($read($patch) === null);
}
check($read(['products' => implode(',', range(1, 200))]) !== null);
$rules = $read(['mode' => 'include', 'products' => "35, 35\n40", 'categories' => '18, 24']);
check($rules['products'] === '35,40' && $rules['categories'] === '18,24');
$ids = [35, 40, 41, 43];
$calls = 0;
$lookup = static function (array $products, string $categories) use ($ids, &$calls): array {
	check($products === $ids && $categories === '18,24');
	$calls++;
	return ['40', '43'];
};
check(Visibility::filter($rules, $ids, $lookup) === [35, 40, 43]);
$rules['mode'] = 'exclude';
check(Visibility::filter($rules, $ids, $lookup) === [41]);
$rules['categories'] = '';
check(Visibility::filter($rules, $ids, $lookup) === [41, 43]);
check(Visibility::filter(Visibility::defaults(), $ids, $lookup) === $ids);
check($calls === 2);
echo "OK visibility $count\n";
