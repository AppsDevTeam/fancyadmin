// Modal nahrazený překreslením snippetu (formulář v něm se uložil) nesmí nechat backdrop a zámek stránky
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

let naja;

function snippetUpdated(snippet) {
	naja.snippetHandler.dispatchEvent(new CustomEvent('afterUpdate', { detail: { snippet, content: snippet.innerHTML } }));
}

function openModal(modal) {
	modal.dispatchEvent(new Event('show.bs.modal', { bubbles: true }));
	document.body.insertAdjacentHTML('beforeend', '<div class="modal-backdrop fade show"></div>');
	document.body.classList.add('modal-open');
	document.body.style.overflow = 'hidden';
}

beforeAll(async () => {
	// formFocus.js čte při načtení matchMedia, jsdom ho nemá
	window.matchMedia = vi.fn((query) => ({ matches: false, media: query, addEventListener() {}, removeEventListener() {} }));
	({ default: naja } = await import('../../assets/js/naja.js'));
	await import('../../assets/js/lazyModal.js');
});

beforeEach(() => {
	document.body.className = '';
	document.body.removeAttribute('style');
	document.body.innerHTML = '<div id="snippet--modals"><div class="modal" id="edit"></div></div><div id="snippet--content"></div>';
});

describe('úklid po překreslení modalu', () => {
	it('modal nahrazený novým zavřeným nenechá backdrop ani zámek posunu', () => {
		openModal(document.getElementById('edit'));

		const modals = document.getElementById('snippet--modals');
		modals.innerHTML = '<div class="modal" id="edit"></div>';
		snippetUpdated(modals);

		expect(document.querySelector('.modal-backdrop')).toBeNull();
		expect(document.body.classList.contains('modal-open')).toBe(false);
		expect(document.body.style.overflow).toBe('');
	});

	it('otevřený modal, do kterého se načetl formulář, zůstane otevřený', () => {
		const modal = document.getElementById('edit');
		openModal(modal);

		modal.innerHTML = '<form></form>';
		snippetUpdated(modal);

		expect(document.querySelector('.modal-backdrop')).not.toBeNull();
		expect(document.body.classList.contains('modal-open')).toBe(true);

		modal.dispatchEvent(new Event('hidden.bs.modal', { bubbles: true }));
	});

	it('zavřený modal se nepočítá', () => {
		const modal = document.getElementById('edit');
		openModal(modal);
		modal.dispatchEvent(new Event('hidden.bs.modal', { bubbles: true }));
		document.body.insertAdjacentHTML('beforeend', '<div class="modal-backdrop"></div>');

		snippetUpdated(document.getElementById('snippet--content'));

		expect(document.querySelector('.modal-backdrop')).toBeNull();
	});
});
