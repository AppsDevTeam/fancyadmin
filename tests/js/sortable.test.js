// Řazení tažením za úchyt (assets/js/sortable.js) - náhrada jQuery UI sortable. Jsdom nemá rozvržení, takže
// polohu položek (getBoundingClientRect) a prvek pod ukazatelem (elementFromPoint) test nastavuje sám: položky
// leží pod sebou po 30 px v pořadí, v jakém byly před tažením, jako v prohlížeči.
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

let sortable;
let stop = null;

const ROW = 30;

beforeAll(async () => {
	({ sortable } = await import('../../assets/js/sortable.js'));
});

afterEach(() => {
	stop?.();
	stop = null;
	document.body.innerHTML = '';
	document.body.className = '';
	delete document.elementFromPoint;
});

function pointer(type, target, x, y, extra = {}) {
	const Constructor = window.PointerEvent ?? MouseEvent;
	const event = new Constructor(type, { bubbles: true, cancelable: true, clientX: x, clientY: y, button: 0, isPrimary: true, ...extra });
	if (event.isPrimary === undefined) {
		Object.defineProperty(event, 'isPrimary', { value: extra.isPrimary ?? true });
	}
	target.dispatchEvent(event);
	return event;
}

// Rozvržení: každé položce (a její části target) obdélník podle pořadí, elementFromPoint vrací položku na dané výšce
function layout(items, { left = 0, width = 300 } = {}) {
	items.forEach((item, index) => {
		const rect = { top: index * ROW, bottom: (index + 1) * ROW, height: ROW, left, right: left + width, width, x: left, y: index * ROW };
		item.getBoundingClientRect = () => rect;
		[...item.querySelectorAll('td, .datagrid-tree-item-content')].forEach((part) => {
			part.getBoundingClientRect = () => rect;
		});
	});
	document.elementFromPoint = (x, y) => {
		const hit = items.find((item) => {
			const rect = item.getBoundingClientRect();
			return y >= rect.top && y < rect.bottom && x >= rect.left && x < rect.right;
		});
		return hit?.querySelector('td, .datagrid-tree-item-content') ?? hit ?? null;
	};
}

function table() {
	document.body.innerHTML = `<table><tbody data-sortable>
		<tr data-id="1" class="row-a"><td class="col-sort"><span class="handle-sort">≡</span></td><td class="col-name">Jedna</td><td class="col-hidden d-none">x</td></tr>
		<tr data-id="2"><td class="col-sort"><span class="handle-sort">≡</span></td><td class="col-name">Dvě</td><td class="col-hidden d-none">x</td></tr>
		<tr data-id="3"><td class="col-sort"><span class="handle-sort">≡</span></td><td class="col-name" colspan="2">Tři</td></tr>
	</tbody></table>`;
	const rows = [...document.querySelectorAll('tr')];
	layout(rows);
	return rows;
}

const ids = () => [...document.querySelectorAll('tbody > tr')].map((row) => row.dataset.id);

function tableSortable(config = {}) {
	const calls = { start: vi.fn(), update: vi.fn(), end: vi.fn() };
	stop = sortable({
		handle: '.handle-sort',
		container: 'tbody[data-sortable]',
		items: 'tr',
		axis: 'y',
		onStart: calls.start,
		onUpdate: calls.update,
		onEnd: calls.end,
		...config,
	});
	return calls;
}

// Táhne za úchyt položky z výšky from na výšku to (v px), mezi tím projde i body cestou
function drag(item, from, to, { finish = true } = {}) {
	const handle = item.querySelector('.handle-sort');
	pointer('pointerdown', handle, 10, from);
	pointer('pointermove', document, 10, from + 5);
	pointer('pointermove', document, 10, to);
	if (finish) {
		pointer('pointerup', document, 10, to);
	}
}

