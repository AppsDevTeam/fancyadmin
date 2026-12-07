// Výběr období nad poli s data-adt-daterange (assets/js/dateRange.js, flatpickr místo jQuery daterangepicker).
// Atribut má tvar, který posílá server (FilterPeriod z adt/datagrid-components, formuláře projektů), hodnota pole
// je popisek předvoleného období nebo vlastní rozsah „od - do“.
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';

let dateRange;

const OPTIONS = {
	locale: { format: 'D.M.YYYY HH:mm', applyLabel: 'Použít', cancelLabel: 'Zrušit', customRangeLabel: 'Vlastní rozsah' },
	ranges: {
		day: { label: 'Poslední den', range: ['6.12.2026 10:00', '7.12.2026 10:00'] },
		week: { label: 'Posledních 7 dní', range: ['30.11.2026 10:00', '7.12.2026 10:00'] },
		// PHP DateTime serializovaný do JSON (formuláře projektů, které range neformátují)
		month: { label: 'Minulý měsíc', range: [{ date: '2026-11-01 00:00:00.000000', timezone: 'Europe/Prague' }, { date: '2026-11-30 23:59:59.000000' }] },
	},
};

beforeAll(async () => {
	document.documentElement.lang = 'cs';
	await import('../../assets/js/_jquery-global.js');
	dateRange = await import('../../assets/js/dateRange.js');
});

afterEach(() => {
	document.querySelectorAll('input[data-adt-daterange]').forEach((input) => input._dateRange?.close());
	document.body.innerHTML = '';
});

function field(value = 'Posledních 7 dní', options = OPTIONS) {
	document.body.innerHTML = `<form><label for="range">Období</label>
		<input type="text" id="range" name="filter[period][range]" readonly data-autosubmit-change value="${value}"></form>
		<div id="outside">mimo</div>`;
	const input = document.getElementById('range');
	input.setAttribute('data-adt-daterange', JSON.stringify(options));
	dateRange.initDateRange(document);
	return input;
}

const popup = () => document.querySelector('.date-range-picker');
const rangeButtons = () => [...popup().querySelectorAll('[data-range]')];
const activeRange = () => popup().querySelector('[data-range].active')?.textContent;
const calendarOf = () => popup().querySelector('.date-range-picker-calendar input')._flatpickr;
const timeOf = (part) => popup().querySelector(`[data-part="${part}"] input`)._flatpickr;
const day = (date) => `${date.getFullYear()}-${date.getMonth() + 1}-${date.getDate()}`;
const hm = (date) => `${date.getHours()}:${String(date.getMinutes()).padStart(2, '0')}`;
const pickedDays = () => calendarOf().selectedDates.map(day);
const pickedTimes = () => [hm(timeOf('start-time').selectedDates[0]), hm(timeOf('end-time').selectedDates[0])];
const ymd = (date) => `${date.getFullYear()}-${date.getMonth() + 1}-${date.getDate()} ${date.getHours()}:${String(date.getMinutes()).padStart(2, '0')}`;

function keydown(target, key, options = {}) {
	const event = new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true, ...options });
	target.dispatchEvent(event);
	return event;
}

describe('formát data jako daterangepicker', () => {
	it('formatDate skládá tokeny momentu', () => {
		const date = new Date(2026, 2, 5, 7, 4, 9);

		expect(dateRange.formatDate(date, 'D.M.YYYY HH:mm')).toBe('5.3.2026 07:04');
		expect(dateRange.formatDate(date, 'DD.MM.YYYY H:mm:ss')).toBe('05.03.2026 7:04:09');
	});

	it('parseDate čte text s časem i bez něj', () => {
		expect(ymd(dateRange.parseDate('5.3.2026 07:04', 'D.M.YYYY HH:mm'))).toBe('2026-3-5 7:04');
		expect(ymd(dateRange.parseDate('15.12.2026 23:59', 'D.M.YYYY HH:mm'))).toBe('2026-12-15 23:59');
		expect(ymd(dateRange.parseDate(' 5.3.2026 ', 'D.M.YYYY HH:mm'))).toBe('2026-3-5 0:00');
	});

	it('parseDate odmítne nesmysl i neexistující datum', () => {
		expect(dateRange.parseDate('Poslední den', 'D.M.YYYY HH:mm')).toBeNull();
		expect(dateRange.parseDate('31.2.2026', 'D.M.YYYY HH:mm')).toBeNull();
		expect(dateRange.parseDate('1.1.2026 25:00', 'D.M.YYYY HH:mm')).toBeNull();
		expect(dateRange.parseDate('', 'D.M.YYYY HH:mm')).toBeNull();
	});

	it('formatRange píše celé dny (00:00 až 23:59) bez času', () => {
		expect(dateRange.formatRange(new Date(2026, 11, 1), new Date(2026, 11, 5, 23, 59), 'D.M.YYYY HH:mm')).toBe('1.12.2026 - 5.12.2026');
		expect(dateRange.formatRange(new Date(2026, 11, 1, 8), new Date(2026, 11, 5, 23, 59), 'D.M.YYYY HH:mm')).toBe('1.12.2026 08:00 - 5.12.2026 23:59');
		expect(dateRange.formatRange(new Date(2026, 11, 1), new Date(2026, 11, 5, 17, 30), 'D.M.YYYY HH:mm')).toBe('1.12.2026 00:00 - 5.12.2026 17:30');
	});
});

