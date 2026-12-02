<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\UI\Components\Controls\Widgets;

use InvalidArgumentException;
use Nette\Application\Attributes\Persistent;
use Nette\Application\UI\Control;

/**
 * Mřížka widgetů (docs/widgets.md) - kdekoli v administraci, víc instancí na stránce. Rozložení skládá
 * projekt v kódu (přehled přes trait `Dashboard` presenteru), data widgetů se načtou až při vykreslení.
 */
class WidgetGridControl extends Control
{
	public const MAX_COLUMNS = 12;

	/** Období mřížky (setPeriods()) - platí pro widgety bez vlastního výběru. */
	#[Persistent]
	public ?string $period = null;

	/** Vlastní období (setCustomPeriod(), `period` = custom): první a poslední den, `Y-m-d`. */
	#[Persistent]
	public ?string $periodFrom = null;

	#[Persistent]
	public ?string $periodTo = null;

	private bool $customPeriod = false;

	private int $columns = 3;

	/** @var array<string, Widget> */
	private array $widgets = [];

	private ?WidgetPeriod $defaultPeriod = null;

	/** Klíč zapamatovaného období (setPeriodRemembered), null = nepamatuje se. */
	private ?string $rememberKey = null;

	private ?WidgetPeriodStorage $periodStorage = null;

	/** Období přišlo v adrese (výběr uživatele nebo odkaz s obdobím) - pak se uloží, jinak se použije uložené. */
	private bool $periodFromRequest = false;

	private bool $rememberedResolved = false;

	/** @var list<WidgetPeriod> */
	private array $periodOptions = [];

	/** @var string|(\Closure(?WidgetPeriod): ?string)|null */
	private string|\Closure|null $headerTitle = null;

	/** @var string|(\Closure(?WidgetPeriod): ?string)|null */
	private string|\Closure|null $headerText = null;

	private ?string $headerImage = null;

	private bool $periodRendered = false;

	private ?string $pageTitle = null;

	private ?string $pageTitleHint = null;

	/** @var string|(\Closure(?WidgetPeriod): ?string)|null */
	private string|\Closure|null $pageSubtitle = null;

	/** @var list<WidgetBadge>|(\Closure(?WidgetPeriod): list<WidgetBadge>) */
	private array|\Closure $pageBadges = [];

	/** @var list<array{label: string, link: ?string}> */
	private array $breadcrumbs = [];

	public function setColumns(int $columns): static
	{
		if ($columns < 1 || $columns > self::MAX_COLUMNS) {
			throw new InvalidArgumentException('Mřížka widgetů má 1 až ' . self::MAX_COLUMNS . ' sloupců.');
		}
		$this->columns = $columns;
		return $this;
	}

	public function getColumns(): int
	{
		return $this->columns;
	}

	/**
	 * Společné období mřížky: výběr v hlavičce mřížky, platí pro všechny widgety bez vlastního výběru
	 * (Widget::setPeriods()). Změna načte stránku znovu - mění se tím většina widgetů.
	 *
	 * @param list<WidgetPeriod>|null $options nabízená období, výchozí všechny předvolby (WidgetPeriod::presets());
	 *        vlastní rozsah se zapíná setCustomPeriod()
	 */
	public function setPeriods(WidgetPeriod $default, ?array $options = null): static
	{
		$options ??= WidgetPeriod::presets();
		$options = array_values(array_filter($options, fn(WidgetPeriod $period): bool => $period !== WidgetPeriod::CUSTOM));
		if (!in_array($default, $options, true)) {
			throw new InvalidArgumentException('Výchozí období musí být mezi nabízenými (vlastní rozsah výchozí být nemůže).');
		}
		$this->defaultPeriod = $default;
		$this->periodOptions = $options;
		return $this;
	}

	/**
	 * Vlastní období od–do (WidgetPeriod::CUSTOM): v nabídce období přibude „Vlastní…“ se dvěma poli pro datum
	 * a tlačítkem Použít. Rozsah je v adrese (`period=custom&periodFrom=…&periodTo=…`) a pamatuje se jako ostatní
	 * období; neplatný rozsah (chybné datum, „od“ po „do“) znamená výchozí období. Data widgetů dostanou
	 * WidgetPeriod::CUSTOM, jehož getRange() vrátí zvolený rozsah (WidgetCustomPeriod).
	 */
	public function setCustomPeriod(bool $enabled = true): static
	{
		$this->customPeriod = $enabled;
		$this->rememberedResolved = false;
		return $this;
	}

