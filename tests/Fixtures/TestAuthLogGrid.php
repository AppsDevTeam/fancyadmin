<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Tests\Fixtures;

use ADT\FancyAdmin\UI\Components\Grids\AuthLog\AuthLogGridTrait;
use Nette\Localization\Translator;

/** Minimalni uzivatel AuthLogGridTrait pro test sloupcu a filtru - cely grid se stavet nemusi. */
final class TestAuthLogGrid
{
	use AuthLogGridTrait;

	public bool $withoutIsActiveColumn = false;

	public function __construct(
		private readonly Translator $translator,
	) {
	}

	public function getTranslator(): Translator
	{
		return $this->translator;
	}
}
