// Filtr v hlavičce sloupce (ColumnFiltersTrait, docs/datagrid-column-filters.md). Panel je Bootstrap dropdown,
// pole se odesílají až tlačítkem Použít. Zavření panelu bez něj vrátí pole na hodnoty ze serveru, takže stav
// filtrů se vždy vykreslí ze serveru a v prohlížeči žije jen otevřeno/zavřeno. Domovem všech polí je panel všech
// filtrů, panel sloupce si pole po dobu otevření půjčí - ve formuláři je každé pole jen jednou.

import { Dropdown, Modal, Tooltip } from 'bootstrap';
import flatpickr from 'flatpickr';
import naja from 'naja';

import { onContentLoaded } from './naja';

const TOGGLE = '[data-part="toggle"]';
const PANEL = '[data-fa-filters-panel]';
const MORE_FILTERS = '_more';
// Jak dlouho po otevření panelu posun stránky panel nezavře (fokus prvního pole může stránkou pohnout)
const SCROLL_GRACE = 300;

// panel, jehož Použít právě odeslal formulář - po překreslení se fokus vrátí na jeho hlavičku
let submittedFrom = null;

// kam vrátit fokus po překreslení gridu jinou akcí než Použít (přepínač, odebraný čip, Zrušit filtry)
let pendingFocus = null;

let calendarLocale = {};

// Jazyk kalendáře období, stejně jako initDateInput: configureColumnFilters({ locale: Czech })
export function configureColumnFilters({ locale } = {}) {
	calendarLocale = locale ?? {};
}

function panelOf(toggle) {
	const menu = Dropdown.getInstance(toggle)?._menu;
	return menu?.matches(PANEL) ? menu : toggle.parentElement.querySelector(':scope > ' + PANEL);
}

function fields(panel) {
	return panel.querySelectorAll('input[name], select[name]');
}

function snapshot(panel) {
	return Array.from(fields(panel), (el) => {
		if (el.type === 'radio' || el.type === 'checkbox') {
			return el.checked;
		}
		if (el.multiple) {
			return Array.from(el.selectedOptions, (option) => option.value);
		}
		return el.value;
	});
}

function restore(panel, values) {
	Array.from(fields(panel)).forEach((el, index) => {
		const value = values[index];
		if (el.type === 'radio' || el.type === 'checkbox') {
			el.checked = value;
		} else if (el.tomselect) {
			el.tomselect.setValue(value, true);
		} else if (el.multiple) {
			Array.from(el.options).forEach((option) => (option.selected = value.includes(option.value)));
		} else {
			el.value = value;
		}
	});
	panel.querySelectorAll('[data-fa-filters-range]').forEach(syncRangeFromHidden);
}

function clear(panel) {
	fields(panel).forEach((el) => {
		if (el.type === 'radio') {
			const defaultValue = el.closest('[data-fa-filters-default-value]')?.dataset.faFiltersDefaultValue;
			el.checked = el.value === (defaultValue ?? '');
		} else if (el.type === 'checkbox') {
			el.checked = false;
		} else if (el.tomselect) {
			el.tomselect.clear(true);
		} else if (el.multiple) {
			Array.from(el.options).forEach((option) => (option.selected = false));
		} else {
			el.value = '';
		}
	});
}

// Zrušit u pole panelu všech filtrů jen u vyplněného pole (Vrátit výchozí u výchozího filtru je vždy)
function isFilled(item) {
	return Array.from(fields(item)).some((el) => {
		if (el.type === 'radio') {
			const defaultValue = el.closest('[data-fa-filters-default-value]')?.dataset.faFiltersDefaultValue;
			return el.checked && el.value !== (defaultValue ?? '');
		}
		if (el.type === 'checkbox') {
			return el.checked;
		}
		if (el.multiple) {
			return Array.from(el.selectedOptions).some((option) => option.value !== '');
		}
		return el.value.trim() !== '';
	});
}

function updateFieldClears(root) {
	root.querySelectorAll('[data-fa-filters-item]').forEach((item) => {
		const button = item.querySelector(':scope > .fa-filters-item-head [data-fa-filters-field-clear]:not([data-fa-filters-keep])');
		if (button) {
			button.hidden = !isFilled(item);
		}
	});
}

document.addEventListener('input', (e) => {
	const panel = e.target.closest?.(PANEL);
	if (panel) {
		updateFieldClears(panel);
	}
});

document.addEventListener('change', (e) => {
	const panel = e.target.closest?.(PANEL);
	if (panel) {
		updateFieldClears(panel);
	}
});

// Pole filtru z panelu všech filtrů do panelu sloupce a zpět
function borrowField(panel) {
	const slot = panel.querySelector('[data-fa-filters-slot-target]');
	if (!slot || slot.firstElementChild) {
		return;
	}
	const item = panel.closest('.datagrid')?.querySelector(`[data-fa-filters-item="${CSS.escape(panel.dataset.faFiltersSlot)}"]`);
	const field = item?.querySelector(':scope > [data-part="field"]');
	if (field) {
		field._faFiltersHome = item;
		slot.append(field);
	}
}

function returnField(panel) {
	const field = panel.querySelector('[data-fa-filters-slot-target] > [data-part="field"]');
	if (field?._faFiltersHome?.isConnected) {
		field._faFiltersHome.append(field);
	}
}