describe('otevření a zavření', () => {
	it('picker se otevře klikem do pole a zavře dalším klikem', () => {
		const input = field();

		expect(popup()).toBeNull();
		expect(input.getAttribute('aria-haspopup')).toBe('dialog');
		expect(input.getAttribute('aria-expanded')).toBe('false');

		input.click();
		expect(popup()).not.toBeNull();
		expect(popup().parentElement).toBe(document.body);
		expect(input.classList.contains('datepicker-open')).toBe(true);
		expect(input.getAttribute('aria-expanded')).toBe('true');

		input.click();
		expect(popup()).toBeNull();
		expect(input.classList.contains('datepicker-open')).toBe(false);
		expect(input.getAttribute('aria-expanded')).toBe('false');
	});

	it.each(['Enter', ' ', 'ArrowDown'])('klávesa „%s“ v poli picker otevře', (key) => {
		const input = field();

		const event = keydown(input, key);

		expect(event.defaultPrevented).toBe(true);
		expect(popup()).not.toBeNull();
	});

	it('Tab picker neotevře', () => {
		const input = field();

		keydown(input, 'Tab');

		expect(popup()).toBeNull();
	});

	it('klik mimo picker ho zavře bez změny hodnoty', () => {
		const input = field();
		const change = vi.fn();
		input.addEventListener('change', change);
		input.click();

		document.getElementById('outside').dispatchEvent(new MouseEvent('pointerdown', { bubbles: true }));

		expect(popup()).toBeNull();
		expect(input.value).toBe('Posledních 7 dní');
		expect(change).not.toHaveBeenCalled();
	});

	it('klik dovnitř pickeru ho nezavře', () => {
		const input = field();
		input.click();

		popup().querySelector('.date-range-picker-ranges').dispatchEvent(new MouseEvent('pointerdown', { bubbles: true }));

		expect(popup()).not.toBeNull();
	});

	it('Esc picker zavře, vrátí fokus do pole a nepustí Esc dál (panel ani modal kolem pole)', () => {
		const input = field();
		input.click();

		const event = keydown(popup(), 'Escape');

		expect(event.defaultPrevented).toBe(true);
		expect(popup()).toBeNull();
		expect(document.activeElement).toBe(input);
	});

	it('Esc, který už zpracoval panel se seznamem (měsíc, čas), picker nechá otevřený', () => {
		const input = field();
		input.click();
		popup().addEventListener('keydown', (e) => e.preventDefault());

		keydown(popup(), 'Escape');

		expect(popup()).not.toBeNull();
	});

	it('po odebrání pole (překreslený snippet) se picker při posunu stránky zavře', () => {
		const input = field();
		input.click();

		input.closest('form').remove();
		window.dispatchEvent(new Event('scroll'));

		expect(popup()).toBeNull();
	});

	it('opakovaná inicializace (další snippet) pole nezdvojí', () => {
		const input = field();
		const instance = input._dateRange;

		dateRange.initDateRange(document);
		input.click();

		expect(input._dateRange).toBe(instance);
		expect(document.querySelectorAll('.date-range-picker')).toHaveLength(1);
	});

	it('initDateRange bere i jQuery objekt a samotné pole', () => {
		document.body.innerHTML = `<input id="a" data-adt-daterange='${JSON.stringify(OPTIONS)}'><input id="b" data-adt-daterange='${JSON.stringify(OPTIONS)}'>`;
		const [a, b] = document.querySelectorAll('input');

		dateRange.initDateRange(window.jQuery(document.body));
		expect(a._dateRange).toBeTruthy();
		expect(b._dateRange).toBeTruthy();

		const c = document.createElement('input');
		c.setAttribute('data-adt-daterange', JSON.stringify(OPTIONS));
		document.body.appendChild(c);
		dateRange.initDateRange(c);
		expect(c._dateRange).toBeTruthy();
	});

	it('pole bez data-adt-daterange se nechá být', () => {
		document.body.innerHTML = '<input id="plain">';

		dateRange.initDateRange(document);

		expect(document.getElementById('plain')._dateRange).toBeUndefined();
	});
});

