# Filtr v hlavičce sloupce

Náhrada tlačítka **Filtry** a řádku filtrů nad gridem (`CollapsibleFiltersTrait`, viz `datagrid-filters.md`).
Klik na název sloupce otevře malý panel (Bootstrap dropdown) s polem filtru jen pro tento sloupec, ikona v poli
hledání panel se všemi filtry gridu. Pod lištou je pruh aktivních filtrů: vybraná sestava, počet „X z Y záznamů“,
čipy s hodnotou a křížkem a odkaz „Zrušit filtry“. Výchozí filtr gridu může být zapínací tlačítko v liště
(„Jen aktivní“).

## Použití

Trait do potomka `ADT\Datagrid\Component\DataGrid` místo `CollapsibleFiltersTrait`:

```php
use ADT\Datagrid\Component\DataGrid;
use ADT\FancyAdmin\UI\Components\Grids\ColumnFiltersTrait;

class AppDataGrid extends DataGrid
{
	use ColumnFiltersTrait;
}
```

Šablona projektu dál dědí z `{extends $originalTemplate}` a vlastní tlačítka lišty přidá blokem `toolbar`, stejně
jako u `CollapsibleFiltersTrait`. Hromadné akce (`addGroupAction()` a spol.) do lišty nepatří, kreslí je trait
v plovoucí liště (níže).

Počet bez filtrů grid nezná, dodá ho vlastník gridu (typicky nový query objekt bez filtrů - u gridu nad
`QueryObjectDataSource` to `BaseGridTrait` udělá sám; grid s jiným zdrojem dat si ho dodá vlastním callbackem),
a projekt může přejmenovat „záznamy“:

```php
$grid->setUnfilteredCountCallback(fn(): int => $this->createUnfilteredQuery()->count());
$grid->setCountTranslation('app.orderGrid.count'); // '{1}%formatted% objednávka|[2,4]…|[5,+Inf[%formatted% objednávek'
```

Výchozí filtr jako zapínací tlačítko v liště (volá se po `setDefaultFilter()`):

```php
$grid->setDefaultFilter(['active' => 1]);
$grid->addDefaultFilterToggle('active', 'app.countryGrid.onlyActive'); // popisek podle výchozí hodnoty
```

Nastavení sloupců (viditelnost, pořadí, šířka z dialogu Sloupce) se bez dalšího drží v session. Uložené sestavy
(filtry + nastavení sloupců pod názvem, soukromé nebo sdílené s týmem) bez úložiště nejsou. Obojí zapne konfigurace,
`BaseGridTrait` pak úložiště každému gridu s `ColumnFiltersTrait` nastaví sám pod klíčem
`{presenter}:{plné jméno gridu}`:

```neon
fancyadmin:
	datagrid:
		presetEntity: App\Model\Entities\GridFilter              # implements GridFilter, use GridFilterTrait + GridFilterPresetTrait
		columnSettingEntity: App\Model\Entities\GridColumnSetting # implements GridColumnSetting, use GridColumnSettingTrait
```

- **Zavřít sestavu** (křížek vpravo v pruhu, Bez sestavy) vrátí sloupce a filtry, které uživatel měl před první
  vybranou sestavou - záloha je v nastavení sloupců pod klíčem `beforePreset`, vzniká při výběru sestavy ze seznamu,
  přepnutí na další sestavu ji nemění. Sestava vzniklá uložením zálohu nemá (změny jsou v ní), Zavřít sestavu pak
  vrátí výchozí filtry i sloupce.
- **Sestavy** leží v tabulce uložených filtrů (`grid_filter`) vedle pokročilých filtrů datagrid-components, odliší je
  sloupec `type` (`GridFilterType::Preset` / `Advanced`). `GridFilterQueryTrait` bez `byType()` vrací jen pokročilé,
  jinak by je pokročilé hledání vypsalo mezi své. Autor je `createdBy`, sdílenou (`shared`) vidí celý tým, měnit
  a mazat ji smí autor a uživatel s právem na plná data (`isAllowedFullDataAclResource()`); v projektu s účty patří
  sestava k vybranému účtu. Unikátní index si entita určí sama - název je unikátní u autora, třeba
  `#[ORM\UniqueConstraint(columns: ['grid', 'type', 'created_by_id', 'name'])]`.
- **Nastavení sloupců** je jeden řádek na identitu a grid (`GridColumnSettingTrait`, unikátní `identity` + `grid`,
  identita se smaže i s nastavením).