// Přilepená hlavička je klon skutečné (datagridInfiniteScroll.js), panel se otevře u té, která je vidět
function visibleToggle(grid, column) {
	const toggles = Array.from(grid.querySelectorAll(`[data-fa-filters-column="${CSS.escape(column)}"]`));
	return toggles.find((toggle) => {
		const rect = toggle.getBoundingClientRect();
		return rect.width > 0 && rect.bottom > 0 && rect.top < window.innerHeight;
	}) ?? toggles.find((toggle) => !toggle.closest('[aria-hidden="true"]')) ?? toggles[0];
}

function submit(panel) {
	submittedFrom = panel.id;
	panel.closest('form').requestSubmit(panel.querySelector('[data-part="apply"]'));
}

// Rozsah dat: viditelné pole s flatpickr v režimu range, hodnoty jdou do skrytých polí od/do filtru knihovny
const PRESETS = {
	today: (now) => [now, now],
	yesterday: (now) => [addDays(now, -1), addDays(now, -1)],
	last7: (now) => [addDays(now, -6), now],
	last30: (now) => [addDays(now, -29), now],
	thisMonth: (now) => [new Date(now.getFullYear(), now.getMonth(), 1), now],
	lastMonth: (now) => [new Date(now.getFullYear(), now.getMonth() - 1, 1), new Date(now.getFullYear(), now.getMonth(), 0)],
	thisYear: (now) => [new Date(now.getFullYear(), 0, 1), now],
};

function addDays(date, days) {
	const result = new Date(date);
	result.setDate(result.getDate() + days);
	return result;
}

function today() {
	const now = new Date();
	return new Date(now.getFullYear(), now.getMonth(), now.getDate());
}

function rangeInputs(input) {
	return [document.getElementById(input.dataset.from), document.getElementById(input.dataset.to)];
}

function sameDay(a, b) {
	return a && b && a.getTime() === b.getTime();
}

function markPreset(input, dates) {
	const now = today();
	input.closest('.fa-filters-panel-body').querySelectorAll('[data-fa-filters-preset]').forEach((button) => {
		const [from, to] = PRESETS[button.dataset.faFiltersPreset](now);
		const active = dates.length === 2 && sameDay(from, dates[0]) && sameDay(to, dates[1]);
		button.classList.toggle('active', active);
		button.setAttribute('aria-pressed', active ? 'true' : 'false');
	});
}

function syncRangeFromHidden(input) {
	const [from, to] = rangeInputs(input);
	const format = input.dataset.format || 'Y-m-d';
	const dates = [from.value, to.value].filter(Boolean).map((value) => flatpickr.parseDate(value, format));
	if (input._flatpickr) {
		input._flatpickr.setDate(dates, false);
	}
	input.value = dates.map((date) => flatpickr.formatDate(date, 'j. n. Y')).join(' – ');
	markPreset(input, dates);
}

function initRange(input) {
	if (input._flatpickr) {
		return;
	}
	const [from, to] = rangeInputs(input);
	const format = input.dataset.format || 'Y-m-d';
	flatpickr(input, {
		mode: 'range',
		static: true,
		locale: { ...calendarLocale, rangeSeparator: ' – ' },
		dateFormat: 'j. n. Y',
		allowInput: false,
		onChange: (dates) => {
			from.value = dates[0] ? flatpickr.formatDate(dates[0], format) : '';
			to.value = dates[1] ? flatpickr.formatDate(dates[1], format) : (dates[0] ? from.value : '');
			markPreset(input, dates);
		},
	});
	syncRangeFromHidden(input);
}

