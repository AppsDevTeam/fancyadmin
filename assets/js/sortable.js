// Řazení tažením za úchyt (řádky gridu, položky stromu) bez jQuery UI.
//
// Delegované na document: položky ani kontejnery se neinicializují, takže řazení funguje
// i v obsahu, který přišel AJAXem (překreslený grid, načtené děti ve stromu).
//
// Tažená položka zůstává tou samou položkou (pozicí fixed nad stránkou), na jejím místě je
// placeholder - stejný tag i třídy jako položka a navíc sortable-placeholder. U řádku tabulky
// má placeholder buňky se třídami buněk řádku, aby se skrytý sloupec (d-none) neukázal
// a tabulka neposkočila. Buňky tažené položky mají po dobu tažení pevnou šířku.

const THRESHOLD = 4;
const SCROLL_EDGE = 40;
const SCROLL_STEP = 12;
// Držení u kraje posun zrychluje až na tolik násobků za tolik ms (dlouhé formuláře s vysokými řádky)
const SCROLL_MAX_SPEEDUP = 8;
const SCROLL_SPEEDUP_MS = 2000;

const HELPER_PROPS = ['position', 'top', 'left', 'width', 'height', 'z-index', 'pointer-events', 'box-sizing'];

/**
 * Zapne řazení tažením pro všechny kontejnery odpovídající selektoru.
 *
 * @param {object} config
 * @param {string} config.handle selektor úchytu, za který se položka táhne
 * @param {string} config.container selektor kontejneru, ve kterém se řadí (rodič položek)
 * @param {string} config.items selektor položek (přímí potomci kontejneru)
 * @param {string} [config.target] selektor části položky, podle jejíž poloviny se rozhoduje před/za (jinak celá položka)
 * @param {'y'} [config.axis] táhnout jen svisle
 * @param {(container: HTMLElement, from: HTMLElement) => boolean} [config.accepts] smí položka z kontejneru from do container (výchozí jen ten samý)
 * @param {(item: HTMLElement, from: HTMLElement) => void} [config.onStart]
 * @param {(item: HTMLElement, from: HTMLElement) => void} [config.onUpdate] položka změnila místo
 * @param {(item: HTMLElement, from: HTMLElement) => void} [config.onEnd] konec tažení (i bez změny a po zrušení)
 * @returns {() => void} vypne řazení
 */
