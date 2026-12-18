import naja from 'naja';
import { onBeforeSnippetUpdate, onContentLoaded } from './naja';
import { fitPopover, isAimingAt } from './popoverPosition';
import { delegate, onDomReady } from './dom';
// Boční menu (wide layout) - toggle sbaleno/rozbaleno, toggleable skupiny, otevírání has-submenu itemů.
// Stav se persistuje v localStorage. V sbaleném režimu otevírá popovery skupin a položek s podmenu JS
// (třída menu-popover-open) a polohuje je přes CSS proměnnou --group-top / --item-top.

const STORAGE_KEY = 'fancyadmin-side-menu';

function readState() {
	try {
		return JSON.parse(localStorage.getItem(STORAGE_KEY)) || {};
	} catch (e) {
		return {};
	}
}

function writeState(state) {
	try {
		localStorage.setItem(STORAGE_KEY, JSON.stringify(state));
	} catch (e) {}
}

// Klíče skupin ukládalo jQuery .data(), které z číselného data-heading udělalo číslo - starý stav v localStorage
// je proto potřeba porovnávat jako text
function headingIndex(headings, key) {
	return headings.findIndex(heading => String(heading) === key);
}

function submenuLabel(item) {
	return [...item.querySelectorAll('.title')].map(title => title.textContent).join('').trim();
}

function applyState() {
	const state = readState();
	// default = zabalené menu, aby uživatel viděl přehled skupin s ikonami; rozbalí si přes toggle
	const collapsed = state.collapsed !== false;
	const wasCollapsed = document.body.classList.contains('menu-collapsed');
	document.body.classList.toggle('menu-collapsed', collapsed);
	// Chrome bug: po toggle body třídy sidebar width ani descendant styly (item
	// layout, group heading, submenu popovery) se nezinvalidují - uživatel musí
	// F5. Fix má dvě části:
	//   1) inline width na sidebar - odkazem na --side-panel-width, ne natvrdo v px,
	//      jinak by se v JS duplikovala šířka ze SCSS (ve sbaleném režimu se počítá
	//      z velikosti čtvercové položky) a po toggle by sidebar držel starou hodnotu
	//   2) detach + immediate reattach sidebar elementu ve stejném JS turnu -
	//      vynutí full style recalc descendantů bez viditelného flashe (browser
	//      nemaluje mid-turn). Bez detach zůstane item layout ve staré verzi.
	// Skip pokud se state nezměnil (initial page load kdy preload script v
	// layout.latte už přidal menu-collapsed na body) - jinak by detach způsobil
	// jednoframový flash sidebar zmizení.
	const sidebar = document.querySelector('.side-panel-wide');
	if (sidebar && wasCollapsed !== collapsed) {
		sidebar.style.width = 'var(--side-panel-width)';
		if (sidebar.parentElement) {
			const parent = sidebar.parentElement;
			const next = sidebar.nextSibling;
			parent.removeChild(sidebar);
			parent.insertBefore(sidebar, next);
		}
	}

	// toggleable skupiny - sbalitelnost v rozbaleném menu
	const collapsedHeadings = state.collapsedHeadings || [];
	document.querySelectorAll('.side-panel-wide .group.toggleable').forEach((group) => {
		group.classList.toggle('collapsed', headingIndex(collapsedHeadings, group.dataset.heading) !== -1);
	});

	// Rozbalené submenu (level 3 inline v rozbaleném režimu).
	// Default: aktivní item (má-li child current URL) je otevřený. Uživatel může kliknutím
	// zavřít (uloží se do closedSubmenus). Explicitní open má přednost nad active-default.
	const openSubmenus = state.openSubmenus || [];
	const closedSubmenus = state.closedSubmenus || [];
	document.querySelectorAll('.side-panel-wide .item.has-submenu').forEach((item) => {
		const label = submenuLabel(item);
		const isActive = item.classList.contains('active');
		let isOpen;
		if (openSubmenus.includes(label)) {
			isOpen = true;
		} else if (closedSubmenus.includes(label)) {
			isOpen = false;
		} else {
			isOpen = isActive;
		}
		item.classList.toggle('open', isOpen);
	});

	// Kulaté tlačítko na hraně menu (sideMenuToggle: edge) - popisek podle toho, co klik udělá
	document.querySelectorAll('.side-panel-toggle--edge').forEach((button) => {
		const label = collapsed ? button.dataset.labelExpand : button.dataset.labelCollapse;
		button.setAttribute('aria-label', label);
		button.setAttribute('title', label);
	});
}

