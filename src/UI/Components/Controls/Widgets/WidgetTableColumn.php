<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\UI\Components\Controls\Widgets;

/**
 * Sloupec widgetu `table`; číselný se formátuje a zarovná doprava i s hlavičkou. `wrap` zalomí dlouhý text
 * (tabulka má jinak jako gridy `white-space: nowrap` a dlouhý text by ji roztáhl do šířky). `group` je nadpis
 * skupiny nad sloupcem - sousední sloupce se stejnou skupinou mají jeden společný („Realizované · tržba“)
 * v pásu nad záhlavím, `groupTone` jeho barva (zelená tržba, oranžová rezervace, červená zrušené…).
 * `hint` je bublina na záhlaví sloupce, `groupHint` na nadpisu skupiny (definice pojmu, bez ikonky - stačí ho
 * uvést u jednoho sloupce skupiny).
 */
final class WidgetTableColumn
{
	public function __construct(
		public readonly string $label,
		public readonly bool $numeric = false,
		public readonly bool $wrap = false,
		public readonly ?string $group = null,
		public readonly ?WidgetTone $groupTone = null,
		public readonly ?string $hint = null,
		public readonly ?string $groupHint = null,
	) {
	}
}