	public function hasCustomPeriod(): bool
	{
		return $this->customPeriod && $this->defaultPeriod !== null;
	}

	public function hasPeriods(): bool
	{
		return $this->defaultPeriod !== null;
	}

	/** @return list<WidgetPeriod> nabízená období, s vlastním rozsahem (setCustomPeriod) jako posledním */
	public function getPeriodOptions(): array
	{
		return $this->hasCustomPeriod() ? [...$this->periodOptions, WidgetPeriod::CUSTOM] : $this->periodOptions;
	}

	/**
	 * Zvolený vlastní rozsah (jen když je zvolené vlastní období a rozsah je platný).
	 *
	 * @return array{\DateTimeImmutable, \DateTimeImmutable}|null [první den, poslední den]
	 */
	public function getCustomRange(): ?array
	{
		return $this->getPeriod() === WidgetPeriod::CUSTOM ? WidgetCustomPeriod::parse($this->periodFrom, $this->periodTo) : null;
	}

	/**
	 * Popisek období do výběru: předvolba svým názvem (klíč překladu, `null`), vlastní rozsah datem
	 * („1. 9. 2026 – 15. 10. 2026“).
	 */
	public function getCustomLabel(): ?string
	{
		$range = $this->getCustomRange();
		return $range !== null ? self::formatDay($range[0]) . ' – ' . self::formatDay($range[1]) : null;
	}

	/**
	 * Přesný rozsah období do bubliny („1. 11. 2026 – 18. 11. 2026“) - poslední den včetně. Vlastní období bez
	 * zvoleného rozsahu null.
	 */
	public function getPeriodRangeText(WidgetPeriod $period, ?\DateTimeImmutable $now = null): ?string
	{
		if ($period === WidgetPeriod::CUSTOM) {
			return $this->getCustomLabel();
		}
		[$from, $to] = $period->getRange($now);
		return self::formatDay($from) . ' – ' . self::formatDay($to->modify('-1 day'));
	}

	private static function formatDay(\DateTimeInterface $date): string
	{
		return $date->format('j. n. Y');
	}

	/** Jména polí vlastního rozsahu v URL (`dashboard-periodFrom`, `dashboard-periodTo`). */
	public function getPeriodFromParameterName(): string
	{
		return $this->getParameterId('periodFrom');
	}

	public function getPeriodToParameterName(): string
	{
		return $this->getParameterId('periodTo');
	}

	/**
	 * Pamatovat si zvolené období mřížky (výchozí v relaci uživatele): období z adresy se uloží, stránka bez
	 * období v adrese (příchod z menu, drobečků, odkazu bez období) použije uložené. Mřížky se stejným klíčem
	 * na různých stránkách sdílí jedno období - přehled a jeho podstránky. Období v adrese má vždy přednost,
	 * takže sdílený odkaz otevře období, které je v něm. Uložené, které stránka nenabízí, se nepoužije.
	 */
	public function setPeriodRemembered(string $key = 'default', ?WidgetPeriodStorage $storage = null): static
	{
		$this->rememberKey = $key;
		$this->periodStorage = $storage;
		$this->rememberedResolved = false;
		return $this;
	}

	/** @param array<string, mixed> $params */
	public function loadState(array $params): void
	{
		parent::loadState($params);
		$this->periodFromRequest = isset($params['period']) && $params['period'] !== '';
		$this->rememberedResolved = false;
	}

	/**
	 * Zvolené období mřížky; neznámé nebo nenabízené znamená výchozí, bez setPeriods() null. Vlastní období
	 * (setCustomPeriod) jen s platným rozsahem - ten pak nastaví WidgetCustomPeriod pro WidgetPeriod::CUSTOM.
	 */
	public function getPeriod(): ?WidgetPeriod
	{
		if ($this->defaultPeriod === null) {
			return null;
		}
		$this->resolveRememberedPeriod();
		$period = WidgetPeriod::fromUrl($this->period, $this->defaultPeriod);
		if ($period === WidgetPeriod::CUSTOM) {
			$range = $this->customPeriod ? WidgetCustomPeriod::parse($this->periodFrom, $this->periodTo) : null;
			if ($range === null) {
				return $this->defaultPeriod;
			}
			WidgetCustomPeriod::set(...$range);
			return WidgetPeriod::CUSTOM;
		}
		return in_array($period, $this->periodOptions, true) ? $period : $this->defaultPeriod;
	}

