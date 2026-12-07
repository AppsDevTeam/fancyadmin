// Řazení řádků gridu tažením (assets/js/datagrid.js nad sortable.js): po přesunu jde ajaxem signál sortable gridu
// s id řádku a sousedů (u stromu i rodiče), parametry s prefixem komponenty. Rozvržení stránky nastavuje test
// (jsdom ho nemá): položky pod sebou po 30 px.
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

let naja;

const ROW = 30;

const nextTick = () => new Promise((resolve) => setTimeout(resolve));

beforeAll(async () => {
	await import('../../assets/js/_jquery-global.js');
	({ default: naja } = await import('../../assets/js/naja.js'));
	await import('../../assets/js/datagrid.js');
});

afterEach(() => {
	vi.restoreAllMocks();
	document.body.innerHTML = '';
	delete document.elementFromPoint;
});

function pointer(type, target, y) {
	const Constructor = window.PointerEvent ?? MouseEvent;
	const event = new Constructor(type, { bubbles: true, cancelable: true, clientX: 10, clientY: y, button: 0, isPrimary: true });
	if (event.isPrimary === undefined) {
		Object.defineProperty(event, 'isPrimary', { value: true });
	}
	target.dispatchEvent(event);
}

function layout(items) {
	items.forEach((item, index) => {
		const rect = { top: index * ROW, bottom: (index + 1) * ROW, height: ROW, left: 0, right: 300, width: 300 };
		item.getBoundingClientRect = () => rect;
		[...item.querySelectorAll('td, .datagrid-tree-item-content')].forEach((part) => {
			part.getBoundingClientRect = () => rect;
		});
	});
	document.elementFromPoint = (x, y) => {
		const hit = items.find((item) => y >= item.getBoundingClientRect().top && y < item.getBoundingClientRect().bottom);
		return hit?.querySelector('td, .datagrid-tree-item-content') ?? null;
	};
}

function drag(item, from, to) {
	pointer('pointerdown', item.querySelector('.handle-sort'), from);
	pointer('pointermove', document, from + 5);
	pointer('pointermove', document, to);
	pointer('pointerup', document, to);
}

describe('řazení řádků tabulky gridu', () => {
	let rows;

	beforeEach(() => {
		document.body.innerHTML = `<div class="flash-stack" data-sortable-error="Nové pořadí se nepodařilo uložit."></div>
		<div class="datagrid"><table><tbody data-sortable data-sortable-url="/admin/category?do=categoryGrid-grid-sortRows" data-sortable-parent-path="categoryGrid-grid">
			<tr data-id="1"><td><span class="handle-sort">≡</span></td><td>Jedna</td></tr>
			<tr data-id="2"><td><span class="handle-sort">≡</span></td><td>Dvě</td></tr>
			<tr data-id="3"><td><span class="handle-sort">≡</span></td><td>Tři</td></tr>
		</tbody></table></div>`;
		rows = [...document.querySelectorAll('tr')];
		layout(rows);
	});

	it('přesun doprostřed pošle id řádku a obou sousedů s prefixem komponenty', () => {
		const request = vi.spyOn(naja, 'makeRequest').mockResolvedValue({});

		drag(rows[0], 15, 50);

		expect(request).toHaveBeenCalledTimes(1);
		expect(request).toHaveBeenCalledWith('GET', '/admin/category?do=categoryGrid-grid-sortRows', {
			'categoryGrid-grid-item_id': '1',
			'categoryGrid-grid-prev_id': '2',
			'categoryGrid-grid-next_id': '3',
		}, expect.objectContaining({ unique: false, ownErrorHandler: true }));
	});

	it('na konec bez next_id, na začátek bez prev_id', () => {
		const request = vi.spyOn(naja, 'makeRequest').mockResolvedValue({});

		drag(rows[0], 15, 80);
		expect(request.mock.calls[0][2]).toEqual({ 'categoryGrid-grid-item_id': '1', 'categoryGrid-grid-prev_id': '3' });

		layout([...document.querySelectorAll('tr')]);
		drag(rows[0], 75, 5);
		expect(request.mock.calls[1][2]).toEqual({ 'categoryGrid-grid-item_id': '1', 'categoryGrid-grid-next_id': '2' });
	});

	it('bez prefixu komponenty (presenter) jdou parametry bez pomlčky', () => {
		document.querySelector('tbody').removeAttribute('data-sortable-parent-path');
		const request = vi.spyOn(naja, 'makeRequest').mockResolvedValue({});

		drag(rows[2], 75, 5);

		expect(request.mock.calls[0][2]).toEqual({ item_id: '3', next_id: '1' });
	});

	it('řádek bez data-id mezi sousedy (detail řádku) se jako soused neposílá', () => {
		rows[1].insertAdjacentHTML('afterend', '<tr class="row-item-detail"><td colspan="2">Detail</td></tr>');
		const request = vi.spyOn(naja, 'makeRequest').mockResolvedValue({});

		drag(rows[2], 75, 50);

		expect(rows[2].nextElementSibling.classList.contains('row-item-detail')).toBe(true);
		expect(request.mock.calls[0][2]).toEqual({ 'categoryGrid-grid-item_id': '3', 'categoryGrid-grid-prev_id': '2' });
	});

	it('puštění na stejném místě nic neposílá', () => {
		const request = vi.spyOn(naja, 'makeRequest').mockResolvedValue({});

		drag(rows[1], 45, 40);

		expect(request).not.toHaveBeenCalled();
	});

	it('tabulka gridu bez řazení (tbody bez data-sortable) se tažením nemění', () => {
		document.querySelector('tbody').removeAttribute('data-sortable');
		const request = vi.spyOn(naja, 'makeRequest').mockResolvedValue({});

		drag(rows[0], 15, 80);

		expect([...document.querySelectorAll('tr')].map((row) => row.dataset.id)).toEqual(['1', '2', '3']);
		expect(request).not.toHaveBeenCalled();
	});

	it('nepovedené uložení ukáže hlášku z flash-stack', async () => {
		vi.spyOn(naja, 'makeRequest').mockRejectedValue(new Error('500'));

		drag(rows[0], 15, 80);
		await nextTick();

		expect(document.querySelector('.flash-stack').textContent).toContain('Nové pořadí se nepodařilo uložit.');
	});
});

