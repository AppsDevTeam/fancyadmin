// Ochrana proti dvojímu kliknutí (dvakrát uložený záznam, dvakrát poslaná SMS).
//
// - AJAX (Naja): tlačítko, kterým se formulář odeslal, a tlačítko-odkaz dostanou disabled a spinner
//   (.btn.loading), opakovaný klik na prvek s běžícím požadavkem se zahodí. Uvolní se po dokončení
//   požadavku (úspěch i chyba), při přesměrování ajaxem až po dokončení následného požadavku.
//   Formuláře s data-adt-submit-form zamyká komponenta Form z adt-js-components, tady se přeskakují.
//   Odeslání bez tlačítka (průběžné hledání a filtry gridu přes requestSubmit()) se nezamyká,
//   novější odeslání musí projít.
// - Nativní odeslání POST (.noajax, upload souboru): tlačítko se zamkne až po sestavení dat
//   formuláře (disabled tlačítko by v datech chybělo a Nette by nepoznalo, čím se odeslalo).
//   Stránka pak odchází; zpět ho vrátí návrat ze zpětné cache prohlížeče, nebo časový limit,
//   když odpověď byl soubor ke stažení a stránka zůstala.

import naja from 'naja';

const SPINNER = '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span>';

const NATIVE_UNLOCK_TIMEOUT = 30000;

const locks = new Map();

function isLocked(el) {
	return locks.has(el);
}

export function lockElement(el) {
	if (isLocked(el)) {
		return;
	}
	const state = {
		disabled: 'disabled' in el ? el.disabled : null,
		ariaDisabled: el.getAttribute('aria-disabled'),
	};
	locks.set(el, state);

	if (state.disabled !== null) {
		el.disabled = true;
	}
	el.setAttribute('aria-disabled', 'true');

	if (el.classList.contains('btn')) {
		el.classList.add('loading');
		// <input type="submit"> spinner mít nemůže
		if (el.tagName !== 'INPUT' && !el.querySelector(':scope > .spinner-border')) {
			// Šířka zůstane, tlačítko pod kurzorem neposkočí
			state.width = el.style.width;
			state.content = el.innerHTML;
			el.style.width = el.getBoundingClientRect().width + 'px';
			el.innerHTML = SPINNER;
		}
	}
}

export function unlockElement(el) {
	const state = locks.get(el);
	if (!state) {
		return;
	}
	locks.delete(el);

	if (state.disabled !== null) {
		el.disabled = state.disabled;
	}
	if (state.ariaDisabled === null) {
		el.removeAttribute('aria-disabled');
	} else {
		el.setAttribute('aria-disabled', state.ariaDisabled);
	}
	el.classList.remove('loading');
	if (state.content !== undefined) {
		el.innerHTML = state.content;
		el.style.width = state.width;
	}
}

function lockTarget(element) {
	if (element instanceof HTMLAnchorElement) {
		return element;
	}
	// Odeslání bez tlačítka (Enter bez výchozího tlačítka, requestSubmit()) - prvkem je formulář
	if (!element.form || element.form.matches('[data-adt-submit-form]')) {
		return null;
	}
	return element;
}

naja.uiHandler.addEventListener('interaction', (e) => {
	const { element, options } = e.detail;
	const target = lockTarget(element);
	if (!target) {
		return;
	}
	if (isLocked(target)) {
		e.preventDefault();
		return;
	}
	// Naja volby při přesměrování ajaxem kopíruje, objekt zůstane společný i následnému požadavku
	options.fancyadminSubmitLock = { element: target };
});

naja.addEventListener('start', (e) => {
	const context = e.detail.options.fancyadminSubmitLock;
	if (context && !context.locked) {
		context.locked = true;
		lockElement(context.element);
	}
});

naja.addEventListener('complete', (e) => {
	const { payload, options } = e.detail;
	const context = options.fancyadminSubmitLock;
	// Při přesměrování uvolní tlačítko až následný požadavek, nebo stránka odejde
	if (!context?.locked || payload?.redirect) {
		return;
	}
	context.locked = false;
	unlockElement(context.element);
});

document.addEventListener('submit', (e) => {
	const form = e.target;
	const submitter = e.submitter;
	if (submitter && isLocked(submitter)) {
		e.preventDefault();
		return;
	}
	if (!submitter || form.hasAttribute('target') || (submitter.getAttribute('formmethod') ?? form.getAttribute('method') ?? 'get').toLowerCase() !== 'post') {
		return;
	}
	// Až po celém zpracování události: validace nebo AJAX (naja.js) mohly odeslání zrušit
	setTimeout(() => {
		if (e.defaultPrevented || isLocked(submitter)) {
			return;
		}
		lockElement(submitter);
		setTimeout(() => unlockElement(submitter), NATIVE_UNLOCK_TIMEOUT);
	});
}, true);

// Stránka obnovená ze zpětné cache prohlížeče ukazuje stav z doby před odchodem
window.addEventListener('pageshow', (e) => {
	if (e.persisted) {
		[...locks.keys()].forEach(unlockElement);
	}
});
