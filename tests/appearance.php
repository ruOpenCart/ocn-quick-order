<?php
// php tests/appearance.php
use Opencart\System\Library\Extension\OcnQuickOrder\Appearance;

require __DIR__ . '/../ocn_quick_order.ocmod/system/library/appearance.php';

function checkDesign(bool $condition, string $case): void {
	if (!$condition) throw new RuntimeException($case);
	echo "OK $case\n";
}

$key = 'module_quick_order_appearance';
$defaults = Appearance::read([]);
checkDesign($defaults['style'] === 'outline' && $defaults['icon'] === 'bolt'
	&& $defaults['width'] === 'normal' && $defaults['corners'] === 'default', 'legacy settings');
foreach (Appearance::OPTIONS as $field => $options) {
	foreach ($options as $value) {
		checkDesign(Appearance::read([$key => [$field => $value]])[$field] === $value, "$field $value");
	}
}
$layout = Appearance::LAYOUT_KEY;
checkDesign(Appearance::layout([]) === ['size'=>'standard','align'=>'stretch','product'=>'below','listing'=>'usual'], 'legacy placement');
foreach (Appearance::LAYOUT as $field => $choices) {
	foreach ($choices as $choice) {
		$stored = Appearance::layout([$layout => [$field => $choice]]);
		checkDesign($stored[$field] === $choice && Appearance::layout([$layout => $stored]) === $stored, "$field $choice");
	}
}
foreach ([null, 'wide', ['size'=>[]], ['align'=>'left'], ['product'=>'<a>'], ['listing'=>'foo'], ['css'=>'none']] as $index => $bad) {
	checkDesign(Appearance::layout([$layout => $bad]) === null, "reject invalid placement $index");
}
$values = ['button' => ['ru-ru' => ' Заказать ', 'en-gb' => 'Tea &amp; coffee'], 'title' => ['ru-ru' => str_repeat('Я', 60)]];
$style = Appearance::read([$key => $values], true);
checkDesign($style['button'] === ['ru-ru' => 'Заказать', 'en-gb' => 'Tea & coffee']
	&& $style['title']['en-gb'] === '' && mb_strlen($style['title']['ru-ru']) === 60, 'locales, request decoding and length');
checkDesign(Appearance::read([$key => $style]) === $style, 'history round trip');
checkDesign(Appearance::read([$key => ['title' => ['en-gb' => "\u{00a0}\u{200b}"]]]) === $defaults, 'blank label fallback');
foreach ([null, false, 'text', ['style' => 'red'], ['icon' => 'bolt fa-x'], ['corners' => []], ['width' => 50],
	['css' => 'display:none'], ['title' => false], ['button' => ['ru-ru' => []]], ['button' => ['fr-fr' => 'oui']],
	['title' => ['ru-ru' => str_repeat('Я', 61)]], ['title' => ['en-gb' => '<svg>']], ['button' => ['en-gb' => "a\nb"]]] as $index => $bad) {
	checkDesign(Appearance::read([$key => $bad]) === null, "reject invalid preset or label $index");
}
checkDesign(Appearance::read([$key => ['title' => ['en-gb' => '&lt;svg&gt;']]], true) === null, 'encoded markup');
