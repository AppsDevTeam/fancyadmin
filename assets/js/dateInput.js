// Datum a čas — flatpickr (https://github.com/flatpickr/flatpickr) místo nativních
// inputů, jejichž formát se řídí jazykem prohlížeče (anglický = mm/dd/rrrr, AM/PM).
//
// Projektu stačí jediný import; vzhled kalendáře si přitáhne `_flatpickr.scss`
// (součást app.scss), takže se nikde nic dalšího nezapojuje:
//
//   import { initDateInput } from '@fancyadmin/js/dateInput';
//   initDateInput({ locale: Czech, minuteIncrement: 15 });
//
// Picker se nasadí sám na každý nativní date / time / datetime-local input (ty
// vyrábí Nette addDate/addTime/addDateTime), takže běžný formulář nemusí nastavovat
// nic — formát hodnoty i meze se odvodí z typu a atributů min/max. Opt-out je třída
// date-default (stejná konvence jako select-default u Tom Selectu). Atribut
// data-flatpickr (JSON) odvozené nastavení přebíjí a zapne picker i na obyčejném
// text inputu. Volá se na DOM ready i po AJAX překreslení; už inicializované inputy
// mají třídu flatpickr-input a přeskakují se.

import flatpickr from 'flatpickr';

import attachDropdown, { placeVertically } from './flatpickrDropdown';
import yearSelect from './flatpickrYearSelect';
import timeSelect from './flatpickrTimeSelect';

const SELECTOR = 'input[type="date"], input[type="time"], input[type="datetime-local"], input[data-flatpickr]';

// Instance kvůli úklidu: kalendář visí v <body>, takže po AJAX překreslení snippetu
// by po odstraněném inputu zůstal viset osiřelý kalendář.
const instances = [];

function cleanup() {
	for (let i = instances.length - 1; i >= 0; i--) {
		if (!instances[i].input.isConnected) {
			instances[i].destroy();
			instances.splice(i, 1);
		}
	}
}

const GAP = 4;

// Místo vestavěného umístění flatpickru: ten počítá výšku kalendáře jen z obsahu (bez odsazení
// a rámečku skinu) a když se nevejde nad pole, otevře ho dolů přes spodek okna - stránka se tím
// prodlouží a dostane posuvník. Tady jako ostatní plovoucí seznamy: pod pole, jinak nad, a vždy v okně.
export function positionCalendar(fp, customPositionElement) {
	const calendar = fp.calendarContainer;
	if (!calendar || fp.config.inline || fp.config.static) {
		return;
	}

	const anchorRect = (customPositionElement || fp._positionElement).getBoundingClientRect();
	const height = calendar.offsetHeight;
	const width = calendar.offsetWidth;
	const placement = placeVertically(anchorRect, height, GAP);
	const top = Math.max(GAP, Math.min(placement.top, window.innerHeight - height - GAP));
	const left = Math.max(GAP, Math.min(anchorRect.left, window.innerWidth - width - GAP));

	calendar.classList.toggle('arrowTop', !placement.above);
	calendar.classList.toggle('arrowBottom', placement.above);
	calendar.style.top = `${Math.round(window.scrollY + top)}px`;
	calendar.style.left = `${Math.round(window.scrollX + left)}px`;
	calendar.style.right = 'auto';
}

// Kalendář visí v <body>, posun obsahu panelu nebo modalu by ho od pole odtrhl (flatpickr hlídá jen resize okna)
document.addEventListener('scroll', () => {
	instances.forEach((instance) => instance.isOpen && positionCalendar(instance));
}, { capture: true, passive: true });

// Nette posílá vteřiny jen u withSeconds; bez detekce by je picker uřízl a odeslaná
// hodnota by se lišila od té načtené.
function hasSeconds(input) {
	return [input.value, input.min, input.max].some((value) => /\d{2}:\d{2}:\d{2}/.test(value || ''));
}

