import { showSortableError } from './flashes';
import { ajax, onContentLoaded } from './naja';
import { sortable } from './sortable';

/**
 * Parametry signálu sortable gridu (item_id, prev_id, next_id, u stromu parent_id) s prefixem komponenty.
 *
 * @param {string|undefined} prefix data-sortable-parent-path
 * @param {Object<string, string|null|undefined>} values
 * @returns {Object<string, string|null>}
 */
function sortableParams(prefix, values) {
	const data = {};
	Object.entries(values).forEach(([key, value]) => {
		if (value !== undefined) {
			data[`${prefix ?? ''}-${key}`.replace(/^-/, '')] = value;
		}
	});
	return data;
}

const siblingId = (sibling) => sibling?.dataset.id ?? undefined;

// chybu ohlásí sama, obecnou hlášku projektu vynechá
const saveOrder = (url, data) => ajax(url, data, { ownErrorHandler: true }).catch(showSortableError);

// Řádky tabulky (ublaboo DataGrid.latte: tbody[data-sortable] s data-sortable-url a data-sortable-parent-path)
sortable({
	handle: '.handle-sort',
	container: '.datagrid tbody[data-sortable]',
	items: 'tr',
	axis: 'y',
	onUpdate: (row, tbody) => {
		saveOrder(tbody.dataset.sortableUrl, sortableParams(tbody.dataset.sortableParentPath, {
			item_id: row.dataset.id,
			prev_id: siblingId(row.previousElementSibling),
			next_id: siblingId(row.nextElementSibling),
		}));
	},
});

/**
 * Položky stromu (DataGridTree.latte): řadí se v rámci úrovně i mezi úrovněmi téhož gridu. Kontejner dětí
 * každé položky nese data-sortable-url, prefix parametrů má kořen .datagrid-tree.
 */
const TREE_CHILDREN = '.datagrid-tree-item-children[data-sortable-url]';

sortable({
	handle: '.handle-sort',
	container: TREE_CHILDREN,
	items: '.datagrid-tree-item:not(.datagrid-tree-header)',
	target: '.datagrid-tree-item-content',
	accepts: (container, from) => container.closest('.datagrid') === from.closest('.datagrid'),
	// Je-li položka jediným dítětem rodiče, šipka rozbalení rodiče po přesunu jinam zmizí
	onStart: (item) => {
		const parent = item.parentElement.closest('.datagrid-tree-item');
		if (parent && parent.querySelectorAll('.datagrid-tree-item:not(.sortable-placeholder)').length === 1) {
			parent.querySelector('[data-toggle-tree]')?.classList.add('toggle-tree-to-delete');
		}
	},
	onUpdate: (item) => {
		document.querySelectorAll('.toggle-tree-to-delete').forEach((toggle) => toggle.remove());

		const container = item.parentElement;
		const parent = container.closest('.datagrid-tree-item');
		if (parent) {
			parent.querySelector('.datagrid-tree-item-children').style.display = 'block';
			parent.classList.add('has-children');
			parent.querySelector('[data-toggle-tree]')?.classList.remove('hidden');
		}

		saveOrder(container.dataset.sortableUrl, sortableParams(item.closest('.datagrid-tree').dataset.sortableParentPath, {
			item_id: item.dataset.id,
			prev_id: siblingId(item.previousElementSibling),
			next_id: siblingId(item.nextElementSibling),
			parent_id: parent?.dataset.id ?? null,
		}));
	},
	onEnd: () => {
		document.querySelectorAll('.toggle-tree-to-delete').forEach((toggle) => toggle.classList.remove('toggle-tree-to-delete'));
	},
});

/**
 * Bez pole Hledat kreslí knihovna řádek filtrů rozbalený (`collapse show`). Lišta s tlačítkem Filtry
 * (DataGridFilters.latte) nese stav ze serveru; do načtení JS řádek schová CSS, tady ho předáme Bootstrapu.
 */
export function initCollapsedFilters($el) {
	$el.find('.datagrid-filters-bar--collapsed').addBack('.datagrid-filters-bar--collapsed').each((index, bar) => {
		const target = bar.querySelector('[data-bs-target]')?.dataset.bsTarget;
		bar.parentElement.querySelectorAll(':scope > ' + target).forEach((filters) => filters.classList.remove('show'));
		bar.classList.remove('datagrid-filters-bar--collapsed');
	});
}

onContentLoaded(initCollapsedFilters);

// Nativní klik: jQuery .click() na odkazu spustí jen jQuery handlery, Naja na něj neslyší
$(document).on('hidden.bs.collapse', '.datagrid form > .collapse', (e) => {
	$(e.currentTarget).closest('form').find('.reset-filter').get(0)?.click();
});

