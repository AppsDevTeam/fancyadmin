// Chyby formuláře v záložkách (docs/form-components.md): záložka Bootstrapu (data-bs-toggle="tab") ukáže
// počet polí s chybou ve svém panelu a stránka otevře panel s chybou, když v otevřeném žádná není -
// jinak by chyba z AJAXového odeslání zůstala ve skrytém panelu. Odkaz #id na pole ve skrytém panelu ho otevře.
import { observe } from 'adt-js-components';
import { onContentLoaded } from './naja';
import { relayoutAll } from './tabs';

const TAB = '[data-fa-tab-errors] [data-bs-toggle="tab"]';

function paneOf(tab) {
	return document.querySelector(tab.dataset.bsTarget || tab.getAttribute('href'));
}

function show(tab) {
	if (window.bootstrap?.Tab) {
		window.bootstrap.Tab.getOrCreateInstance(tab).show();
	}
}

function update(nav, allowReveal = true) {
	const tabs = [...nav.querySelectorAll(TAB)];
	let resized = false;
	tabs.forEach((tab) => {
		const count = paneOf(tab)?.querySelectorAll('.is-invalid:is(input, textarea, select)').length ?? 0;
		let badge = tab.querySelector(':scope > .fa-tab-errors');
		if (!badge) {
			badge = document.createElement('span');
			badge.className = 'fa-tab-errors';
			tab.append(badge);
		}
		resized ||= badge.textContent !== String(count);
		badge.textContent = String(count);
		badge.hidden = count === 0;
	});
	// Odznak mění šířku záložky, podtržení se musí přepočítat
	if (resized) {
		relayoutAll();
	}

	const active = tabs.find((tab) => tab.classList.contains('active'));
	if (!allowReveal || active && paneOf(active)?.querySelector('.is-invalid')) {
		return;
	}
	const invalid = tabs.find((tab) => paneOf(tab)?.querySelector('.is-invalid'));
	if (invalid) {
		show(invalid);
	}
}

// Otevře všechny panely nad prvkem (záložky stránky i jazyků)
export function reveal(element) {
	let pane = element.closest('.tab-pane');
	while (pane) {
		const tab = document.querySelector(`[data-bs-toggle="tab"][data-bs-target="#${CSS.escape(pane.id)}"], [data-bs-toggle="tab"][href="#${CSS.escape(pane.id)}"]`);
		if (tab && !pane.classList.contains('active')) {
			show(tab);
		}
		pane = pane.parentElement?.closest('.tab-pane');
	}
}

function init(nav) {
	if (nav.dataset.faTabErrorsReady) {
		return;
	}
	nav.dataset.faTabErrorsReady = '1';

	const form = nav.closest('form') ?? document;
	new MutationObserver((mutations) => {
		const fields = mutations.map((mutation) => mutation.target).filter((target) => target.matches?.('input, textarea, select'));
		if (fields.length) {
			// Chyba ve skrytém panelu vzniká jen validací při odeslání, pole v otevřeném panelu se mění při psaní
			update(nav, fields.some((field) => field.classList.contains('is-invalid') && field.closest('.tab-pane:not(.active)')));
		} else if (mutations.some((mutation) => [...mutation.removedNodes].some((node) => node.querySelector?.('.is-invalid')))) {
			// Odebraný řádek nebo jazyk s chybou
			update(nav, false);
		}
	}).observe(form, { subtree: true, childList: true, attributes: true, attributeFilter: ['class'] });
	update(nav);
}

document.addEventListener('click', (e) => {
	const link = e.target.closest('a[href^="#"]');
	const target = link && link.getAttribute('href').length > 1 ? document.getElementById(link.getAttribute('href').slice(1)) : null;
	if (target?.closest('.tab-pane:not(.active)')) {
		e.preventDefault();
		reveal(target);
		target.scrollIntoView({ block: 'center' });
		target.focus?.({ preventScroll: true });
	}
});

onContentLoaded(() => {
	document.querySelectorAll('[data-fa-tab-errors]').forEach(update);
});

export const stopObserving = observe('[data-fa-tab-errors]', init);
