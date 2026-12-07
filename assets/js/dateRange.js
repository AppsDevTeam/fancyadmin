// Výběr období nad poli s atributem data-adt-daterange (flatpickr, dřív jQuery daterangepicker).
//
// Atribut nese JSON ve tvaru, který posílal daterangepicker, takže se serverová strana nemění
// (FilterPeriod z adt/datagrid-components, formuláře projektů):
//
//   { locale: { format: 'D.M.YYYY HH:mm', applyLabel, cancelLabel, customRangeLabel },
//     ranges: { klíč: { label: 'Dnes', range: ['7.12.2026 0:00', '7.12.2026 23:59'] } } }
//
// Hodnota pole je popisek předvoleného období, nebo vlastní rozsah „od - do“ ve formátu
// locale.format. Vlastní rozsah na celé dny (od 00:00 do 23:59) se píše bez času.
// Po výběru dostane pole nativní událost change (bublá, takže ji vidí i data-autosubmit-change).

import flatpickr from 'flatpickr';

import { enhanceCalendar } from './dateInput';
import timeSelect from './flatpickrTimeSelect';
import yearSelect from './flatpickrYearSelect';

const SELECTOR = 'input[data-adt-daterange]';
const DEFAULT_FORMAT = 'D.M.YYYY HH:mm';
const SEPARATOR = ' - ';
const GAP = 6;
// Dva měsíce vedle sebe jen tam, kde se vejdou
const TWO_MONTHS_MIN_WIDTH = 768;

const pad = (value) => String(value).padStart(2, '0');

const TOKENS = {
	YYYY: (date) => String(date.getFullYear()),
	MM: (date) => pad(date.getMonth() + 1),
	M: (date) => String(date.getMonth() + 1),
	DD: (date) => pad(date.getDate()),
	D: (date) => String(date.getDate()),
	HH: (date) => pad(date.getHours()),
	H: (date) => String(date.getHours()),
	mm: (date) => pad(date.getMinutes()),
	ss: (date) => pad(date.getSeconds()),
};
const TOKEN_PATTERN = /YYYY|MM|M|DD|D|HH|H|mm|ss/g;

/**
 * Datum ve formátu daterangepickeru (moment: D.M.YYYY HH:mm).
 *
 * @param {Date} date
 * @param {string} format
 * @returns {string}
 */
export function formatDate(date, format) {
	return format.replace(TOKEN_PATTERN, (token) => TOKENS[token](date));
}

/**
 * Text ve formátu daterangepickeru na datum; bere i formát bez času (vlastní rozsah na celé dny).
 *
 * @param {string} text
 * @param {string} format
 * @returns {Date|null}
 */
export function parseDate(text, format) {
	for (const candidate of [format, dateOnly(format)]) {
		const tokens = [];
		const pattern = candidate.split(TOKEN_PATTERN).map((literal) => literal.replace(/[.*+?^${}()|[\]\\]/g, '\\$&').replace(/\s+/g, '\\s*'));
		candidate.replace(TOKEN_PATTERN, (token) => tokens.push(token));
		const match = new RegExp('^\\s*' + pattern.reduce((regex, literal, i) => regex + (i ? '(\\d{1,4})' : '') + literal, '') + '\\s*$').exec(text);
		if (!match) {
			continue;
		}

		const parts = { Y: new Date().getFullYear(), M: 1, D: 1, H: 0, m: 0, s: 0 };
		tokens.forEach((token, i) => {
			parts[token === 'mm' ? 'm' : token === 'ss' ? 's' : token[0]] = parseInt(match[i + 1], 10);
		});
		const date = new Date(parts.Y, parts.M - 1, parts.D, parts.H, parts.m, parts.s);

		// 31.2. by Date přelil do března
		return date.getMonth() === parts.M - 1 && date.getDate() === parts.D && parts.H < 24 && parts.m < 60 ? date : null;
	}

	return null;
}

function dateOnly(format) {
	return format.replace(/[\sT]*H.*$/, '');
}

/**
 * Hranice předvoleného období: text ve formátu pickeru, nebo PHP DateTime serializovaný do JSON ({date: 'Y-m-d H:i:s.u'}).
 *
 * @param {string|{date: string}} value
 * @param {string} format
 * @returns {Date|null}
 */
