// Spodní lišta bočního panelu (sidePanel.js) - Enter v poli odesílá první submit formuláře v DOM
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

const block = (html) => `<div class="mb-3">${html}</div>`;
const save = '<button type="submit" name="_submit" class="btn btn-primary">Uložit</button>';
const remove = '<button type="submit" name="delete" class="btn btn-outline-danger">Smazat</button>';

async function render(content) {
	document.body.innerHTML = '<div class="side-panel-template-container"><h2 class="side-panel-template-title"></h2>'
		+ `<div id="snippet--sidePanel"><form>${content}</form></div></div>`;
	await vi.waitFor(() => expect(document.querySelector('.side-panel-actions')).not.toBeNull());
	return document.querySelector('form');
}

const names = (elements) => [...elements].map((el) => el.name);

beforeAll(async () => {
	window.matchMedia = vi.fn((query) => ({ matches: true, media: query, addEventListener() {}, removeEventListener() {} }));
	await import('../../assets/js/sidePanel.js');
});

beforeEach(() => {
	document.body.innerHTML = '';
});

describe('lišta bočního panelu', () => {
	it.each([
		['Smazat za Uložit', block(save) + block(remove)],
		['Smazat před Uložit', block(remove) + block(save)],
		['tlačítka bez obalu', save + remove],
	])('první submit je Uložit - %s', async (_, buttons) => {
		const form = await render(block('<input name="title">') + buttons);

		expect(names(form.querySelectorAll('[type="submit"]'))).toEqual(['_submit', 'delete']);
		expect(form.querySelector('.side-panel-actions-secondary').textContent).toBe('Smazat');
		expect(form.querySelector('.side-panel-actions-submit').textContent).toBe('Uložit');
	});

	it('druhé běžné tlačítko bez obalu není mazání', async () => {
		const form = await render(block('<input name="title">') + '<button type="submit" name="draft" class="btn btn-outline-secondary">Uložit koncept</button>' + save);

		expect(form.querySelector('.side-panel-actions-secondary')).toBeNull();
		expect(names(form.querySelectorAll('.side-panel-actions-submit'))).toEqual(['draft', '_submit']);
	});
});
