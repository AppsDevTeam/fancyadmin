<?php

namespace ADT\FancyAdmin\Model\Menu;

use ADT\FancyAdmin\Model\Menu\Traits\TCurrentLinkTrait;
use ADT\FancyAdmin\Model\Security\SecurityUser;
use Nette\Application\UI\Component;
use Nette\Security\Resource;
use Nette\Utils\Html;

class NavbarMenuItem
{
	use TCurrentLinkTrait;

	protected string $label = 'Test';
	protected string $faIcon = 'chart-simple';
	protected ?string $svgIcon = null;
	protected float $svgIconStrokeWidth = 1.7;

	protected ?NavbarSubmenu $submenu = null;
	protected ?string $link = null;
	protected array $linkArgs = [];
	protected ?Resource $resource = null;
	protected ?\Closure $condition = null;
	protected int $recentItemsLimit = 0;

	/** @var \Closure(?Component): (bool|int|string|null)|bool|int|string|null */
	protected \Closure|bool|int|string|null $badge = null;

	/** @var array<string, string|int|bool|null> */
	protected array $linkAttributes = [];

	public function getLabel(): string
	{
		return $this->label;
	}

	public function setLabel(string $label): self
	{
		$this->label = $label;
		return $this;
	}

	public function getFaIcon(): string
	{
		return $this->faIcon;
	}

	public function setFaIcon(string $faIcon): self
	{
		$this->faIcon = $faIcon;
		return $this;
	}

	public function getSvgIcon(): ?string
	{
		return $this->svgIcon;
	}

	/**
	 * Vlastní ikona místo Font Awesome (má přednost před setFaIcon()), např. obrysové ikony z návrhu projektu.
	 * Buď data cesty (atribut `d`) obrysové ikony 24×24 - vykreslí se tahem barvy textu (`currentColor`)
	 * o tloušťce $strokeWidth se zaoblenými konci, nebo celé `<svg>…</svg>` (vloží se, jak je - kód projektu,
	 * ne vstup uživatele). Ikona z dat cesty má velikost 1em a třídu `menu-svg-icon`, sedí tam, kde ikona písma.
	 */
	public function setSvgIcon(?string $svgIcon, float $strokeWidth = 1.7): self
	{
		$this->svgIcon = $svgIcon;
		$this->svgIconStrokeWidth = $strokeWidth;
		return $this;
	}

	/** Ikona položky do šablony menu: SVG ze setSvgIcon(), jinak `<i class="fa-solid fa-…">`. */
	public function getIconHtml(): Html
	{
		if ($this->svgIcon === null) {
			return Html::el('i')->class('fa-solid fa-' . $this->faIcon);
		}

		if (str_starts_with(ltrim($this->svgIcon), '<svg')) {
			return Html::fromHtml($this->svgIcon);
		}

		return Html::el('svg', [
			'class' => 'menu-svg-icon',
			'viewBox' => '0 0 24 24',
			'width' => '1em',
			'height' => '1em',
			'fill' => 'none',
			'stroke' => 'currentColor',
			'stroke-width' => $this->svgIconStrokeWidth,
			'stroke-linecap' => 'round',
			'stroke-linejoin' => 'round',
			'aria-hidden' => 'true',
		])->addHtml(Html::el('path', ['d' => $this->svgIcon]));
	}

	public function getSubmenu(): ?NavbarSubmenu
	{
		return $this->submenu;
	}

	/**
	 * @param \Closure(SecurityUser, ?Component): bool $condition presenter je null, když se menu
	 *                                                  vyhodnocuje mimo požadavek (nástroj AI open_page)
	 */
	public function setCondition(\Closure $condition): self
	{
		$this->condition = $condition;
		return $this;
	}

	/**
	 * @param Component|null $presenter null = mimo požadavek (nástroj AI open_page ve workeru) -
	 *                                  podmínka setCondition() dostane null
	 */
	public function isVisible(SecurityUser $user, ?Component $presenter = null): bool
	{
		if ($this->getAclResource() && !$user->isAllowed($this->getAclResource())) {
			return false;
		}
		return $this->condition === null || ($this->condition)($user, $presenter);
	}

	/**
	 * Jediná podpoložka, kterou uživatel vidí, když položka nemá vlastní odkaz. Menu ji vykreslí jako přímý
	 * odkaz s popiskem a ikonou položky (rozbalovat podmenu s jednou volbou nemá smysl) - typicky skupina,
	 * ze které ACL nebo setCondition() nechaly jednu položku, nebo Administrace jen s Profily.
	 */
	public function getSingleSubmenuItem(SecurityUser $user, ?Component $presenter = null): ?NavbarSubmenuItem
	{
		if ($this->getLink() || !$this->getSubmenu() || !$this->isVisible($user, $presenter)) {
			return null;
		}

		$items = array_values(array_filter(
			$this->getSubmenu()->getVisibleSubMenuItems($user, $presenter),
			fn($item) => !$item instanceof NavbarSubmenuHeading,
		));

		return count($items) === 1 ? $items[0] : null;
	}

