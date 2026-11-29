// Potvrzení akce gridu (data-datagrid-confirm): odkazy jdou přes Naja i bez třídy .ajax, potvrzení (modal
// z dialog.js, zachytává klik ve fázi capture) se ptá jednou - rozšíření datagrid.confirm se podruhé neptá
import { beforeAll, beforeEach, describe, expect, it } from 'vitest';

function link(attrs) {
	document.body.innerHTML = `<div class="datagrid"><a href="/admin/settings/product?do=grid-duplicate" ${attrs} data-datagrid-confirm="Opravdu?">Duplikovat</a></div>`;
	return document.querySelector('a');
}

// Bootstrap vloží modal do stránky až po animaci backdropu
async function askedTexts() {
	await new Promise((resolve) => setTimeout(resolve, 400));
	return [...document.querySelectorAll('.fcadmin-dialog .fcadmin-dialog__text')].map((el) => el.textContent);
}

beforeAll(async () => {
	await import('../../assets/js/_jquery-global.js');
	await import('../../assets/js/naja.js');
	await import('../../assets/js/dialog.js');
	await import('../../assets/js/datagrid/datagrid.js');
});

beforeEach(() => {
	document.body.innerHTML = '';
});

describe('potvrzení akce gridu', () => {
	it('odkaz bez .ajax, který přebírá Naja, se ptá jednou', async () => {
		link('class="btn btn-secondary"').click();

		expect(await askedTexts()).toEqual(['Opravdu?']);
	});

	it('odkaz s .ajax se ptá jednou', async () => {
		link('class="ajax datagrid-delete"').click();

		expect(await askedTexts()).toEqual(['Opravdu?']);
	});

	it('odkaz .noajax (mimo Naja) se ptá jednou a bez potvrzení nikam nejde', async () => {
		const event = new MouseEvent('click', { bubbles: true, cancelable: true });
		link('class="noajax"').dispatchEvent(event);

		expect(event.defaultPrevented).toBe(true);
		expect(await askedTexts()).toEqual(['Opravdu?']);
	});
});