- **Přechod existujícího projektu**: bez sestav se nic nemění - `GridFilterTrait` je stejný a `GridFilterQueryTrait`
  filtruje podle typu, jen když ho entita má. Kdo sestavy zapne, přidá entitě `GridFilterPresetTrait` (sloupce
  `type` s výchozím `advanced`, `shared` s výchozím 1 - dosavadní pokročilé filtry jsou společné - a `columns`)
  a vygeneruje migraci. Query objekt uložených filtrů může přepisy `byGrid()` / `byName()` kvůli návratovému typu
  smazat, trait už vrací `static`.
- Jiné úložiště (třeba API) jde nastavit ručně přes `setColumnSettingsStorage()` / `setPresetStorage()`
  (`GridColumnSettingsStorage`, `GridPresetStorage`).

JS a styly:

```js
import { configureColumnFilters } from '@fancyadmin/js/columnFilters';
configureColumnFilters({ locale: Czech }); // jazyk kalendáře období
```

`_datagridColumnFilters.scss` je součástí `app.scss`.

## Co je kde

| soubor | co dělá |
|---|---|
| `src/UI/Components/Grids/ColumnFiltersTrait.php` | šablona, filtry do panelů, čipy, hodnoty čipů, počty, výchozí filtr |
| `src/UI/Components/Grids/FilterChip.php` | jeden čip pruhu |
| `src/UI/Components/Grids/GridColumnSettingsStorage.php` | úložiště nastavení sloupců u uživatele |
| `src/UI/Components/Grids/GridPresetStorage.php`, `GridPreset.php`, `GridPresetException.php` | uložené sestavy |
| `src/Model/Grid/DoctrineGridPresetStorage.php`, `DoctrineGridColumnSettingsStorage.php` | úložiště v entitách projektu (konfigurace `datagrid`) |
| `src/Model/Entities/GridFilterPresetTrait.php`, `GridColumnSettingTrait.php`, `Enums/GridFilterType.php` | entity sestav a nastavení sloupců |
| `src/UI/Components/Grids/DataGridColumnFilters.latte` | lišta, pruh, hlavička s panely, pole podle typu, prázdný výsledek |
| `assets/js/columnFilters.js` | panely (Popper `fixed`), půjčení pole panelu sloupce, Použít, Zrušit filtr, vrácení hodnot při zavření, období, fokus |
| `assets/scss/_datagridColumnFilters.scss` | vzhled, proměnné `--fa-filters-*` pro světlý i tmavý režim |
| `src/lang/fcadmin.*.yml` | `fcadmin.datagrid.columnFilters.*` |

## Chování

- **Panel všech filtrů** (`[data-part="more-filters"]`, otevře ho ikona `fa-sliders` v poli hledání s počtem
  aktivních filtrů, grid bez hledání má místo ní tlačítko Filtry v liště; v testech `[data-fa-filters-column="_more"]`).
  Má sekce **Sloupce v tabulce**, **Skryté sloupce** (s tlačítkem Zobrazit sloupec) a **Další filtry**
  (`getFilterSections()`; filtr bez sloupce = ani stejný klíč, ani `getColumn()`). U vyplněného pole je Zrušit
  (u výchozího filtru vždy Vrátit výchozí), v patičce Zrušit vše a Použít. Zrušit i Zrušit vše jen vyprázdní pole,
  odešle až Použít. Hledání je široké nejvýš 420 px (nejméně 260 px). Panel začíná na levé hraně hledání a má jeho šířku (nejméně 360 px). Projekt, který filtr
  bez sloupce mít nechce, si to hlídá sám (testem nad gridy).
- **Kde je pole filtru.** Každé pole je v DOM jen jednou, formulář tak nemá duplicitní `name`: domovem je
  panel všech filtrů. Panel sloupce (hlavička viditelného sloupce se stejným klíčem nebo sloupce, nad kterým
  filtr hledá, `OneColumnFilter::getColumn()`) si pole při otevření půjčí a po zavření vrátí (`columnFilters.js`).
- **Panel sloupce:** nadpis sloupce, Skrýt sloupec (`hideColumn!`, ne u prvního sloupce a jen u gridu se
  skrývatelnými sloupci), pole s popiskem Filtr a patička Zrušit filtr (`[data-part="field-clear"]`, vyprázdní
  a hned odešle) a Použít. Šířka 280 px.
- **Čip** filtru viditelného sloupce otevře panel sloupce, filtr skrytého sloupce (ikona `fa-eye-slash`) nebo bez
  sloupce otevře panel všech filtrů a jeho pole krátce podbarví. Celá hodnota a upozornění na skrytý sloupec
  jsou v tooltipu.