describe('řazení položek stromového gridu', () => {
	let items;

	beforeEach(() => {
		document.body.innerHTML = `<div class="datagrid"><div class="datagrid-tree-item-children datagrid-tree" data-sortable-url="/admin/category?do=categoryGrid-grid-sortRows" data-sortable-parent-path="categoryGrid-grid">
			<div class="datagrid-tree-item datagrid-tree-header"><div class="datagrid-tree-item-content">Název</div></div>
			<div class="datagrid-tree-item has-children" data-id="1">
				<div class="datagrid-tree-item-content"><a data-toggle-tree href="#">▸</a><span class="handle-sort">≡</span> Jedna</div>
				<div class="datagrid-tree-item-children" data-sortable-url="/admin/category?do=categoryGrid-grid-sortRows">
					<div class="datagrid-tree-item" data-id="11"><div class="datagrid-tree-item-content"><span class="handle-sort">≡</span> Jedna.jedna</div>
						<div class="datagrid-tree-item-children" data-sortable-url="/admin/category?do=categoryGrid-grid-sortRows"></div></div>
				</div>
			</div>
			<div class="datagrid-tree-item" data-id="2">
				<div class="datagrid-tree-item-content"><a data-toggle-tree class="hidden" href="#">▸</a><span class="handle-sort">≡</span> Dvě</div>
				<div class="datagrid-tree-item-children" data-sortable-url="/admin/category?do=categoryGrid-grid-sortRows" style="display: none"></div>
			</div>
		</div></div>`;
		const byId = (id) => document.querySelector(`[data-id="${id}"]`);
		items = { 1: byId(1), 11: byId(11), 2: byId(2) };
		layout([document.querySelector('.datagrid-tree-header'), items[1], items[11], items[2]]);
	});

	it('přesun mezi kořenové položky pošle parent_id null jako vynechaný parametr', () => {
		const request = vi.spyOn(naja, 'makeRequest').mockResolvedValue({});

		drag(items[11], 75, 110);

		expect(items[11].parentElement).toBe(items[2].parentElement);
		expect(request).toHaveBeenCalledWith('GET', '/admin/category?do=categoryGrid-grid-sortRows', {
			'categoryGrid-grid-item_id': '11',
			'categoryGrid-grid-prev_id': '2',
			'categoryGrid-grid-parent_id': null,
		}, expect.objectContaining({ ownErrorHandler: true }));
	});

	it('jedinému dítěti, které odejde jinam, rodič ztratí šipku rozbalení', () => {
		vi.spyOn(naja, 'makeRequest').mockResolvedValue({});

		drag(items[11], 75, 110);

		expect(items[1].querySelector('[data-toggle-tree]')).toBeNull();
	});

	it('pod jinou položku pošle parent_id, rodič se rozbalí a ukáže šipku', () => {
		const request = vi.spyOn(naja, 'makeRequest').mockResolvedValue({});
		const children = items[2].querySelector('.datagrid-tree-item-children');
		const hit = document.elementFromPoint;
		document.elementFromPoint = (x, y) => (y >= 200 ? children : hit(x, y));

		drag(items[11], 75, 210);

		expect(items[11].parentElement).toBe(children);
		expect(children.style.display).toBe('block');
		expect(items[2].classList.contains('has-children')).toBe(true);
		expect(items[2].querySelector('[data-toggle-tree]').classList.contains('hidden')).toBe(false);
		expect(request.mock.calls[0][2]).toEqual({ 'categoryGrid-grid-item_id': '11', 'categoryGrid-grid-parent_id': '2' });
	});

	it('na hlavičku stromu se položka pustit nedá a zrušené tažení nechá šipku rodiče', () => {
		const request = vi.spyOn(naja, 'makeRequest').mockResolvedValue({});

		pointer('pointerdown', items[11].querySelector('.handle-sort'), 75);
		pointer('pointermove', document, 80);
		pointer('pointermove', document, 15);
		document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));

		expect(items[11].parentElement).toBe(items[1].querySelector('.datagrid-tree-item-children'));
		expect(items[1].querySelector('[data-toggle-tree]').classList.contains('toggle-tree-to-delete')).toBe(false);
		expect(request).not.toHaveBeenCalled();
	});
});
