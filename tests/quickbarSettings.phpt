<?php

declare(strict_types=1);

use ADT\FancyAdmin\Model\Quickbar\QuickbarItem;
use ADT\FancyAdmin\Model\Quickbar\QuickbarSettings;
use Tester\Assert;

/**
 * Nastavení rychlé lišty (QuickbarSettings, README kap. 29): vypínač a položky.
 */

require __DIR__ . '/bootstrap.php';

/** @param array<string, mixed> $values */
function quickbarSettings(array $values): QuickbarSettings
{
	return new class ($values) extends QuickbarSettings {
		/** @param array<string, mixed> $values */
		public function __construct(private readonly array $configured)
		{
		}

		protected function getValues(): array
		{
			return $this->configured;
		}
	};
}

test('bez nastavení je lišta vypnutá', function () {
	Assert::same([], quickbarSettings([])->getItems());
});


test('vypnutá lišta nemá položky ani s nimi zapnutými', function () {
	Assert::same([], quickbarSettings(['enabled' => false, 'search' => true, 'chat' => true])->getItems());
});

test('zapnutá lišta vrací položky v pořadí návrhu, neplatná hodnota bere výchozí', function () {
	$settings = quickbarSettings(['enabled' => true, 'search' => true, 'ai' => false, 'todo' => 'ano', 'notifications' => false, 'chat' => true]);

	Assert::same([QuickbarItem::Search, QuickbarItem::Todo, QuickbarItem::Chat], $settings->getItems());
});
