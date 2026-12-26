import naja from 'naja';
import { interceptServerFlashes, showServerFlash, splitMessage } from './flashes';
import { onBeforeSnippetUpdate } from './naja';
import { focusFirstField, keepTabInside, leaveFieldOnEscape } from './formFocus';
import { showConfirm } from './dialog';
import { delegate, onDomReady } from './dom';

onDomReady(() => {
	const panels = {
		'snippet--sidePanel': { isDirty: false },
		'snippet--sidePanelStacked': { isDirty: false },
	};

	let stackedTarget = null;

	const hasContent = (container) => !!container && !!container.querySelector('[id^="snippet--sidePanel"] :is(form, .side-panel-body, .side-panel-loading)');

	function getPanelId(el) {
		const snippet = el.closest('.side-panel-template-container')?.querySelector('[id^="snippet--sidePanel"]');
		return snippet ? snippet.id : null;
	}

	function closeSidePanel(panelId) {
		document.getElementById(panelId)?.replaceChildren();
		panels[panelId].isDirty = false;
		if (panelId === 'snippet--sidePanelStacked') {
			stackedTarget = null;
		}
	}

	function tryClose(panelId) {
		if (!panelId || !panels[panelId]) return;
		if (!panels[panelId].isDirty) {
			closeSidePanel(panelId);
			return;
		}

		// Primarni je zustat v uprave - zahozeni rozdelane prace je ta mene obvykla volba.
		const config = document.querySelector('#' + panelId + ' .side-panel-config')?.dataset || {};
		showConfirm({
			title: config.closeConfirm || 'Close without saving?',
			text: config.closeConfirmText || null,
			confirm: config.closeConfirmDiscard || null,
			cancel: config.closeConfirmContinue || null,
			primary: 'cancel',
			onConfirm: () => closeSidePanel(panelId),
		});
	}

	// Formulář, který požadavek odeslal (options.element je formulář nebo jeho tlačítko, naja.js)
	function getForm(options) {
		const el = options.element;
		return el instanceof HTMLFormElement ? el : (el && el.form) || null;
	}

	function getFormPanelId(options) {
		const form = getForm(options);
		if (!form) {
			return null;
		}
		for (const panelId in panels) {
			if (form.closest('#' + panelId)) {
				return panelId;
			}
		}
		return null;
	}

	function fillStackedTarget(result) {
		if (!result || !stackedTarget) return;

		if (stackedTarget instanceof HTMLSelectElement) {
			const value = String(result.value);
			let option = [...stackedTarget.options].find((el) => el.value === value);
			if (!option) {
				option = new Option(result.label, value);
				stackedTarget.append(option);
			}
			if (stackedTarget.multiple) {
				option.selected = true;
			} else {
				stackedTarget.value = value;
			}
		} else {
			stackedTarget.value = result.value ?? '';
		}
		stackedTarget.dispatchEvent(new Event('change', { bubbles: true }));
	}

	// Reset dirty řešíme už v "before" fázi odeslání formuláře z panelu.
	// Důvod: po úspěchu může jiný posluchač (SubmitForm) ve své "success"
	// fázi panel rovnou zavřít (např. po stažení souboru), a to dřív, než by
	// se sem stihl dostat "success" – reset by tak přišel pozdě a vyskočil by
	// potvrzovací dialog "Opravdu zavřít bez uložení?".
	naja.addEventListener('before', function (e) {
		const { options } = e.detail;
		// Optimisticky bereme odeslání panel formuláře jako "uloženo".
		const panelId = getFormPanelId(options);
		if (panelId) {
			panels[panelId].isDirty = false;
			// Formulář ve vlastní šabloně panelu (AI chat) panel nezavírá
			if (!getForm(options).closest('.side-panel-body')) {
				pendingSave = { container: document.getElementById(panelId).closest('.side-panel-template-container'), at: Date.now() };
			}
		}
	});

	naja.addEventListener('success', function (e) {
		const { payload, options } = e.detail;
		// Validace na serveru selhala → formulář zůstává rozdělaný.
		if (payload && payload.hasErrors) {
			const panelId = getFormPanelId(options);
			if (panelId) {
				panels[panelId].isDirty = true;
				// Až po vložení snippetů s hláškami
				const container = document.getElementById(panelId).closest('.side-panel-template-container');
				setTimeout(() => showErrorTab(container));
			}
			return;
		}
		// Otevření panelu / standardní uložení s překreslením snippetu → čisté.
		for (const panelId in panels) {
			if (payload && payload.snippets && (panelId in payload.snippets)) {
				panels[panelId].isDirty = false;
			}
		}
		if (payload && payload.sidePanelStackedResult) {
			fillStackedTarget(payload.sidePanelStackedResult);
			panels['snippet--sidePanel'].isDirty = true;
			stackedTarget = null;
		}
	});

	// Potvrzení uložení (docs/flashes.md). Odpověď panel překreslí hned (snippet panelu, po
	// přesměrování celé body), proto se potvrzení kreslí na kopii panelu s pozadím.
	let pendingSave = null;
	let saved = null;

	onBeforeSnippetUpdate(function (el) {
		// Po přesměrování se čeká až na následný požadavek
		if (!pendingSave || saved || Date.now() - pendingSave.at > 15000) return;
		const container = pendingSave.container;
		if (!el.contains(container) && !container.contains(el)) return;

		// Bez obsahu - klonovaný formulář by zdvojil pole i komponenty; šířka z něj se drží inline
		const ghost = container.cloneNode(true);
		ghost.style.setProperty('--width', getComputedStyle(container).maxWidth);
		ghost.querySelector('[id^="snippet--sidePanel"]').replaceChildren();
		ghost.querySelectorAll('[id]').forEach((el) => el.removeAttribute('id'));
		ghost.classList.add('side-panel-template-container--saved');
		const backdrop = container.previousElementSibling.cloneNode(false);
		document.body.append(backdrop, ghost);
		saved = { backdrop, ghost };
	});

	// Volá se po každé odpovědi (i bez zpráv), až po překreslení snippetů
	interceptServerFlashes((items) => {
		if (!saved) return false;
		const { backdrop, ghost } = saved;
		saved = null;
		pendingSave = null;

		// Skutečný panel je v DOM před kopií
		const real = document.querySelector(ghost.matches('.side-panel-template-container--stacked') ? '.side-panel-template-container--stacked' : '.side-panel-template-container:not(.side-panel-template-container--stacked)');
		const success = items.find((item) => item.type === 'success');
		// Panel zůstal otevřený (chyby validace) nebo není co potvrdit
		if (hasContent(real) || !success) {
			backdrop.remove();
			ghost.remove();
			return false;
		}

		const { title, text, isHtml } = splitMessage(success.node);
		const layer = document.createElement('div');
		layer.className = 'side-panel-saved';
		layer.setAttribute('role', 'status');
		layer.innerHTML =
			'<div class="side-panel-saved-check"><svg width="36" height="36" viewBox="0 0 24 24" fill="none" aria-hidden="true">' +
				'<path d="M5 12.5l4.5 4.5L19 7.5" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/>' +
			'</svg></div>' +
			'<div class="side-panel-saved-text"><div class="side-panel-saved-title"></div><div class="side-panel-saved-subtitle"></div></div>';
		layer.querySelector('.side-panel-saved-title')[isHtml ? 'innerHTML' : 'textContent'] = title;
		layer.querySelector('.side-panel-saved-subtitle').textContent = text;
		ghost.append(layer);
		requestAnimationFrame(() => requestAnimationFrame(() => layer.classList.add('side-panel-saved--visible')));

		// Panel se zavírá skoro hned, fajfka se dokreslí během odjezdu; ostatní zprávy z odpovědi až potom a postupně
		setTimeout(() => {
			ghost.classList.remove('side-panel-template-container--open');
			backdrop.classList.remove('side-panel-template-backdrop--open');
			setTimeout(() => {
				backdrop.remove();
				ghost.remove();
			}, 420);
			items.filter((item) => item !== success).forEach((item, i) => setTimeout(() => showServerFlash(item), 300 + i * 200));
		}, 150);
		return true;
	});

	naja.addEventListener('before', function (e) {
		const el = e.detail.options.element;
		if (!el || !el.matches('[data-fancyadmin-side-panel-stacked]')) {
			return;
		}
		stackedTarget = el.closest('.input-group')?.querySelector('select, input:not([type="hidden"]), textarea') || null;
		const stacked = document.getElementById('snippet--sidePanelStacked');
		if (stacked) {
			stacked.innerHTML = '<div class="side-panel-loading"><div class="spinner-border" role="status"></div></div>';
		}
	});

	naja.addEventListener('complete', function () {
		document.querySelectorAll('#snippet--sidePanelStacked > .side-panel-loading').forEach((el) => el.remove());
	});

	// Nadpis nového záznamu je text tlačítka, které panel otevřelo; ikonové tlačítko dá svůj popisek
	function triggerTitle(el) {
		const text = el.matches('.btn, .dropdown-item') ? el.textContent.replace(/\s+/g, ' ').trim() : '';
		return text || el.getAttribute('title') || el.getAttribute('data-bs-original-title') || el.getAttribute('aria-label') || '';
	}

	naja.addEventListener('before', function (e) {
		const { options } = e.detail;
		const el = options.element;
		if (!el) return;
		const stacked = el.matches('[data-fancyadmin-side-panel-stacked]');
		// Odeslání formuláře z panelu nadpis nemění
		if (!stacked && el.closest('.side-panel-template-container')) return;
		options.sidePanelTitle = { stacked, title: triggerTitle(el) };
	});

	naja.addEventListener('success', function (e) {
		const { payload, options } = e.detail;
		const pending = options.sidePanelTitle;
		const snippet = pending && (pending.stacked ? 'snippet--sidePanelStacked' : 'snippet--sidePanel');
		if (!pending || !payload || !payload.snippets || !(snippet in payload.snippets)) return;
		const container = document.getElementById(snippet).closest('.side-panel-template-container');
		container.dataset.triggerTitle = pending.title;
		applyTitle(container);
	});

	// Úprava má název záznamu ze serveru (.side-panel-config[data-title]), jinak text tlačítka
	function applyTitle(container) {
		const title = container.querySelector('.side-panel-template-title');
		const config = container.querySelector('[id^="snippet--sidePanel"] .side-panel-config');
		if (title) {
			setText(title, (config && config.dataset.title) || container.dataset.triggerTitle || '');
		}
		[['.side-panel-template-subtitle', 'subtitle'], ['.side-panel-template-avatar', 'avatar']].forEach(([selector, key]) => {
			const el = container.querySelector(selector);
			if (!el) return;
			setText(el, (config && config.dataset[key]) || '');
			el.hidden = !el.textContent;
		});
	}

	// Jen při změně - zápis textu je mutace a observer panelu by applyPanelState točil pořád dokola
	function setText(el, text) {
		if (el.textContent !== text) el.textContent = text;
	}

	// Záložky ze začátku formuláře patří do hlavičky pod nadpis
	function buildHeaderTabs(container) {
		let row = container.querySelector('.side-panel-template-tabs');
		const tabs = container.querySelector('[id^="snippet--sidePanel"] form > :is(.nav-tabs-wrap, .nav-tabs)');
		if (!tabs) {
			// Záložky formuláře, který už v panelu není (zavření, jiný obsah)
			if (row && !container.contains(row.form)) row.remove();
			return;
		}

		if (!row) {
			row = document.createElement('div');
			row.className = 'side-panel-template-tabs';
			container.querySelector('.side-panel-template-header').after(row);
		}
		row.form = tabs.closest('form');
		// Okraje patřily místu ve formuláři, v hlavičce je řídí řada
		[...tabs.classList].filter((cls) => /^m[tbsexy]?-/.test(cls)).forEach((cls) => tabs.classList.remove(cls));
		row.replaceChildren(tabs);
		showErrorTab(container);
	}

	// Chyba v jiné záložce přepne na ni; klientská je jen v Nette.formErrors, serverová jen ve snippetu *-errors
	function showErrorTab(container, afterSubmit = false) {
		const form = container.querySelector('[id^="snippet--sidePanel"] form');
		if (!form) return;
		const clientErrors = afterSubmit && window.Nette ? (window.Nette.formErrors || []).map((error) => error.element) : [];
		const invalid = clientErrors.find((el) => el && form.contains(el))
			|| form.querySelector('.is-invalid')
			|| [...form.querySelectorAll('[id$="-errors"]')].find((el) => el.textContent.trim());
		const pane = invalid && invalid.closest('.tab-pane:not(.active)');
		const tab = pane && pane.id && container.querySelector('.side-panel-template-tabs [data-bs-target="#' + pane.id + '"]');
		if (tab) tab.click();
	}

	// Změna hodnoty v inputu → dirty. Obsah, který si ukládá sám (např. AI chat),
	// se z toho vyjímá atributem data-fancyadmin-side-panel-no-dirty.
	const markDirty = (e, input) => {
		if (input.closest('[data-fancyadmin-side-panel-no-dirty]')) {
			return;
		}
		const panelId = getPanelId(input);
		if (panelId && panels[panelId]) {
			panels[panelId].isDirty = true;
		}
	};
	delegate('change', '[id^="snippet--sidePanel"] form :is(input, select, textarea, button)', markDirty);
	delegate('input', '[id^="snippet--sidePanel"] form :is(input, select, textarea, button)', markDirty);

	// Přidání / odebrání řádku replikátorem → dirty
	delegate('click', '[id^="snippet--sidePanel"] [data-adt-replicator-add], [id^="snippet--sidePanel"] [data-adt-replicator-remove]', (e, button) => {
		const panelId = getPanelId(button);
		if (panelId && panels[panelId]) {
			panels[panelId].isDirty = true;
		}
	});

	// Spodní lišta panelu: [přepínač] [Smazat] ....... [Uložit]. Renderer vypisuje tlačítka
	// a přepínač nad nimi jako samostatné bloky na konci formuláře, takže u delších
	// formulářů odjedou pod přehyb. Složíme je do jednoho pruhu, zbytek dělá CSS.
	function buildFormActions(container) {
		container.querySelectorAll('[id^="snippet--sidePanel"] form').forEach((form) => {
			if (form.querySelector(':scope > .side-panel-actions')) return;
			// formuláře uvnitř vlastní šablony panelu (setBodyTemplate) mají vlastní layout
			if (form.closest('.side-panel-body')) return;

			const fieldSelector = ':is(input:not([type="hidden"], [type="submit"], [type="button"], [type="reset"], [type="image"]), select, textarea)';
			const fields = form.querySelectorAll(fieldSelector);
			const lastField = fields[fields.length - 1];

			// Skrytý submit je jen nosič signálu. Do lišty jdou tlačítka za posledním polem;
			// tlačítko mezi poli (načíst dodací list) patří k polím kolem sebe.
			const allButtons = Array.from(form.querySelectorAll('[type="submit"]:not([hidden])'));
			if (!allButtons.length) return;
			let buttons = allButtons.filter((button) => !lastField || (lastField.compareDocumentPosition(button) & Node.DOCUMENT_POSITION_FOLLOWING));
			if (!buttons.length) {
				buttons = [allButtons[allButtons.length - 1]];
			}

			// Mazání a podobné akce (btn-danger) nejsou hlavní tlačítko, i když je formulář přidá
			// až za Uložit - jinak by Uložit zůstalo mezi poli a dole by stálo Smazat
			const isDanger = (button) => button.matches('.btn-danger, .btn-outline-danger');
			const main = buttons.filter((button) => !isDanger(button)).pop() ?? buttons[buttons.length - 1];

			// Tlačítko i s obalem, ale bez polí - sekce může obalit celý formulář (identita)
			const wrap = (button) => {
				let element = button;
				while (element.parentElement !== form && !element.parentElement.querySelector(fieldSelector)) {
					element = element.parentElement;
				}
				return element;
			};
			const mainWrap = wrap(main);
			const wraps = [...new Set(buttons.map(wrap))];

			// Stav záznamu bereme do lišty, jen když stojí těsně nad tlačítky; jinde ve
			// formuláři patří ke kontextu okolních polí. V liště ho kreslíme jako přepínač
			// (form-switch je bootstrapí třída pro vzhled, na odesílaná data nemá vliv).
			const above = wraps[0].previousElementSibling;
			const toggle = above && above.querySelector('input[name="isActive"]') ? above : null;

			// Lišta musí být přímo ve formuláři, jinak ji CSS nedotlačí dolů
			const actions = document.createElement('div');
			actions.className = 'side-panel-actions';
			form.append(actions);

			if (toggle) {
				toggle.classList.add('side-panel-actions-toggle');
				toggle.querySelector('.form-check').classList.add('form-switch');
				actions.append(toggle);
			}
			const isDangerWrap = (element) => (element.matches('[type="submit"]') ? [element] : Array.from(element.querySelectorAll('[type="submit"]'))).every(isDanger);
			const secondary = wraps.filter((element) => element !== mainWrap && isDangerWrap(element));
			wraps.filter((element) => !secondary.includes(element)).forEach((element) => {
				element.classList.add('side-panel-actions-submit');
				actions.append(element);
			});
			// Až za hlavní tlačítko: Enter v poli odešle formulář prvním submitem v DOM a jinak by mazal.
			// Vlevo ho drží order v _layout.scss.
			secondary.forEach((element) => {
				element.classList.add('side-panel-actions-secondary');
				actions.append(element);
			});

			// Posouvá se jen obal polí, lišta pod ním zůstává na místě
			const scroll = document.createElement('div');
			scroll.className = 'side-panel-scroll';
			scroll.append(...Array.from(form.childNodes).filter((node) => node !== actions));
			form.prepend(scroll);
		});
	}

	// Linka pod hlavičkou až po odrolování, nad lištou jen dokud je pod ní další obsah
	function updateLines(container) {
		const scroller = container.querySelector('.side-panel-scroll') || container.querySelector('[id^="snippet--sidePanel"]');
		if (!scroller) return;
		container.classList.toggle('side-panel-template-container--scrolled', scroller.scrollTop > 0);
		container.classList.toggle('side-panel-template-container--more', scroller.scrollTop + scroller.clientHeight < scroller.scrollHeight - 1);
	}

	// Kurzor do prvního pole až po vysunutí panelu - Tom Select a flatpickr se na nová pole napojují asynchronně
	const pendingFocus = new Map();

	function scheduleFocus(container) {
		const state = { slid: false };
		pendingFocus.set(container, state);
		const slid = (e) => {
			if (e && (e.target !== container || e.propertyName !== 'transform')) return;
			container.removeEventListener('transitionend', slid);
			state.slid = true;
			focusWhenReady(container);
		};
		container.addEventListener('transitionend', slid);
		// Bez animace (prefers-reduced-motion) transitionend nepřijde
		setTimeout(slid, 600);
	}

	// Formulář může dorazit až po vysunutí (panel se otevřel s načítáním)
	function focusWhenReady(container) {
		const state = pendingFocus.get(container);
		const form = container.querySelector('[id^="snippet--sidePanel"] form');
		if (!state || !state.slid || !form) return;
		pendingFocus.delete(container);
		if (!form.closest('.side-panel-body')) focusFirstField(form);
	}

	// Otevřený stav panelů jako třídy - CSS se podle nich vysouvá a ztmavuje pozadí.
	// Přes :has(form) se změna v Chrome projeví naráz a přechod neproběhne. Třída se
	// nastavuje až o dva snímky později: vložený obsah přepočítá :has() pravidla
	// kontejneru (velikost panelu) a změna třídy ve stejném snímku by přechod zahodila.
	// Sleduje se celé body, protože panely jsou uvnitř snippetu body.
	function applyPanelState() {
		const main = document.querySelector('.side-panel-template-container:not(.side-panel-template-container--stacked, .side-panel-template-container--saved)');
		const stacked = document.querySelector('.side-panel-template-container--stacked:not(.side-panel-template-container--saved)');
		const mainOpen = hasContent(main);
		const stackedOpen = hasContent(stacked);

		[[main, mainOpen], [stacked, stackedOpen]].forEach(([container, open]) => {
			if (!container) return;
			if (open) {
				applyTitle(container);
				buildHeaderTabs(container);
				buildFormActions(container);
				updateLines(container);
				// Šířku určuje velikost z obsahu (:has v CSS), zapamatujeme ji pro zavírání
				container.style.removeProperty('--width');
				container.dataset.openWidth = getComputedStyle(container).maxWidth;
				if (!container.classList.contains('side-panel-template-container--open')) {
					scheduleFocus(container);
				}
				focusWhenReady(container);
			}
			if (!open) {
				pendingFocus.delete(container);
				buildHeaderTabs(container);
			}
			container.classList.toggle('side-panel-template-container--open', open);
			const backdrop = container.previousElementSibling;
			if (backdrop && backdrop.classList.contains('side-panel-template-backdrop')) {
				backdrop.classList.toggle('side-panel-template-backdrop--open', open);
			}
		});
		if (main) {
			main.classList.toggle('side-panel-template-container--covered', mainOpen && stackedOpen);
		}
	}

	// Zavřením zmizí obsah i s velikostí panelu a širší panel by se před odjetím naráz
	// zúžil. Šířku podržíme inline hned v callbacku observeru (ještě před vykreslením).
	function holdClosingWidth() {
		document.querySelectorAll('.side-panel-template-container--open').forEach((container) => {
			if (container.dataset.openWidth && !hasContent(container)) {
				container.style.setProperty('--width', container.dataset.openWidth);
			}
		});
	}

	let syncScheduled = false;
	function syncPanelState() {
		holdClosingWidth();
		if (syncScheduled) return;
		syncScheduled = true;
		requestAnimationFrame(() => requestAnimationFrame(() => {
			syncScheduled = false;
			applyPanelState();
		}));
	}

	new MutationObserver(syncPanelState).observe(document.body, { childList: true, subtree: true });

	// scroll nebublá, proto zachycení na dokumentu
	document.addEventListener('scroll', (e) => {
		const container = e.target instanceof Element && e.target.closest('.side-panel-template-container');
		if (container) updateLines(container);
	}, true);
	// Přepnutí záložky v hlavičce začne nový obsah od začátku
	delegate('shown.bs.tab', '.side-panel-template-container', (e, container) => {
		if (e.target.closest('.side-panel-template-tabs')) {
			const scroller = container.querySelector('.side-panel-scroll') || container.querySelector('[id^="snippet--sidePanel"]');
			if (scroller) scroller.scrollTop = 0;
		}
		updateLines(container);
	});
	// Klientská validace neodešle formulář, chybu ale může mít v jiné záložce; capture, aby to běželo před odesláním
	document.addEventListener('click', (e) => {
		const container = e.target instanceof Element && e.target.closest('.side-panel-template-container [type="submit"]')?.closest('.side-panel-template-container');
		if (container) setTimeout(() => showErrorTab(container, true));
	}, true);
	window.addEventListener('resize', () => {
		document.querySelectorAll('.side-panel-template-container--open').forEach(updateLines);
	});
	// TAB z panelu nevyjde na stránku za pozadím
	document.addEventListener('keydown', (e) => {
		const container = e.target instanceof Element && e.target.closest('.side-panel-template-container--open');
		if (container) keepTabInside(e, container);
	});
	// Na window, aby přednost měl Esc rozbaleného seznamu, kalendáře nebo rychlé lišty (zavolají preventDefault)
	window.addEventListener('keydown', (e) => {
		if (e.key !== 'Escape' || e.defaultPrevented || document.querySelector('.modal.show')) return;
		const container = document.querySelector('.side-panel-template-container--stacked.side-panel-template-container--open')
			|| document.querySelector('.side-panel-template-container--open');
		if (!container || leaveFieldOnEscape(e, container)) return;
		e.preventDefault();
		tryClose(getPanelId(container));
	});
	applyPanelState();

	delegate('click', '.side-panel-template-backdrop:not(.side-panel-template-backdrop--stacked)', () => tryClose('snippet--sidePanel'));
	delegate('click', '.side-panel-template-backdrop--stacked', () => tryClose('snippet--sidePanelStacked'));
	delegate('click', '.side-panel-template-close', (e, button) => tryClose(getPanelId(button)));
});
