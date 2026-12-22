// Tabulka opakovaných řádků (assets/js/rowEditor.js): prázdný stav, zvýraznění a fokus nového řádku.
import { afterAll, beforeAll, expect, it } from 'vitest';

let stopObserving;

const nextTick = () => new Promise((resolve) => setTimeout(resolve));
const row = (name) => `<tr data-adt-replicator-item><td><input type="hidden" name="id"><input name="${name}"></td></tr>`;

async function render(rows) {
	document.body.innerHTML = `<div data-fa-row-editor>
		<div data-fa-row-editor-table><table><tbody data-adt-replicator="">${rows}</tbody></table></div>
		<p data-fa-row-editor-empty hidden>Zatím nic</p>
	</div>`;
	await nextTick();
	return {
		body: document.querySelector('tbody'),
		table: document.querySelector('[data-fa-row-editor-table]'),
		empty: document.querySelector('[data-fa-row-editor-empty]'),
	};
}

beforeAll(async () => {
	({ stopObserving } = await import('../../assets/js/rowEditor.js'));
});

afterAll(() => {
	stopObserving();
	document.body.innerHTML = '';
});

it('bez řádků ukáže prázdný stav místo tabulky', async () => {
	const { table, empty } = await render('');

	expect(table.hidden).toBe(true);
	expect(empty.hidden).toBe(false);
});

it('přidaný řádek se zvýrazní, dostane fokus do prvního viditelného pole a prázdný stav zmizí', async () => {
	const { body, table, empty } = await render('');

	body.insertAdjacentHTML('beforeend', row('price'));
	await nextTick();

	expect(table.hidden).toBe(false);
	expect(empty.hidden).toBe(true);
	expect(body.firstElementChild.classList.contains('is-new')).toBe(true);
	expect(document.activeElement.name).toBe('price');
});

it('odebráním posledního řádku se prázdný stav vrátí', async () => {
	const { body, table, empty } = await render(row('price'));
	expect(table.hidden).toBe(false);

	body.firstElementChild.remove();
	await nextTick();

	expect(table.hidden).toBe(true);
	expect(empty.hidden).toBe(false);
});
