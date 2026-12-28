<?php
use Opencart\System\Library\Extension\OcnQuickOrder\Schedule;

require __DIR__ . '/../ocn_quick_order.ocmod/system/library/schedule.php';

function checkSchedule(bool $ok, string $case): void {
	if (!$ok) throw new RuntimeException($case);
	echo "OK $case\n";
}

$now = new DateTimeImmutable('2026-12-28 10:00:00', new DateTimeZone('Asia/Kolkata'));
$default = Schedule::read([]);
checkSchedule(!Schedule::slots($default, $now), 'legacy free text by default');
$hours = ['enabled' => '1', 'step' => '30', 'days' => [1 => '09:00-11:10'] + array_fill(2, 6, '')];
$read = static fn($data) => Schedule::read([Schedule::KEY => $data]);
$settings = $read($hours);
checkSchedule($settings['step'] === 30 && $settings['enabled'] === 1, 'normalize form values');
$slots = Schedule::slots($settings, $now);
checkSchedule($slots['28.12.2026'] === ['10:30–11:00 UTC+05:30'], 'future starts and whole intervals only');
checkSchedule(count($slots) === 2 && count($slots['04.01.2027']) === 4, 'weekdays, weekend and year boundary');
checkSchedule(count(Schedule::slots($settings, $now->modify('+30 minutes'))) === 1, 'expire at start');
foreach (['9:00-18:00','22:00-08:00','09:00-09:20','09:60-11:00','00:00-24:00','','<script>',[]] as $i=>$bad) {
	$data = $hours;
	$data['days'][1] = $bad;
	checkSchedule($read($data) === null, "reject invalid hours $i");
}
foreach (['enabled'=>2,'step'=>'15','days'=>[],'extra'=>true] as $key=>$bad) {
	checkSchedule($read([$key=>$bad]+$hours) === null, "reject invalid $key");
}
$zone = new DateTimeZone('Europe/Berlin');
$settings['days'][7] = '01:00-04:00';
$spring = Schedule::slots($settings, new DateTimeImmutable('2026-03-29 00:00', $zone));
checkSchedule($spring['29.03.2026'] === ['01:00–01:30 UTC+01:00','03:00–03:30 UTC+02:00','03:30–04:00 UTC+02:00'], 'skip spring clock gap');
$fall = Schedule::slots($settings, new DateTimeImmutable('2026-10-25 00:00', $zone));
checkSchedule(count($fall['25.10.2026']) === 5 && count(array_unique($fall['25.10.2026'])) === 5, 'no duplicates during autumn clock change');
