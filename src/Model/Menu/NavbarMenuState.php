<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Menu;

use ADT\FancyAdmin\Model\Security\SecurityUser;
use Nette\Application\UI\Component;
use Nette\Http\SessionSection;

/**
 * Stav menu uživatele v session: naposledy otevřené podpoložky (NavbarMenuItem::setRecentItems())
 * a zavřené podsekce podmenu (NavbarSubmenu::setCollapsibleHeadings()). Položka menu i nadpis
 * se poznají podle popisku, podpoložka podle odkazu a jeho parametrů.
 */
class NavbarMenuState
{
	public const string SESSION_SECTION = 'fancyadmin.navbarMenu';

	/** Zavřené podsekce posílá prohlížeč, ať jimi nejde nafouknout session. */
	private const int MAX_COLLAPSED = 100;

	public function __construct(
		private readonly SessionSection $session,
	) {}

	/** Zapíše stránku, na které uživatel je, mezi naposledy otevřené u položek, které je mají zapnuté. */
	public function recordVisit(NavbarMenu $menu, Component $presenter): void
	{
		foreach ($menu->getMenuItems() as $menuItem) {
			$limit = $menuItem->getRecentItemsLimit();
			if ($limit === 0 || !$menuItem->getSubmenu()) {
				continue;
			}

			foreach ($menuItem->getSubmenu()->getSubMenuItems() as $item) {
				if ($item instanceof NavbarSubmenuItem && $item->isCurrent($presenter)) {
					$recent = $this->session->get('recent') ?? [];
					$ids = array_values(array_diff($recent[$menuItem->getLabel()] ?? [], [self::getItemId($item)]));
					array_unshift($ids, self::getItemId($item));
					// O jednu víc, než se zobrazuje - aktuální stránka se v seznamu nevypisuje
					$recent[$menuItem->getLabel()] = array_slice($ids, 0, $limit + 1);
					$this->session->set('recent', $recent);
					break;
				}
			}
		}
	}

	/**
	 * Naposledy otevřené podpoložky, které uživatel vidí, bez té, na které právě je.
	 *
	 * @return list<NavbarSubmenuItem>
	 */
	public function getRecentItems(NavbarMenuItem $menuItem, SecurityUser $user, Component $presenter): array
	{
		$limit = $menuItem->getRecentItemsLimit();
		if ($limit === 0 || !$menuItem->getSubmenu()) {
			return [];
		}

		$items = [];
		foreach ($menuItem->getSubmenu()->getSubMenuItems() as $item) {
			if ($item instanceof NavbarSubmenuItem) {
				$items[self::getItemId($item)] ??= $item;
			}
		}

		$recent = [];
		foreach ($this->session->get('recent')[$menuItem->getLabel()] ?? [] as $id) {
			$item = $items[$id] ?? null;
			if ($item === null || $item->isCurrent($presenter) || !$item->isVisible($user, $presenter)) {
				continue;
			}
			$recent[] = $item;
			if (count($recent) === $limit) {
				break;
			}
		}

		return $recent;
	}

	public function isHeadingCollapsed(NavbarMenuItem $menuItem, NavbarSubmenuHeading $heading): bool
	{
		return isset($this->session->get('collapsed')[$menuItem->getLabel()][$heading->getLabel()]);
	}

	public function setHeadingCollapsed(string $menuItem, string $heading, bool $collapsed): void
	{
		$state = $this->session->get('collapsed') ?? [];
		if ($collapsed) {
			if (count($state, COUNT_RECURSIVE) - count($state) >= self::MAX_COLLAPSED) {
				return;
			}
			$state[$menuItem][$heading] = true;
		} else {
			unset($state[$menuItem][$heading]);
			if (empty($state[$menuItem])) {
				unset($state[$menuItem]);
			}
		}
		$this->session->set('collapsed', $state ?: null);
	}

	private static function getItemId(NavbarSubmenuItem $item): string
	{
		return $item->getLink() . ($item->getLinkArgs() ? '?' . http_build_query($item->getLinkArgs()) : '');
	}
}
