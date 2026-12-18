<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\UI\Presenters;

use Attribute;

/**
 * Panel zprava má právo signálu presenteru, kterým se otevírá: při signálu do panelu (odeslání formuláře)
 * ověří #[SecurityCheckAttribute] signálu `$signal`, bez `editId` (nový záznam) signálu `$newSignal`.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final readonly class SecurityCheckSignalAttribute
{
	public function __construct(
		private string $signal,
		private ?string $newSignal = null,
	) {
	}

	public function getSignal(): string
	{
		return $this->signal;
	}

	public function getNewSignal(): string
	{
		return $this->newSignal ?? $this->signal;
	}
}