function parseRangeValue(value, format) {
	if (value && typeof value === 'object' && value.date) {
		const date = new Date(value.date.replace(' ', 'T').replace(/\.\d+$/, ''));
		return Number.isNaN(date.getTime()) ? null : date;
	}

	return typeof value === 'string' ? parseDate(value, format) : null;
}

/**
 * Text pole pro vlastní rozsah; celé dny (00:00 až 23:59) bez času.
 *
 * @param {Date} start
 * @param {Date} end
 * @param {string} format
 * @returns {string}
 */
export function formatRange(start, end, format) {
	const wholeDays = start.getHours() === 0 && start.getMinutes() === 0 && end.getHours() === 23 && end.getMinutes() === 59;
	const used = wholeDays ? dateOnly(format) : format;

	return formatDate(start, used) + SEPARATOR + formatDate(end, used);
}

// Názvy dnů a měsíců z Intl podle jazyka stránky, projekt nemusí nic nastavovat. 7. 1. 2024 je neděle.
function calendarLocale() {
	const lang = document.documentElement.lang || 'cs';
	const weekday = (style) => new Intl.DateTimeFormat(lang, { weekday: style });
	const month = (style) => new Intl.DateTimeFormat(lang, { month: style });
	// Intl čísluje dny 1 (pondělí) až 7 (neděle), flatpickr 0 (neděle) až 6
	let weekInfo = null;
	try {
		const locale = new Intl.Locale(lang);
		weekInfo = locale.getWeekInfo?.() ?? locale.weekInfo ?? null;
	} catch {
		weekInfo = null;
	}

	return {
		weekdays: {
			shorthand: Array.from({ length: 7 }, (_, i) => weekday('short').format(new Date(2024, 0, 7 + i))),
			longhand: Array.from({ length: 7 }, (_, i) => weekday('long').format(new Date(2024, 0, 7 + i))),
		},
		months: {
			shorthand: Array.from({ length: 12 }, (_, i) => month('short').format(new Date(2024, i, 1))),
			longhand: Array.from({ length: 12 }, (_, i) => month('long').format(new Date(2024, i, 1))),
		},
		firstDayOfWeek: weekInfo ? weekInfo.firstDay % 7 : 1,
		rangeSeparator: SEPARATOR,
		time_24hr: true,
	};
}

/**
 * Nastavení z data-adt-daterange.
 *
 * @param {HTMLInputElement} input
 */
function readOptions(input) {
	const options = JSON.parse(input.getAttribute('data-adt-daterange') || '{}');
	const locale = options.locale ?? {};
	const format = locale.format || DEFAULT_FORMAT;

	const ranges = Object.entries(options.ranges ?? {}).map(([key, item]) => ({
		key,
		label: item.label,
		start: parseRangeValue(item.range?.[0], format),
		end: parseRangeValue(item.range?.[1], format),
	}));

	return {
		format,
		ranges,
		applyLabel: locale.applyLabel || 'Apply',
		cancelLabel: locale.cancelLabel || 'Cancel',
		customRangeLabel: locale.customRangeLabel || 'Custom range',
		minuteIncrement: options.timePickerIncrement ?? 1,
	};
}

/**
 * Výběr období pro jedno pole.
 *
 * @param {HTMLInputElement} input
 */