document.addEventListener('click', (e) => {
	const preset = e.target.closest('[data-fa-filters-preset]');
	if (preset) {
		const input = preset.closest('.fa-filters-panel-body').querySelector('[data-fa-filters-range]');
		initRange(input);
		input._flatpickr.setDate(PRESETS[preset.dataset.faFiltersPreset](today()), true);
		return;
	}

	const clearButton = e.target.closest('[data-fa-filters-clear]');
	if (clearButton) {
		const panel = clearButton.closest(PANEL);
		clear(panel);
		submit(panel);
		return;
	}

	// Zrušit u pole a Zrušit vše v panelu všech filtrů jen vyprázdní pole, odešle až Použít
	const fieldClear = e.target.closest('[data-fa-filters-field-clear]');
	if (fieldClear) {
		clear(fieldClear.closest('[data-fa-filters-item]'));
		updateFieldClears(fieldClear.closest(PANEL));
		return;
	}

	const draftClear = e.target.closest('[data-fa-filters-clear-draft]');
	if (draftClear) {
		clear(draftClear.closest(PANEL));
		updateFieldClears(draftClear.closest(PANEL));
		return;
	}

	const columnsChip = e.target.closest('[data-fa-filters-columns-open]');
	if (columnsChip) {
		Tooltip.getInstance(columnsChip)?.hide();
		Modal.getOrCreateInstance(document.querySelector(columnsChip.dataset.bsTarget)).show(columnsChip);
		return;
	}

	// Čip otevře panel svého sloupce, filtr skrytého sloupce nebo bez sloupce panel všech filtrů; až po kliknutí,
	// jinak by ho Bootstrap hned zavřel
	const chip = e.target.closest('[data-fa-filters-open]');
	if (chip) {
		const column = chip.dataset.faFiltersOpen;
		const toggle = visibleToggle(chip.closest('.datagrid'), column);
		if (toggle) {
			if (column === MORE_FILTERS) {
				panelOf(toggle)._faFiltersFocus = chip.dataset.faFiltersFocus;
			}
			setTimeout(() => Dropdown.getOrCreateInstance(toggle).show());
		}
		return;
	}

	// Přepínač výchozího filtru se odešle hned, signálem bez formuláře
	const defaultToggle = e.target.closest('[data-fa-filters-default-toggle]');
	if (defaultToggle) {
		pendingFocus = { id: defaultToggle.id };
		naja.makeRequest('GET', defaultToggle.dataset.faFiltersDefaultToggle, null, { history: false });
		return;
	}

	const searchClear = e.target.closest('[data-fa-filters-search-clear]');
	if (searchClear) {
		const input = searchClear.closest('[data-part="search"]').querySelector('[data-fa-filters-fulltext]');
		input._faFiltersSent ??= input.defaultValue.trim();
		input.value = '';
		searchClear.hidden = true;
		submitFulltext(input);
		return;
	}

	// Úprava sestavy vymění obsah téhož dropdownu: seznam → formulář → potvrzení smazání
	const presetEdit = e.target.closest('[data-fa-filters-preset-edit]');
	if (presetEdit) {
		Tooltip.getInstance(presetEdit)?.hide();
		const menu = presetEdit.closest('[data-part="sets"]');
		const form = document.getElementById(presetEdit.dataset.faFiltersPresetEdit);
		menu.querySelector('[data-fa-filters-sets-list]').hidden = true;
		form.hidden = false;
		form.querySelector('[data-fa-filters-preset-name]').focus();
		return;
	}

	const presetBack = e.target.closest('[data-fa-filters-preset-back]');
	if (presetBack) {
		resetPresetList(presetBack.closest('[data-part="sets"]'));
		return;
	}

	const deleteAsk = e.target.closest('[data-fa-filters-preset-delete-ask], [data-fa-filters-preset-delete-back]');
	if (deleteAsk) {
		const form = deleteAsk.closest('[data-fa-filters-preset-form]');
		const asking = deleteAsk.matches('[data-fa-filters-preset-delete-ask]');
		form.querySelectorAll('[data-fa-filters-preset-fields]').forEach((el) => {
			el.hidden = asking;
		});
		form.querySelector('[data-fa-filters-preset-confirm]').hidden = !asking;
		form.querySelector(asking ? '[data-part="set-delete"]' : '[data-fa-filters-preset-delete-ask]').focus();
		return;
	}

	const presetSave = e.target.closest('[data-fa-filters-preset-save]');
	if (presetSave) {
		savePreset(presetSave.closest('[data-fa-filters-preset-form], [data-fa-filters-preset-save-form]'));
		return;
	}

	const exportSubmit = e.target.closest('[data-fa-filters-export-submit]');
	if (exportSubmit) {
		runExport(exportSubmit.closest('[data-fa-filters-export]'));
		return;
	}

	const overwrite = e.target.closest('[data-fa-filters-preset-overwrite]');
	if (overwrite) {
		sendPreset(overwrite, { overwrite: overwrite.dataset.faFiltersPresetOverwrite });
		return;
	}

	// Uložit jako novou sestavu ze šipky u Uložit změny: místo nabídky formulář v témže panelu
	const saveAs = e.target.closest('[data-fa-filters-save-as]');
	if (saveAs) {
		const panel = saveAs.closest(PANEL);
		panel.querySelector('[data-fa-filters-save-menu]').hidden = true;
		const form = panel.querySelector('[data-fa-filters-preset-save-form]');
		form.hidden = false;
		openSheet(panel, panel._faFiltersToggle);
		form.querySelector('[data-fa-filters-preset-name]').select();
		return;
	}

	const cancel = e.target.closest('[data-fa-filters-preset-cancel]');
	if (cancel) {
		const panel = cancel.closest('.dropdown-menu');
		const toggle = document.querySelector(`[aria-controls="${CSS.escape(panel.id)}"]`);
		if (toggle) {
			Dropdown.getOrCreateInstance(toggle).hide();
		}
		return;
	}

	const showAll = e.target.closest('[data-fa-filters-columns-all]');
	if (showAll) {
		const dialog = showAll.closest('.modal');
		dialog.querySelectorAll('[data-fa-filters-column-visible]').forEach((checkbox) => {
			checkbox.checked = true;
			checkbox.closest('[data-fa-filters-column-key]').classList.remove('is-hidden');
		});
		updateColumnsCount(dialog);
		return;
	}

	const reset = e.target.closest('[data-fa-filters-columns-reset]');
	if (reset) {
		resetColumns(reset.closest('.modal'));
		return;
	}

	const apply = e.target.closest('[data-fa-filters-columns-apply]');
	if (apply) {
		saveColumns(apply.closest('.modal'));
		return;
	}

	const remove = e.target.closest('[data-part="chip-remove"]');
	if (remove) {
		const chips = Array.from(remove.closest('.fa-filters-chips').children);
		pendingFocus = { grid: gridName(remove), chip: chips.indexOf(remove.closest('[data-part="chip"]')) };
		return;
	}

	const clearAll = e.target.closest('[data-part="clear-all"], [data-part="reset"]');
	if (clearAll) {
		pendingFocus = { grid: gridName(clearAll), bar: true };
	}
});

function gridName(el) {
	return el.closest('[data-datagrid-name]')?.dataset.datagridName ?? null;
}

// Uložené sestavy: nová sestava a úprava názvu a viditelnosti jdou signálem gridu, pole nejsou ve formuláři filtrů
function savePreset(form) {
	const data = {
		name: form.querySelector('[data-fa-filters-preset-name]').value,
		shared: form.querySelector('[data-fa-filters-preset-shared]')?.checked ? '1' : '0',
	};
	if (form.dataset.id) {
		data.id = form.dataset.id;
	}
	sendPreset(form, data);
}

