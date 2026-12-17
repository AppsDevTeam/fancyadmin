# Karta

Karta je bílý box s obsahem (panel na detailu, widget Dashboardu, sekce formuláře). Nadpis a hlavička karty mají jeden vzhled pro celou aplikaci, projekt je nepřebíjí.

## Nadpis karty `.card-title`

```html
<h2 class="card-title"><i class="fa-solid fa-align-left"></i>Popis</h2>
```

- 14 px (`$control-font-sm`, stejně jako subtaby `.nav-tabs-sm` v hlavičce karty), tučnost 600, barva `--fa-text-strong`.
- Ikona je volitelná, `--fa-text-muted`, pevná šířka, mezera 8 px.
- Úroveň nadpisu (`h2`-`h6`) podle struktury stránky, vzhled je pro všechny stejný. Bootstrapový okraj `.card-title` je zrušený, mezeru dává hlavička nebo rodič.
- Widgety Dashboardu (`.fa-widget-title`) mají stejný vzhled přes mixin `card-title` z `_card.scss`.

### Nadpis s proklikem `.card-title-link`

Když nadpis vede na celostránkový přehled (např. Pokladna na kartě klienta):

```html
<h2 class="card-title">
	<a href="…" class="card-title-link"><i class="fa-regular fa-cash-register"></i><span>Pokladna</span></a>
</h2>
```

Text v primární barvě, při najetí podtržený jen text ve `span` (ne ikona).

## Hlavička karty `.card-head`

Řádek s nadpisem vlevo a filtrem, přepínačem nebo tlačítkem vpravo, pod ním mezera 12 px. Na úzké šířce se zalomí.

```html
<div class="card-head">
	<h2 class="card-title"><i class="fa-regular fa-history"></i>Přehled událostí</h2>
	<a class="btn btn-sm btn-primary btn-new" href="…">Nový doklad</a>
</div>
```

## Co nedělat

- Nadpis karty nepsat jako `<strong>` v `.card-header` ani jako holý `h6` s vlastní velikostí a barvou.
- Velikost, řez ani barvu nadpisu v projektu nepřebíjet. Projekt smí upravit jen rozložení (např. šířku ikony kvůli zarovnání s obsahem).
