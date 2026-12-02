<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\UI\Components\Controls\Widgets;

use DateTimeImmutable;
use LogicException;

/**
 * Rozsah vlastního období mřížky (WidgetPeriod::CUSTOM, WidgetGridControl::setCustomPeriod()). WidgetPeriod je enum
 * a datum v sobě nést nemůže - rozsah zvolený v mřížce proto drží tahle třída a WidgetPeriod::CUSTOM->getRange()
 * ho čte. Nastavuje ho mřížka pokaždé, když vrací vlastní období (WidgetGridControl::getPeriod()), takže platí
 * rozsah té mřížky, jejíž období se právě čte.
 */
final class WidgetCustomPeriod
{
	private static ?DateTimeImmutable $from = null;

	/** Výlučný konec (první okamžik po posledním dni) - jako ostatní období. */
	private static ?DateTimeImmutable $to = null;

	/** Formát dat vlastního období v URL a v polích formuláře (`<input type="date">`). */
	public const DATE_FORMAT = 'Y-m-d';

	/**
	 * @param DateTimeImmutable $from první den
	 * @param DateTimeImmutable $lastDay poslední den (včetně)
	 */
	public static function set(DateTimeImmutable $from, DateTimeImmutable $lastDay): void
	{
		self::$from = $from->modify('midnight');
		self::$to = $lastDay->modify('midnight +1 day');
	}

	public static function reset(): void
	{
		self::$from = self::$to = null;
	}

	/** @return array{DateTimeImmutable, DateTimeImmutable} */
	public static function getRange(): array
	{
		if (self::$from === null || self::$to === null) {
			throw new LogicException('Vlastní období (WidgetPeriod::CUSTOM) nemá rozsah - nastavuje ho WidgetGridControl::getPeriod().');
		}
		return [self::$from, self::$to];
	}

	/**
	 * Rozsah z URL / formuláře (`Y-m-d`); neplatné datum nebo „od“ po „do“ = null.
	 *
	 * @return array{DateTimeImmutable, DateTimeImmutable}|null [první den, poslední den]
	 */
	public static function parse(?string $from, ?string $to): ?array
	{
		$parse = static function (?string $value): ?DateTimeImmutable {
			if ($value === null || !preg_match('~^\d{4}-\d{2}-\d{2}$~', $value)) {
				return null;
			}
			$date = DateTimeImmutable::createFromFormat('!' . self::DATE_FORMAT, $value);
			return $date !== false && $date->format(self::DATE_FORMAT) === $value ? $date : null;
		};
		[$fromDate, $toDate] = [$parse($from), $parse($to)];

		return $fromDate !== null && $toDate !== null && $fromDate <= $toDate ? [$fromDate, $toDate] : null;
	}
}
