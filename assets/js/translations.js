// Jazykové verze polí jako záložky (docs/form-components.md, šablona src/UI/Components/FormComponents/formComponents.latte).
// Záložky vykresluje server, modul přidává stav vyplnění jazyka (tečka / půlka / kroužek, chyba = vykřičník),
// přidání jazyka přes builtin Replicator (řádek dostane jazyk z výběru a vlastní záložku) a odebrání jazyka.
import { observe } from 'adt-js-components';

// Stav vyplnění počítají jen pole formuláře (ne vnitřní pole Tom Selectu), bez zaškrtávátek a pomocných polí s data-fa-translations-ignore
const FIELDS = 'input[name]:not([type=hidden], [type=button], [type=submit], [type=checkbox], [type=radio], [data-fa-translations-ignore]), textarea[name]:not([data-fa-translations-ignore]), select[name]:not(.fa-translations__locale, [data-fa-translations-ignore])';

function text(root, key) {
	return root.dataset['text' + key.charAt(0).toUpperCase() + key.slice(1)] ?? '';
}

function announce(root, message) {
	const live = root.querySelector('[data-fa-translations-status]');
	if (live) {
		live.textContent = '';
		requestAnimationFrame(() => {
			live.textContent = message;
		});
	}
}

function isFilled(field) {
	return String(field.value ?? '').trim() !== '';
}

function paneState(pane) {
	const fields = [...pane.querySelectorAll(FIELDS)];
	const filled = fields.filter(isFilled).length;
	if (!fields.length || filled === 0) {
		return 'empty';
	}
	return filled === fields.length ? 'complete' : 'partial';
}

function tabOf(root, pane) {
	return root.querySelector(`[data-fa-translations-tabs] [data-bs-target="#${CSS.escape(pane.id)}"]`);
}

function show(tab) {
	if (window.bootstrap?.Tab) {
		window.bootstrap.Tab.getOrCreateInstance(tab).show();
	}
}

function renderStates(root) {
	root.querySelectorAll('[data-fa-translations-pane]').forEach((pane) => {
		const tab = tabOf(root, pane);
		if (!tab) {
			return;
		}
		const state = paneState(pane);
		const hasError = !!pane.querySelector('.is-invalid');
		tab.querySelector('.fa-translations__state').className = 'fa-translations__state fa-translations__state--' + state;
		tab.classList.toggle('has-error', hasError);
		const sr = tab.querySelector('[data-fa-translations-sr]');
		sr.textContent = (sr.dataset.name ??= sr.textContent) + ', ' + text(root, hasError ? 'error' : state);
	});
}

function createTab(pane, name) {
	const item = document.createElement('li');
	item.className = 'nav-item';
	item.setAttribute('role', 'presentation');
	item.innerHTML = '<button type="button" class="nav-link" data-bs-toggle="tab" role="tab" aria-selected="false">'
		+ '<span aria-hidden="true"></span>'
		+ '<span class="fa-translations__state" aria-hidden="true"></span>'
		+ '<i class="fa-regular fa-circle-exclamation fa-translations__error-icon" aria-hidden="true"></i>'
		+ '<span class="visually-hidden" data-fa-translations-sr></span>'
		+ '</button>';
	const tab = item.firstElementChild;
	tab.id = pane.id + '-tab';
	tab.dataset.bsTarget = '#' + pane.id;
	tab.dataset.lang = pane.dataset.lang;
	tab.setAttribute('aria-controls', pane.id);
	tab.firstElementChild.textContent = pane.dataset.lang.toUpperCase();
	tab.querySelector('[data-fa-translations-sr]').textContent = name;
	return item;
}