export function sortable(config) {
	const accepts = config.accepts ?? ((container, from) => container === from);

	const onPointerDown = (event) => {
		if (event.button !== 0 || !event.isPrimary) {
			return;
		}
		const handle = event.target.closest?.(config.handle);
		const item = handle?.closest(config.items);
		const from = item?.parentElement;
		if (!item || !from?.matches(config.container)) {
			return;
		}
		// Úchyt vnořené položky patří jen jí, ne položce nad ní
		if (handle.closest(config.items) !== item) {
			return;
		}

		event.preventDefault();
		startTracking(item, from, event);
	};

	const startTracking = (item, from, downEvent) => {
		const original = { parent: from, next: item.nextSibling };
		let placeholder = null;
		let offset = null;
		let lockedCells = [];
		// Posouvá se nejbližší posouvatelný předek kontejneru (administrace posouvá .container-main, ne okno)
		let scroller = null;
		let pointerAt = null;
		let scrollFrame = null;

		const begin = () => {
			const rect = item.getBoundingClientRect();
			offset = { x: downEvent.clientX - rect.left, y: downEvent.clientY - rect.top, left: rect.left };

			placeholder = createPlaceholder(item, rect);
			lockedCells = lockCellWidths(item);
			item.before(placeholder);

			item.classList.add('sortable-helper');
			Object.assign(item.style, {
				position: 'fixed',
				top: `${rect.top}px`,
				left: `${rect.left}px`,
				width: `${rect.width}px`,
				height: `${rect.height}px`,
				zIndex: '1080',
				pointerEvents: 'none',
				boxSizing: 'border-box',
			});
			document.body.classList.add('sortable-active');
			scroller = scrollParent(from);

			config.onStart?.(item, from);
		};

		const move = (event) => {
			const top = event.clientY - offset.y;
			const left = config.axis === 'y' ? offset.left : event.clientX - offset.x;
			item.style.top = `${top}px`;
			item.style.left = `${left}px`;

			const x = config.axis === 'y' ? horizontalProbe(placeholder) : event.clientX;
			placePlaceholder(x, event.clientY);
			pointerAt = { x, y: event.clientY };
			if (autoScroll(scroller, event.clientY)) {
				keepScrolling();
			}
		};

		// Ukazatel stojící u kraje posouvá dál: bez pohybu myši nepřijde pointermove a dlouhý seznam
		// by šel projít jen popojížděním. Po posunu se pod ukazatelem objeví jiná položka.
		const keepScrolling = () => {
			if (scrollFrame !== null) {
				return;
			}
			const started = performance.now();
			const frame = (now) => {
				const speedup = 1 + (SCROLL_MAX_SPEEDUP - 1) * Math.min(Math.max(now - started, 0) / SCROLL_SPEEDUP_MS, 1);
				if (placeholder && autoScroll(scroller, pointerAt.y, Math.round(SCROLL_STEP * speedup))) {
					placePlaceholder(pointerAt.x, pointerAt.y);
					scrollFrame = requestAnimationFrame(frame);
				} else {
					scrollFrame = null;
				}
			};
			scrollFrame = requestAnimationFrame(frame);
		};

		const placePlaceholder = (x, y) => {
			const hit = document.elementFromPoint(x, y);
			if (!hit || hit === placeholder || placeholder.contains(hit)) {
				return;
			}

			// Prázdný kontejner (bez položek, např. děti položky stromu) - leží uvnitř položky, proto má přednost před ní
			const container = hit.closest(config.container);
			if (container && !item.contains(container) && accepts(container, from) && !hasItems(container)) {
				if (placeholder.parentElement !== container) {
					container.appendChild(placeholder);
				}
				return;
			}

			const over = hit.closest(config.items);
			if (over && over !== item && !item.contains(over) && over.parentElement?.matches(config.container) && accepts(over.parentElement, from)) {
				const reference = (config.target && over.querySelector(`:scope > ${config.target}`)) || over;
				const rect = reference.getBoundingClientRect();
				if (y < rect.top + rect.height / 2) {
					if (over.previousElementSibling !== placeholder) {
						over.before(placeholder);
					}
				} else if (over.nextElementSibling !== placeholder) {
					over.after(placeholder);
				}
			}
		};

		const hasItems = (container) => [...container.children].some((child) => child !== placeholder && child !== item && child.matches(config.items));

		const finish = (cancelled) => {
			document.removeEventListener('pointermove', onMove);
			document.removeEventListener('pointerup', onUp);
			document.removeEventListener('pointercancel', onCancel);
			document.removeEventListener('keydown', onKeyDown, true);
			if (scrollFrame !== null) {
				cancelAnimationFrame(scrollFrame);
				scrollFrame = null;
			}

			if (!placeholder) {
				return;
			}

			if (cancelled) {
				original.parent.insertBefore(item, original.next);
				placeholder.remove();
			} else {
				placeholder.replaceWith(item);
			}

			HELPER_PROPS.forEach((prop) => item.style.removeProperty(prop));
			item.classList.remove('sortable-helper');
			lockedCells.forEach(([cell, width]) => { cell.style.width = width; });
			document.body.classList.remove('sortable-active');

			const moved = item.parentElement !== original.parent || item.nextSibling !== original.next;
			if (!cancelled && moved) {
				config.onUpdate?.(item, from);
			}
			config.onEnd?.(item, from);
		};

		const onMove = (event) => {
			if (!placeholder) {
				if (Math.hypot(event.clientX - downEvent.clientX, event.clientY - downEvent.clientY) < THRESHOLD) {
					return;
				}
				begin();
			}
			event.preventDefault();
			move(event);
		};
		const onUp = () => finish(false);
		const onCancel = () => finish(true);
		// Esc tažení zruší a nesmí zavřít panel ani modal, ve kterém grid je (formFocus.js)
		const onKeyDown = (event) => {
			if (event.key === 'Escape' && placeholder) {
				event.preventDefault();
				event.stopPropagation();
				finish(true);
			}
		};

		document.addEventListener('pointermove', onMove);
		document.addEventListener('pointerup', onUp);
		document.addEventListener('pointercancel', onCancel);
		document.addEventListener('keydown', onKeyDown, true);
	};

	document.addEventListener('pointerdown', onPointerDown);

	return () => document.removeEventListener('pointerdown', onPointerDown);
}

