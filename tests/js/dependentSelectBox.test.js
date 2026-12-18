// Závislý select (NasExt DependentSelectBox): po změně rodiče si vyžádá položky signálem a vymění je.
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

let initDependentSelectBoxes;
let TomSelect;
let requests;

const nextTick = () => new Promise(resolve => setTimeout(resolve));

function payload(data) {
	return { dependentselectbox: { id: 'frm-city', prompt: false, value: null, disabledWhenEmpty: null, items: [], ...data } };
}

// fetch vyřizuje test sám (respond), aby šlo ověřit i pořadí odpovědí
function deferredFetch() {
	requests = [];
	window.fetch = vi.fn((url, init) => new Promise((resolve) => {
		requests.push({
			url,
			init,
			respond: async (body) => {
				resolve(new Response(JSON.stringify(body), { headers: { 'Content-Type': 'application/json' } }));
				await nextTick();
			},
		});
	}));
}

function dependentSelect(attrs = {}) {
	const { id = 'frm-city', parents = { country: 'frm-country' }, params = { country: 'frm-country' }, multiple = false } = attrs;
	return `<select id="${id}" ${multiple ? 'multiple' : ''}
		data-dependentselectbox="/connector?do=form-city-load"
		data-dependentselectbox-parents='${JSON.stringify(parents)}'
		data-dependentselectbox-params='${JSON.stringify(params)}'>
		<option value="">Vyberte</option>
	</select>`;
}

function countrySelect() {
	return `<select id="frm-country"><option value=""></option><option value="cz">CZ</option><option value="sk">SK</option></select>`;
}

function change(el, value) {
	el.value = value;
	el.dispatchEvent(new Event('change', { bubbles: true }));
}

function options(select) {
	return [...select.options].map(option => [option.value, option.textContent]);
}

beforeAll(async () => {
	({ initDependentSelectBoxes } = await import('../../assets/js/dependentSelectBox.js'));
	TomSelect = (await import('tom-select')).default;
});

beforeEach(() => {
	deferredFetch();
});

afterEach(() => {
	vi.useRealTimers();
	document.body.innerHTML = '';
});

describe('načtení položek', () => {
	it('po změně rodiče pošle AJAX signál s parametry a vymění položky', async () => {
		document.body.innerHTML = countrySelect() + dependentSelect();
		initDependentSelectBoxes(document);
		const city = document.getElementById('frm-city');
		const changed = vi.fn();
		document.addEventListener('change', changed);

		change(document.getElementById('frm-country'), 'cz');

		expect(requests).toHaveLength(1);
		expect(requests[0].url).toBe('/connector?do=form-city-load&country=cz');
		expect(requests[0].init.headers['X-Requested-With']).toBe('XMLHttpRequest');

		await requests[0].respond(payload({
			prompt: 'Vyberte město',
			value: 2,
			items: [{ key: 1, value: 'Praha' }, { key: 2, value: 'Brno' }],
		}));

		expect(options(city)).toEqual([['', 'Vyberte město'], ['1', 'Praha'], ['2', 'Brno']]);
		expect(city.value).toBe('2');
		expect(changed.mock.calls.map(([e]) => e.target)).toContain(city);
		document.removeEventListener('change', changed);
	});

	it('bez výběru ze serveru zůstane vybraná první položka, prompt: false prompt nepřidá', async () => {
		document.body.innerHTML = countrySelect() + dependentSelect();
		initDependentSelectBoxes(document);
		const city = document.getElementById('frm-city');

		change(document.getElementById('frm-country'), 'cz');
		await requests[0].respond(payload({ items: [{ key: 1, value: 'Praha' }, { key: 2, value: 'Brno' }] }));

		expect(options(city)).toEqual([['1', 'Praha'], ['2', 'Brno']]);
		expect(city.value).toBe('1');
	});

	it('vyprázdněný rodič select vyprázdní bez požadavku a změnu pošle dál', () => {
		document.body.innerHTML = countrySelect() + dependentSelect();
		initDependentSelectBoxes(document);
		const city = document.getElementById('frm-city');
		const changed = vi.fn();
		city.addEventListener('change', changed);

		change(document.getElementById('frm-country'), '');

		expect(requests).toHaveLength(0);
		expect(options(city)).toEqual([['', '']]);
		expect(changed).toHaveBeenCalledTimes(1);
	});

	it('odpověď staršího požadavku po novějším ani po vyprázdnění nic nepřepíše', async () => {
		document.body.innerHTML = countrySelect() + dependentSelect();
		initDependentSelectBoxes(document);
		const country = document.getElementById('frm-country');
		const city = document.getElementById('frm-city');

		change(country, 'cz');
		change(country, 'sk');
		await requests[1].respond(payload({ items: [{ key: 3, value: 'Bratislava' }] }));
		await requests[0].respond(payload({ items: [{ key: 1, value: 'Praha' }] }));
		expect(options(city)).toEqual([['3', 'Bratislava']]);

		change(country, 'cz');
		change(country, '');
		await requests[2].respond(payload({ items: [{ key: 1, value: 'Praha' }] }));
		expect(options(city)).toEqual([['', '']]);
	});

	it('odpověď bez dependentselectbox nebo chyba serveru select nechá být', async () => {
		document.body.innerHTML = countrySelect() + dependentSelect();
		initDependentSelectBoxes(document);
		const city = document.getElementById('frm-city');

		change(document.getElementById('frm-country'), 'cz');
		await requests[0].respond({ snippets: {} });

		window.fetch = vi.fn(() => Promise.resolve(new Response('<html>', { status: 500 })));
		change(document.getElementById('frm-country'), 'sk');
		await nextTick();

		expect(options(city)).toEqual([['', 'Vyberte']]);
	});
});

