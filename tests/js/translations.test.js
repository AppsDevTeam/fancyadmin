// Jazykové verze polí (assets/js/translations.js): stav vyplnění v záložce, přidání a odebrání jazyka
// a otevření jazyka s chybou. Replicator zastupuje jednoduchá náhrada, Bootstrap Tab přepíná jen třídy.
import { afterAll, beforeAll, beforeEach, describe, expect, it } from 'vitest';

let stopObserving;

const nextTick = () => new Promise((resolve) => setTimeout(resolve));

function tab(lang, active = false) {
	return `<li class="nav-item"><button type="button" class="nav-link${active ? ' active' : ''}" data-bs-toggle="tab" data-bs-target="#t-${lang}" data-lang="${lang}">
		<span>${lang.toUpperCase()}</span><span class="fa-translations__state"></span><span data-fa-translations-sr>${lang}</span>
	</button></li>`;
}

function pane(lang, { active = false, name = '', description = '', invalid = false } = {}) {
	return `<section class="tab-pane${active ? ' active show' : ''}" id="t-${lang}" data-fa-translations-pane data-lang="${lang}" data-adt-replicator-item>
		<h3 class="fa-translations__pane-title"></h3>
		<select name="${lang}[locale]" class="fa-translations__locale"><option value="en">en</option><option value="de">de</option><option value="fr">fr</option></select>
		<input type="text" name="${lang}[name]" value="${name}" class="form-control${invalid ? ' is-invalid' : ''}">
		<textarea name="${lang}[description]">${description}</textarea>
		<input type="checkbox" name="${lang}[flag]">
		<select name="${lang}[source]" data-fa-translations-ignore><option value="cs">cs</option></select>
		<button type="button" data-adt-replicator-remove></button>
	</section>`;
}

async function render(en = {}, { available = ['de', 'fr'] } = {}) {
	document.body.innerHTML = `<div data-fa-translations data-fa-translations-id="t"
		data-text-complete="vyplněno" data-text-partial="částečně" data-text-empty="nevyplněno" data-text-error="chyba"
		data-text-added="Přidáno %language%" data-text-removed="Odebráno %language%">
		<ul data-fa-translations-tabs>${tab('cs', true)}${tab('en')}</ul>
		<div data-fa-translations-add><select data-fa-translations-add-select>${available.map((code) => `<option value="${code}">${code}</option>`).join('')}</select>
			<button type="button" data-fa-translations-add-button></button></div>
		${pane('cs', { active: true, name: 'Název', description: 'Popis' })}
		<div data-replicator>${pane('en', en)}</div>
		<p data-fa-translations-status></p>
	</div>`;
	const root = document.querySelector('[data-fa-translations]');
	const rows = root.querySelector('[data-replicator]');
	// Atribut až po vložení, aby se na obal nenavázal skutečný Replicator
	rows.adtReplicator = {
		addRow() {
			rows.insertAdjacentHTML('beforeend', pane('new'));
			return [rows.lastElementChild];
		},
	};
	root.addEventListener('click', (e) => e.target.closest('[data-adt-replicator-remove]')?.closest('[data-adt-replicator-item]').remove());
	const { querySelector } = root;
	root.querySelector = (selector) => (selector === '[data-adt-replicator]' ? rows : querySelector.call(root, selector));
	await nextTick();
	return root;
}

const tabOf = (root, lang) => root.querySelector(`.nav-link[data-lang="${lang}"]`);
const stateOf = (root, lang) => tabOf(root, lang).querySelector('.fa-translations__state').className.split('--')[1];
const activeTab = (root) => root.querySelector('.nav-link.active').dataset.lang;

beforeAll(async () => {
	window.bootstrap = {
		Tab: {
			getOrCreateInstance: (link) => ({
				show() {
					document.querySelectorAll('.nav-link, .tab-pane').forEach((el) => el.classList.remove('active', 'show'));
					link.classList.add('active');
					document.querySelector(link.dataset.bsTarget)?.classList.add('active', 'show');
				},
			}),
		},
	};
	({ stopObserving } = await import('../../assets/js/translations.js'));
});

beforeEach(() => {
	document.body.innerHTML = '';
});

afterAll(() => {
	stopObserving();
	delete window.bootstrap;
	document.body.innerHTML = '';
});

describe('stav vyplnění', () => {
	it.each([
		['complete', { name: 'Name', description: 'Text' }],
		['partial', { name: 'Name' }],
		['empty', {}],
	])('%s podle textových polí, bez zaškrtávátek a data-fa-translations-ignore', async (state, en) => {
		expect(stateOf(await render(en), 'en')).toBe(state);
	});

	it('se přepočítá při psaní i s textem pro čtečky', async () => {
		const root = await render({ name: 'Name' });
		const description = root.querySelector('[name="en[description]"]');

		description.value = 'Text';
		description.dispatchEvent(new Event('input', { bubbles: true }));

		expect(stateOf(root, 'en')).toBe('complete');
		expect(tabOf(root, 'en').querySelector('[data-fa-translations-sr]').textContent).toBe('en, vyplněno');
	});
});

describe('přidání a odebrání jazyka', () => {
	it('nový řádek dostane jazyk, id a otevřenou záložku a jazyk zmizí z nabídky', async () => {
		const root = await render();

		root.querySelector('[data-fa-translations-add-button]').click();

		const added = root.querySelector('#t-de');
		expect(added.dataset.lang).toBe('de');
		expect(added.querySelector('.fa-translations__locale').value).toBe('de');
		expect(activeTab(root)).toBe('de');
		expect([...root.querySelector('[data-fa-translations-add-select]').options].map((option) => option.value)).toEqual(['fr']);
	});

	it('po posledním jazyku se nabídka schová a odebráním se vrátí', async () => {
		const root = await render({}, { available: ['de'] });
		const add = root.querySelector('[data-fa-translations-add]');

		root.querySelector('[data-fa-translations-add-button]').click();
		expect(add.hidden).toBe(true);

		root.querySelector('#t-de [data-adt-replicator-remove]').click();
		await nextTick();

		expect(add.hidden).toBe(false);
		expect(tabOf(root, 'de')).toBeNull();
		expect(activeTab(root)).toBe('cs');
	});
});

describe('chyba ve skrytém jazyce', () => {
	it('ze serveru otevře jeho záložku a označí ji', async () => {
		const root = await render({ invalid: true });

		expect(activeTab(root)).toBe('en');
		expect(tabOf(root, 'en').classList.contains('has-error')).toBe(true);
	});

	it('z validace při odeslání otevře jeho záložku', async () => {
		const root = await render({ name: 'Name' });
		expect(activeTab(root)).toBe('cs');

		root.querySelector('[name="en[name]"]').classList.add('is-invalid');
		await nextTick();

		expect(activeTab(root)).toBe('en');
	});
});