function createDateRange(input) {
	let popup = null;
	let calendar = null;
	let startTime = null;
	let endTime = null;
	let options = null;
	let initialDates = null;

	const currentRange = () => options.ranges.find((range) => range.label === input.value.trim()) ?? null;

	// Rozsah v poli: předvolený podle popisku, vlastní z textu. Bez hodnoty dnešek.
	const currentDates = () => {
		const range = currentRange();
		if (range?.start && range?.end) {
			return [range.start, range.end];
		}

		const [from, to] = input.value.split(SEPARATOR);
		const start = from ? parseDate(from, options.format) : null;
		let end = to ? parseDate(to, options.format) : null;
		if (start && end) {
			// Konec bez času je konec dne
			if (!/\d+:\d+/.test(to)) {
				end.setHours(23, 59, 0, 0);
			}
			return [start, end];
		}

		const today = new Date();
		return [new Date(today.getFullYear(), today.getMonth(), today.getDate()), new Date(today.getFullYear(), today.getMonth(), today.getDate(), 23, 59)];
	};

	const setValue = (value) => {
		input.value = value;
		input.dispatchEvent(new Event('change', { bubbles: true }));
	};

	const button = (className, label) => {
		const element = document.createElement('button');
		element.type = 'button';
		element.className = className;
		element.textContent = label;
		return element;
	};

	const timePicker = (container, date) => {
		const field = document.createElement('input');
		field.type = 'hidden';
		container.appendChild(field);

		return flatpickr(field, {
			inline: true,
			noCalendar: true,
			enableTime: true,
			time_24hr: true,
			minuteIncrement: options.minuteIncrement,
			defaultDate: date,
			locale: calendarLocale(),
			plugins: [timeSelect()],
		});
	};

	const withTime = (day, timeInstance) => {
		const date = new Date(day);
		const time = timeInstance.selectedDates[0];
		date.setHours(time ? time.getHours() : 0, time ? time.getMinutes() : 0, 0, 0);
		return date;
	};

	const updateCustom = () => {
		const [start, end] = calendar.selectedDates;
		popup.querySelector('[data-part="start-date"]').textContent = start ? formatDate(start, dateOnly(options.format)) : '';
		popup.querySelector('[data-part="end-date"]').textContent = end ? formatDate(end, dateOnly(options.format)) : '';
		popup.querySelector('[data-part="apply"]').disabled = calendar.selectedDates.length < 2;
	};

	// Kalendář a čas vznikají až s viditelnou sekcí: flatpickr si při stavbě měří šířku dnů,
	// ve skrytém prvku by vyšla nulová a kalendář by zůstal prázdný.
	const buildCustom = () => {
		const custom = popup.querySelector('.date-range-picker-custom');
		calendar = flatpickr(custom.querySelector('.date-range-picker-calendar input'), {
			inline: true,
			mode: 'range',
			showMonths: window.innerWidth >= TWO_MONTHS_MIN_WIDTH ? 2 : 1,
			defaultDate: initialDates,
			locale: calendarLocale(),
			plugins: [yearSelect()],
			onChange: updateCustom,
		});
		enhanceCalendar(calendar);
		startTime = timePicker(custom.querySelector('[data-part="start-time"]'), initialDates[0]);
		endTime = timePicker(custom.querySelector('[data-part="end-time"]'), initialDates[1]);
		updateCustom();
	};

	const showCustom = () => {
		popup.classList.add('date-range-picker--custom');
		if (!calendar) {
			buildCustom();
		}
		popup.querySelectorAll('[data-range]').forEach((item) => item.classList.toggle('active', item.dataset.range === ''));
		position();
	};

	const build = () => {
		options = readOptions(input);
		const active = currentRange();
		initialDates = currentDates();

		popup = document.createElement('div');
		popup.className = 'date-range-picker';
		popup.setAttribute('role', 'dialog');
		if (input.id) {
			popup.id = `${input.id}-picker`;
		}

		const list = document.createElement('div');
		list.className = 'date-range-picker-ranges';
		[...options.ranges, { key: '', label: options.customRangeLabel }].forEach((range) => {
			const item = button('date-range-picker-range', range.label);
			item.dataset.range = range.key;
			item.classList.toggle('active', range === active || (range.key === '' && !active));
			list.appendChild(item);
		});

		const custom = document.createElement('div');
		custom.className = 'date-range-picker-custom';
		custom.innerHTML = `
			<div class="date-range-picker-calendar"><input type="hidden"></div>
			<div class="date-range-picker-times">
				<div class="date-range-picker-time"><span data-part="start-date"></span><div data-part="start-time"></div></div>
				<span class="date-range-picker-separator">-</span>
				<div class="date-range-picker-time"><span data-part="end-date"></span><div data-part="end-time"></div></div>
			</div>
			<div class="date-range-picker-buttons"></div>`;

		const cancel = button('btn btn-sm btn-outline-secondary', options.cancelLabel);
		cancel.dataset.part = 'cancel';
		const apply = button('btn btn-sm btn-primary', options.applyLabel);
		apply.dataset.part = 'apply';
		custom.querySelector('.date-range-picker-buttons').append(cancel, apply);

		popup.append(list, custom);
		document.body.appendChild(popup);

		if (!active) {
			showCustom();
		}

		list.addEventListener('click', (event) => {
			const item = event.target.closest('[data-range]');
			if (!item) {
				return;
			}
			if (item.dataset.range === '') {
				showCustom();
				return;
			}
			setValue(item.textContent);
			close(true);
		});

		cancel.addEventListener('click', () => close(true));
		apply.addEventListener('click', () => {
			const [from, to] = calendar.selectedDates;
			setValue(formatRange(withTime(from, startTime), withTime(to, endTime), options.format));
			close(true);
		});
	};

	const position = () => {
		if (!popup) {
			return;
		}
		if (!input.isConnected) {
			close();
			return;
		}

		const inputRect = input.getBoundingClientRect();
		const popupRect = popup.getBoundingClientRect();

		const fitsBelow = inputRect.bottom + GAP + popupRect.height <= window.innerHeight;
		const fitsAbove = inputRect.top - GAP - popupRect.height >= 0;
		const top = fitsBelow || !fitsAbove ? inputRect.bottom + GAP : inputRect.top - GAP - popupRect.height;

		let left = inputRect.left;
		if (left + popupRect.width > window.innerWidth - GAP) {
			left = inputRect.right - popupRect.width;
		}
		left = Math.max(GAP, Math.min(left, window.innerWidth - popupRect.width - GAP));

		popup.style.setProperty('--date-range-top', `${Math.round(top)}px`);
		popup.style.setProperty('--date-range-left', `${Math.round(left)}px`);
	};

	const onPointerDown = (event) => {
		if (!popup.contains(event.target) && event.target !== input) {
			close();
		}
	};

	const onKeyDown = (event) => {
		// Esc, který už zpracoval panel se seznamem (měsíc, rok, čas), zavře jen ten
		if (event.key === 'Escape' && !event.defaultPrevented) {
			// a ne panel nebo modal kolem pole (formFocus.js)
			event.preventDefault();
			close(true);
		}
	};

	const open = () => {
		if (popup) {
			return;
		}
		build();
		position();

		input.classList.add('datepicker-open');
		input.setAttribute('aria-expanded', 'true');

		document.addEventListener('pointerdown', onPointerDown, true);
		document.addEventListener('keydown', onKeyDown);
		window.addEventListener('scroll', position, true);
		window.addEventListener('resize', position);
	};

	/**
	 * @param {boolean} [focusInput] vrátit fokus do pole (zavřeno z pickeru, ne klikem jinam)
	 */
	const close = (focusInput = false) => {
		if (!popup) {
			return;
		}

		document.removeEventListener('pointerdown', onPointerDown, true);
		document.removeEventListener('keydown', onKeyDown);
		window.removeEventListener('scroll', position, true);
		window.removeEventListener('resize', position);

		[calendar, startTime, endTime].forEach((instance) => instance?.destroy());
		calendar = startTime = endTime = null;
		popup.remove();
		popup = null;

		input.classList.remove('datepicker-open');
		input.setAttribute('aria-expanded', 'false');
		if (focusInput && input.isConnected) {
			input.focus();
		}
	};

	input.setAttribute('aria-haspopup', 'dialog');
	input.setAttribute('aria-expanded', 'false');
	input.addEventListener('click', () => (popup ? close() : open()));
	input.addEventListener('keydown', (event) => {
		if (['Enter', ' ', 'ArrowDown'].includes(event.key) && !popup) {
			event.preventDefault();
			open();
		}
	});

	return { open, close, get popup() { return popup; } };
}

/**
 * Nasadí výběr období na pole s data-adt-daterange. Volá app.js pro každý načtený obsah (stránka i překreslený snippet).
 *
 * @param {Element|Document|{get: function(number): Element}} el kořen (i jQuery objekt z onContentLoaded)
 */
export function initDateRange(el = document) {
	const root = typeof el?.get === 'function' ? el.get(0) : el;
	if (!root?.querySelectorAll) {
		return;
	}

	const inputs = [...root.querySelectorAll(SELECTOR)];
	if (root.matches?.(SELECTOR)) {
		inputs.unshift(root);
	}

	inputs.forEach((input) => {
		// Aplikace může mít ještě vlastní inicializaci, pole už s pickerem necháme být
		if (!input._dateRange) {
			input._dateRange = createDateRange(input);
		}
	});
}

export default { initDateRange };