function addLanguage(root) {
	const select = root.querySelector('[data-fa-translations-add-select]');
	const replicator = root.querySelector('[data-adt-replicator]')?.adtReplicator;
	const option = select?.selectedOptions[0];
	if (!option || !replicator) {
		return;
	}

	const code = option.value;
	const name = option.textContent.trim();
	const pane = replicator.addRow()[0];
	pane.id = root.dataset.faTranslationsId + '-' + code;
	pane.dataset.lang = code;
	pane.setAttribute('aria-labelledby', pane.id + '-tab');
	pane.querySelector('.fa-translations__pane-title').textContent = name;
	const locale = pane.querySelector('.fa-translations__locale');
	if (locale) {
		locale.value = code;
	}

	root.querySelector('[data-fa-translations-tabs]').append(createTab(pane, name));
	root.querySelector('[data-fa-translations-empty]')?.remove();
	option.remove();
	syncAdd(root);
	renderStates(root);
	show(tabOf(root, pane));
	pane.querySelector(FIELDS)?.focus();
	announce(root, text(root, 'added').replace('%language%', name));
}

// Builtin Replicator řádek odebere až při bublání, tady se zachytí jazyk a záložka ještě předtím
function removeLanguage(root, pane) {
	const tab = tabOf(root, pane);
	const name = tab?.querySelector('[data-fa-translations-sr]')?.dataset.name ?? pane.dataset.lang;
	const select = root.querySelector('[data-fa-translations-add-select]');
	if (select) {
		const option = document.createElement('option');
		option.value = pane.dataset.lang;
		option.textContent = name;
		select.append(option);
	}
	const wasActive = tab?.classList.contains('active');
	tab?.parentElement.remove();
	syncAdd(root);

	setTimeout(() => {
		const first = root.querySelector('[data-fa-translations-tabs] .nav-link');
		if (wasActive && first) {
			show(first);
			first.focus();
		}
		announce(root, text(root, 'removed').replace('%language%', name));
	});
}

function syncAdd(root) {
	const add = root.querySelector('[data-fa-translations-add]');
	const select = add?.querySelector('select');
	if (add && select) {
		add.hidden = select.options.length === 0;
	}
}

// Chyba ve skrytém jazyce: otevře se záložka prvního jazyka s chybou
function revealError(root) {
	const active = root.querySelector('[data-fa-translations-pane].active');
	if (active?.querySelector('.is-invalid')) {
		return;
	}
	const invalid = root.querySelector('[data-fa-translations-pane] .is-invalid');
	const pane = invalid?.closest('[data-fa-translations-pane]');
	if (pane) {
		show(tabOf(root, pane));
	}
}

function init(root) {
	if (root.dataset.faTranslationsReady) {
		return;
	}
	root.dataset.faTranslationsReady = '1';

	root.addEventListener('click', (e) => {
		if (e.target.closest('[data-fa-translations-add-button]')) {
			e.preventDefault();
			addLanguage(root);
			return;
		}
		const remove = e.target.closest('[data-adt-replicator-remove]');
		const pane = remove?.closest('[data-fa-translations-pane]');
		if (pane && root.contains(pane)) {
			removeLanguage(root, pane);
		}
	}, true);
	root.addEventListener('input', () => renderStates(root));
	root.addEventListener('change', () => renderStates(root));

	// Chyby validace přidávají a odebírají .is-invalid na polích; změny tříd záložek samotných se nepočítají
	new MutationObserver((mutations) => {
		const fields = mutations.map((mutation) => mutation.target).filter((target) => target.matches?.('input, textarea, select'));
		if (fields.length) {
			renderStates(root);
			// Chyba ve skrytém jazyce vzniká jen validací při odeslání, pole otevřeného jazyka se mění při psaní
			if (fields.some((field) => field.classList.contains('is-invalid') && field.closest('[data-fa-translations-pane]:not(.active)'))) {
				revealError(root);
			}
		}
	}).observe(root, { subtree: true, attributes: true, attributeFilter: ['class'] });

	syncAdd(root);
	renderStates(root);
	revealError(root);
}

export const stopObserving = observe('[data-fa-translations]', init);