	public function isEnabledSubmenu(SecurityUser $user, Component $presenter): bool
	{
		if ($this->getAclResource()) {
			return $user->isAllowed($this->getAclResource());
		}

		if ($this->condition !== null && !($this->condition)($user, $presenter)) {
			return false;
		}

		if (!$this->getSubmenu() || count($this->getSubmenu()->getSubMenuItems()) === 0) {
			return true;
		}

		foreach ($this->getSubmenu()->getSubMenuItems() as $subMenuItem) {
			if ($subMenuItem instanceof NavbarSubmenuHeading) {
				continue;
			}
			if ($subMenuItem->isVisible($user, $presenter)) {
				return true;
			}
		}

		return false;
	}

	private function setSubmenu(NavbarSubmenu $submenu): self
	{
		$this->submenu = $submenu;
		return $this;
	}

	public function getLink(): ?string
	{
		return $this->link;
	}

	public function setLink(string $link): self
	{
		$this->link = $link;
		return $this;
	}

	public function getLinkArgs(): array
	{
		return $this->linkArgs;
	}

	public function setLinkArgs(array $linkArgs): self
	{
		$this->linkArgs = $linkArgs;
		return $this;
	}

	/**
	 * Nahoře v podmenu ukáže naposledy otevřené podpoložky (pamatuje si je session, viz NavbarMenuState),
	 * stránka, na které uživatel právě je, mezi nimi není. 0 = vypnuto (výchozí).
	 */
	public function setRecentItems(int $limit = 3): self
	{
		$this->recentItemsLimit = max(0, $limit);
		return $this;
	}

	public function getRecentItemsLimit(): int
	{
		return $this->recentItemsLimit;
	}

	public function setupSubmenuItems(callable $setupSubmenuItem): self
	{
		$submenu = $this->submenu ?? new NavbarSubmenu($this);
		$setupSubmenuItem($submenu);
		$this->setSubmenu($submenu);
		return $this;
	}

	public function isCurrent(Component $presenter): bool {
		if ($this->getSubmenu()) {
			foreach ($this->getSubmenu()->getSubMenuItems() as $submenuItem) {
				if ($submenuItem instanceof NavbarSubmenuHeading) {
					continue;
				}
				if ($submenuItem->isCurrent($presenter)) {
					return true;
				}
			}
		}

		return $this->isMenuLinkCurrent($presenter, $this->getLink(), $this->getLinkArgs());
	}

	/**
	 * Štítek u ikony položky: `true` = tečka (např. nepřečtené novinky), číslo nebo text = bublina s hodnotou,
	 * `null` / `false` / `0` / `''` = nic. `Closure` dostane presenter (null mimo požadavek) a vyhodnotí se až
	 * při vykreslení menu. Vidět je i ve sbaleném menu a v menu na mobilu.
	 *
	 * @param \Closure(?Component): (bool|int|string|null)|bool|int|string|null $badge
	 */
	public function setBadge(\Closure|bool|int|string|null $badge): self
	{
		$this->badge = $badge;
		return $this;
	}

	/** Štítek k vykreslení: `true` = tečka, jinak hodnota; nic = null. */
	public function getBadge(?Component $presenter = null): bool|int|string|null
	{
		$badge = $this->badge instanceof \Closure ? ($this->badge)($presenter) : $this->badge;
		return $badge === false || $badge === 0 || $badge === '' ? null : $badge;
	}

	/**
	 * Další atributy odkazu položky (např. `['data-legacy-panel' => true]` - projekt otevře stránku v bočním
	 * panelu, `['target' => '_blank']`). `true` = atribut bez hodnoty, `null` / `false` = vynechat.
	 *
	 * @param array<string, string|int|bool|null> $attributes
	 */
	public function setLinkAttributes(array $attributes): self
	{
		$this->linkAttributes = $attributes;
		return $this;
	}

	/** @return array<string, string|int|bool|null> */
	public function getLinkAttributes(): array
	{
		return $this->linkAttributes;
	}

	public function getAclResource(): ?Resource
	{
		return $this->resource;
	}

	public function setAclResource(?Resource $resource): self
	{
		$this->resource = $resource;
		return $this;
	}
}