function sendPreset(form, data) {
	const name = form.querySelector('[data-fa-filters-preset-name]');
	const error = form.querySelector('[data-fa-filters-preset-error]');
	name?.classList.remove('is-invalid');
	naja.makeRequest('POST', form.dataset.url, data, { history: false }).then((payload) => {
		if (payload?.faFiltersPresetError && name) {
			name.classList.add('is-invalid');
			error.textContent = payload.faFiltersPresetError;
			name.focus();
		}
	});
}

// Export: stažení jde mimo AJAX na adresu signálu, odeslání na e-mail AJAXem (soubor se připraví a e-mail zařadí do fronty)
function runExport(panel) {
	const format = panel.querySelector('[data-fa-filters-export-format]:checked')?.value ?? 'xlsx';
	const visible = panel.querySelector('[data-fa-filters-export-visible]').checked ? '1' : '0';
	const toggle = document.querySelector(`[aria-controls="${CSS.escape(panel.id)}"]`);

	if (!panel.querySelector('[data-fa-filters-export-mail]').checked) {
		const url = new URL(panel.dataset.faFiltersExport, window.location.href);
		url.searchParams.set(panel.dataset.paramFormat, format);
		url.searchParams.set(panel.dataset.paramVisible, visible);
		window.location.href = url.toString();
		Dropdown.getOrCreateInstance(toggle).hide();
		return;
	}

	const email = panel.querySelector('[data-fa-filters-export-email]');
	const error = panel.querySelector('[data-fa-filters-export-error]');
	email.classList.remove('is-invalid');
	naja.makeRequest('POST', panel.dataset.faFiltersExport, { format, visible, email: email.value }, { history: false }).then((payload) => {
		if (payload?.faFiltersExportError) {
			email.classList.add('is-invalid');
			error.textContent = payload.faFiltersExportError;
			email.focus();
		} else {
			Dropdown.getOrCreateInstance(toggle).hide();
		}
	});
}

document.addEventListener('change', (e) => {
	const mail = e.target.closest('[data-fa-filters-export-mail]');
	if (!mail) {
		return;
	}
	const panel = mail.closest('[data-fa-filters-export]');
	panel.querySelector('[data-fa-filters-export-mail-field]').hidden = !mail.checked;
	const submit = panel.querySelector('[data-fa-filters-export-submit]');
	submit.textContent = mail.checked ? submit.dataset.labelSend : submit.dataset.labelDownload;
	if (mail.checked) {
		panel.querySelector('[data-fa-filters-export-email]').focus();
	}
});

// Rozbalený Tom Select se při stisku tlačítka v patičce zavře (ztratí fokus) a panel se zkrátí: tlačítko ujede nahoru
// dřív, než se myš uvolní, klik skončí mimo panel a ten se zavře bez odeslání. Použít i Zrušit filtr proto běží už
// na stisk, ve fázi capture - dřív, než Tom Select zareaguje.
let pressedFooterButton = null;
document.addEventListener('mousedown', (e) => {
	const button = e.button === 0 && e.target.closest(`${PANEL} [data-part="apply"], ${PANEL} [data-fa-filters-clear]`);
	if (!button) {
		return;
	}
	e.preventDefault();
	pressedFooterButton = button;
	const panel = button.closest(PANEL);
	if (button.matches('[data-fa-filters-clear]')) {
		clear(panel);
	}
	submit(panel);
}, true);

// Klik, který po stisku přijde na totéž tlačítko, už nic neodesílá
document.addEventListener('click', (e) => {
	if (pressedFooterButton && e.target.closest('[data-part="apply"], [data-fa-filters-clear]') === pressedFooterButton) {
		e.preventDefault();
		e.stopImmediatePropagation();
	}
	pressedFooterButton = null;
}, true);

// Výběr více hodnot se skupinami: klik na nadpis skupiny vybere celou skupinu, u vybrané ji odznačí
document.addEventListener('mousedown', (e) => {
	const header = e.target.closest('.fa-filters-ts-dropdown .optgroup-header');
	const tomSelect = header?.closest('.ts-dropdown')?._faTomSelect;
	if (!tomSelect || !tomSelect.settings.mode || tomSelect.settings.mode !== 'multi') {
		return;
	}
	e.preventDefault();
	const group = header.closest('[data-group]').dataset.group;
	const values = Object.values(tomSelect.options).filter((option) => String(option.optgroup) === group).map((option) => String(option.value));
	const selected = tomSelect.items.map(String);
	if (values.every((value) => selected.includes(value))) {
		values.forEach((value) => tomSelect.removeItem(value, true));
	} else {
		tomSelect.addItems(values, true);
	}
	tomSelect.refreshOptions(false);
});

// Hledání ve viditelných sloupcích: 400 ms po posledním znaku a aspoň 2 znaky, smazání a Enter hned
const FULLTEXT_DELAY = 400;

function submitFulltext(input) {
	clearTimeout(input._faFiltersTimer);
	const value = input.value.trim();
	if (value === input._faFiltersSent) {
		return;
	}
	input._faFiltersSent = value;
	pendingFocus = { id: input.id };
	input.closest('form').requestSubmit();
}

document.addEventListener('input', (e) => {
	const input = e.target.closest('[data-fa-filters-fulltext]');
	if (!input) {
		return;
	}
	const searchClear = input.closest('[data-part="search"]')?.querySelector('[data-fa-filters-search-clear]');
	if (searchClear) {
		searchClear.hidden = input.value === '';
	}
	input._faFiltersSent ??= input.defaultValue.trim();
	clearTimeout(input._faFiltersTimer);
	const value = input.value.trim();
	if (value === '') {
		submitFulltext(input);
	} else if (value.length >= Number(input.dataset.faFiltersFulltext)) {
		input._faFiltersTimer = setTimeout(() => submitFulltext(input), FULLTEXT_DELAY);
	}
});