describe('položky', () => {
	it('skupiny jako optgroup, atributy položek a výběr uvnitř skupiny', async () => {
		document.body.innerHTML = countrySelect() + dependentSelect();
		initDependentSelectBoxes(document);
		const city = document.getElementById('frm-city');

		change(document.getElementById('frm-country'), 'cz');
		await requests[0].respond(payload({
			value: '12',
			items: [
				{ key: 1, value: 'Praha', attributes: { value: 1, disabled: true, 'data-region': 'A', title: false } },
				{ key: 'Morava', value: { 11: { key: 11, value: 'Brno' }, 12: { key: 12, value: 'Zlín', attributes: { 'data-region': 'Z' } } } },
			],
		}));

		const praha = city.querySelector('option[value="1"]');
		expect(praha.disabled).toBe(true);
		expect(praha.dataset.region).toBe('A');
		expect(praha.hasAttribute('title')).toBe(false);

		const group = city.querySelector('optgroup');
		expect(group.label).toBe('Morava');
		expect([...group.children].map(option => option.textContent)).toEqual(['Brno', 'Zlín']);
		expect(group.querySelector('option[value="12"]').dataset.region).toBe('Z');
		expect(city.value).toBe('12');
	});

	it('disabledWhenEmpty: bez položek select zakáže, s položkami povolí', async () => {
		document.body.innerHTML = countrySelect() + dependentSelect();
		initDependentSelectBoxes(document);
		const country = document.getElementById('frm-country');
		const city = document.getElementById('frm-city');

		change(country, 'cz');
		await requests[0].respond(payload({ disabledWhenEmpty: true, items: [] }));
		expect(city.disabled).toBe(true);

		change(country, 'sk');
		await requests[1].respond(payload({ disabledWhenEmpty: true, items: [{ key: 3, value: 'Bratislava' }] }));
		expect(city.disabled).toBe(false);
	});

	it('bez disabledWhenEmpty stav disabled nemění', async () => {
		document.body.innerHTML = countrySelect() + dependentSelect();
		initDependentSelectBoxes(document);
		const city = document.getElementById('frm-city');
		city.disabled = true;

		change(document.getElementById('frm-country'), 'cz');
		await requests[0].respond(payload({ items: [{ key: 1, value: 'Praha' }] }));

		expect(city.disabled).toBe(true);
	});

	it('vícenásobný select vybere všechny hodnoty ze serveru', async () => {
		document.body.innerHTML = countrySelect() + dependentSelect({ multiple: true });
		initDependentSelectBoxes(document);
		const city = document.getElementById('frm-city');

		change(document.getElementById('frm-country'), 'cz');
		await requests[0].respond(payload({ value: [1, 3], items: [{ key: 1, value: 'Praha' }, { key: 2, value: 'Brno' }, { key: 3, value: 'Plzeň' }] }));

		expect([...city.selectedOptions].map(option => option.value)).toEqual(['1', '3']);
	});
});

