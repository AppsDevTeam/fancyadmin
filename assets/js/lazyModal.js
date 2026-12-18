// Modal s obsahem načítaným až při prvním otevření (docs/lazy-modal.md). data-lazy-url je signál
// lazyComponent! (LazyComponentsTrait), který překreslí snippet těla modalu - stránka se tak
// nezdržuje sestavováním formulářů, které uživatel většinou neotevře. Po načtení dostane modal
// data-lazy-state="loaded" a událost lazy-modal:loaded; kód, který formulář v modalu předvyplňuje,
// na ni počká přes whenLazyModalLoaded().

import { delegate } from './dom';
import { ajax, onContentLoaded } from './naja';
import { focusFirstField, keepTabInside, leaveFieldOnEscape } from './formFocus';

export function whenLazyModalLoaded(modal, callback) {
	if (!modal.dataset.lazyUrl || modal.dataset.lazyState === 'loaded') {
		callback();
		return;
	}
	modal.addEventListener('lazy-modal:loaded', () => callback(), { once: true });
}

delegate('show.bs.modal', '.modal[data-lazy-url]', (e, modal) => {
	if (modal.dataset.lazyState) {
		return;
	}
	modal.dataset.lazyState = 'loading';
	ajax(modal.dataset.lazyUrl, null, { history: false })
		.then(() => {
			modal.dataset.lazyState = 'loaded';
			modal.dispatchEvent(new CustomEvent('lazy-modal:loaded', { bubbles: true }));
		})
		.catch(() => {
			// Další otevření to zkusí znovu
			delete modal.dataset.lazyState;
		});
});

// Kurzor do prvního pole; obsah líného modalu se na Tom Select napojí až po vložení
delegate('shown.bs.modal', '.modal', (e, modal) => {
	whenLazyModalLoaded(modal, () => requestAnimationFrame(() => focusFirstField(modal)));
});

// Bootstrap vrací jen fokus, který vyšel ven - TAB z posledního prvku by se zastavil v liště prohlížeče
document.addEventListener('keydown', (e) => {
	const modal = e.target instanceof Element && e.target.closest('.modal.show');
	if (modal) keepTabInside(e, modal);
});

// Bootstrap zavírá modal na Esc posluchačem přímo na .modal, Esc z pole proto zastaví už .modal-dialog
const escapeDialogs = new WeakSet();

delegate('show.bs.modal', '.modal', (e, modal) => {
	const dialog = modal.querySelector('.modal-dialog');
	if (!dialog || escapeDialogs.has(dialog)) return;
	escapeDialogs.add(dialog);
	dialog.addEventListener('keydown', (e) => {
		if (leaveFieldOnEscape(e, modal)) e.stopPropagation();
	});
});

// Formulář v modalu se uloží a přesměruje, překreslení stránky nahradí otevřený modal novým zavřeným.
// Backdrop a zámek posunu stránky by pak zůstaly viset, protože je už nemá kdo zavřít.
const openModals = new Set();

delegate('show.bs.modal', '.modal', (e, modal) => {
	openModals.add(modal);
});

delegate('hidden.bs.modal', '.modal', (e, modal) => {
	openModals.delete(modal);
});

onContentLoaded(() => {
	openModals.forEach((modal) => {
		if (!modal.isConnected) {
			openModals.delete(modal);
		}
	});
	if (openModals.size) {
		return;
	}
	document.querySelectorAll('.modal-backdrop').forEach((backdrop) => backdrop.remove());
	document.body.classList.remove('modal-open');
	document.body.style.removeProperty('overflow');
	document.body.style.removeProperty('padding-right');
});