/**
 * @param {HTMLElement} item
 * @param {DOMRect} rect
 * @returns {HTMLElement}
 */
function createPlaceholder(item, rect) {
	const placeholder = document.createElement(item.tagName);
	placeholder.className = item.className;
	placeholder.classList.add('sortable-placeholder');
	placeholder.style.height = `${rect.height}px`;

	if (item.tagName === 'TR') {
		[...item.children].forEach((cell) => {
			const copy = document.createElement(cell.tagName);
			copy.className = cell.className;
			if (cell.colSpan > 1) {
				copy.colSpan = cell.colSpan;
			}
			placeholder.appendChild(copy);
		});
	}

	return placeholder;
}

/**
 * Řádek vytržený z tabulky by buňky srazil na šířku obsahu - po dobu tažení drží šířku z tabulky.
 *
 * @param {HTMLElement} item
 * @returns {Array<[HTMLElement, string]>} buňky s původní inline šířkou
 */
function lockCellWidths(item) {
	if (item.tagName !== 'TR') {
		return [];
	}

	return [...item.children].map((cell) => {
		const previous = cell.style.width;
		cell.style.width = `${cell.getBoundingClientRect().width}px`;
		return [cell, previous];
	});
}

/**
 * Při tažení jen svisle se místo hledá uprostřed kontejneru, ať je ukazatel vodorovně kdekoli.
 *
 * @param {HTMLElement} placeholder
 * @returns {number}
 */
function horizontalProbe(placeholder) {
	const rect = placeholder.parentElement.getBoundingClientRect();
	return Math.max(rect.left, 0) + Math.min(rect.width / 2, 40);
}

/**
 * Nejbližší svisle posouvatelný předek, null = posouvá se okno.
 *
 * @param {HTMLElement} element
 * @returns {HTMLElement|null}
 */
function scrollParent(element) {
	for (let el = element; el && el !== document.body && el !== document.documentElement; el = el.parentElement) {
		if (/(auto|scroll|overlay)/.test(getComputedStyle(el).overflowY) && el.scrollHeight > el.clientHeight) {
			return el;
		}
	}
	return null;
}

/**
 * Ukazatel u horního nebo dolního kraje viditelné části posouvaného prvku (okna) ho posune.
 *
 * @param {HTMLElement|null} scroller
 * @param {number} y
 * @param {number} [step] o kolik px
 * @returns {boolean} posunulo se
 */
function autoScroll(scroller, y, step = SCROLL_STEP) {
	let top = 0;
	let bottom = window.innerHeight;
	if (scroller) {
		const rect = scroller.getBoundingClientRect();
		top = Math.max(rect.top, 0);
		bottom = Math.min(rect.bottom, window.innerHeight);
	}

	const delta = y < top + SCROLL_EDGE ? -step : (y > bottom - SCROLL_EDGE ? step : 0);
	if (!delta) {
		return false;
	}

	if (!scroller) {
		const before = window.scrollY;
		window.scrollBy(0, delta);
		return window.scrollY !== before;
	}

	const before = scroller.scrollTop;
	scroller.scrollTop += delta;
	return scroller.scrollTop !== before;
}

export default sortable;
