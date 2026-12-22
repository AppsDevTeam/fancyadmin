# Komponenty formulářů

Stavební bloky dlouhých formulářů detailu záznamu: sekce jako karta, výběr typu jako dlaždice, jazykové
verze polí jako záložky, tabulka opakovaných řádků, zděděná hodnota, informační box a přepínač
Aktivní v hlavičce. Nejsou to komponenty se stavem, ale šablony, SCSS a JS nad poli Nette Forms.

## Co je kde

| soubor | co dělá |
|---|---|
| `src/UI/Components/FormComponents/formComponents.latte` | bloky `formSection`, `choiceTiles`, `statusSwitch`, `translations` |
| `assets/scss/_formSection.scss`, `_choiceTiles.scss`, `_translations.scss`, `_rowEditor.scss`, `_fallbackInput.scss`, `_callout.scss`, `_statusSwitch.scss`, `_tabErrors.scss` | vzhled (součást `app.scss`), jen `--fa-*`, `--primaryColor` a `--bs-*` |
| `assets/js/translations.js` | stav vyplnění jazyka, přidání a odebrání jazyka, otevření jazyka s chybou |
| `assets/js/tabErrors.js` | počet chyb v záložkách stránky, otevření záložky s chybou, odkaz `#id` na pole ve skryté záložce |
| `assets/js/rowEditor.js` | prázdný stav tabulky řádků, zvýraznění a fokus nového řádku |
| `src/lang/fcadmin.*.yml` | texty `fcadmin.translations.*`, `fcadmin.statusSwitch.*`, `fcadmin.rowEditor.*` |

JS si projekt importuje sám (`@fancyadmin/js/translations`, `@fancyadmin/js/tabErrors`, `@fancyadmin/js/rowEditor`),
moduly běží na DOM ready i na HTML vložené AJAXem (`observe()`) a na jeden prvek se nenavážou dvakrát.

Nové proměnné v `_variables.scss` (odvozené přes `color-mix()`, platí pro světlý i tmavý režim):
`--fa-section-padding-x`, `--fa-override-bg`, `--fa-override-border`,
`--fa-tile-selected-bg`, `--fa-state-complete`, `--fa-state-partial`, `--fa-state-empty`.

## Šablona

```latte
{import ADT\FancyAdmin\UI\Components\FormComponents\FormComponents::TEMPLATE}
```

### Sekce formuláře

```latte
{embed formSection, title: 'Cena', description: 'Základní cena dopravy.', id: 'prices'}
	{block actions}<a href="…" class="btn btn-sm btn-outline-secondary">…</a>{/block}
	{block body}{formPair price}{/block}
{/embed}
```

Karta s nadpisem, popisem a nepovinnými akcemi v hlavičce. `id` dostane `<section>`, takže na sekci jde
navázat přepínač Nette (`->toggle('prices')`) nebo odkaz `#prices`. Nadpis a rozložení hlavičky jsou
`.card-title` a `.card-head` z [card.md](card.md).

### Dlaždice

```latte
{include choiceTiles, control: $form['type'], options: [
	1 => [icon: 'fa-truck', description: 'Kurýr doveze zásilku domů'],
]}
```

`RadioList` jako mřížka dlaždic (4 → 2 → 1 sloupec). Pod dlaždicí je skutečné radio, šipky i mezerník
fungují nativně, vybraný stav nerozlišuje jen barva (kroužek vpravo). Chyby jdou do
`snippet-{htmlId}-errors` jako u ostatních polí.

### Přepínač Aktivní v hlavičce

```latte
{include statusSwitch, control: $form['isActive'], form: $form->getElementPrototype()->getAttribute('id')}
```

Hlavička stránky je mimo `<form>`, pole k formuláři patří přes atribut `form`. Text *Aktivní* / *Neaktivní*
a barvu přepíná CSS (`:has(:checked)`), vlastní texty přes `on` a `off`.

### Jazykové verze

```latte
{embed translations, container: $form['translations'] ?? null, defaultLocale: 'cs', locales: ['cs' => 'Čeština', 'en' => 'Angličtina'], id: 'delivery-translations'}
	{block default}{formPair name}{/block}
	{block fields}{formPair $translation['name']}{/block}
{/embed}
```

- `container` je `DynamicContainer` překladů, ve kterém každý řádek nese jazyk v poli `locale`
  (`localeControl`). Bez něj (e-shop s jedním jazykem) se vykreslí jen blok `default`, bez záložek.
