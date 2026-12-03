// Ochrana proti dvojímu kliknutí (submitLock.js): tlačítko s běžícím požadavkem je disabled se spinnerem,
// druhý klik nic neodešle a po dokončení (200 i chyba) se tlačítko vrátí.
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

let naja;
let requests;
let respond;

function deferredFetch() {
	requests = [];
	window.fetch = (request) => new Promise((resolve) => {
		requests.push({ request, resolve });
	});
	respond = async (body = {}, status = 200) => {
		const { resolve } = requests.shift();
		const done = new Promise(r => naja.addEventListener('complete', () => setTimeout(r), { once: true }));
		resolve(new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }));
		await done;
	};
}

beforeAll(async () => {
	naja = (await import('../../assets/js/naja.js')).default;
	document.dispatchEvent(new Event('DOMContentLoaded'));
});

beforeEach(() => {
	deferredFetch();
	document.body.innerHTML = `
		<form id="ajax" method="post" action="/save">
			<input name="name" value="x">
			<button type="submit" name="send" class="btn btn-primary">Odeslat</button>
		</form>
		<form id="adt" method="post" action="/save" data-adt-submit-form>
			<button type="submit" name="send" class="btn btn-primary">Odeslat</button>
		</form>
		<a id="link" class="btn btn-outline-primary" href="/connector?do=run">Spustit</a>`;
});

afterEach(() => {
	vi.useRealTimers();
});

describe('AJAX', () => {
	it('zamkne tlačítko formuláře, druhý klik nic neodešle a po 200 ho vrátí', async () => {
		const button = document.querySelector('#ajax button');
		button.click();

		expect(requests).toHaveLength(1);
		expect(button.disabled).toBe(true);
		expect(button.classList.contains('loading')).toBe(true);
		expect(button.querySelector('.spinner-border')).not.toBeNull();

		button.click();
		document.querySelector('#ajax').requestSubmit(button);
		expect(requests).toHaveLength(1);

		await respond();
		expect(button.disabled).toBe(false);
		expect(button.classList.contains('loading')).toBe(false);
		expect(button.textContent).toBe('Odeslat');
	});

	it('po chybě serveru tlačítko vrátí', async () => {
		const button = document.querySelector('#ajax button');
		button.click();
		await respond({}, 500);

		expect(button.disabled).toBe(false);
		expect(button.textContent).toBe('Odeslat');
	});

	it('uvolní tlačítko až po požadavku, na který se přesměrovalo', async () => {
		const button = document.querySelector('#ajax button');
		button.click();
		await respond({ redirect: '/saved' });

		expect(requests).toHaveLength(1);
		expect(button.disabled).toBe(true);

		await respond();
		expect(button.disabled).toBe(false);
	});

	it('odkaz s běžícím požadavkem druhým klikem nic neodešle', async () => {
		const link = document.querySelector('#link');
		link.click();
		link.click();

		expect(requests).toHaveLength(1);
		expect(link.classList.contains('loading')).toBe(true);
		expect(link.getAttribute('aria-disabled')).toBe('true');

		await respond();
		expect(link.classList.contains('loading')).toBe(false);
		expect(link.hasAttribute('aria-disabled')).toBe(false);
		expect(link.textContent).toBe('Spustit');
	});

	// Průběžné hledání a filtry gridu - novější odeslání musí projít
	it('odeslání bez tlačítka nezamyká', () => {
		const form = document.querySelector('#ajax');
		form.requestSubmit();
		form.requestSubmit();

		expect(requests).toHaveLength(2);
		expect(form.querySelector('button').disabled).toBe(false);
	});

	it('formulář s data-adt-submit-form nechá komponentě Form z adt-js-components', () => {
		const button = document.querySelector('#adt button');
		button.click();

		expect(requests).toHaveLength(1);
		expect(button.classList.contains('loading')).toBe(false);
	});
});

describe('nativní odeslání (noajax)', () => {
	beforeEach(() => {
		document.body.innerHTML = `
			<form id="native" class="noajax" method="post" action="/upload">
				<button type="submit" name="send" class="btn btn-primary">Nahrát</button>
			</form>
			<form id="get" class="noajax" method="get" action="/search">
				<button type="submit" class="btn btn-primary">Hledat</button>
			</form>`;
	});

	function submit(form, submitter) {
		const event = new SubmitEvent('submit', { bubbles: true, cancelable: true, submitter });
		// jsdom odeslání formuláře neumí, stránka by jinak odešla
		form.addEventListener('submit', (e) => e.preventDefault(), { once: true });
		form.dispatchEvent(event);
		return event;
	}

	it('tlačítko zamkne až po odeslání a druhé odeslání zastaví', async () => {
		vi.useFakeTimers();
		const form = document.querySelector('#native');
		const button = form.querySelector('button');

		// Stránka odchází - nativní odeslání tady nikdo nezrušil
		const event = new SubmitEvent('submit', { bubbles: true, cancelable: true, submitter: button });
		form.dispatchEvent(event);
		expect(button.disabled).toBe(false);

		vi.advanceTimersByTime(0);
		expect(button.disabled).toBe(true);
		expect(button.classList.contains('loading')).toBe(true);

		expect(submit(form, button).defaultPrevented).toBe(true);

		// Odpověď byl soubor ke stažení a stránka zůstala
		vi.advanceTimersByTime(30000);
		expect(button.disabled).toBe(false);
		expect(button.textContent).toBe('Nahrát');
	});

	it('zrušené odeslání (neplatný formulář) nezamyká', () => {
		vi.useFakeTimers();
		const form = document.querySelector('#native');
		const button = form.querySelector('button');
		submit(form, button);

		vi.advanceTimersByTime(0);
		expect(button.disabled).toBe(false);
	});

	it('GET formulář nezamyká', () => {
		vi.useFakeTimers();
		const form = document.querySelector('#get');
		const button = form.querySelector('button');
		form.dispatchEvent(new SubmitEvent('submit', { bubbles: true, cancelable: true, submitter: button }));

		vi.advanceTimersByTime(0);
		expect(button.disabled).toBe(false);
	});

	it('návrat ze zpětné cache prohlížeče tlačítko vrátí', () => {
		vi.useFakeTimers();
		const form = document.querySelector('#native');
		const button = form.querySelector('button');
		form.dispatchEvent(new SubmitEvent('submit', { bubbles: true, cancelable: true, submitter: button }));
		vi.advanceTimersByTime(0);
		expect(button.disabled).toBe(true);

		window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true }));
		expect(button.disabled).toBe(false);
	});
});