/**
 * Funkce zajistuje proklik na detail, pokud je na radku jenom jeden sloupec s odkazem ve sloupci col-name (musime mit
 * name pokazde i kdyby slo o id nebo jiny identifikator) Je klikatelny cely radek az na bunky obsahujici tlacitka, selecty
 * nebo inputy, stejne tak ignoruje sloupec col-action
 */
$(document).on('click', '.click-line-detail table tbody td:not(.col-action):not(:has(button, input, select))', (e) => {
	$(e.currentTarget).closest('tr').find('.col-name > a').click();
});

/**
 * Funkce zajistuje proklik na detail kery je uvedeny ve sloupci col-name (musime mit name pokazde i kdyby slo
 * o id nebo jiny identifikator) a ignoruje kliknuti na bunky obsahujici odkaz, select, tlacitka ci inputy, steje tak
 * ignoruje sloupec col-action. Sloupcum s odkazem (i col-name) je treba pridat tridu click-line-detail-no-link-im-the-link.
 */
$(document).on('click', '.click-line-detail-no-link table tbody td:not(.col-action):not(:has(a, button, input, select))', (e) => {
	$(e.currentTarget).closest('tr').find('.col-name > a').click();
});

/**
 * Funkce slouzi k prokliku pres bunku, ktera obsahuje link. Napriklad pokud budeme mit moznost se prokliknout jak na detail
 * zarizeni, tak platby. Musime ale na bunku dat classu click-line-detail-no-link-im-the-link
 */
$(document).on('click', '.click-line-detail-no-link-im-the-link', (e) => {
	$(e.currentTarget).find('a').click();
});

/**
 * Proklik na detail ve stromovem gridu (DataGridTree.latte). Strom nema tabulku, radek je .datagrid-tree-item-content,
 * prvni sloupec (obdoba col-name) je .datagrid-tree-item-left a vedle odkazu na detail je v nem odkaz sipky
 * [data-toggle-tree]. Detail je prvni odkaz v .datagrid-tree-item-left, ktery neni sipka.
 *
 * Klik na odkaz (i sipku), tlacitko, input, select nebo akce (.datagrid-tree-item-right-actions) dela dal svoje.
 * Stejne jako u tabulky click-line-detail ignoruje sloupce s tlacitky, inputy a selecty, click-line-detail-no-link
 * navic i sloupce s odkazem.
 *
 * Odkaz se klika nativne (link.click()), jQuery .click() na <a> nenaviguje.
 */
const treeRowSelector = '.datagrid-tree-item:not(.datagrid-tree-header) > .datagrid-tree-item-content';

const openTreeRowDetail = (e, ignoredColumnSelector) => {
	const $target = $(e.target);
	if ($target.closest('a, button, input, select, textarea, label, .datagrid-tree-item-right-actions', e.currentTarget).length) {
		return;
	}
	if ($target.closest('.datagrid-tree-item-right-columns-column', e.currentTarget).is(ignoredColumnSelector)) {
		return;
	}
	const link = $(e.currentTarget).find('.datagrid-tree-item-left a:not([data-toggle-tree])').get(0);
	if (link) {
		link.click();
	}
};

$(document).on('click', '.click-line-detail ' + treeRowSelector, (e) => {
	openTreeRowDetail(e, ':has(button, input, select)');
});

$(document).on('click', '.click-line-detail-no-link ' + treeRowSelector, (e) => {
	openTreeRowDetail(e, ':has(a, button, input, select)');
});

$(document).on('click', 'tbody tr:not(.row-item-detail) td:not(.col-action)', function (event) {
	// Odkaz, tlačítko i prvek formuláře dělá své, detail řádku nepřepíná - ani klik na ikonu uvnitř nich
	if ($(event.target).closest('a, button, input, select, textarea, label, .dropdown-menu, .menu-open-button', this).length) {
		return;
	}

	let $tr = $(this).parent();

	// Rozbalený smí být jen jeden detail — ostatní v tabulce zavřeme
	$tr.closest('tbody').find('tr.row-item-detail.toggled').not($tr.next())
		.removeClass('toggled')
		.find('.item-detail-content').css('display', 'none');

	if ($tr.next().hasClass('toggled')) {
		$tr.next().removeClass('toggled');
		$tr.next().find('.item-detail-content').css('display', 'none');
	} else {
		$tr.next().addClass('toggled');
		$tr.next().find('.item-detail-content').css('display', 'block');
	}
});