	/**
	 * Uloží období z adresy, nebo bez něj vezme uložené - až při prvním čtení období, protože setPeriods()
	 * a setPeriodRemembered() mohou přijít i po načtení stavu.
	 */
	private function resolveRememberedPeriod(): void
	{
		if ($this->rememberKey === null || $this->rememberedResolved) {
			return;
		}
		if ($this->periodStorage === null) {
			try {
				$session = $this->getPresenterIfExists()?->getSession();
			} catch (\Nette\InvalidStateException) {
				$session = null; // presenter bez relace (testy) - období se nepamatuje
			}
			$this->periodStorage = $session ? new SessionWidgetPeriodStorage($session) : null;
		}
		$storage = $this->periodStorage;
		$this->rememberedResolved = true;
		if ($storage === null) {
			return;
		}
		// vlastní rozsah se ukládá jako jeden řetězec `custom|od|do` (úložiště drží jen řetězec období)
		if ($this->periodFromRequest && $this->period !== null) {
			$storage->set($this->rememberKey, $this->period === WidgetPeriod::CUSTOM->value
				? implode('|', [$this->period, (string) $this->periodFrom, (string) $this->periodTo])
				: $this->period);
		} elseif ($this->period === null) {
			$stored = $storage->get($this->rememberKey);
			if ($stored !== null && str_starts_with($stored, WidgetPeriod::CUSTOM->value . '|')) {
				[$this->period, $this->periodFrom, $this->periodTo] = explode('|', $stored, 3) + [1 => null, 2 => null];
			} else {
				$this->period = $stored;
			}
		}
	}

	/** @param array<string, mixed> $params */
	public function saveState(array &$params): void
	{
		if (!array_key_exists('period', $params)) {
			// Výchozí nebo neplatné období do odkazů nepatří; rozsah jen u vlastního období
			$period = $this->getPeriod();
			$params['period'] = $period !== $this->defaultPeriod ? $period?->value : null;
			$custom = $period === WidgetPeriod::CUSTOM;
			$params['periodFrom'] = $custom ? $this->periodFrom : null;
			$params['periodTo'] = $custom ? $this->periodTo : null;
		} elseif (($params['period'] ?? null) !== WidgetPeriod::CUSTOM->value) {
			// odkaz s jiným obdobím rozsah vlastního nepřenáší
			$params += ['periodFrom' => null, 'periodTo' => null];
		}
		parent::saveState($params);
	}

	/** Jméno pole s obdobím mřížky v URL (`dashboard-period`). */
	public function getPeriodParameterName(): string
	{
		return $this->getParameterId('period');
	}

	/**
	 * Hlavička mřížky (pás nad widgety): nadpis, text a výběr období mřížky.
	 *
	 * @param string|(\Closure(?WidgetPeriod): ?string) $title
	 * @param string|(\Closure(?WidgetPeriod): ?string)|null $text
	 */
	public function setHeader(string|\Closure $title, string|\Closure|null $text = null): static
	{
		$this->headerTitle = $title;
		$this->headerText = $text;
		return $this;
	}

	public function getHeaderTitle(): ?string
	{
		return $this->headerTitle instanceof \Closure ? ($this->headerTitle)($this->getPeriod()) : $this->headerTitle;
	}

	public function getHeaderText(): ?string
	{
		return $this->headerText instanceof \Closure ? ($this->headerText)($this->getPeriod()) : $this->headerText;
	}

	/**
	 * Obrázek v pásu hlavičky (fotka, panorama): vpravo, zleva ho překryje primární barva a dolů pás
	 * měkce přejde do pozadí stránky za první řadou widgetů.
	 */
	public function setHeaderImage(?string $url): static
	{
		$this->headerImage = $url;
		return $this;
	}

	public function getHeaderImage(): ?string
	{
		return $this->headerImage;
	}

	private bool $headerFullWidth = false;