document.addEventListener('submit', (e) => {
	const panel = e.submitter?.closest(PANEL);
	if (panel) {
		submittedFrom = panel.id;
	}
});

const PHONE = window.matchMedia('(max-width: 575.98px)');

// Dialog Sloupce: první sloupec (.is-locked) zůstává nahoře, uloží se až tlačítkem Použít
function movableColumns(list) {
	return Array.from(list.children).filter((item) => !item.classList.contains('is-locked'));
}

function moveColumn(item, step) {
	const sibling = step < 0 ? item.previousElementSibling : item.nextElementSibling;
	if (!sibling || sibling.classList.contains('is-locked')) {
		return;
	}
	if (step < 0) {
		sibling.before(item);
	} else {
		sibling.after(item);
	}
}

function updateColumnsCount(dialog) {
	const count = dialog.querySelector('[data-fa-filters-columns-count]');
	const shown = dialog.querySelectorAll('[data-fa-filters-column-visible]:checked').length;
	count.textContent = count.dataset.template.replace('%shown%', String(shown));
}

function resetColumns(dialog) {
	const list = dialog.querySelector('.fa-filters-columns');
	Array.from(list.children)
		.sort((a, b) => a.dataset.faFiltersColumnDefault - b.dataset.faFiltersColumnDefault)
		.forEach((item) => {
			const visible = item.dataset.faFiltersColumnDefaultVisible === '1';
			item.querySelector('[data-fa-filters-column-visible]').checked = visible;
			item.classList.toggle('is-hidden', !visible);
			item.querySelector('[data-fa-filters-column-width][value="auto"]').checked = true;
			list.append(item);
		});
	updateColumnsCount(dialog);
}

document.addEventListener('keydown', (e) => {
	const grip = e.target.closest?.('[data-grip]');
	if (!grip || (e.key !== 'ArrowUp' && e.key !== 'ArrowDown')) {
		return;
	}
	e.preventDefault();
	moveColumn(grip.closest('[data-fa-filters-column-key]'), e.key === 'ArrowUp' ? -1 : 1);
	grip.focus();
});

// DOM se přeskládá až po puštění a bez přechodu (.is-sorting pryč), jinak by řádky odjely z místa
document.addEventListener('pointerdown', (e) => {
	const grip = e.target.closest('[data-grip]');
	if (!grip || e.button !== 0) {
		return;
	}
	e.preventDefault();
	const item = grip.closest('[data-fa-filters-column-key]');
	const list = item.parentElement;
	const items = movableColumns(list);
	const from = items.indexOf(item);
	const step = items.length > 1
		? items[1].getBoundingClientRect().top - items[0].getBoundingClientRect().top
		: item.getBoundingClientRect().height;
	const min = -from * step - 10;
	const max = (items.length - 1 - from) * step + 10;
	const startY = e.clientY;
	let to = from;

	list.classList.add('is-sorting');
	item.classList.add('is-dragging');

	const move = (ev) => {
		const dy = Math.max(min, Math.min(max, ev.clientY - startY));
		to = Math.max(0, Math.min(items.length - 1, from + Math.round(dy / step)));
		item.style.transform = `translateY(${dy}px)`;
		items.forEach((other, index) => {
			if (other === item) {
				return;
			}
			const shift = from < index && index <= to ? -step : (to <= index && index < from ? step : 0);
			other.style.transform = shift ? `translateY(${shift}px)` : '';
		});
	};

	const end = () => {
		window.removeEventListener('pointermove', move);
		window.removeEventListener('pointerup', end);
		window.removeEventListener('pointercancel', end);
		list.classList.remove('is-sorting');
		item.classList.remove('is-dragging');
		items.forEach((other) => {
			other.style.transform = '';
		});
		if (to !== from) {
			const target = items[to];
			if (to < from) {
				target.before(item);
			} else {
				target.after(item);
			}
			item.classList.add('is-moved');
			setTimeout(() => item.classList.remove('is-moved'), 350);
		}
		grip.focus({ preventScroll: true });
	};

	window.addEventListener('pointermove', move);
	window.addEventListener('pointerup', end);
	window.addEventListener('pointercancel', end);
});

function saveColumns(dialog) {
	const columns = Array.from(dialog.querySelectorAll('[data-fa-filters-column-key]'), (item) => ({
		key: item.dataset.faFiltersColumnKey,
		visible: item.querySelector('[data-fa-filters-column-visible]').checked,
		width: item.querySelector('[data-fa-filters-column-width]:checked')?.value ?? 'auto',
	}));
	dialog._faFiltersApplied = true;
	Modal.getOrCreateInstance(dialog).hide();
	naja.makeRequest('POST', dialog.dataset.faFiltersColumnsSave, { columns: JSON.stringify(columns) }, { history: false });
}

// Modal uvnitř gridu (pevně umístěný obsah stránky) by skončil pod zatmavením, po dobu otevření je v body.
// Zavření bez Použít vrátí dialog do stavu ze serveru.
document.addEventListener('show.bs.modal', (e) => {
	const dialog = e.target;
	if (!dialog.matches('[data-part="columns-dialog"]') || dialog.parentElement === document.body) {
		return;
	}
	dialog._faFiltersHome = { parent: dialog.parentElement, next: dialog.nextSibling };
	dialog._faFiltersList = dialog.querySelector('.fa-filters-columns').cloneNode(true);
	dialog._faFiltersApplied = false;
	document.body.append(dialog);
	updateColumnsCount(dialog);
});

