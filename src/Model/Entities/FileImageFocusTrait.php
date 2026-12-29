<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Entities;

use Doctrine\ORM\Mapping as ORM;

/**
 * Bod ořezu fotky (HasImageFocus) na souborové entitě projektu - přidává sloupce focus_x a focus_y, migraci
 * vygeneruje projekt (migrations:diff). Vybírá se ve formuláři (ImageFieldsTrait::addImage(), focus), web ho vypíše
 * filtrem thumbnailFocus. Nová fotka = nový soubor, bod se tak na jinou fotku nepřenese.
 */
trait FileImageFocusTrait
{
	#[ORM\Column(nullable: true)]
	protected ?int $focusX = null;

	#[ORM\Column(nullable: true)]
	protected ?int $focusY = null;


	public function getFocusX(): ?int
	{
		return $this->focusX;
	}


	public function getFocusY(): ?int
	{
		return $this->focusY;
	}


	public function setFocus(?int $x, ?int $y): static
	{
		$both = $x !== null && $y !== null;
		$this->focusX = $both ? max(0, min(100, $x)) : null;
		$this->focusY = $both ? max(0, min(100, $y)) : null;
		return $this;
	}


	public function getObjectPosition(): ?string
	{
		return $this->focusX === null || $this->focusY === null ? null : $this->focusX . '% ' . $this->focusY . '%';
	}
}