describe('rodiče a parametry', () => {
	it('víc rodičů, parametry ze zaškrtávátka a vícenásobného selectu, prázdný parametr vynechá', () => {
		document.body.innerHTML = countrySelect() + `
			<input type="checkbox" id="frm-active" checked>
			<select id="frm-tags" multiple><option value="a" selected>A</option><option value="b&c" selected>B</option></select>
			<select id="frm-note"><option value="">-</option></select>`
			+ dependentSelect({
				parents: { country: 'frm-country', active: 'frm-active', tags: 'frm-tags' },
				params: { country: 'frm-country', active: 'frm-active', tags: 'frm-tags', note: 'frm-note', missing: 'frm-missing' },
			});
		initDependentSelectBoxes(document);

		document.getElementById('frm-country').value = 'cz';
		const active = document.getElementById('frm-active');
		active.click();

		expect(requests).toHaveLength(1);
		expect(requests[0].url).toBe('/connector?do=form-city-load&country=cz&active=0&tags[]=a&tags[]=b%26c');

		document.getElementById('frm-tags').dispatchEvent(new Event('change', { bubbles: true }));
		expect(requests).toHaveLength(2);
	});

	it('textový rodič načítá po keyup až po pauze (350 ms), jednou za sérii stisků', () => {
		vi.useFakeTimers();
		document.body.innerHTML = '<input type="text" id="frm-zip">' + dependentSelect({ parents: { zip: 'frm-zip' }, params: { zip: 'frm-zip' } });
		initDependentSelectBoxes(document);
		const zip = document.getElementById('frm-zip');

		zip.value = '11';
		zip.dispatchEvent(new KeyboardEvent('keyup', { bubbles: true }));
		vi.advanceTimersByTime(200);
		zip.value = '110';
		zip.dispatchEvent(new KeyboardEvent('keyup', { bubbles: true }));
		zip.dispatchEvent(new Event('change', { bubbles: true }));
		vi.advanceTimersByTime(349);
		expect(requests).toHaveLength(0);

		vi.advanceTimersByTime(1);
		expect(requests).toHaveLength(1);
		expect(requests[0].url).toBe('/connector?do=form-city-load&zip=110');
	});

	it('jeden rodič více závislých selectů, řetěz rodič -> select -> select', async () => {
		document.body.innerHTML = countrySelect()
			+ dependentSelect()
			+ dependentSelect({ id: 'frm-currency' })
			+ dependentSelect({ id: 'frm-street', parents: { city: 'frm-city' }, params: { city: 'frm-city' } });
		initDependentSelectBoxes(document);

		change(document.getElementById('frm-country'), 'cz');
		expect(requests).toHaveLength(2);

		await requests[0].respond(payload({ value: 1, items: [{ key: 1, value: 'Praha' }] }));
		expect(requests).toHaveLength(3);
		expect(requests[2].url).toBe('/connector?do=form-city-load&city=1');
	});
});

describe('opakovaná inicializace', () => {
	it('druhé volání nad stejnými prvky rodiče nenaváže znovu', () => {
		document.body.innerHTML = '<div id="snippet">' + countrySelect() + dependentSelect() + '</div>';
		initDependentSelectBoxes(document);
		initDependentSelectBoxes(document);
		initDependentSelectBoxes(document.getElementById('snippet'));
		initDependentSelectBoxes(document.getElementById('frm-city'));

		change(document.getElementById('frm-country'), 'cz');

		expect(requests).toHaveLength(1);
	});

	it('překreslený select (snippet) se plní, i když rodič zůstal; překreslený rodič se naváže znovu', async () => {
		document.body.innerHTML = countrySelect() + '<div id="snippet">' + dependentSelect() + '</div>';
		initDependentSelectBoxes(document);

		const snippet = document.getElementById('snippet');
		snippet.innerHTML = dependentSelect();
		initDependentSelectBoxes(snippet);
		const city = document.getElementById('frm-city');

		change(document.getElementById('frm-country'), 'cz');
		expect(requests).toHaveLength(1);
		await requests[0].respond(payload({ items: [{ key: 1, value: 'Praha' }] }));
		expect(options(city)).toEqual([['1', 'Praha']]);

		document.getElementById('frm-country').outerHTML = countrySelect();
		initDependentSelectBoxes(document);
		change(document.getElementById('frm-country'), 'sk');
		expect(requests).toHaveLength(2);
	});

	it('select bez data-dependentselectbox ani prvky mimo kořen nenaváže', () => {
		document.body.innerHTML = countrySelect() + '<div id="a"></div><div id="b">' + dependentSelect() + '</div>';
		initDependentSelectBoxes(document.getElementById('a'));

		change(document.getElementById('frm-country'), 'cz');

		expect(requests).toHaveLength(0);
	});
});

describe('Tom Select', () => {
	it('převezme nové položky, výběr i disabled z původního selectu', async () => {
		document.body.innerHTML = countrySelect() + dependentSelect();
		const city = document.getElementById('frm-city');
		city.innerHTML = '<option value="">Vyberte</option><option value="9" selected>Staré</option>';
		const tomSelect = new TomSelect(city, {});
		initDependentSelectBoxes(document);
		expect(tomSelect.getValue()).toBe('9');

		change(document.getElementById('frm-country'), 'cz');
		await requests[0].respond(payload({
			prompt: 'Vyberte město',
			value: 2,
			items: [{ key: 1, value: 'Praha' }, { key: 2, value: 'Brno' }],
		}));

		expect(Object.keys(tomSelect.options).sort()).toEqual(['1', '2']);
		expect(tomSelect.getValue()).toBe('2');
		expect(options(city)).toEqual([['', 'Vyberte město'], ['1', 'Praha'], ['2', 'Brno']]);
		expect(city.value).toBe('2');

		change(document.getElementById('frm-country'), 'sk');
		await requests[1].respond(payload({ disabledWhenEmpty: true, items: [] }));

		expect(Object.keys(tomSelect.options)).toEqual([]);
		expect(tomSelect.getValue()).toBe('');
		expect(tomSelect.isDisabled).toBe(true);
		expect(city.options).toHaveLength(0);
	});
});