describe('předvolená období', () => {
	it('seznam má předvolby ze serveru a vlastní rozsah, aktivní je ta z pole', () => {
		field('Posledních 7 dní').click();

		expect(rangeButtons().map((button) => button.textContent)).toEqual(['Poslední den', 'Posledních 7 dní', 'Minulý měsíc', 'Vlastní rozsah']);
		expect(rangeButtons().every((button) => button.type === 'button')).toBe(true);
		expect(activeRange()).toBe('Posledních 7 dní');
		expect(popup().classList.contains('date-range-picker--custom')).toBe(false);
	});

	it('klik na předvolbu zapíše její popisek, pošle change (bublá, autosubmit) a picker zavře', () => {
		const input = field('Posledních 7 dní');
		const change = vi.fn();
		input.closest('form').addEventListener('change', change);
		const jqueryChange = vi.fn();
		window.jQuery(document).on('change.dateRangeTest', '[data-autosubmit-change]', jqueryChange);
		input.click();

		rangeButtons()[0].click();
		window.jQuery(document).off('change.dateRangeTest');

		expect(input.value).toBe('Poslední den');
		expect(change).toHaveBeenCalledTimes(1);
		expect(jqueryChange).toHaveBeenCalledTimes(1);
		expect(popup()).toBeNull();
		expect(document.activeElement).toBe(input);
	});

	it('kalendář vzniká až po přepnutí na vlastní rozsah (ve skryté sekci by měl nulovou šířku)', () => {
		field('Posledních 7 dní').click();

		expect(popup().querySelector('.flatpickr-calendar')).toBeNull();
		rangeButtons().at(-1).click();
		expect(popup().querySelectorAll('.flatpickr-calendar')).toHaveLength(3);
		rangeButtons().at(-1).click();
		expect(popup().querySelectorAll('.flatpickr-calendar')).toHaveLength(3);
	});

	it('kalendář vlastního rozsahu začíná na datech předvolby z pole', () => {
		field('Posledních 7 dní').click();
		rangeButtons().at(-1).click();

		expect(pickedDays()).toEqual(['2026-11-30', '2026-12-7']);
		expect(pickedTimes()).toEqual(['10:00', '10:00']);
	});

	it('hranice předvolby jako PHP DateTime v JSON se přečtou', () => {
		field('Minulý měsíc').click();
		rangeButtons().at(-1).click();

		expect(pickedDays()).toEqual(['2026-11-1', '2026-11-30']);
		expect(pickedTimes()).toEqual(['0:00', '23:59']);
	});
});