document.addEventListener('hidden.bs.modal', (e) => {
	const dialog = e.target;
	if (!dialog.matches('[data-part="columns-dialog"]') || !dialog._faFiltersHome) {
		return;
	}
	if (!dialog._faFiltersApplied) {
		dialog.querySelector('.fa-filters-columns').replaceWith(dialog._faFiltersList);
	}
	const { parent, next } = dialog._faFiltersHome;
	dialog._faFiltersHome = null;
	if (parent.isConnected) {
		parent.insertBefore(dialog, next);
	} else {
		dialog.remove();
	}
});

document.addEventListener('change', (e) => {
	const checkbox = e.target.closest('[data-fa-filters-column-visible]');
	if (checkbox) {
		checkbox.closest('[data-fa-filters-column-key]').classList.toggle('is-hidden', !checkbox.checked);
		updateColumnsCount(checkbox.closest('.modal'));
	}
});

// Telefon: panely a seznam sestav jsou spodní list, dvoupoložková nabídka u Uložit změny zůstává dropdownem
const SHEET = '.fa-filters-panel, [data-part="sets"]';

function isSheet(menu) {
	return PHONE.matches && menu.matches(SHEET) && !menu.querySelector('[data-fa-filters-save-menu]:not([hidden])');
}

// List na konec formuláře (v hlavičce tabulky by ho přerostl lepivý řádek), ztmavení jako prvek, aby klik nedošel na odkaz pod ním
function openSheet(menu, toggle) {
	if (!isSheet(menu) || menu.classList.contains('fa-filters-sheet')) {
		return;
	}
	menu._faFiltersSheetToggle = toggle;
	if (!menu._faFiltersSheetEsc) {
		menu._faFiltersSheetEsc = true;
		menu.addEventListener('keydown', closeSheetOnEscape);
	}
	const form = menu.closest('form');
	if (form && menu.parentElement !== form) {
		menu._faFiltersHome = { parent: menu.parentElement, next: menu.nextSibling };
		form.append(menu);
	}
	const scrim = document.createElement('div');
	scrim.className = 'fa-filters-scrim';
	menu.before(scrim);
	menu._faFiltersScrim = scrim;
	menu.classList.add('fa-filters-sheet');
	document.body.classList.add('fa-filters-sheet-open');
}

// Bootstrap hledá tlačítko mezi sousedy nabídky a u přesunutého listu nic nezavře (preventDefault ale zavolá);
// Esc rozbaleného Tom Selectu sem nedojde, Tom Select zastaví jeho šíření
function closeSheetOnEscape(e) {
	const toggle = e.currentTarget._faFiltersSheetToggle;
	if (e.key !== 'Escape' || !e.currentTarget.classList.contains('fa-filters-sheet') || !toggle) {
		return;
	}
	e.preventDefault();
	e.stopPropagation();
	Dropdown.getInstance(toggle)?.hide();
	toggle.focus({ preventScroll: true });
}

function closeSheet(menu) {
	menu._faFiltersScrim?.remove();
	menu._faFiltersScrim = null;
	menu.classList.remove('fa-filters-sheet');
	const home = menu._faFiltersHome;
	if (home) {
		home.parent.insertBefore(menu, home.next);
		menu._faFiltersHome = null;
	}
	if (!document.querySelector('.fa-filters-sheet')) {
		document.body.classList.remove('fa-filters-sheet-open');
	}
}

function menuOf(toggle) {
	return Dropdown.getInstance(toggle)?._menu ?? toggle.parentElement.querySelector(':scope > .dropdown-menu');
}

document.addEventListener('show.bs.dropdown', (e) => {
	const panel = e.target.matches(TOGGLE) ? panelOf(e.target) : null;
	if (panel) {
		borrowField(panel);
		panel._faFiltersValues = snapshot(panel);
	}
	const menu = menuOf(e.target);
	if (menu?.matches(SHEET)) {
		openSheet(menu, e.target);
	}
	if (menu?.matches('.fa-filters-panel')) {
		menu._faFiltersToggle = e.target;
		menu._faFiltersShownAt = Date.now();
		fitToViewport(menu, e.target);
	}
});

function resetPresetList(menu) {
	menu.querySelector('[data-fa-filters-sets-list]').hidden = false;
	menu.querySelectorAll('[data-fa-filters-preset-form]').forEach((form) => {
		form.hidden = true;
		form.querySelectorAll('[data-fa-filters-preset-fields]').forEach((el) => {
			el.hidden = false;
		});
		form.querySelector('[data-fa-filters-preset-confirm]').hidden = true;
	});
}

document.addEventListener('hidden.bs.dropdown', (e) => {
	const menu = menuOf(e.target);
	if (menu?.matches('[data-part="sets"]')) {
		resetPresetList(menu);
	}
	if (menu?.matches(SHEET)) {
		closeSheet(menu);
	}
	if (menu?.matches('.fa-filters-panel')) {
		menu.querySelectorAll('select.tomselected').forEach((select) => select.tomselect.close());
		returnField(menu);
		const saveMenu = menu.querySelector('[data-fa-filters-save-menu]');
		if (saveMenu) {
			saveMenu.hidden = false;
			menu.querySelector('[data-fa-filters-preset-save-form]').hidden = true;
		}
	}
});

// Panely u hlavičky a hledání se při posunu stránky zavřou (zůstaly by viset na místě); spodní list na telefonu ne
window.addEventListener('scroll', () => {
	if (PHONE.matches) {
		return;
	}
	document.querySelectorAll('.fa-filters-panel.show').forEach((menu) => {
		if (menu._faFiltersToggle && Date.now() - menu._faFiltersShownAt > SCROLL_GRACE) {
			Dropdown.getInstance(menu._faFiltersToggle)?.hide();
		}
	});
}, { passive: true });

