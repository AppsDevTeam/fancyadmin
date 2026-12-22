// Chyby formuláře v záložkách stránky (assets/js/tabErrors.js): počet chyb u záložky, otevření záložky s chybou
// a odkaz na pole ve skryté záložce.
import { afterAll, beforeAll, beforeEach, expect, it, vi } from 'vitest';

let stopObserving;

const nextTick = () => new Promise((resolve) => setTimeout(resolve));
const badge = (id) => document.querySelector(`[data-bs-target="#${id}"] .fa-tab-errors`);
const active = () => document.querySelector('.nav-link.active').dataset.bsTarget;

async function render(a = '', b = '') {
	document.body.innerHTML = `<form>
		<ul data-fa-tab-errors>
			<li><button type="button" class="nav-link active" data-bs-toggle="tab" data-bs-target="#a">A</button></li>
			<li><button type="button" class="nav-link" data-bs-toggle="tab" data-bs-target="#b">B</button></li>
		</ul>
		<a href="#field-b">Opravit</a>
		<div class="tab-pane active" id="a"><input id="field-a" class="${a}"></div>
		<div class="tab-pane" id="b"><input id="field-b" class="${b}"></div>
	</form>`;
	await nextTick();
}

beforeAll(async () => {
	Element.prototype.scrollIntoView = vi.fn();
	// jsdom nemá matchMedia ani ResizeObserver, potřebuje je tabs.js
	window.matchMedia = () => ({ matches: false, addEventListener() {} });
	window.ResizeObserver = class { observe() {} };
	window.bootstrap = {
		Tab: {
			getOrCreateInstance: (link) => ({
				show() {
					document.querySelectorAll('.nav-link, .tab-pane').forEach((el) => el.classList.remove('active'));
					link.classList.add('active');
					document.querySelector(link.dataset.bsTarget).classList.add('active');
				},
			}),
		},
	};
	({ stopObserving } = await import('../../assets/js/tabErrors.js'));
});

beforeEach(() => {
	document.body.innerHTML = '';
});

afterAll(() => {
	stopObserving();
	delete window.bootstrap;
	document.body.innerHTML = '';
});

it('bez chyb zůstane otevřená první záložka a počty jsou skryté', async () => {
	await render();

	expect(active()).toBe('#a');
	expect(badge('a').hidden).toBe(true);
	expect(badge('b').hidden).toBe(true);
});

it('chyba ze serveru ve skryté záložce ji otevře a ukáže počet', async () => {
	await render('', 'is-invalid');

	expect(active()).toBe('#b');
	expect(badge('b').hidden).toBe(false);
	expect(badge('b').textContent).toBe('1');
});

it('chyba v otevřené záložce ji nepřepne', async () => {
	await render('is-invalid', 'is-invalid');

	expect(active()).toBe('#a');
	expect(badge('b').textContent).toBe('1');
});

it('chyba z validace při odeslání otevře skrytou záložku', async () => {
	await render();

	document.getElementById('field-b').classList.add('is-invalid');
	await nextTick();

	expect(active()).toBe('#b');
});

it('odkaz na pole ve skryté záložce ji otevře a pole zaostří', async () => {
	await render();

	document.querySelector('a').click();

	expect(active()).toBe('#b');
	expect(document.activeElement.id).toBe('field-b');
});

it('odebrání řádku s chybou počet sníží', async () => {
	await render('is-invalid');
	expect(badge('a').textContent).toBe('1');

	const row = document.createElement('div');
	row.append(document.getElementById('field-a'));
	document.getElementById('a').append(row);
	await nextTick();
	row.remove();
	await nextTick();

	expect(badge('a').hidden).toBe(true);
});