describe('řazení řádků tabulky', () => {
	let rows;

	beforeEach(() => {
		rows = table();
	});

	it('řádek přetažený do spodní poloviny posledního řádku skončí za ním', () => {
		const calls = tableSortable();

		drag(rows[0], 15, 80);

		expect(ids()).toEqual(['2', '3', '1']);
		expect(calls.update).toHaveBeenCalledTimes(1);
		expect(calls.update).toHaveBeenCalledWith(rows[0], rows[0].parentElement);
		expect(calls.end).toHaveBeenCalledTimes(1);
	});

	it('řádek přetažený do horní poloviny prvního řádku skončí před ním', () => {
		const calls = tableSortable();

		drag(rows[2], 75, 5);

		expect(ids()).toEqual(['3', '1', '2']);
		expect(calls.update).toHaveBeenCalledTimes(1);
	});

	it('řádek puštěný na svém místě pořadí nemění a uložení se nevolá', () => {
		const calls = tableSortable();

		drag(rows[1], 45, 40);

		expect(ids()).toEqual(['1', '2', '3']);
		expect(calls.update).not.toHaveBeenCalled();
		expect(calls.end).toHaveBeenCalledTimes(1);
	});

	it('pohyb pod práh tažení je jen klik - žádný placeholder ani uložení', () => {
		const calls = tableSortable();
		const handle = rows[0].querySelector('.handle-sort');

		pointer('pointerdown', handle, 10, 15);
		pointer('pointermove', document, 11, 16);
		expect(document.querySelector('.sortable-placeholder')).toBeNull();
		pointer('pointerup', document, 11, 16);

		expect(calls.start).not.toHaveBeenCalled();
		expect(calls.update).not.toHaveBeenCalled();
		expect(calls.end).not.toHaveBeenCalled();
	});

	it('za řádek mimo úchyt se netáhne', () => {
		const calls = tableSortable();

		pointer('pointerdown', rows[0].querySelector('.col-name'), 10, 15);
		pointer('pointermove', document, 10, 80);
		pointer('pointerup', document, 10, 80);

		expect(ids()).toEqual(['1', '2', '3']);
		expect(calls.start).not.toHaveBeenCalled();
	});

	it('pravé tlačítko myši ani druhý prst tažení nezačnou', () => {
		const calls = tableSortable();
		const handle = rows[0].querySelector('.handle-sort');

		pointer('pointerdown', handle, 10, 15, { button: 2 });
		pointer('pointermove', document, 10, 80);
		pointer('pointerup', document, 10, 80);
		pointer('pointerdown', handle, 10, 15, { isPrimary: false });
		pointer('pointermove', document, 10, 80);
		pointer('pointerup', document, 10, 80);

		expect(ids()).toEqual(['1', '2', '3']);
		expect(calls.start).not.toHaveBeenCalled();
	});

	it('mimo kontejner řazení (tbody bez data-sortable) se netáhne', () => {
		rows[0].parentElement.removeAttribute('data-sortable');
		const calls = tableSortable();

		drag(rows[0], 15, 80);

		expect(ids()).toEqual(['1', '2', '3']);
		expect(calls.start).not.toHaveBeenCalled();
	});

	it('pointerdown na úchytu brání výběru textu', () => {
		tableSortable();

		const event = pointer('pointerdown', rows[0].querySelector('.handle-sort'), 10, 15);
		pointer('pointerup', document, 10, 15);

		expect(event.defaultPrevented).toBe(true);
	});

	it('během tažení je na místě řádku placeholder s buňkami se třídami buněk řádku', () => {
		tableSortable();

		drag(rows[0], 15, 20, { finish: false });

		const placeholder = document.querySelector('tr.sortable-placeholder');
		expect(placeholder).not.toBeNull();
		expect(placeholder.classList.contains('row-a')).toBe(true);
		expect([...placeholder.children].map((cell) => cell.className)).toEqual(['col-sort', 'col-name', 'col-hidden d-none']);
		expect(placeholder.style.height).toBe('30px');
		expect(placeholder.nextElementSibling).toBe(rows[0]);

		pointer('pointerup', document, 10, 20);
	});

	it('placeholder přebírá i colspan buňky', () => {
		tableSortable();

		drag(rows[2], 75, 80, { finish: false });

		const placeholder = document.querySelector('tr.sortable-placeholder');
		expect([...placeholder.children].map((cell) => cell.colSpan)).toEqual([1, 2]);

		pointer('pointerup', document, 10, 80);
	});

	it('tažený řádek visí nad stránkou s pevnou šířkou buněk a po puštění se všechno vrátí', () => {
		rows[0].children[1].style.width = '120px';
		const calls = tableSortable();

		drag(rows[0], 15, 50, { finish: false });

		expect(calls.start).toHaveBeenCalledWith(rows[0], rows[0].parentElement);
		expect(rows[0].classList.contains('sortable-helper')).toBe(true);
		expect(rows[0].style.position).toBe('fixed');
		expect(rows[0].style.pointerEvents).toBe('none');
		expect(rows[0].style.top).toBe('35px');
		expect(rows[0].style.left).toBe('0px');
		expect(rows[0].children[0].style.width).toBe('300px');
		expect(document.body.classList.contains('sortable-active')).toBe(true);

		pointer('pointerup', document, 10, 50);

		expect(rows[0].classList.contains('sortable-helper')).toBe(false);
		expect(rows[0].getAttribute('style') ?? '').toBe('');
		expect(rows[0].children[0].style.width).toBe('');
		expect(rows[0].children[1].style.width).toBe('120px');
		expect(document.body.classList.contains('sortable-active')).toBe(false);
		expect(document.querySelector('.sortable-placeholder')).toBeNull();
	});

	it('při tažení jen svisle se vodorovná poloha ukazatele neuplatní', () => {
		tableSortable();
		const handle = rows[0].querySelector('.handle-sort');

		pointer('pointerdown', handle, 10, 15);
		// daleko vpravo mimo tabulku - místo se hledá uvnitř tabulky
		pointer('pointermove', document, 900, 20);
		pointer('pointermove', document, 900, 80);

		expect(rows[0].style.left).toBe('0px');
		pointer('pointerup', document, 900, 80);
		expect(ids()).toEqual(['2', '3', '1']);
	});

	it('Esc tažení zruší, vrátí řádek na místo a nezavře panel kolem gridu', () => {
		const calls = tableSortable();

		drag(rows[0], 15, 80, { finish: false });
		const escape = new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true });
		const outer = vi.fn();
		document.addEventListener('keydown', outer);
		document.body.dispatchEvent(escape);
		document.removeEventListener('keydown', outer);

		expect(escape.defaultPrevented).toBe(true);
		expect(outer).not.toHaveBeenCalled();
		expect(ids()).toEqual(['1', '2', '3']);
		expect(calls.update).not.toHaveBeenCalled();
		expect(calls.end).toHaveBeenCalledTimes(1);
		expect(document.querySelector('.sortable-placeholder')).toBeNull();

		// po zrušení už pohyb ani puštění nic nedělají
		pointer('pointermove', document, 10, 80);
		pointer('pointerup', document, 10, 80);
		expect(ids()).toEqual(['1', '2', '3']);
		expect(calls.end).toHaveBeenCalledTimes(1);
	});

	it('Esc bez tažení nechá být', () => {
		tableSortable();

		const escape = new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true });
		document.body.dispatchEvent(escape);

		expect(escape.defaultPrevented).toBe(false);
	});

	it('pointercancel (např. systémové gesto) tažení zruší', () => {
		const calls = tableSortable();

		drag(rows[0], 15, 80, { finish: false });
		pointer('pointercancel', document, 10, 80);

		expect(ids()).toEqual(['1', '2', '3']);
		expect(calls.update).not.toHaveBeenCalled();
		expect(calls.end).toHaveBeenCalledTimes(1);
	});

	it('vypnuté řazení na úchyt nereaguje', () => {
		const calls = tableSortable();
		stop();
		stop = null;

		drag(rows[0], 15, 80);

		expect(ids()).toEqual(['1', '2', '3']);
		expect(calls.start).not.toHaveBeenCalled();
	});

	it('u kraje okna stránku posouvá', () => {
		tableSortable();
		const scroll = vi.spyOn(window, 'scrollBy').mockImplementation(() => {});

		drag(rows[1], 45, 5, { finish: false });
		expect(scroll).toHaveBeenLastCalledWith(0, -12);
		pointer('pointermove', document, 10, window.innerHeight - 5);
		expect(scroll).toHaveBeenLastCalledWith(0, 12);

		pointer('pointerup', document, 10, 5);
		scroll.mockRestore();
	});

	it('u kraje posouvatelného předka posouvá jeho, ne okno, i když ukazatel stojí', () => {
		// Administrace se neposouvá oknem, ale prvkem kolem obsahu (.container-main)
		const main = document.createElement('div');
		main.style.overflowY = 'auto';
		document.body.appendChild(main);
		main.appendChild(document.querySelector('table'));
		Object.defineProperty(main, 'scrollHeight', { value: 5000 });
		Object.defineProperty(main, 'clientHeight', { value: 400 });
		main.getBoundingClientRect = () => ({ top: 0, bottom: 400, height: 400, left: 0, right: 300, width: 300 });
		main.scrollTop = 1000;
		const windowScroll = vi.spyOn(window, 'scrollBy').mockImplementation(() => {});
		const frames = [];
		const raf = vi.spyOn(window, 'requestAnimationFrame').mockImplementation((cb) => frames.push(cb));
		tableSortable();

		drag(rows[1], 45, 20, { finish: false });
		expect(main.scrollTop).toBe(988);
		expect(windowScroll).not.toHaveBeenCalled();

		// Bez dalšího pohybu myši posouvá po snímcích dál
		const now = performance.now();
		frames.shift()(now);
		frames.shift()(now);
		expect(main.scrollTop).toBe(964);

		// Držení u kraje posun zrychluje
		frames.shift()(now + 5000);
		expect(main.scrollTop).toBe(964 - 96);

		// Mimo kraj se zastaví
		pointer('pointermove', document, 10, 300);
		const scrolled = main.scrollTop;
		frames.shift()(now);
		expect(main.scrollTop).toBe(scrolled);
		expect(frames).toHaveLength(0);

		pointer('pointerup', document, 10, 300);
		windowScroll.mockRestore();
		raf.mockRestore();
	});
});