- **Kdy se filtruje.** Až tlačítkem **Použít** (nebo Enter v textovém poli). Trait vypíná autosubmit knihovny.
  Zavření panelu bez Použít (Esc, klik mimo, posun stránky) vrátí pole na hodnoty ze serveru.
  Panel je vysoký nejvýš do spodního okraje okna nebo rychlé lišty (výšku dopočítá `columnFilters.js` podle
  místa pod tlačítkem), hlavička a patička stojí a posouvá se jen obsah.
- **Načítání při scrollu** (`datagrid-infinite-scroll`): lišta `.fa-filters-bar` zůstává přilepená nahoře
  stejně jako dřív `.main-search-filter` a hlavička tabulky se přilepí pod ni. Při scrollu nahoru se nad lištu vrací
  hlavička stránky, ale jen první `#content > .header`; další `.header` na stránce (nadpisy sekcí s gridy) zůstávají na místě.
  Počet načtených stránek je v persistentním `page` gridu (`handleLoadMore()` ho nastaví a odpověď přepíše adresu
  přes `_datagrid_url`), donačtení nepřidává záznam historie. Zpět z detailu i obnovení stránky tak vykreslí stejné
  řádky a obnovená pozice ve stránce sedí.
- **Zrušit filtr** v panelu vyprázdní jeho pole a odešle formulář, křížek u čipu volá `resetColumnFilter!`,
  „Zrušit filtry“ v pruhu `clearFilters!` (filtry na výchozí hodnoty, hledaný text zůstává), „Zrušit všechny
  filtry“ v prázdném výsledku `resetFilter!` (i hledání).
- **Pruh** je vidět jen s aktivním filtrem, vybranou sestavou nebo sloupci jinými než výchozí. **Počet** „X z Y“ (X tučně), bez filtrů a
  hledání jen „Y záznamů“.
  Při načítání při scrollu (`setInfiniteScroll()`) dává X zdroj dat - stránkovač počet nezná a vykreslené jsou
  jen načtené řádky.
- **Výchozí filtr** gridu (`setDefaultFilter()`) ve výchozí hodnotě se za aktivní nepočítá a čip nemá. Jiná hodnota
  je běžný čip, jehož křížek vrátí výchozí hodnotu, ne prázdný filtr.
- **Přepínač výchozího filtru** (`addDefaultFilterToggle()`) je zapínací tlačítko v liště za výběrem sestavy
  (`btn-outline-primary`, zapnuté `active` a `aria-pressed`), zapnutý = výchozí hodnota. Vypnutí
  nastaví „Vše“ (`DEFAULT_FILTER_ALL`, `all` - prázdná hodnota by z URL zmizela a grid si stav jinde nepamatuje,
  takže by se po načtení vrátil výchozí filtr) signálem `toggleDefaultFilter!`. Trait přidá volbu „Vše“
  výběrovému filtru (`addFilterSelect()`) a dotazu ji předá jako žádnou hodnotu; jiný filtr (ajax select bez
  pevných voleb) zůstane v panelu, jak je, „Vše“ je jen stav přepínače. Dokud platí výchozí hodnota, řídí se viditelnost sloupce filtru
  nastavením sloupců (typicky `setDefaultHide()`); jiná hodnota sloupec zobrazí vždy a sloupec, který vypnutím
  přibyl, se krátce podbarví (`data-fa-filters-revealed`, `.fa-filters-col-new`). Pole ukazuje volby
  jako tlačítka s poznámkou „výchozí“ a místo Zrušit filtr má Vrátit výchozí.
- **Hledání ve viditelných sloupcích** (`addFilterFulltext()`, filtr `fulltext`): pole na začátku lišty, mimo
  překreslovaný snippet (rozepsaný text i fokus zůstanou). Odešle se 400 ms po posledním znaku od 2 znaků,
  smazání, křížek v poli a Enter hned. Hledá přes NEBO ve všech textových filtrech sloupců, které jsou vidět. `BaseGridTrait`
  ho přidá každému gridu nad `QueryObjectDataSource` s textovým filtrem (bez vlastního `search`): každý filtr
  pustí na nový query objekt
  gridu (`createQueryObject()` + `initQueryObject()`, vlastní podmínka filtru, jinak `by(sloupce, CONTAINS)`),
  sjednotí nalezená ID a grid omezí `by('id', $ids)` - filtry s vlastní podmínkou přes NEBO jinak spojit nejde.
  Hledání není aktivní filtr: nemá čip ani počet.
