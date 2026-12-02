<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\UI\Components\Grids;

/** Čip aktivního filtru v pruhu nad gridem (ColumnFiltersTrait). */
final class FilterChip
{
	/** Bez vybrané sestavy */
	public const string STATE_NONE = 'none';

	/** Hodnota je stejná jako ve vybrané sestavě */
	public const string STATE_SAVED = 'saved';

	/** Filtr ve vybrané sestavě není nebo má jinou hodnotu, bez vybrané sestavy každý */
	public const string STATE_UNSAVED = 'unsaved';

	/** Filtr je ve vybrané sestavě, uživatel ho odebral (hodnota je ze sestavy) */
	public const string STATE_REMOVED = 'removed';

	public function __construct(
		public readonly string $key,
		public readonly string $label,
		public readonly string $value,
		public readonly ?string $column,
		public readonly bool $columnVisible,
		public readonly string $state = self::STATE_NONE,
	) {
	}

	/** Čip filtru viditelného sloupce otevře panel v hlavičce, ostatní panel všech filtrů. */
	public function opensColumnPanel(): bool
	{
		return $this->column !== null && $this->columnVisible;
	}

	public function isOnHiddenColumn(): bool
	{
		return $this->column !== null && !$this->columnVisible;
	}
}