describe('řazení položek stromu', () => {
	let items;

	beforeEach(() => {
		document.body.innerHTML = `<div class="datagrid">
			<div class="datagrid-tree-item-children" data-sortable-url="/sort">
				<div class="datagrid-tree-item" data-id="1">
					<div class="datagrid-tree-item-content"><span class="handle-sort">≡</span> Jedna</div>
					<div class="datagrid-tree-item-children" data-sortable-url="/sort">
						<div class="datagrid-tree-item" data-id="11">
							<div class="datagrid-tree-item-content"><span class="handle-sort">≡</span> Jedna.jedna</div>
							<div class="datagrid-tree-item-children" data-sortable-url="/sort"></div>
						</div>
					</div>
				</div>
				<div class="datagrid-tree-item" data-id="2">
					<div class="datagrid-tree-item-content"><span class="handle-sort">≡</span> Dvě</div>
					<div class="datagrid-tree-item-children" data-sortable-url="/sort"></div>
				</div>
			</div>
		</div>
		<div class="datagrid">
			<div class="datagrid-tree-item-children" data-sortable-url="/other">
				<div class="datagrid-tree-item" data-id="9">
					<div class="datagrid-tree-item-content"><span class="handle-sort">≡</span> Jiný grid</div>
				</div>
			</div>
		</div>`;
		const byId = (id) => document.querySelector(`[data-id="${id}"]`);
		items = { 1: byId(1), 11: byId(11), 2: byId(2), 9: byId(9) };
		// pořadí na stránce: 1, 11 (dítě 1), 2, 9 (jiný grid)
		layout([items[1], items[11], items[2], items[9]]);
	});

	function treeSortable() {
		const update = vi.fn();
		stop = sortable({
			handle: '.handle-sort',
			container: '.datagrid-tree-item-children[data-sortable-url]',
			items: '.datagrid-tree-item',
			target: '.datagrid-tree-item-content',
			accepts: (container, from) => container.closest('.datagrid') === from.closest('.datagrid'),
			onUpdate: update,
		});
		return update;
	}

	it('položku jde přesunout do jiné úrovně téhož gridu', () => {
		const update = treeSortable();

		drag(items[2], 75, 50);

		expect(items[2].parentElement).toBe(items[1].querySelector('.datagrid-tree-item-children'));
		expect(items[2].previousElementSibling).toBe(items[11]);
		expect(update).toHaveBeenCalledWith(items[2], items[1].parentElement);
	});

	it('do jiného gridu položka nejde', () => {
		const update = treeSortable();

		drag(items[2], 75, 100);

		expect(items[2].parentElement).toBe(items[1].parentElement);
		expect(update).not.toHaveBeenCalled();
	});

	it('úchyt vnořené položky táhne jen ji, ne rodiče', () => {
		const update = treeSortable();

		drag(items[11], 45, 80);

		expect(items[11].parentElement).toBe(items[2].parentElement);
		expect(items[2].nextElementSibling).toBe(items[11]);
		expect(items[1].parentElement).toBe(items[2].parentElement);
		expect(update).toHaveBeenCalledWith(items[11], items[1].querySelector('.datagrid-tree-item-children'));
	});

	it('rodič se nedá pustit do vlastních dětí', () => {
		const update = treeSortable();

		drag(items[1], 15, 50);

		expect(items[1].parentElement).toBe(items[2].parentElement);
		expect(items[1].contains(items[1].parentElement)).toBe(false);
		expect(update).not.toHaveBeenCalled();
	});

	it('položku jde pustit do prázdného kontejneru dětí', () => {
		const update = treeSortable();
		const empty = items[2].querySelector('.datagrid-tree-item-children');
		const hit = document.elementFromPoint;
		document.elementFromPoint = (x, y) => (y >= 200 ? empty : hit(x, y));

		drag(items[11], 45, 210);

		expect(items[11].parentElement).toBe(empty);
		expect(update).toHaveBeenCalledTimes(1);
	});

	it('placeholder položky stromu je div se třídami položky', () => {
		treeSortable();

		drag(items[2], 75, 80, { finish: false });

		const placeholder = document.querySelector('.sortable-placeholder');
		expect(placeholder.tagName).toBe('DIV');
		expect(placeholder.classList.contains('datagrid-tree-item')).toBe(true);
		expect(placeholder.children.length).toBe(0);

		pointer('pointerup', document, 10, 80);
	});
});
