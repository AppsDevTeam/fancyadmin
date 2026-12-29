<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Entities\Traits;

/**
 * Soubor s bodem ořezu fotky (FileImageFocusTrait): bod, který má zůstat vidět, když web fotku ořízne
 * (object-fit: cover). V % šířky a výšky od levého horního rohu, null = střed.
 */
interface HasImageFocus
{
	public function getFocusX(): ?int;

	public function getFocusY(): ?int;

	/** Obě souřadnice, nebo žádná */
	public function setFocus(?int $x, ?int $y): static;

	/** Hodnota CSS `object-position`, null = bez vybraného bodu */
	public function getObjectPosition(): ?string;
}