describe('vlastní rozsah', () => {
	it('klik na Vlastní rozsah ukáže kalendář, čas od a do a tlačítka s popisky ze serveru', () => {
		field('Posledních 7 dní').click();

		rangeButtons().at(-1).click();

		expect(popup().classList.contains('date-range-picker--custom')).toBe(true);
		expect(activeRange()).toBe('Vlastní rozsah');
		expect(popup().querySelector('.flatpickr-calendar.inline')).not.toBeNull();
		expect(timeOf('start-time')).toBeTruthy();
		expect(timeOf('end-time')).toBeTruthy();
		expect(popup().querySelector('[data-part="cancel"]').textContent).toBe('Zrušit');
		expect(popup().querySelector('[data-part="apply"]').textContent).toBe('Použít');
	});

	it('pole s vlastním rozsahem otevře rovnou kalendář s jeho daty a časy', () => {
		field('1.12.2026 08:15 - 5.12.2026 17:30').click();

		expect(popup().classList.contains('date-range-picker--custom')).toBe(true);
		expect(activeRange()).toBe('Vlastní rozsah');
		expect(pickedDays()).toEqual(['2026-12-1', '2026-12-5']);
		expect(pickedTimes()).toEqual(['8:15', '17:30']);
		expect(popup().querySelector('[data-part="start-date"]').textContent).toBe('1.12.2026');
		expect(popup().querySelector('[data-part="end-date"]').textContent).toBe('5.12.2026');
	});

	it('rozsah na celé dny bez času v poli = od 00:00 do 23:59', () => {
		field('1.12.2026 - 5.12.2026').click();

		expect(pickedDays()).toEqual(['2026-12-1', '2026-12-5']);
		expect(pickedTimes()).toEqual(['0:00', '23:59']);
	});

	it('Použít zapíše rozsah s časy ve formátu ze serveru a pošle change', () => {
		const input = field('1.12.2026 08:15 - 5.12.2026 17:30');
		const change = vi.fn();
		input.addEventListener('change', change);
		input.click();

		calendarOf().setDate([new Date(2026, 10, 2), new Date(2026, 10, 9)], true);
		timeOf('start-time').setDate(new Date(2026, 0, 1, 9, 5), true);
		popup().querySelector('[data-part="apply"]').click();

		expect(input.value).toBe('2.11.2026 09:05 - 9.11.2026 17:30');
		expect(change).toHaveBeenCalledTimes(1);
		expect(popup()).toBeNull();
	});

	it('celé dny jdou do pole bez času', () => {
		const input = field('Posledních 7 dní');
		input.click();
		rangeButtons().at(-1).click();

		calendarOf().setDate([new Date(2026, 10, 2), new Date(2026, 10, 9)], true);
		timeOf('start-time').setDate(new Date(2026, 0, 1, 0, 0), true);
		timeOf('end-time').setDate(new Date(2026, 0, 1, 23, 59), true);
		popup().querySelector('[data-part="apply"]').click();

		expect(input.value).toBe('2.11.2026 - 9.11.2026');
	});

	it('Použít je vypnuté, dokud není vybraný konec rozsahu', () => {
		field('1.12.2026 - 5.12.2026').click();
		const apply = popup().querySelector('[data-part="apply"]');

		expect(apply.disabled).toBe(false);
		calendarOf().setDate([new Date(2026, 10, 2)], true);
		expect(apply.disabled).toBe(true);
		expect(popup().querySelector('[data-part="end-date"]').textContent).toBe('');
		calendarOf().setDate([new Date(2026, 10, 2), new Date(2026, 10, 4)], true);
		expect(apply.disabled).toBe(false);
		expect(popup().querySelector('[data-part="end-date"]').textContent).toBe('4.11.2026');
	});

	it('Zrušit picker zavře a hodnotu nechá', () => {
		const input = field('1.12.2026 - 5.12.2026');
		const change = vi.fn();
		input.addEventListener('change', change);
		input.click();

		calendarOf().setDate([new Date(2026, 10, 2), new Date(2026, 10, 4)], true);
		popup().querySelector('[data-part="cancel"]').click();

		expect(input.value).toBe('1.12.2026 - 5.12.2026');
		expect(change).not.toHaveBeenCalled();
		expect(popup()).toBeNull();
		expect(document.activeElement).toBe(input);
	});

	it('zavření zničí instance flatpickru (nic nevisí v body)', () => {
		const input = field('1.12.2026 - 5.12.2026');
		input.click();

		input.click();

		expect(document.querySelectorAll('.flatpickr-calendar')).toHaveLength(0);
	});

	it('prázdné pole začne dneškem na celý den', () => {
		field('').click();
		const today = day(new Date());

		expect(pickedDays()).toEqual([today, today]);
		expect(pickedTimes()).toEqual(['0:00', '23:59']);
		expect(activeRange()).toBe('Vlastní rozsah');
	});

	it('selecty v kalendáři nesmí převzít Tom Select', () => {
		field('1.12.2026 - 5.12.2026').click();

		const selects = [...popup().querySelectorAll('select')];
		expect(selects.length).toBeGreaterThanOrEqual(4);
		selects.forEach((select) => expect(select.classList.contains('select-default')).toBe(true));
	});

	it('názvy dnů a měsíců jsou podle jazyka stránky, týden od pondělí', () => {
		field('1.12.2026 - 5.12.2026').click();

		const weekdays = [...popup().querySelectorAll('.flatpickr-weekday')].slice(0, 7).map((day) => day.textContent.trim());
		expect(weekdays[0]).toBe(new Intl.DateTimeFormat('cs', { weekday: 'short' }).format(new Date(2024, 0, 8)));
		expect(popup().textContent).toContain(new Intl.DateTimeFormat('cs', { month: 'long' }).format(new Date(2026, 11, 1)));
	});

	it('bez popisků ze serveru má tlačítka výchozí texty', () => {
		field('', { ranges: {} }).click();

		expect(rangeButtons().map((button) => button.textContent)).toEqual(['Custom range']);
		expect(popup().querySelector('[data-part="apply"]').textContent).toBe('Apply');
	});
});
