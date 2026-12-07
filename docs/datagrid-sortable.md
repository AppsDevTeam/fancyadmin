# Řazení řádků gridu tažením (`sortable.js`)

Grid se `setSortable()` se řadí tažením za úchyt `.handle-sort` (šablony ublaboo i `DataGridTree.latte`).
Dřív to dělalo jQuery UI sortable z `jquery-ui-bundle`, které s jQuery 4 nefunguje. Teď je to vlastní
modul bez závislostí `assets/js/sortable.js`, zapojený v `assets/js/datagrid.js`.

## Co se děje

- **Tabulka** (`tbody[data-sortable]` uvnitř `.datagrid`): řadí se řádky `tr`, jen svisle.
- **Strom** (`.datagrid-tree-item-children[data-sortable-url]`): řadí se položky
  `.datagrid-tree-item` (bez hlavičky) v rámci úrovně i mezi úrovněmi téhož gridu, do jiného gridu
  ne. O tom, jestli položka padne před nebo za jinou, rozhoduje polovina jejího řádku
  (`.datagrid-tree-item-content`), ne celé položky i s dětmi.
- Po puštění na jiném místě jde ajaxem (`ajax()` z `naja.js`, s `ownErrorHandler`) signál
  `data-sortable-url` s parametry `item_id`, `prev_id`, `next_id` a u stromu `parent_id` (u kořenové
  položky se nepošle), všechny s prefixem `data-sortable-parent-path`. Soused bez `data-id`
  (rozbalený detail řádku) se neposílá. Nepovedené uložení ukáže hlášku
  `fcadmin.global.flashes.sortableError`.
- Puštění na původním místě nic neposílá. Esc tažení zruší a vrátí řádek (a do panelu ani modalu
  kolem gridu se nedostane), stejně tak `pointercancel`.
- Táhne se myší, perem i prstem (pointer events), úchyt má `touch-action: none`. U horního a dolního
  okraje okna se stránka posouvá.

## Vzhled

| třída | kde |
|---|---|
| `.sortable-placeholder` | místo, kam položka padne: stejný tag a třídy jako položka, u řádku tabulky buňky se třídami buněk řádku (skrytý sloupec `d-none` se tak neukáže a tabulka neposkočí) |
| `.sortable-helper` | tažená položka, `position: fixed` nad stránkou, buňky řádku drží šířku z tabulky |
| `body.sortable-active` | během tažení (kurzor, bez výběru textu) |

## Vlastní použití

```js
import { sortable } from '@fancyadmin/js/sortable';

sortable({
	handle: '.handle',               // úchyt
	container: '.my-list',           // rodič položek
	items: '.my-item',               // položky (přímí potomci kontejneru)
	axis: 'y',                       // nepovinné, jen svisle
	target: '.my-item-row',          // nepovinné, část položky pro rozhodnutí před/za
	accepts: (container, from) => …, // nepovinné, smí položka do jiného kontejneru (výchozí jen ten samý)
	onStart: (item, from) => {},
	onUpdate: (item, from) => {},    // položka změnila místo
	onEnd: (item, from) => {},       // konec tažení, i bez změny a po zrušení
});
```

Vrací funkci, která řazení vypne.

## Přechod z jQuery UI

- Z `package.json` projektu pryč `jquery-ui-bundle` a jeho import z vlastního JS (pokud projekt
  jQuery UI nepoužívá jinde).
- `window.datagridSortable()` a `window.datagridSortableTree()` nejsou, řazení se neinicializuje.
- Události `sortstart` / `sortupdate` a třídy `ui-sortable-*` nejsou; vlastní CSS na
  `.ui-sortable-placeholder` / `.ui-sortable-helper` přejmenovat na `.sortable-placeholder` / `.sortable-helper`.