- **Vlastní hledání gridu** (filtr `search`, grid bez hledání ve viditelných sloupcích): stejné pole
  s placeholderem „Hledat“ a odesílá se stejně (od 2 znaků, smazání a Enter hned). Samostatné pole
  `filter-search` knihovny se kreslí jen u gridu, který má obojí.
- **Čip Sloupce** (`COLUMNS_CHIP`, `getColumnsChip()`): když se sloupce liší od výchozích (pořadí z definice,
  skryté podle `setDefaultHide()`, šířky Auto - `getColumnState()`), je v pruhu čip „Sloupce: 6 z 8 zobrazeno,
  pořadí, šířky“ (jen části, které se od výchozích liší, např. jen „Sloupce: šířky“). Klik otevře dialog Sloupce, křížek (`resetColumns!`) vrátí při neuložené změně sloupce
  sestavy, jinak výchozí. Stav proti sestavě má jako čipy filtrů, sestava s jinými sloupci po návratu na výchozí
  ukáže odebraný čip s ↺ (týž signál). Uložit jako sestavu jde i jen se změněnými sloupci. Čip stojí vždy první, od filtrů ho dělí oddělovač.
- **Uložené sestavy:** výběr sestavy je tlačítko za hledáním (záložka, název vybrané sestavy nebo „Sestavy“,
  persistentní parametr gridu `preset`), první oddíl pruhu je záložka, název sestavy · počet (bez sestavy jen počet), křížek
  Zavřít sestavu (zůstane uložená) je úplně vpravo za uložením. Text „upraveno“ se nikde neukazuje, změnu proti
  sestavě ukazují čárkované čipy a Uložit změny. Mezery v pruhu dává jen `gap` (8 px), oddělovače mají barvu rámečku. Seznam sestav je menu akcí: Bez sestavy (zavře sestavu), Moje a Sdílené sestavy s
  fajfkou u vybrané, pod názvem „Hledá „…““ a viditelnost („Soukromá“, „Sdílená s týmem“, „Sdílená · autor“); u mých tužka, která
  ve stejném dropdownu ukáže úpravu (název, viditelnost, Smazat s potvrzením ve stejném místě, Uložit). Uložit
  jako novou je jen v pruhu. Uložení
  je vpravo v pruhu podle stavu: bez sestavy „Uložit jako sestavu“, sestava beze změn „Uloženo“, moje upravená
  sestava „Uložit změny“ (POST `overwrite`) se šipkou (Uložit jako novou sestavu, Zahodit změny = znovu
  `applyPreset!` s `discard`), cizí upravená sestava Zahodit změny a Uložit jako novou. Panel nové sestavy předvyplní
  „název - kopie“ a řekne, co se uloží (filtry, hledaný text, sloupce). Sestava ukládá filtry (i vlastní hledání `search` a „Vše“
  přepínače výchozího filtru, vynechává `fulltext` a nezaškrtnutá zaškrtávátka) a nastavení sloupců; výběr (`applyPreset!`) nastaví obojí, křížek (`clearPreset!`) vrátí výchozí
  filtry. Plný čip = uloženo ve vybrané sestavě, čárkovaný = neuloženo, bez vybrané sestavy jsou čárkované všechny
  (`FilterChip::$state`). Pořadí čipů filtrů: nejdřív filtry uložené v sestavě, pak neuložené (nové i změněné, čárkovaný
  obrys `.is-unsaved`) a na konci odebrané filtry sestavy (přeškrtnuté `.is-removed`, vrátí je signál
  `restorePresetFilter!`) - jen ty, jejichž hodnota se od sestavy liší (filtr sestavy ve výchozí hodnotě
  nebo „Vše“ přepínače odebraný není). Nová sestava `savePreset!` (POST `name`, `shared`), přejmenování a viditelnost
  `updatePreset!` (POST `id`, `name`, `shared`), smazání `deletePreset!`. Pole sestav nemají `name`, do formuláře
  filtrů se neposílají. Hlášky jsou flash zprávy (uložená sestava, uložené změny, zahozené změny, smazaná
  sestava, upravené sloupce). Kdo smí sestavu měnit, rozhoduje úložiště (`GridPreset::$editable`, jinak
  `GridPresetException` 403); neplatný název vrátí JS v `payload.faFiltersPresetError`.