- `default` jsou pole výchozího jazyka, první záložka s odznakem *výchozí*. Formulář, který má pole
  výchozího jazyka jinde, předá `hasDefault: false` - záložky jsou pak jen pro překlady.
- Záložka nese stav vyplnění jazyka: plná tečka (vše vyplněno), půlka (částečně), prázdný kroužek (nic)
  a vykřičník místo tečky, když je v jazyce chyba. Stav se přepočítá při psaní. Počítají se textová pole
  a výběry, ne zaškrtávátka; pomocné pole v panelu (např. výběr, odkud obsah zkopírovat) dostane
  `data-fa-translations-ignore`.
- Lišta je hlavička karty se záložkami z [tabs.md](tabs.md) (`.tabs-header`, `.nav-tabs-sm`), jezdec a posuvnou
  lištu dodává `@fancyadmin/js/tabs`. Pod 768 px je přidání jazyka nad záložkami.
- *Přidat jazyk* nabízí jazyky z `locales`, které ještě nemají řádek. Řádek přidá builtin Replicator
  (`addRow()`), modul mu nastaví jazyk a záložku. Odebrání je builtin `data-adt-replicator-remove`, jazyk se
  vrátí do nabídky.
- Panely jazyků leží v obalu replikátoru, ne přímo v `.tab-content`, proto je skrývá vlastní pravidlo
  `.fa-translations .tab-pane:not(.active)`.
- Chyba ve skrytém jazyce (validace při odeslání, AJAXová odpověď) otevře jeho záložku. Při psaní v otevřeném
  jazyce se záložka nepřepíná.

## Záložky stránky s chybami

Záložky Bootstrapu (`data-bs-toggle="tab"`) s atributem `data-fa-tab-errors` na `<ul>` dostanou u každé
záložky počet polí s `.is-invalid` v jejím panelu. Při načtení, po AJAXu a po validaci při odeslání se
otevře záložka s chybou, když v otevřené žádná není. Odkaz `<a href="#id-pole">` na pole ve skrytém panelu
otevře všechny panely nad ním (i záložku jazyka) a pole zaostří.

## Tabulka opakovaných řádků

Markup nad builtiny Replicator a ReplicatorRows (`docs/js-components.md`):

```html
<div class="fa-row-editor" data-fa-row-editor data-adt-replicator-rows="">
	<div class="fa-row-editor__scroll" data-fa-row-editor-table>
		<table class="table fa-row-editor__table">
			<thead>…</thead>
			<tbody data-adt-replicator="…šablona <tr>…">
				<tr class="fa-row-editor__row" data-adt-replicator-item>
					<td><label class="fa-row-editor__label" for="…">Země</label><select data-adt-select='{"dropdownParent": "body"}' …></select></td>
					<td class="fa-row-editor__actions">
						<button type="button" class="fa-row-editor__remove" data-adt-replicator-remove aria-label="Odebrat">…</button>
					</td>
				</tr>
			</tbody>
		</table>
	</div>
	<p class="fa-row-editor__empty" data-fa-row-editor-empty hidden>Zatím žádná země.</p>
	<div class="fa-row-editor__footer"><span></span><button type="button" data-adt-replicator-rows-add>Přidat</button></div>
</div>
```

Od 768 px tabulka, pod tím každý řádek jako karta s viditelnými popisky (`.fa-row-editor__label` je na
desktopu jen pro čtečky). Číselné sloupce `.fa-row-editor__num` jsou zarovnané vpravo. Prázdná hodnota
`data-adt-replicator-rows` = odebrání řádku formulář neodesílá. Tabulka má `overflow`, select v ní proto potřebuje
`data-adt-select='{"dropdownParent": "body"}'`, jinak se jeho seznam ořízne.

## Zděděná hodnota

`<input class="form-control fa-fallback-input" placeholder="12.90">` - nepovinné pole, které přebírá hodnotu
odjinud. Zděděná hodnota je v placeholderu, vyplněné pole se zvýrazní jako vlastní hodnota (rámeček, pozadí,
řez písma). Pole musí mít placeholder vždy, aspoň mezeru, jinak `:placeholder-shown` neplatí. Legenda nad
tabulkou: `.fa-fallback-legend` s `.fa-fallback-legend__swatch` a `--override`.

## Informační box

`.fa-callout` (informace) a `.fa-callout--warning`: `__top` s `__body` (ikona `__icon`, `__title`, `__text`)
a akcí vpravo, pod tím přehled hodnot `__items` > `__item` (`__item-key`, `dl.__item-values` > `__pair`).
