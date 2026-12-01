// Vlastní období mřížky (WidgetGridControl::setCustomPeriod, assets/js/widgets.js): volba „Vlastní…“ formulář
// neodešle, ukáže a zapne pole od–do; Použít jde stisknout až s platným rozsahem, „od“ po „do“ ukáže hlášku.
// Jiná volba pole schová, vypne (neposílají se) a formulář odešle jako dřív.
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

let validateCustomPeriod;

beforeAll(async () => {
	await import('../../assets/js/_jquery-global.js');
	({ validateCustomPeriod } = await import('../../assets/js/widgets.js'));
});

beforeEach(() => {
	document.body.innerHTML = `<form class="fa-widgets-period" method="get" action="/admin/">
		<select name="dashboard-period" data-widget-grid-period>
			<option value="thisMonth" selected title="Období: 1. 11. 2026 – 18. 11. 2026">Tento měsíc</option>
			<option value="custom">Vlastní…</option>
		</select>
		<button type="button" data-widget-grid-period-custom-toggle>Změnit rozsah</button>
		<div class="fa-widgets-period-custom" data-widget-grid-period-custom hidden>
			<input type="date" name="dashboard-periodFrom" disabled data-widget-grid-period-from>
			<input type="date" name="dashboard-periodTo" disabled data-widget-grid-period-to>
			<button type="submit" disabled data-widget-grid-period-apply>Použít</button>
			<span data-widget-grid-period-error hidden>Datum „od“ musí být před datem „do“.</span>
		</div>
	</form>`;
});

const form = () => document.querySelector('form');
const box = () => document.querySelector('[data-widget-grid-period-custom]');
const from = () => document.querySelector('[data-widget-grid-period-from]');
const to = () => document.querySelector('[data-widget-grid-period-to]');
const apply = () => document.querySelector('[data-widget-grid-period-apply]');
const error = () => document.querySelector('[data-widget-grid-period-error]');

function choose(value) {
	const select = document.querySelector('[data-widget-grid-period]');
	select.value = value;
	select.dispatchEvent(new Event('change', { bubbles: true }));
}

function type(input, value) {
	input.value = value;
	input.dispatchEvent(new Event('input', { bubbles: true }));
}

describe('vlastní období mřížky', () => {
	it('„Vlastní…“ formulář neodešle, ukáže a zapne pole; Použít až s oběma daty', () => {
		const submit = vi.spyOn(form(), 'requestSubmit').mockImplementation(() => {});
		choose('custom');

		expect(submit).not.toHaveBeenCalled();
		expect(box().hidden).toBe(false);
		expect(from().disabled).toBe(false);
		expect(to().disabled).toBe(false);
		expect(apply().disabled).toBe(true);

		type(from(), '2026-09-01');
		expect(apply().disabled).toBe(true);
		type(to(), '2026-10-15');
		expect(apply().disabled).toBe(false);
		expect(error().hidden).toBe(true);
	});

	it('„od“ po „do“: hláška a Použít nejde stisknout', () => {
		choose('custom');
		type(from(), '2026-10-15');
		type(to(), '2026-09-01');

		expect(error().hidden).toBe(false);
		expect(apply().disabled).toBe(true);
		expect(validateCustomPeriod(box())).toBe(false);

		type(to(), '2026-10-15');
		expect(error().hidden).toBe(true);
		expect(apply().disabled).toBe(false);
	});

	it('jiná volba pole schová a vypne a formulář odešle', () => {
		const submit = vi.spyOn(form(), 'requestSubmit').mockImplementation(() => {});
		choose('custom');
		choose('thisMonth');

		expect(submit).toHaveBeenCalledTimes(1);
		expect(box().hidden).toBe(true);
		expect(from().disabled).toBe(true);
		expect(to().disabled).toBe(true);
	});

	it('zvolené vlastní období: panel je zavřený, otevře ho tlačítko vedle výběru, zavře klik mimo a Escape', () => {
		const select = document.querySelector('[data-widget-grid-period]');
		select.value = 'custom';
		from().disabled = to().disabled = false;
		from().value = '2026-09-01';
		to().value = '2026-10-15';

		const toggle = document.querySelector('[data-widget-grid-period-custom-toggle]');
		toggle.dispatchEvent(new MouseEvent('click', { bubbles: true }));
		expect(box().hidden).toBe(false);
		expect(apply().disabled).toBe(false);

		document.body.dispatchEvent(new MouseEvent('click', { bubbles: true }));
		expect(box().hidden).toBe(true);
		expect(from().disabled).toBe(false);

		toggle.dispatchEvent(new MouseEvent('click', { bubbles: true }));
		document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
		expect(box().hidden).toBe(true);
	});

	it('klik do kalendáře (mimo formulář) panel nezavře', () => {
		choose('custom');
		const calendar = document.createElement('div');
		calendar.className = 'flatpickr-calendar';
		document.body.append(calendar);
		calendar.dispatchEvent(new MouseEvent('click', { bubbles: true }));
		expect(box().hidden).toBe(false);
	});

	it('bez vlastního období (bez polí) se změna odešle jako dřív', () => {
		box().remove();
		const submit = vi.spyOn(form(), 'requestSubmit').mockImplementation(() => {});
		choose('thisMonth');
		expect(submit).toHaveBeenCalledTimes(1);
	});
});