// Délka z CSS proměnné (např. `0.3s`, `180ms`) v ms; prázdná nebo neplatná = 0
function cssDurationMs(element, name) {
	const value = getComputedStyle(element).getPropertyValue(name).trim();
	const number = parseFloat(value);
	if (!Number.isFinite(number)) {
		return 0;
	}

	return value.endsWith('ms') ? number : number * 1000;
}

let toggleTimers = [];

function setCollapsed(collapsed) {
	const state = readState();
	state.collapsed = collapsed;
	writeState(state);
	applyState();
}

// Sbalení / rozbalení celého menu ve fázích (CSS v _sidepanel.scss, „Animace sbalení / rozbalení“):
// před sbalením zmizí nadpisy skupin (--menu-wide-toggle-fade-out-duration), pak se přepne režim
// a panel mění šířku, nový obsah najede (--menu-wide-toggle-content-in-*). S nulovými délkami
// (výchozí) se režim přepne hned jako dřív.
delegate('click', '.side-panel-toggle', function () {
	const sidebar = document.querySelector('.side-panel-wide');
	// Přepnutí šířky menu mění layout skupin a podmenu - nemá se animovat
	document.querySelectorAll('.side-panel-wide').forEach(panel => panel.classList.remove('menu-animate'));
	const collapse = !document.body.classList.contains('menu-collapsed');

	if (!sidebar || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
		setCollapsed(collapse);
		return;
	}

	// Klik během rozběhnuté animace ji ukončí a přepne hned
	toggleTimers.forEach(clearTimeout);
	toggleTimers = [];
	sidebar.classList.remove('menu-toggle-out', 'menu-toggle-in');

	// Fáze před sbalením jen když jsou nadpisy skupin, jinak by se čekalo naprázdno
	const fadeOut = collapse && sidebar.querySelector('.group-heading')
		? cssDurationMs(sidebar, '--menu-wide-toggle-fade-out-duration')
		: 0;

	const switchMode = () => {
		sidebar.classList.remove('menu-toggle-out');
		const header = sidebar.querySelector('.side-panel-header');
		const from = { width: sidebar.offsetWidth, header: header?.offsetHeight };
		setCollapsed(collapse);
		// applyState() panel přepojí do DOM (viz tam), proto znovu
		const current = document.querySelector('.side-panel-wide');
		const currentHeader = current.querySelector('.side-panel-header');
		const widthDuration = cssDurationMs(current, '--menu-wide-toggle-duration');
		// Přepojený element CSS přechod nespustí (nemá předchozí styl) - šířku panelu a výšku pásu s logem
		// (tlačítko na hraně jede s ním) proto rozjede Web Animations API z rozměrů před přepnutím
		if (widthDuration > 0) {
			const timing = {
				duration: widthDuration,
				easing: getComputedStyle(current).getPropertyValue('--menu-wide-toggle-easing').trim() || 'ease',
			};
			current.animate([{ width: from.width + 'px' }, { width: current.offsetWidth + 'px' }], timing);
			if (currentHeader && from.header) {
				currentHeader.animate([{ height: from.header + 'px' }, { height: currentHeader.offsetHeight + 'px' }], timing);
			}
		}
		const contentIn = cssDurationMs(current, '--menu-wide-toggle-content-in-duration');
		if (contentIn > 0) {
			current.classList.add('menu-toggle-in');
		}
		const duration = Math.max(
			widthDuration,
			contentIn > 0 ? contentIn + cssDurationMs(current, '--menu-wide-toggle-content-in-delay') : 0,
		);
		toggleTimers.push(setTimeout(() => {
			current.classList.remove('menu-toggling', 'menu-toggle-in');
		}, duration + 50));
	};

	sidebar.classList.add('menu-toggling');
	if (fadeOut > 0) {
		// Výchozí stav přechodu (max-height nadpisu) se musí vykreslit dřív než cílový
		void sidebar.offsetHeight;
		sidebar.classList.add('menu-toggle-out');
		toggleTimers.push(setTimeout(switchMode, fadeOut));
	} else {
		switchMode();
	}
});