	/**
	 * Pás hlavičky přes celou šířku stránky (k okrajům obsahové části, bez zaoblení), nadpis a období zůstávají
	 * zarovnané se sloupcem widgetů. Bez volby je pás široký jako mřížka.
	 */
	public function setHeaderFullWidth(bool $fullWidth = true): static
	{
		$this->headerFullWidth = $fullWidth;
		return $this;
	}

	public function isHeaderFullWidth(): bool
	{
		return $this->headerFullWidth;
	}

	public function hasHeader(): bool
	{
		return $this->headerTitle !== null || ($this->hasPeriods() && !$this->periodRendered);
	}

	/** Nadpis sekce nad kartami (SectionWidget) přes celou šířku mřížky. */
	public function addSection(string $name, string $title): SectionWidget
	{
		return $this->addWidget(new SectionWidget($name, $title))->setSpan(self::MAX_COLUMNS);
	}

	/** @param callable(?WidgetPeriod): (int|float|string) $value */
	public function addStat(string $name, string $title, callable $value): StatWidget
	{
		return $this->addWidget(new StatWidget($name, $title, $value));
	}

	/** @param callable(?WidgetPeriod): iterable<WidgetTile> $tiles */
	public function addTiles(string $name, callable $tiles, ?string $title = null): TilesWidget
	{
		return $this->addWidget(new TilesWidget($name, $tiles, $title));
	}

	/**
	 * @param array<string, string|WidgetTableColumn> $columns
	 * @param callable(?WidgetPeriod): iterable<array<string, mixed>> $rows
	 */
	public function addTable(string $name, string $title, array $columns, callable $rows): TableWidget
	{
		return $this->addWidget(new TableWidget($name, $title, $columns, $rows));
	}

	/** @param callable(?WidgetPeriod): (int|float|string|null) $value */
	public function addKpi(string $name, string $title, callable $value): KpiWidget
	{
		return $this->addWidget(new KpiWidget($name, $title, value: $value));
	}

	/** @param callable(?WidgetPeriod): iterable<WidgetFigure> $parts */
	public function addKpiParts(string $name, string $title, callable $parts): KpiWidget
	{
		return $this->addWidget(new KpiWidget($name, $title, parts: $parts));
	}

	/** @param callable(?WidgetPeriod): iterable<WidgetFigure> $figures */
	public function addFigures(string $name, string $title, callable $figures): FiguresWidget
	{
		return $this->addWidget(new FiguresWidget($name, $title, $figures));
	}

	/** @param callable(?WidgetPeriod): iterable<WidgetAlert> $alerts */
	public function addAlerts(string $name, string $title, callable $alerts): AlertsWidget
	{
		return $this->addWidget(new AlertsWidget($name, $title, $alerts));
	}

	/** @param callable(?WidgetPeriod): iterable<WidgetFunnelStep> $steps */
	public function addFunnel(string $name, string $title, callable $steps): FunnelWidget
	{
		return $this->addWidget(new FunnelWidget($name, $title, $steps));
	}

	/** @param callable(?WidgetPeriod): ?WidgetCallout $callout */
	public function addCallout(string $name, string $title, callable $callout): CalloutWidget
	{
		return $this->addWidget(new CalloutWidget($name, $title, $callout));
	}

	/** @param callable(?WidgetPeriod): iterable<WidgetChecklist> $items */
	public function addChecklist(string $name, string $title, callable $items): ChecklistWidget
	{
		return $this->addWidget(new ChecklistWidget($name, $title, $items));
	}

	/** @param callable(?WidgetPeriod): WidgetScore $score */
	public function addScore(string $name, string $title, callable $score): ScoreWidget
	{
		return $this->addWidget(new ScoreWidget($name, $title, $score));
	}

	/** @param callable(?WidgetPeriod): WidgetChart $chart */
	public function addChart(string $name, string $title, callable $chart): ChartWidget
	{
		return $this->addWidget(new ChartWidget($name, $title, $chart));
	}

	/** @param array<string, mixed>|(\Closure(?WidgetPeriod): array<string, mixed>) $parameters */
	public function addTemplate(string $name, ?string $title, string $file, array|\Closure $parameters = []): TemplateWidget
	{
		return $this->addWidget(new TemplateWidget($name, $title, $file, $parameters));
	}