// Panel začíná u tlačítka, výška podle okna by ho na nízké obrazovce nechala přetéct přes
// okraj a Použít by nešlo stisknout (stránka se pod pevně umístěným panelem neposune).
// Počítá se z tlačítka, ne z panelu - Popper panel umístí až po události show.
// Rychlá lišta dole by zakryla patičku panelu s Použít, počítá se jen místo nad ní.
function fitToViewport(menu, toggle) {
	const rect = toggle.getBoundingClientRect();
	const quickbar = document.querySelector('.quickbar');
	const quickbarTop = quickbar?.getClientRects().length ? quickbar.getBoundingClientRect().top : window.innerHeight;
	const space = Math.max(Math.min(window.innerHeight, quickbarTop) - rect.bottom, rect.top) - 16;
	menu.style.setProperty('--fa-filters-panel-max-height', Math.max(space, 200) + 'px');
	const search = toggle.closest('[data-part="search"]');
	if (search && menu.matches('[data-part="more-filters"]')) {
		const room = window.innerWidth - search.getBoundingClientRect().left - 8;
		menu.style.setProperty('--fa-filters-panel-width', Math.min(room, Math.max(search.offsetWidth, 360)) + 'px');
	}
}

window.addEventListener('resize', () => {
	document.querySelectorAll('.fa-filters-panel.show').forEach((menu) => {
		if (menu._faFiltersToggle) {
			fitToViewport(menu, menu._faFiltersToggle);
		}
	});
});

document.addEventListener('shown.bs.dropdown', (e) => {
	const panel = e.target.matches(TOGGLE) ? panelOf(e.target) : null;
	if (!panel) {
		return;
	}
	updateFieldClears(panel);
	panel.querySelectorAll('[data-fa-filters-range]').forEach(initRange);
	const focusKey = panel._faFiltersFocus;
	panel._faFiltersFocus = null;
	const item = focusKey ? panel.querySelector(`[data-fa-filters-item="${CSS.escape(focusKey)}"]`) : null;
	if (item) {
		item.classList.add('is-focused');
		setTimeout(() => item.classList.remove('is-focused'), 1400);
		item.scrollIntoView({ block: 'nearest' });
	}
	panel.querySelectorAll('select.tomselected').forEach((select) => floatTomSelect(select.tomselect));
	// V panelu všech filtrů a ve spodním listu fokus na panel: první pole by rozbalilo Tom Select, na telefonu i klávesnici
	if (panel.matches('[data-part="more-filters"], .fa-filters-sheet')) {
		(item ?? panel).focus();
		return;
	}
	const first = panel.querySelector('.fa-filters-field input:not([type="hidden"]):not([readonly]), .fa-filters-field select, .fa-filters-field .ts-control input');
	(first?.tomselect?.control_input ?? first)?.focus();
});

// Seznam Tom Selectu v panelu plave nad oknem (panel má overflow: hidden a seznam by ořízl); v body je jen po dobu
// otevření, po zavření se vrátí do pole - překreslený panel by jinak v body nechal osiřelé seznamy
function floatTomSelect(tomSelect) {
	if (tomSelect._faFloating) {
		return;
	}
	tomSelect._faFloating = true;
	tomSelect.dropdown._faTomSelect = tomSelect;
	// Pod polem u dolního okraje (spodní list na telefonu) není místo, seznam se otevře nad polem
	const position = tomSelect.positionDropdown.bind(tomSelect);
	tomSelect.positionDropdown = () => {
		position();
		const rect = tomSelect.control.getBoundingClientRect();
		const height = tomSelect.dropdown.offsetHeight;
		if (rect.bottom + height + 8 > window.innerHeight && rect.top - height - 8 > 0) {
			tomSelect.dropdown.style.top = (rect.top + window.scrollY - height - 8) + 'px';
		}
	};
	tomSelect.dropdown.classList.add('fa-filters-ts-dropdown');
	tomSelect.on('dropdown_open', () => {
		tomSelect.settings.dropdownParent = 'body';
		document.body.append(tomSelect.dropdown);
		tomSelect.positionDropdown();
		// Při otevření panelu se seznam rozbalí dřív, než Popper panel umístí
		requestAnimationFrame(() => tomSelect.isOpen && tomSelect.positionDropdown());
	});
	tomSelect.on('dropdown_close', () => {
		tomSelect.settings.dropdownParent = null;
		tomSelect.wrapper.append(tomSelect.dropdown);
	});
}

// Tom Select přepočítá pozici jen při posunu okna, ne při posunu obsahu panelu
document.addEventListener('scroll', (e) => {
	if (!(e.target instanceof Element) || !e.target.closest(PANEL)) {
		return;
	}
	document.querySelectorAll('body > .fa-filters-ts-dropdown').forEach((dropdown) => {
		dropdown._faTomSelect?.positionDropdown();
	});
}, { capture: true, passive: true });

document.addEventListener('hide.bs.dropdown', (e) => {
	// Klik do seznamu Tom Selectu (je v body) není klik mimo panel
	if (e.clickEvent?.composedPath().some((el) => el instanceof Element && el.matches('.fa-filters-ts-dropdown'))) {
		e.preventDefault();
		return;
	}
	const panel = e.target.matches(TOGGLE) ? panelOf(e.target) : null;
	if (panel && panel.id !== submittedFrom && panel._faFiltersValues) {
		restore(panel, panel._faFiltersValues);
	}
});