// Animace rozbalování jen po kliku uživatele, ne při načtení stránky (viz _sidepanel.scss)
function enableMenuAnimation() {
	document.querySelectorAll('.side-panel-wide').forEach(panel => panel.classList.add('menu-animate'));
}

// Rozbalené podmenu u spodního okraje (malý notebook) se doroluje do pohledu, nadpis ale nahoru neodjede.
// Výška je známá až po animaci rozbalení, proto až po transitionend (s pojistkou, kdyby neproběhla).
function revealInMenu(el) {
	const menuBody = el.closest('.menu-body');
	if (!menuBody) return;
	let timer = null;
	const reveal = (e) => {
		if (e && e.target !== el) return;
		el.removeEventListener('transitionend', reveal);
		clearTimeout(timer);
		const box = el.getBoundingClientRect();
		const view = menuBody.getBoundingClientRect();
		const by = Math.min(box.bottom - view.bottom, box.top - view.top);
		if (by > 0) menuBody.scrollBy({ top: by, behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
	};
	el.addEventListener('transitionend', reveal);
	timer = setTimeout(reveal, 300);
}

delegate('click', '.side-panel-wide .group.toggleable .group-heading', function (e, heading) {
	enableMenuAnimation();
	const key = heading.closest('.group').dataset.heading;
	const state = readState();
	const collapsed = state.collapsedHeadings || [];
	const idx = headingIndex(collapsed, key);
	if (idx === -1) {
		collapsed.push(key);
	} else {
		collapsed.splice(idx, 1);
	}
	state.collapsedHeadings = collapsed;
	writeState(state);
	applyState();
	if (idx !== -1 && !document.body.classList.contains('menu-collapsed')) {
		revealInMenu(heading.closest('.group'));
	}
});

// Klik na header má-submenu itemu = toggle open/closed. Persistuje se do dvou seznamů
// (openSubmenus / closedSubmenus), aby šlo přepsat active-default z applyState.
delegate('click', '.side-panel-wide .item.has-submenu > .item-header', function (e, header) {
	if (document.body.classList.contains('menu-collapsed')) {
		return;
	}
	e.preventDefault();
	e.stopPropagation();
	enableMenuAnimation();
	const item = header.closest('.item.has-submenu');
	const label = submenuLabel(item);
	const isCurrentlyOpen = item.classList.contains('open');

	const state = readState();
	state.openSubmenus = (state.openSubmenus || []).filter(l => l !== label);
	state.closedSubmenus = (state.closedSubmenus || []).filter(l => l !== label);
	if (isCurrentlyOpen) {
		state.closedSubmenus.push(label);
	} else {
		state.openSubmenus.push(label);
	}
	writeState(state);
	applyState();
	if (!isCurrentlyOpen) {
		revealInMenu(item);
	}
});

// Popover sbaleného menu otevírá JS, ne :hover: myš jedoucí šikmo do otevřeného popoveru přejede
// cestou jiné položky a ty ho nesmí přepnout (princip menu-aim od Amazonu, ale k opravdové poloze popoveru).
const POPOVER_OPEN_CLASS = 'menu-popover-open';
const POPOVER_OWNERS = '.side-panel-wide .menu-body > .item.has-submenu, .side-panel-wide .group';
// Jak dlouho smí myš stát nad jinou položkou, než se popover přepne
const AIM_DELAY_MS = 300;
const LEAVE_DELAY_MS = 400;
const TRACKED_POSITIONS = 3;

let openOwner = null;
let hoveredOwner = null;
let aimTimer = null;
let leaveTimer = null;
const mousePositions = [];

function popoverOf(owner) {
	return owner.querySelector(owner.classList.contains('group') ? ':scope > .group-items' : ':scope > .submenu');
}

// Výšku popoveru jde změřit až otevřený; kotva podle okna, ne offsetTop - menu při nižším okně roluje
function positionPopover(owner) {
	const popover = popoverOf(owner);
	if (!popover) {
		return;
	}

	const { top, scrollable } = fitPopover(owner.getBoundingClientRect().top, popover.scrollHeight, window.innerHeight);
	owner.style.setProperty(owner.classList.contains('group') ? '--group-top' : '--item-top', top + 'px');
	popover.classList.toggle('popover-scrollable', scrollable);
}

function openPopover(owner) {
	clearTimeout(aimTimer);
	aimTimer = null;
	document.querySelectorAll('.' + POPOVER_OPEN_CLASS).forEach(element => {
		if (element !== owner) {
			element.classList.remove(POPOVER_OPEN_CLASS);
		}
	});
	openOwner = owner;

	if (owner && !owner.classList.contains(POPOVER_OPEN_CLASS)) {
		owner.classList.add(POPOVER_OPEN_CLASS);
		positionPopover(owner);
	}
}

function isAimingAtOpenPopover(position) {
	if (!openOwner?.isConnected || !mousePositions.length) {
		return false;
	}

	const popover = popoverOf(openOwner);

	return !!popover && isAimingAt(mousePositions[0], position, popover.getBoundingClientRect());
}

function restartAimTimer() {
	clearTimeout(aimTimer);
	aimTimer = setTimeout(() => openPopover(hoveredOwner), AIM_DELAY_MS);
}

document.addEventListener('mouseover', function (event) {
	if (!event.target.closest('.side-panel-wide') || !document.body.classList.contains('menu-collapsed')) {
		return;
	}

	clearTimeout(leaveTimer);
	// Mimo položky (prázdné místo pod nimi, patička) = null, popover se zavře
	hoveredOwner = event.target.closest(POPOVER_OWNERS);

	if (hoveredOwner !== openOwner && isAimingAtOpenPopover({ x: event.clientX, y: event.clientY })) {
		restartAimTimer();
	} else {
		openPopover(hoveredOwner);
	}
});

document.addEventListener('mousemove', function (event) {
	const position = { x: event.clientX, y: event.clientY };

	if (aimTimer !== null) {
		if (isAimingAtOpenPopover(position)) {
			restartAimTimer();
		} else {
			openPopover(hoveredOwner);
		}
	}

	mousePositions.push(position);
	if (mousePositions.length > TRACKED_POSITIONS) {
		mousePositions.shift();
	}
});

document.addEventListener('mouseout', function (event) {
	if (event.target.closest('.side-panel-wide') && !event.relatedTarget?.closest?.('.side-panel-wide')) {
		clearTimeout(aimTimer);
		aimTimer = null;
		clearTimeout(leaveTimer);
		leaveTimer = setTimeout(() => openPopover(null), LEAVE_DELAY_MS);
	}
});

// Zavírací podsekce (NavbarSubmenu::setCollapsibleHeadings()): přepne se hned ve všech kopiích menu
// (boční, mobilní, rychlá lišta), stav jde signálem do session, aby ji server vykreslil stejně.
delegate('click', '[data-submenu-section-toggle]', function (e, clicked) {
	e.preventDefault();
	e.stopPropagation();
	const collapse = clicked.getAttribute('aria-expanded') === 'true';
	document.querySelectorAll('[data-submenu-section-toggle]').forEach((toggle) => {
		if (toggle.dataset.submenuSectionUrl !== clicked.dataset.submenuSectionUrl) {
			return;
		}
		toggle.setAttribute('aria-expanded', collapse ? 'false' : 'true');
		toggle.parentElement.querySelectorAll(`[data-submenu-section="${toggle.dataset.submenuSectionToggle}"]`).forEach((item) => {
			item.hidden = collapse;
		});
	});
	if (openOwner?.isConnected) {
		positionPopover(openOwner);
	}

	const url = new URL(clicked.dataset.submenuSectionUrl, window.location.href);
	url.searchParams.set('collapsed', collapse ? '1' : '0');
	fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } });
});

onDomReady(applyState);

window.addEventListener('resize', function () {
	if (openOwner?.isConnected) {
		positionPopover(openOwner);
	}
});

onContentLoaded(function () {
	applyState();
});

// Menu je ve snippetu body, takže ho každý ajaxový přechod vymění za nový element a odscrollované
// menu by skočilo nahoru. Zvýraznění položek ale musí dál počítat server, proto se menu překresluje
// a jen se mu vrátí scroll.
let menuScrollTop = null;

onBeforeSnippetUpdate(function (snippet) {
	const menuBody = snippet.querySelector(':scope .side-panel-wide .menu-body');
	if (menuBody) {
		menuScrollTop = menuBody.scrollTop;
	}
});

naja.snippetHandler.addEventListener('afterUpdate', function (e) {
	const menuBody = e.detail.snippet.querySelector(':scope .side-panel-wide .menu-body');
	if (menuBody && menuScrollTop !== null) {
		menuBody.scrollTop = menuScrollTop;
		menuScrollTop = null;
	}
});