	/**
	 * @template T of Widget
	 * @param T $widget
	 * @return T
	 */
	public function addWidget(Widget $widget): Widget
	{
		if (isset($this->widgets[$widget->getName()])) {
			throw new InvalidArgumentException("Widget '{$widget->getName()}' už v mřížce je.");
		}
		$this->widgets[$widget->getName()] = $widget;
		$widget->setPeriodFallback($this->getPeriod(...));
		$this->addComponent(new WidgetControl($widget), $widget->getName());
		return $widget;
	}

	public function getWidget(string $name): Widget
	{
		return $this->widgets[$name] ?? throw new InvalidArgumentException("Widget '$name' v mřížce není.");
	}

	/** @return list<Widget> seřazené podle pozice, se stejnou pozicí v pořadí přidání */
	public function getWidgets(): array
	{
		$widgets = array_values($this->widgets);
		usort($widgets, fn(Widget $a, Widget $b): int => $a->getPosition() <=> $b->getPosition());
		return $widgets;
	}

	public function getSpan(Widget $widget): int
	{
		return min($widget->getSpan(), $this->columns);
	}

	public function render(): void
	{
		$this->template->widgetGrid = $this;
		$this->template->setFile(__DIR__ . '/WidgetGridControl.latte');
		$this->template->render();
	}

	/**
	 * Jen výběr období (`{control dashboard:period}`) - do hlavičky stránky podstránky dashboardu. Mřížka
	 * vykreslená potom ho už nemá; bez nadpisu (setHeader) pak nemá ani pás hlavičky.
	 */
	public function renderPeriod(): void
	{
		$this->periodRendered = true;
		$this->template->widgetGrid = $this;
		$this->template->setFile(__DIR__ . '/WidgetGridPeriod.latte');
		$this->template->render();
	}

	/**
	 * Hlavička podstránky dashboardu (`{control dashboard:page}`): drobečková navigace, ve stejném řádku
	 * vpravo výběr období, pod ní nadpis a šedý podtitul. Poslední drobeček je aktuální stránka (bez odkazu).
	 *
	 * @param string|(\Closure(?WidgetPeriod): ?string)|null $subtitle podtitul (období, rozsah dat)
	 * @param array<string, ?string> $breadcrumbs popisek => odkaz (null u aktuální stránky)
	 * @param string|null $titleHint bublina na nadpisu (definice pojmu, bez ikonky)
	 */
	public function setPage(string $title, string|\Closure|null $subtitle = null, array $breadcrumbs = [], ?string $titleHint = null): static
	{
		$this->pageTitle = $title;
		$this->pageTitleHint = $titleHint;
		$this->pageSubtitle = $subtitle;
		$this->breadcrumbs = [];
		foreach ($breadcrumbs as $label => $link) {
			$this->breadcrumbs[] = ['label' => (string) $label, 'link' => $link];
		}
		return $this;
	}

	/**
	 * Štítky za podtitulem hlavičky podstránky („zatím není tržba“), pole `WidgetBadge` nebo `Closure` s obdobím.
	 *
	 * @param list<WidgetBadge>|(\Closure(?WidgetPeriod): list<WidgetBadge>) $badges
	 */
	public function setPageBadges(array|\Closure $badges): static
	{
		$this->pageBadges = $badges;
		return $this;
	}

	/** @return list<WidgetBadge> */
	public function getPageBadges(): array
	{
		return $this->pageBadges instanceof \Closure ? ($this->pageBadges)($this->getPeriod()) : $this->pageBadges;
	}

	public function getPageTitle(): ?string
	{
		return $this->pageTitle;
	}

	public function getPageTitleHint(): ?string
	{
		return $this->pageTitleHint;
	}

	public function getPageSubtitle(): ?string
	{
		return $this->pageSubtitle instanceof \Closure ? ($this->pageSubtitle)($this->getPeriod()) : $this->pageSubtitle;
	}

	/** @return list<array{label: string, link: ?string}> */
	public function getBreadcrumbs(): array
	{
		return $this->breadcrumbs;
	}

	/** Hlavička podstránky (setPage) včetně výběru období - mřížka vykreslená potom ho už nemá. */
	public function renderPage(): void
	{
		$this->periodRendered = $this->hasPeriods();
		$this->template->widgetGrid = $this;
		$this->template->setFile(__DIR__ . '/WidgetGridPage.latte');
		$this->template->render();
	}

	public function isPeriodRendered(): bool
	{
		return $this->periodRendered;
	}
}
