/**
 * Klientská část NasExt DependentSelectBox (původně jQuery plugin Dušana Hudáka): po změně rodičovského
 * pole si select vyžádá ze serveru (signál z data-dependentselectbox) nové položky a vymění je.
 */
import { queryAll } from './dom';

const SELECTOR = '[data-dependentselectbox]';
const SUGGEST_TIMEOUT = 350;

// rodičovské pole -> id závislých selectů; rodič i select se může překreslit každý zvlášť, proto vazba
// na id a select se hledá až při události
const bound = new WeakMap();
const timeouts = new Map();
const requests = new Map();

function parseJson(value) {
	try {
		return JSON.parse(value || '{}') ?? {};
	} catch {
		return {};
	}
}

function isTextField(el) {
	return el.type === 'text' || el.nodeName === 'TEXTAREA';
}

function fieldValue(el) {
	return el.multiple ? [...el.selectedOptions].map(option => option.value) : el.value;
}

function signalLink(select) {
	let link = select.dataset.dependentselectbox;
	if (!link) {
		return null;
	}

	for (const [name, id] of Object.entries(parseJson(select.dataset.dependentselectboxParams))) {
		const el = document.getElementById(id);
		if (!el) {
			continue;
		}

		const value = el.type === 'checkbox' ? (el.checked ? 1 : 0) : fieldValue(el);
		if (value === '') {
			continue;
		}

		for (const item of Array.isArray(value) ? value : [value]) {
			link += (link.includes('?') ? '&' : '?') + encodeURIComponent(name) + (Array.isArray(value) ? '[]' : '') + '=' + encodeURIComponent(item);
		}
	}

	return link;
}

function isSelected(key, value) {
	if (value === null || value === undefined) {
		return false;
	}

	return (Array.isArray(value) ? value : [value]).some(item => String(item) === String(key));
}

function createOption(key, item, value) {
	const option = document.createElement('option');
	option.value = key;
	option.textContent = item.value;

	for (const [name, attrValue] of Object.entries(item.attributes ?? {})) {
		if (attrValue !== null && attrValue !== false) {
			option.setAttribute(name, attrValue === true ? '' : attrValue);
		}
	}

	if (isSelected(key, value)) {
		option.defaultSelected = true;
	}

	return option;
}

// Tom Select si položky pamatuje sám; clear() před výměnou, protože při odebrání vybrané položky přepisuje
// <option> v původním selectu (případně přidá prázdnou), a sync() až po ní, kdy převezme položky i výběr
function replaceOptions(select, options) {
	const tomSelect = select.tomselect;
	tomSelect?.clear(true);
	tomSelect?.clearOptions();
	select.replaceChildren(...options);
	tomSelect?.sync();
	select.dispatchEvent(new Event('change', { bubbles: true }));
}

function fill(data) {
	const select = document.getElementById(data.id);
	if (!select) {
		return;
	}

	const options = [];
	if (data.prompt !== false && data.prompt !== undefined) {
		const prompt = document.createElement('option');
		prompt.value = '';
		prompt.textContent = data.prompt ?? '';
		options.push(prompt);
	}

	const items = Object.values(data.items ?? {});
	for (const item of items) {
		if (item.value !== null && typeof item.value === 'object') {
			const group = document.createElement('optgroup');
			group.label = item.key;
			for (const [key, groupItem] of Object.entries(item.value)) {
				group.append(createOption(key, groupItem, data.value));
			}
			options.push(group);
		} else {
			options.push(createOption(item.key, item, data.value));
		}
	}

	if (data.disabledWhenEmpty) {
		select.disabled = items.length === 0;
	}

	replaceOptions(select, options);
}

function load(parent, select) {
	const link = signalLink(select);
	if (!link) {
		return;
	}

	// novější požadavek (i vyprázdnění) přebíjí odpověď staršího, která by mohla dorazit později
	const request = (requests.get(select.id) ?? 0) + 1;
	requests.set(select.id, request);

	const value = fieldValue(parent);
	if (!value) {
		const empty = document.createElement('option');
		empty.value = '';
		replaceOptions(select, [empty]);
		return;
	}

	fetch(link, { headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' } })
		.then(response => response.ok ? response.json() : null)
		.then(payload => {
			if (requests.get(select.id) === request && payload?.dependentselectbox) {
				fill(payload.dependentselectbox);
			}
		})
		.catch(() => {});
}

function onParentEvent(e) {
	const parent = e.currentTarget;
	for (const id of bound.get(parent)) {
		const run = () => {
			const select = document.getElementById(id);
			if (select) {
				load(parent, select);
			}
		};

		if (e.type === 'keyup') {
			clearTimeout(timeouts.get(id));
			timeouts.set(id, setTimeout(run, SUGGEST_TIMEOUT));
		} else {
			run();
		}
	}
}

/**
 * Naváže závislé selecty (data-dependentselectbox) v kořeni i kořen sám na jejich rodičovská pole.
 * Opakované volání nad stejnými prvky (onContentLoaded po každém snippetu) nic nenaváže dvakrát.
 *
 * @param {Element|Document} root
 */
export function initDependentSelectBoxes(root = document) {
	for (const select of queryAll(root, SELECTOR)) {
		if (!select.id) {
			continue;
		}

		for (const id of Object.values(parseJson(select.dataset.dependentselectboxParents))) {
			const parent = document.getElementById(id);
			if (!parent) {
				continue;
			}

			if (!bound.has(parent)) {
				bound.set(parent, new Set());
				parent.addEventListener(isTextField(parent) ? 'keyup' : 'change', onParentEvent);
			}
			bound.get(parent).add(select.id);
		}
	}
}