- **Export** (`setExportPanel($handler, $email)`): tlačítko a panel místo tlačítek exportů knihovny - formát
  XLSX / CSV, „Jen sloupce zobrazené v tabulce“ (výchozí) a „Poslat na e-mail“ s předvyplněnou adresou. Stažení
  otevře JS mimo AJAX na adrese signálu `exportGrid!` (parametry `format`, `visible`), odeslání jde AJAXem
  (POST `format`, `visible`, `email`); neplatnou adresu vrátí `payload.faFiltersExportError`. Data a soubor
  připraví `$handler` vlastníka gridu podle aktuálních filtrů a hledání. Hotové napojení na adt/exporter je
  `addExportPanel()` z `BaseGridTrait`, viz [datagrid-export.md](datagrid-export.md).
- **Sloupce:** tlačítko Sloupce (jen grid s `setColumnsHideable()`) nahrazuje ozubené kolo knihovny a otevře dialog
  s jedním seznamem všech sloupců v aktuálním pořadí: úchyt (přetažení myší, na úchytu šipky nahoru a dolů),
  zaškrtávátko viditelnosti (skrytý sloupec zůstává na svém místě), šířka Úzký / Auto / Široký jako `view-switch`
  (`fa-filters-col-narrow` / `-wide` na buňkách), nad seznamem „Zobrazeno X z Y“. První sloupec gridu
  (`getLockedColumn()`, přišpendlený vlevo) je zamčený nahoře a vždy zobrazený, server ho tak drží i v
  `saveColumns!` a `hideColumn!`. Grid, kde první sloupec záznam neidentifikuje, zámek vypne
  `setFirstColumnLocked(false)`: všechny sloupce jdou přesouvat i skrýt a přišpendlí se ten, který je první. Patička: Zobrazit vše, Obnovit výchozí (pořadí z definice gridu, viditelnost podle
  `setDefaultHide()`, šířky Auto), Zrušit a Použít. Uloží se až Použít (signál `saveColumns!`, POST `columns` = JSON). Skryté sloupce knihovny
  (`_grid_hidden_columns`) trait čte a ukládá v tomtéž nastavení, takže `showColumn!` / `hideColumn!` fungují dál.
  Sloupce, které nastavení nezná (přibyly později), jsou na konci. Dialog se po dobu otevření přesune do `body`
  (obsah stránky je pevně umístěný, modal by skončil pod zatmavením) a zavření bez Použít ho vrátí.
- **Hromadné akce** (`datagridBulk.js`): select knihovny s Provést nahradila plovoucí lišta dole uprostřed, která se
  ukáže po zaškrtnutí řádku - zrušení výběru, počet („2 vybrané objednávky“, překlady `{prefix}one/few/many`,
  `setBulkLabel('admin.orderGrid.bulk')`) a akce jako tlačítka s ikonou (`->setAttribute(self::GROUP_ACTION_ICON,
  'print')`). Na desktopu nejvýš `BULK_VISIBLE_ACTIONS` tlačítek, další v nabídce Další, na telefonu jen nabídka Akce
  (spodní list). Na stránce s rychlou lištou se ukáže na jejím místě a lišta se do zrušení výběru schová
  (`body.fa-bulk-active`). Tlačítko jen nastaví skrytý výběr akce knihovny a odešle formulář gridu, akce s doplňujícím
  polem (`addGroupSelectAction` s volbami, text) ho ukáže v okně; pole je formuláři přiřazené atributem `form`, okno se
  po dobu otevření přesune do `body`. Výběr přežije načtení dalších řádků (nekonečné stránkování), jiné překreslení
  gridu a provedená akce ho zruší. Esc v liště výběr zruší a vrátí fokus na naposledy zaškrtnutý řádek.
- **Mezery:** lišta, pruh filtrů a tabulka jsou od sebe 8 px (`form:has(> .fa-filters-bar)`, gap 5 px + spodní okraj 3 px lišty a pruhu).
- **Tablet** (576-991 px): Sloupce a Export jsou jen ikona (`.fa-filters-bar-btn`, text zůstává v `title`
  a `aria-label`), hledání nejméně 220 px, panel všech filtrů nepřeteče pravý okraj okna. Jinak jako desktop.