// Enter v textovém poli panelu = Použít (formulář gridu má víc tlačítek, výchozí by bylo jiné)
document.addEventListener('keydown', (e) => {
	if (e.key !== 'Enter' || e.target.tagName !== 'INPUT') {
		return;
	}
	if (e.target.matches('[data-fa-filters-export-email]')) {
		e.preventDefault();
		runExport(e.target.closest('[data-fa-filters-export]'));
		return;
	}
	if (e.target.matches('[data-fa-filters-preset-name]')) {
		e.preventDefault();
		savePreset(e.target.closest('[data-fa-filters-preset-form], [data-fa-filters-preset-save-form]'));
		return;
	}
	if (e.target.matches('[data-fa-filters-fulltext]')) {
		e.preventDefault();
		e.target._faFiltersSent ??= e.target.defaultValue.trim();
		submitFulltext(e.target);
		return;
	}
	const panel = e.target.closest(PANEL);
	if (panel && !e.target.closest('.ts-wrapper')) {
		e.preventDefault();
		submit(panel);
	}
});

// Řada čipů na telefonu: šipky a zeslabení okraje jako posuvné záložky (tabs.js), jen když se čipy nevejdou
function updateChipArrows(scroll) {
	const row = scroll.querySelector('.fa-filters-chip-row');
	const [prev, next] = scroll.querySelectorAll(':scope > .nav-tabs-arrow');
	scroll.classList.toggle('is-scroll', PHONE.matches && row.scrollWidth > row.clientWidth + 1);
	const scrolling = scroll.classList.contains('is-scroll');
	const canStart = scrolling && row.scrollLeft > 1;
	const canEnd = scrolling && row.scrollLeft < row.scrollWidth - row.clientWidth - 1;
	prev.disabled = !canStart;
	next.disabled = !canEnd;
	scroll.classList.toggle('can-scroll-start', canStart);
	scroll.classList.toggle('can-scroll-end', canEnd);
}

function initChipArrows(scroll) {
	if (scroll.dataset.faFiltersReady) {
		return;
	}
	scroll.dataset.faFiltersReady = '1';
	const row = scroll.querySelector('.fa-filters-chip-row');
	row.addEventListener('scroll', () => updateChipArrows(scroll), { passive: true });
	new ResizeObserver(() => updateChipArrows(scroll)).observe(scroll);
	updateChipArrows(scroll);
}

document.addEventListener('click', (e) => {
	const arrow = e.target.closest('[data-fa-filters-chips-scroll]');
	if (!arrow) {
		return;
	}
	const row = arrow.parentElement.querySelector('.fa-filters-chip-row');
	row.scrollLeft += Number(arrow.dataset.faFiltersChipsScroll) * Math.max(120, row.clientWidth * 0.7);
});

PHONE.addEventListener('change', () => document.querySelectorAll('.fa-filters-chip-scroll').forEach(updateChipArrows));

// Panel uvnitř .table-responsive by se ořízl, Popper ho proto pozicuje vůči oknu
export function initColumnFilters($el) {
	$el[0].querySelectorAll(TOGGLE).forEach((toggle) => {
		// Panel všech filtrů začíná na levé hraně hledání, ne u ikony
		const search = toggle.closest('[data-part="search"]');
		Dropdown.getOrCreateInstance(toggle, {
			autoClose: 'outside',
			offset: [0, search ? 6 : 8],
			reference: search ?? 'toggle',
			popperConfig: (config) => ({ ...config, strategy: 'fixed' }),
		});
	});

	$el[0].querySelectorAll('.fa-filters-chip-scroll').forEach(initChipArrows);

	const revealed = $el[0].querySelector('[data-fa-filters-revealed]');
	if (revealed) {
		const table = revealed.closest('.datagrid')?.querySelector('table');
		table?.querySelectorAll(`.col-${CSS.escape(revealed.dataset.faFiltersRevealed)}`).forEach((cell) => cell.classList.add('fa-filters-col-new'));
	}

	if (pendingFocus) {
		const target = pendingFocus;
		setTimeout(() => {
			if (pendingFocus === target) {
				pendingFocus = null;
			}
			focusAfterRedraw(target);
		});
	}

	// Snippety gridu se překreslují postupně, hlavička je hotová až po posledním
	if (submittedFrom) {
		const id = submittedFrom;
		setTimeout(() => {
			const panel = document.getElementById(id);
			panel?.parentElement.querySelector(':scope > ' + TOGGLE)?.focus();
			if (submittedFrom === id) {
				submittedFrom = null;
			}
		});
	}
}

// Po odebrání čipu fokus na další čip, bez něj na Zrušit filtry; když zmizí celý pruh (nebo po Zrušit filtry), do lišty
function focusAfterRedraw(target) {
	if (target.id) {
		document.getElementById(target.id)?.focus();
		return;
	}

	const grid = document.querySelector(`[data-datagrid-name="${CSS.escape(target.grid ?? '')}"]`) ?? document;
	if (target.chip !== undefined) {
		const chips = grid.querySelectorAll('.fa-filters-chips > [data-part="chip"] > .fa-filters-chip-edit');
		const next = chips[Math.min(target.chip, chips.length - 1)] ?? grid.querySelector('[data-part="clear-all"]');
		if (next) {
			next.focus();
			return;
		}
	}

	const bar = grid.querySelector('[data-part="bar"]');
	bar?.querySelector('input:not([type="hidden"]), select, button, a[href]')?.focus();
}

onContentLoaded(initColumnFilters);