// Nastavení odvozené z typu inputu. dateFormat musí odpovídat formátu, ve kterém
// hodnotu čeká Nette DateTimeControl (ten ji v inputu i vykresluje); altFormat je jen
// zobrazení pro uživatele, původní input zůstává skrytý s hodnotou pro server.
function typeDefaults(input) {
	const seconds = hasSeconds(input);

	switch (input.type) {
		case 'date':
			return { dateFormat: 'Y-m-d', altInput: true, altFormat: 'd.m.Y', allowInput: true };

		case 'time':
			return {
				dateFormat: seconds ? 'H:i:S' : 'H:i',
				enableTime: true,
				enableSeconds: seconds,
				noCalendar: true,
				time_24hr: true,
				allowInput: true,
			};

		case 'datetime-local':
			return {
				dateFormat: seconds ? 'Y-m-d\\TH:i:S' : 'Y-m-d\\TH:i',
				enableTime: true,
				enableSeconds: seconds,
				time_24hr: true,
				altInput: true,
				altFormat: seconds ? 'd.m.Y H:i:S' : 'd.m.Y H:i',
				allowInput: true,
			};

		default:
			return {};
	}
}

// Atributy min/max vyrábí Nette z pravidla RANGE. Pro flatpickr je to jiná dvojice
// klíčů — a u data navíc rozsah, ze kterého plugin skládá seznam roků.
function rangeOptions(input) {
	const range = {};

	if (input.type === 'time') {
		if (input.min) range.minTime = input.min;
		if (input.max) range.maxTime = input.max;
	} else {
		if (input.min) range.minDate = input.min;
		if (input.max) range.maxDate = input.max;
	}

	return range;
}

export function initDateInput(defaults = {}) {
	cleanup();

	document.querySelectorAll(SELECTOR).forEach((input) => {
		if (input.classList.contains('flatpickr-input') || input.classList.contains('date-default')) {
			return;
		}

		const derived = { ...typeDefaults(input), ...rangeOptions(input) };
		const options = JSON.parse(input.dataset.flatpickr || '{}');

		// type=text, aby prohlížeč nenabízel vlastní nativní picker vedle flatpickru
		input.type = 'text';

		const instance = flatpickr(input, {
			// Rok, hodiny a minuty jsou v kalendáři rozbalovací seznamy; flatpickr je
			// renderuje jako číselná pole se šipkami, která se špatně trefují.
			plugins: [yearSelect(), timeSelect()],
			position: positionCalendar,
			...defaults,
			// Formát drátové hodnoty diktuje server, ne projekt — proto až za defaults.
			...derived,
			...options,
		});

		enhanceCalendar(instance);

		labelAltInput(input, instance.altInput);

		instances.push(instance);
	});
}

/**
 * Select měsíce v hlavičce kalendáře: mimo Tom Select a se stejným panelem jako rok a čas.
 * Pro kalendáře, které vyrábí jiný kód než initDateInput (výběr období).
 *
 * @param {object} instance instance flatpickru
 */
export function enhanceCalendar(instance) {
	// Interní select měsíce nesmí dostat Tom Select (builtin Select z adt-js-components)
	// - jeho seznam by se otvíral mimo kalendář; třídu přidáváme synchronně,
	// MutationObserver komponenty běží až po dokončení initu.
	instance.monthsDropdownContainer?.classList.add('select-default');

	// Seznam měsíců kreslí stejný panel jako rok a čas (pluginy si ho napojují
	// samy), jinak by jako jediný zůstal nativní
	if (instance.monthsDropdownContainer) {
		attachDropdown(instance.monthsDropdownContainer, instance.calendarContainer, { minWidth: 150 });
	}
}

// Původní input je s altInput skrytý, popisek (<label for>, aria-label) by jinak patřil
// neviditelnému poli - odečítač by viditelné pole nepojmenoval a klik na label nic neudělal.
function labelAltInput(input, altInput) {
	if (!altInput) {
		return;
	}

	if (input.hasAttribute('aria-label')) {
		altInput.setAttribute('aria-label', input.getAttribute('aria-label'));
	}

	if (input.id) {
		altInput.id = `${input.id}-alt`;
		document.querySelectorAll('label[for]').forEach((label) => {
			if (label.htmlFor === input.id) {
				label.htmlFor = altInput.id;
			}
		});
	}
}

export default { initDateInput, enhanceCalendar, positionCalendar };
