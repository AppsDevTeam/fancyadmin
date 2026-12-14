# Datum a čas (flatpickr)

Pole pro datum a čas používají [flatpickr](https://github.com/flatpickr/flatpickr) místo
nativních inputů, jejichž formát se řídí jazykem prohlížeče (anglický = `mm/dd/rrrr`, AM/PM).

Balíček dodává **vzhled i chování**. Flatpickr je jeho závislost: `app.js` ho potřebuje pro výběr
období (`dateRange.js`) a `app.scss` přes `@use 'flatpickr'` nese vzhled kalendáře. Na datová pole
formulářů se ale picker sám nezapne, to projekt zapojí jedním initem (viz workflow níž); od té chvíle
picker naskakuje na datová pole sám a formulář nemusí dělat nic.

---

## Co je kde

| soubor | co dělá |
|---|---|
| `assets/scss/_flatpickr.scss` | vzhled kalendáře; na prvním řádku si přes `@use` natahuje základní CSS flatpickru |
| `assets/js/dateInput.js` | inicializace pickeru, úklid instancí po AJAXu, zapojení obou pluginů |
| `assets/js/flatpickrYearSelect.js` | plugin: rok jako rozbalovací seznam |
| `assets/js/flatpickrTimeSelect.js` | plugin: hodiny a minuty jako rozbalovací seznamy |
| `assets/js/flatpickrDropdown.js` | panel se seznamem pro všechny tři selecty (měsíc, rok, čas) |
| `assets/js/dateRange.js` | výběr období nad poli s `data-adt-daterange` (viz níž) |
| `assets/scss/_dateRange.scss` | vzhled výběru období |

`app.scss` skin i výběr období importuje, `app.js` načítá `dateRange.js` (ten si flatpickr
a pluginy natáhne sám). `dateInput.js` se na pole formulářů nasazuje až z projektu.

---

## Zapojení v projektu (jednorázově)

**1. Závislost** - flatpickr musí mít projekt v `package.json` (fancyadmin ho importuje z `app.js`):

```bash
yarn add flatpickr
```

**2. SCSS** - nic, skin je v `app.scss`. Projekt, který si ho dřív natahoval sám
(`@use '…/vendor/adt/fancyadmin/assets/scss/flatpickr'`), ho může nechat i odebrat: jde o stejný
soubor a Sass ho načte jednou.

**3. JS** — init na DOM ready i po AJAXu:

```js
import { Czech } from 'flatpickr/dist/l10n/cs.js';
import { initDateInput } from '@fancyadmin/js/dateInput';
import { onContentLoaded } from '@fancyadmin/js/naja';

const options = { locale: Czech, minuteIncrement: 15 };

onContentLoaded(function () { initDateInput(options); });
```

Tím to končí — zbytek (pluginy, panel se seznamem) si `dateInput.js` natáhne sám.

---

## Použití ve formuláři

Markup — **nic**. Picker se nasadí na každý nativní `date` / `time` / `datetime-local`
input, tedy na všechno, co vyrobí `addDate()`, `addTime()` a `addDateTime()`:

```php
$form->addDateTime('startsAt', 'Od');   // picker, 24h, zobrazuje d.m.Y H:i
$form->addDate('issuedAt', 'Vystaveno');
```

Z typu inputu se odvodí `dateFormat` (formát, ve kterém hodnotu čeká Nette
`DateTimeControl` — `Y-m-d`, `H:i`, `Y-m-d\TH:i`, s vteřinami u `withSeconds`), české
zobrazení přes `altInput`/`altFormat` a `allowInput`. Atributy `min`/`max`, které Nette
vykresluje z pravidla `RANGE`, se mapují na `minDate`/`maxDate` (u času
`minTime`/`maxTime`).

### Přebití pro konkrétní pole

Atribut `data-flatpickr` (JSON) má přednost před odvozeným nastavením i před výchozím
z `initDateInput`. Hodí se na meze, které nejsou validačním pravidlem — typicky datum
narození, kde jde jen o rozsah roků v seznamu:

```php
$form->addDate('dateOfBirth', 'Datum narození')
    ->setHtmlAttribute('data-flatpickr', Json::encode([
        'minDate' => (new DateTimeImmutable('-120 years'))->format('Y-m-d'),
        'maxDate' => (new DateTimeImmutable('today'))->format('Y-m-d'),
    ]));
```

Stejný atribut zapne picker i na obyčejném `text` inputu (např. ovladač v toolbaru);
tam se neodvozuje nic, všechno řeknou options.

### Vypnutí pickeru

Třída `date-default` na inputu — stejná konvence jako `select-default` u Tom Selectu.
Pole pak zůstane nativní.

---

## Co picker umí navíc proti výchozímu flatpickru

| prvek | kdo ho vyrábí |
|---|---|
| měsíc | flatpickr sám (`monthSelectorType: "dropdown"` je výchozí) |
| rok | plugin `flatpickrYearSelect` — flatpickr ho renderuje jako číselné pole |
| hodiny a minuty | plugin `flatpickrTimeSelect` — seznam vedle číselného pole, které zůstává editovatelné |

Rozbalený seznam u všech tří nekreslí prohlížeč, ale `flatpickrDropdown.js`: na `mousedown`
zruší nativní seznam a vedle pole vykreslí vlastní panel (`.flatpickr-dropdown`). Důvod je
v šířce a umístění — nativní seznam je široký jako select (u času, kde je ze selectu vidět
jen šipka, tedy pár pixelů) a Firefox ho překlápí přes kalendář, aby vybraná položka seděla
na tlačítku. Select zůstává v DOM kvůli hodnotě, klávesnici a přístupnosti; šipkami jde
hodnotu měnit bez otevírání panelu.

Rozsah let se bere z `minDate`/`maxDate` (ty můžou přijít i z atributů `min`/`max`),
jinak je to aktuální rok ±10. **Pro pole typu „datum narození" je proto potřeba nastavit
`minDate`,** jinak se starší ročník nedá vybrat ze seznamu.

Krok minut se bere z `minuteIncrement` instance (výchozí flatpickr = 5). Má odpovídat
mřížce, ve které projekt plánuje — jinak jdou vybrat časy, které v kalendáři neexistují.
V adt-dent je to 15 minut (`SLOT_MINUTES` v `calendar-common.js`).

---

## Na co si dát pozor

**Neimportuj v projektu `flatpickr/dist/flatpickr.css`.** Skin si ho tahá sám a druhá kopie
by podle pořadí ve svazku mohla náš vzhled přebít.

**Specificita.** Základní CSS flatpickru cílí na prvky dvěma třídami
(`.flatpickr-current-month .flatpickr-monthDropdown-months`). Pravidla ve skinu proto musí mít
aspoň tři, jinak tiše spadnou na vendor vzhled — stalo se to při přesunu společného bloku
o úroveň výš (zmizela šipka selectu a odsazení položek).

**Tom Select.** Každý `<select>` uvnitř kalendáře musí mít třídu `select-default`, jinak si ho
převezme Tom Select (builtin `Select` z adt-js-components s `select.selector`
`select:not(.select-default)`) a otevře jeho seznam mimo kalendář. Pluginy si ji přidávají samy,
u měsíce to dělá `dateInput.js`. Hlídá to `tests/js/flatpickrSelects.test.js`.

**Panel se seznamem** se vkládá do `fp.calendarContainer` a pozici dostává v proměnných
`--dropdown-top` / `--dropdown-left` (počítá ji JS z polohy pole v okně). Otevírá se pod pole,
nad něj, když se dole nevejde, a když se nevejde nikam, na stranu s víc místem a zkrácený na ni
(`--dropdown-max-height`). K vybrané položce se posouvá jen samotný panel - `scrollIntoView`
by posouval i stránku.

**Umístění kalendáře** nedělá flatpickr, ale `positionCalendar()` z `dateInput.js` (option
`position`, jde použít i u vlastních instancí): vestavěné počítá výšku kalendáře bez odsazení
skinu a co se nevejde nad pole, otevře dolů přes spodek okna, takže se stránka prodlouží
a dostane posuvník. Vlastní umístění vybírá stranu stejně jako panel se seznamem (sdílené
`placeVertically()` z `flatpickrDropdown.js`, používá ho i výběr období), kalendář drží vždy
v okně a po posunu panelu nebo modalu ho přesune za polem.

**Projekt bez pickeru na formulářích** (bez `initDateInput`) nese flatpickr stejně, kvůli výběru
období v `app.js`.

---

## Výběr období (`data-adt-daterange`)

Pole s atributem `data-adt-daterange` dostane výběr období: vlevo předvolená období, při vlastním
rozsahu vpravo kalendář flatpickru (`mode: 'range'`, na širší obrazovce dva měsíce) a čas od a do
(plugin `flatpickrTimeSelect`), dole Zrušit a Použít. Nahrazuje jQuery `daterangepicker`, atribut
má stejný tvar, takže serverová strana (`FilterPeriod` z `adt/datagrid-components`, formuláře projektů)
zůstává:

```php
$form->addText('dateRange')
    ->setHtmlAttribute('readonly', 'readonly')
    ->setHtmlAttribute('data-adt-daterange', [
        'locale' => [
            'format' => 'D.M.YYYY HH:mm',          // tokeny momentu: D, DD, M, MM, YYYY, H, HH, mm, ss
            'applyLabel' => 'Použít',
            'cancelLabel' => 'Zrušit',
            'customRangeLabel' => 'Vlastní rozsah',
        ],
        'ranges' => [
            'today' => ['label' => 'Dnes', 'range' => ['7.12.2026 0:00', '7.12.2026 23:59']],
        ],
        'timePickerIncrement' => 15,                // nepovinné, krok minut (výchozí 1)
    ]);
```

- Hodnota pole je popisek předvolby, nebo vlastní rozsah `od - do` ve formátu `locale.format`.
  Rozsah na celé dny (od 00:00 do 23:59) se píše bez času (`1.12.2026 - 5.12.2026`), server ho čte
  jako od půlnoci do konce dne (`FilterPeriod`, `DateRangeFilterForm` v projektech to umí).
- Hranice předvolby (`range`) jsou text ve formátu `locale.format`, nebo PHP `DateTime`
  serializovaný do JSON (`{date: 'Y-m-d H:i:s.u'}`).
- Po výběru dostane pole nativní `change` (bublá), takže funguje `data-autosubmit-change` i jQuery
  handler `$(…).on('change')`.
- Názvy dnů a měsíců a první den týdne bere z `Intl` podle `<html lang>`, projekt nic nenastavuje.
- Esc picker zavře a do panelu ani modalu kolem pole se nedostane (`preventDefault`, viz `formFocus.js`).
- Pole už inicializované (i vlastním kódem projektu, `input._dateRange`) se přeskakuje; init volá
  `app.js` pro stránku i každý překreslený snippet.

### Přechod z daterangepickeru

Z `package.json` projektu pryč: `daterangepicker`, `moment` (pokud ho projekt nepoužívá sám)
a `jquery-ui-bundle` (viz [datagrid-sortable.md](datagrid-sortable.md)), import `jquery-ui-bundle`
z vlastního JS. Styly `.daterangepicker` v projektu už nic nestylují, vzhled má `.date-range-picker`.
