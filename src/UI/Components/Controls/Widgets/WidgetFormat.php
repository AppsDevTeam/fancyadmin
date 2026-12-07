<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\UI\Components\Controls\Widgets;

final class WidgetFormat
{
	/** Číslo po česku (mezera mezi tisíci, desetinná čárka), text beze změny. */
	public static function value(int|float|string|null $value): string
	{
		if ($value === null) {
			return '';
		}
		if (is_string($value)) {
			return $value;
		}
		$decimals = is_float($value) && floor($value) !== $value ? 2 : 0;

		return number_format($value, $decimals, ',', "\u{a0}");
	}

	/**
	 * Podíl 0–1 jako celé procento pro třídy fa-widgets-width-* a fa-widgets-grow-* (atribut style by CSP
	 * bez 'unsafe-inline' ve style-src zablokovala). Nenulový podíl dá aspoň 1, aby úplně nezmizel.
	 */
	public static function percent(float $ratio): int
	{
		return $ratio > 0 ? max(1, min(100, (int) round($ratio * 100))) : 0;
	}

	/** Ikona Font Awesome: holé jméno dostane `fa-solid`, plné třídy (`fa-regular fa-box`) zůstanou. */
	public static function icon(string $icon): string
	{
		return str_starts_with($icon, 'fa-') ? $icon : 'fa-solid fa-' . $icon;
	}
}