- **Telefon** (pod 576 px): hledání na celý řádek, pod ním výběr sestavy (s názvem) a vpravo ikony Sloupce
  a Export. Nabídka ⋯ zůstává jen gridu s exporty knihovny bez panelu Export. Pruh má tři řádky: název
  a počet, čipy v jednom řádku s vodorovným posunem a šipkami jako posuvné záložky (`.fa-filters-chip-scroll`, `.nav-tabs-arrow`,
  zeslabení okraje mixin `scroll-fade` z `_tabs.scss`; na desktopu `display: contents`),
  dole Zrušit filtry vlevo a uložení s textem vpravo. Panely, seznam sestav (i úprava a smazání), panel uložení
  a dialog Sloupce jsou spodní list (`.fa-filters-sheet`, úchyt, zaoblení nahoře, ztmavení `.fa-filters-scrim`,
  klik do něj list zavře); nabídka u Uložit změny se dvěma položkami zůstává dropdownem, list z ní je až
  formulář Uložit jako novou. List se po dobu otevření přesune na konec formuláře gridu (jinak by ho přerostly
  vrstvy lepivé hlavičky tabulky), Esc proto zavírá `columnFilters.js` sám - Bootstrap by u přesunuté nabídky
  nenašel její tlačítko. Posun stránky list nezavře, fokus jde na list (ne do pole, vyjela by klávesnice).
  Dialog Sloupce je bez přepínače šířky (uložené šířky zůstávají), řádek se přetahuje i prstem (pointer
  events, `touch-action: none` na úchytu). Rozbalený seznam Tom Selectu u spodního okraje okna se otevře nad
  polem. Prázdný výsledek je na středu viditelné části posouvané tabulky.
- **Fokus po překreslení:** po Použít na hlavičku, po přepínači na přepínač, po odebrání čipu na další čip
  (bez něj na Zrušit filtry, bez pruhu do lišty).
- **Hlavička:** název filtrovatelného sloupce je tečkovaně podtržený, při najetí a s aktivním filtrem v barvě
  značky (`.fa-filters-toggle.is-active`), bez podkladu. Čtečka hodnotu filtru přečte ze skrytého textu.
- **Výběr s volbou Vše:** volba s prázdnou hodnotou (`['' => 'Vše', …]`) je v Tom Selectu placeholder
  a výběr jde zrušit křížkem (`addFilterSelect()` traitu, atribut `data-adt-select`).
- **Malý grid v panelu** (`CompactDataGridTrait`, [datagrid-compact.md](datagrid-compact.md)) má vlastní šablonu,
  `ColumnFiltersTrait` se s ním nekombinuje - grid v panelu dědí ze třídy projektu bez traitu.
- **Pole podle typu filtru:** text (Obsahuje), výběr a výběr více hodnot (Tom Select, rozbalený seznam plave nad oknem - po dobu otevření je v `body`, klik do něj panel nezavře a při posunu obsahu panelu se přepočítá jeho pozice),
  výběr s volbami jen 1 a 0 jako přepínač Vše / Ano / Ne, datum, období (rychlé volby + pole od - do
  s kalendářem flatpickr `range`, který se rozbalí pod polem v toku panelu, hodnoty do skrytých polí od/do
  filtru knihovny), rozsah čísel a zaškrtávátko.
  Vlastní filtr projektu s typem `select` (třeba ajax select, který nedědí z `FilterSelect`) je výběr a čip
  ukazuje popisek vybrané položky z prvku formuláře, ne její hodnotu.
- **Zaškrtávátko** (`addFilterCheckbox()`): nezaškrtnuté formulář posílá jako `false` (v adrese `false`), to není
  aktivní filtr ani čip.
- **Výběr více hodnot se skupinami** (`addFilterMultiSelect()` s volbami ve skupinách = `optgroup`): klik na nadpis
  skupiny v nabídce Tom Selectu vybere celou skupinu, u celé vybrané ji odznačí. Celá vybraná skupina (víc než
  jedna volba) je v čipu jednou položkou „Skupina (vše)“.
- **Prázdný výsledek** s aktivním filtrem nebo hledáním: ikona, nadpis a „Zrušit všechny filtry“ (zruší i hledání),
  na středu přes celou šířku tabulky (buňka s `colspan` nedostane mez ani zkracování prvního sloupce).
- Hledání (`search`, v liště sestav), přepínač aktivity, období (`FilterPeriod`), přepínače a exporty zůstávají v liště.
  Pokročilé hledání (`advancedSearch`) trait nevykresluje.
- Lišta i plovoucí panely filtrů (`.fa-filters-panel`) mají stupeň sm jako hlavička stránky (`$toolbar-contexts`):
  tlačítka, pole, Tom Select i hledání 32 px, ostatní rozbalovací menu a modaly zůstávají ve výchozím stupni.
  Pole hledání má barvy ostatních polí (`--inputBackground`, `--inputBorder`, hover a fokus jen rámeček).
