import $ from './_jquery-global';
import './_momentGlobal';
import moment from 'moment';
import 'daterangepicker';

// Nazvy dnu a mesicu z Intl podle jazyka stranky - locale soubory momentu se ve Vite buildu
// registruji do jine instance, nez kterou pouziva daterangepicker. 7. 1. 2024 je nedele.
function getCalendarLocale() {
	const lang = document.documentElement.lang || 'cs';
	const weekday = new Intl.DateTimeFormat(lang, { weekday: 'short' });
	const month = new Intl.DateTimeFormat(lang, { month: 'long' });
	// Intl cisluje dny 1 (pondeli) az 7 (nedele), daterangepicker 0 (nedele) az 6.
	const weekInfo = new Intl.Locale(lang).getWeekInfo?.();

	return {
		daysOfWeek: Array.from({ length: 7 }, (_, i) => weekday.format(new Date(2024, 0, 7 + i))),
		monthNames: Array.from({ length: 12 }, (_, i) => month.format(new Date(2024, i, 1))),
		firstDay: weekInfo ? weekInfo.firstDay % 7 : 1,
	};
}

// Vola app.js pro kazdy nacteny obsah (stranka i prekresleny snippet).
export function initDateRange(el) {
	const $noSelect2Class = 'select-default';
	const $input = $(el).find('input[data-adt-daterange]');
	// Aplikace muze mit jeste vlastni inicializaci, pole uz s kalendarem nechame byt.
	if ($input.length && !$input.data('daterangepicker')) {
		const options = JSON.parse($input.attr('data-adt-daterange'));
		const predefinedRanges = options.ranges;
		const value = $input.val();

		let start;
		let end;
		if (getKeyByLabel(value)) {
			start = predefinedRanges[getKeyByLabel(value)].range[0];
			end = predefinedRanges[getKeyByLabel(value)].range[1];
		} else {
			const parts = value.split(' - ');
			start = moment(parts[0], 'D.M.YYYY HH:mm');
			end = moment(parts[1], 'D.M.YYYY HH:mm');
		}

		const transformedRanges = {};
		for (const key in predefinedRanges) {
			const item = predefinedRanges[key];
			const label = item.label;
			let range = item.range;

			// Kontrola jestli range obsahuje objekty (PHP DateTime serializace)
			if (typeof range[0] === 'object' && range[0] !== null && range[0].date) {
				range = [
					range[0],
					range[1]
				];
			}

			transformedRanges[label] = range;
		}
		options.ranges = transformedRanges;

		$input.daterangepicker({
			parentEl: $(document).find('[data-app-container]')[0],
			timePicker: true,
			timePicker24Hour: true,
			timePickerSeconds: false,
			startDate: start,
			endDate: end,
			autoUpdateInput: false,
			...options,
			locale: {
				...getCalendarLocale(),
				...options.locale
			}
		});
		$input.on('show.daterangepicker', function(ev, picker) {
			document.body.style.overflow = 'auto';

			$('.daterangepicker select.hourselect').addClass($noSelect2Class);
			$('.daterangepicker select.minuteselect').addClass($noSelect2Class);
			$('.daterangepicker select.secondselect').addClass($noSelect2Class);
		});

		$input.on('apply.daterangepicker', (ev, picker) => {
			const label = picker.chosenLabel;
			if (label && label !== picker.locale.customRangeLabel) {
				$input.val(picker.chosenLabel);
			} else {
				let pickerLocaleFormat = picker.locale.format;

				if (picker.startDate.format('HH:mm') === '00:00:00' && picker.endDate.format('HH:mm') === '23:59:59') {
					pickerLocaleFormat = 'D.M.YYYY';
				}

				$input.val(
					picker.startDate.format(pickerLocaleFormat) +
					' - ' +
					picker.endDate.format(pickerLocaleFormat)
				);
			}
			$input.trigger('change');
		});

		$input.on('show.daterangepicker', function(e, picker) {
			const $container = picker.container;

			$(this).addClass('datepicker-open');
			$container.addClass('select-default');
		});

		$input.on('hide.daterangepicker', function() {
			$(this).removeClass('datepicker-open');
		});

		function getKeyByLabel(label) {
			for (const key in predefinedRanges) {
				if (predefinedRanges[key].label === label) {
					return key;
				}
			}
			return null;
		}
	}
}
