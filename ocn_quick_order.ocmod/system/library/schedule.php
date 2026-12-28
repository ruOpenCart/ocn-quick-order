<?php
namespace Opencart\System\Library\Extension\OcnQuickOrder;

use DateTimeImmutable;

final class Schedule {
	public const KEY = 'module_quick_order_schedule';
	public const STEPS = [30, 60, 120];

	public static function defaults(): array {
		return ['enabled' => 0, 'step' => 60, 'days' => array_fill(1, 5, '09:00-18:00') + [6 => '', 7 => '']];
	}

	/** Empty days are closed. Only complete windows inside the working day are offered. */
	public static function read(array $settings): ?array {
		if (!array_key_exists(self::KEY, $settings)) return self::defaults();
		$data = $settings[self::KEY];
		if (!is_array($data) || count($data) !== 3 || !in_array($data['enabled'] ?? null, [0, 1, '0', '1'], true)
			|| !in_array($data['step'] ?? null, [30, 60, 120, '30', '60', '120'], true)
			|| !is_array($data['days'] ?? null) || count($data['days']) !== 7) return null;

		$days = [];
		$step = (int)$data['step'];
		for ($i = 1; $i <= 7; $i++) {
			$day = $data['days'][$i] ?? null;
			if (!is_string($day)) return null;
			$days[$i] = trim($day);
			if ($days[$i] === '') continue;
			if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)-([01]\d|2[0-3]):([0-5]\d)$/D', $days[$i], $m)
				|| ($m[3] - $m[1]) * 60 + $m[4] - $m[2] < $step) return null;
		}
		if ($data['enabled'] && !array_filter($days)) return null;
		return ['enabled' => (int)$data['enabled'], 'step' => $step, 'days' => $days];
	}

	/** Use the storefront timezone. Include the same weekday next week even after closing time. */
	public static function slots(array $schedule, DateTimeImmutable $now): array {
		if (!$schedule['enabled']) return [];
		$slots = [];
		$step = $schedule['step'];
		$day = $now->setTime(12, 0);
		for ($i = 0; $i <= 7; $i++, $day = $day->modify('+1 day')) {
			$hours = $schedule['days'][(int)$day->format('N')];
			if ($hours === '') continue;
			[$from, $to] = explode('-', $hours);
			$start = (int)substr($from, 0, 2) * 60 + (int)substr($from, 3);
			$end = (int)substr($to, 0, 2) * 60 + (int)substr($to, 3);
			for ($t = $start; $t + $step <= $end; $t += $step) {
				$a = $day->setTime(intdiv($t, 60), $t % 60);
				$b = $day->setTime(intdiv($t + $step, 60), ($t + $step) % 60);
				// Skip clocks shifted by daylight saving and intervals crossing a change of offset.
				if ($a <= $now || $a->format('H:i') !== sprintf('%02d:%02d', intdiv($t, 60), $t % 60)
					|| $a->getOffset() !== $b->getOffset() || $b->getTimestamp() - $a->getTimestamp() !== $step * 60) continue;
				$slots[$a->format('d.m.Y')][] = $a->format('H:i') . '–' . $b->format('H:i') . ' UTC' . $a->format('P');
			}
		}
		return $slots;
	}
}
