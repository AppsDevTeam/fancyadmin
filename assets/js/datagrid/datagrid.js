// nastaví window.naja dřív, než ho datagrid níž použije
import '../naja';
import { confirmClick, isConfirmed } from '../dialog';
import { delegate } from '../dom';

var dataGridRegisterExtension, dataGridRegisterAjaxCall, dataGridLoad, dataGridSubmitForm;

if (typeof naja !== "undefined") {
	var isNaja2 = function () { return naja && naja.VERSION && naja.VERSION >= 2 };
	var najaEventParams = function (params) { return isNaja2() ? params.detail : params };
	var najaRequest = function (params) { return isNaja2() ? params.detail.request : params.xhr };
	dataGridRegisterExtension = function (name, extension) {
		var init = extension.init;
		var success = extension.success;
		var before = extension.before;
		var complete = extension.complete;
		var interaction = extension.interaction;


		var NewExtension = function NewExtension(naja, name) {
			this.name = name;

			this.initialize = function (naja) {
				if(init) {
					naja.addEventListener('init', function (params)  {
						init(najaEventParams(params).defaultOptions);
					});
				}

				if(success) {
					naja.addEventListener('success', function (params)  {
						var payload = isNaja2() ? params.detail.payload : params.response;
						success(payload, najaEventParams(params).options);
					});
				}

				var interactionTarget = naja;
				if (isNaja2()) {
					interactionTarget = interactionTarget.uiHandler;
				}

				interactionTarget.addEventListener('interaction', function (params) {
					if (isNaja2()) {
						params.detail.options.nette = {
							el: params.detail.element
						}
					} else {
						params.options.nette = {
							el: params.element
						}
					}
					if (interaction) {
						if (!interaction(najaEventParams(params).options)){
							params.preventDefault();
						}
					}
				});

				if(before) {
					naja.addEventListener('before', function (params) {
						if (!before(najaRequest(params), najaEventParams(params).options))
							params.preventDefault();
					});
				}

				if(complete) {
					naja.addEventListener('complete', function (params) {
						complete(najaRequest(params), najaEventParams(params).options);
					});
				}
			}
			if (!isNaja2()) {
				this.initialize(naja);
			}
			return this;
		}

		if (isNaja2()) {
			naja.registerExtension(new NewExtension(null, name));
		} else {
			naja.registerExtension(NewExtension, name);
		}
	};


	dataGridRegisterAjaxCall = function (params) {
        var method = params.type || 'GET';
        var data = params.data || null;

		naja.makeRequest(method, params.url, data, {})
			.then(params.success)
			.catch(params.error);
	};

	dataGridLoad = function () {
		naja.uiHandler.bindUI(document.body);
	};

	dataGridSubmitForm = function (form) {
		return naja.uiHandler.submitForm(form);
	};
} else {
	throw new Error("Include Naja.js for datagrids to work!")
}


var datagridShiftGroupSelection, getEventDomPath,
	indexOf = [].indexOf || function(item) { for (var i = 0, l = this.length; i < l; i++) { if (i in this && this[i] === item) return i; } return -1; };

// Hodnota data-* atributu převedená jako jQuery .data(): true/false/null, čísla a JSON
var dataValue = function(el, name) {
	var value = el.getAttribute('data-' + name);
	if (value === null) {
		return undefined;
	}
	if (value === 'true') {
		return true;
	}
	if (value === 'false') {
		return false;
	}
	if (value === 'null') {
		return null;
	}
	if (value === +value + '') {
		return +value;
	}
	if (/^(?:\{[\w\W]*\}|\[[\w\W]*\])$/.test(value)) {
		try {
			return JSON.parse(value);
		} catch (e) {
			return value;
		}
	}
	return value;
};

var parseHtml = function(html) {
	var template = document.createElement('template');
	template.innerHTML = html.trim();
	return template.content;
};

// Pořadí mezi sourozenci (jQuery .index()), -1 bez prvku
var elementIndex = function(el) {
	var index = 0;
	if (!el) {
		return -1;
	}
	while ((el = el.previousElementSibling)) {
		index++;
	}
	return index;
};

// Náhrada jQuery slideToggle('fast'). Další přepnutí během animace ji nejdřív dokončí (jQuery je řadil za sebe).
var slideAnimations = new WeakMap();

var slideToggle = function(el, done) {
	var animation, overflow, style, full, empty, finish, hide;
	slideAnimations.get(el)?.();

	hide = getComputedStyle(el).display !== 'none';
	if (!hide) {
		el.style.display = '';
		if (getComputedStyle(el).display === 'none') {
			el.style.display = 'block';
		}
	}

	overflow = el.style.overflow;
	finish = function() {
		slideAnimations.delete(el);
		animation?.cancel();
		el.style.overflow = overflow;
		if (hide) {
			el.style.display = 'none';
		}
		done?.();
	};

	if (typeof el.animate !== 'function') {
		return finish();
	}

	style = getComputedStyle(el);
	full = { height: style.height, paddingTop: style.paddingTop, paddingBottom: style.paddingBottom, marginTop: style.marginTop, marginBottom: style.marginBottom };
	empty = { height: '0px', paddingTop: '0px', paddingBottom: '0px', marginTop: '0px', marginBottom: '0px' };
	el.style.overflow = 'hidden';
	animation = el.animate(hide ? [full, empty] : [empty, full], { duration: 200, easing: 'ease-in-out' });
	slideAnimations.set(el, finish);
	animation.onfinish = function() {
		if (slideAnimations.get(el) === finish) {
			finish();
		}
	};
};

// Klik na `[data-datagrid-confirm]` potvrzuje dialog.js (modal misto confirm()). Tady
// zustava jen pojistka pro ajaxove pozadavky, ktere nevznikly klikem - zastavi se, zepta
// a po potvrzeni se element klikne znovu.
var datagridConfirm = function(settings) {
	var el, confirm_message;
	if (settings.nette) {
		el = settings.nette.el;
		confirm_message = dataValue(el, 'datagrid-confirm');
		if (confirm_message && !isConfirmed(el)) {
			confirmClick(el, confirm_message);
			return false;
		}
	}
	return true;
};

dataGridRegisterExtension('datagrid.confirm', {
	interaction: function(settings) {
		return datagridConfirm(settings);
	}
});


// Odeslání tlačítkem: nativní click() spustí submit, na který slyší Naja
delegate('change', 'select[data-autosubmit-per-page]', function(e, select) {
	var buttons;
	buttons = select.parentElement.querySelectorAll('input[type=submit]');
	if (buttons.length === 0) {
		buttons = select.parentElement.querySelectorAll('button[type=submit]');
	}
	buttons.forEach(function(button) {
		button.click();
	});
});

delegate('change', 'select[data-autosubmit]', function(e, select) {
	return dataGridSubmitForm(select.closest('form'));
});

delegate('change', 'input[data-autosubmit][data-autosubmit-change]', function(e, input) {
	clearTimeout(window.datagrid_autosubmit_timer);
	return window.datagrid_autosubmit_timer = setTimeout(function() {
		return dataGridSubmitForm(input.closest('form'));
	}, 200);
});

delegate('search', 'input[type=search][data-autosubmit]', function(e, input) {
	// Nativní křížek pole hledání; Enter odešle keyup níž
	if (input.value === '') {
		clearTimeout(window.datagrid_autosubmit_timer);
		return dataGridSubmitForm(input.closest('form'));
	}
});

delegate('keyup', 'input[data-autosubmit]', function(e, input) {
	var code;
	code = e.which || e.keyCode || 0;
	if ((code !== 13) && ((code >= 9 && code <= 40) || (code >= 112 && code <= 123))) {
		return;
	}
	clearTimeout(window.datagrid_autosubmit_timer);
	return window.datagrid_autosubmit_timer = setTimeout(function() {
		return dataGridSubmitForm(input.closest('form'));
	}, 200);
});

delegate('keydown', '.datagrid-inline-edit input', function(e, input) {
	var code;
	code = e.which || e.keyCode || 0;
	if (code === 13) {
		e.stopPropagation();
		e.preventDefault();
		input.closest('tr')?.querySelectorAll('.col-action-inline-edit [name="inline_edit[submit]"]').forEach(function(button) {
			button.click();
		});
	}
});

delegate('keydown', 'input[data-datagrid-manualsubmit]', function(e, input) {
	var code;
	code = e.which || e.keyCode || 0;
	if (code === 13) {
		e.stopPropagation();
		e.preventDefault();
		return dataGridSubmitForm(input.closest('form'));
	}
});

getEventDomPath = function(e) {
	var node, path;
	if (indexOf.call(e, path) >= 0) {
		return e.path;
	}
	path = [];
	node = e.target;
	while (node !== document.body) {
		if (node === null) {
			break;
		}
		path.push(node);
		node = node.parentNode;
	}
	return path;
};

datagridShiftGroupSelection = function() {
	var last_checkbox;
	last_checkbox = null;
	return document.addEventListener('click', function(e) {
		var checkboxes_rows, current_index, el, event, i, ie, input, j, k, last_checkbox_row, last_checkbox_tbody, last_index, len, len1, len2, ref, ref1, results, row, rows;
		ref = getEventDomPath(e);
		for (i = 0, len = ref.length; i < len; i++) {
			el = ref[i];
			if (el instanceof Element && el.matches('.col-checkbox') && last_checkbox && e.shiftKey) {
				current_index = elementIndex(el.closest('tr'));
				last_checkbox_row = last_checkbox.closest('tr');
				last_index = elementIndex(last_checkbox_row);
				last_checkbox_tbody = last_checkbox_row?.closest('tbody');
				checkboxes_rows = last_checkbox_tbody ? Array.from(last_checkbox_tbody.querySelectorAll('tr')) : [];
				if (current_index > last_index) {
					rows = checkboxes_rows.slice(last_index, current_index);
				} else if (current_index < last_index) {
					rows = checkboxes_rows.slice(current_index + 1, last_index);
				}
				if (!rows) {
					return;
				}
				for (j = 0, len1 = rows.length; j < len1; j++) {
					row = rows[j];
					input = row.querySelector('.col-checkbox input[type=checkbox]');
					if (input) {
						input.checked = true;
						ie = window.navigator.userAgent.indexOf("MSIE ");
						if (ie) {
							event = document.createEvent('Event');
							event.initEvent('change', true, true);
						} else {
							event = new Event('change', {
								'bubbles': true
							});
						}
						input.dispatchEvent(event);
					}
				}
			}
		}
		ref1 = getEventDomPath(e);
		results = [];
		for (k = 0, len2 = ref1.length; k < len2; k++) {
			el = ref1[k];
			if (el instanceof Element && el.matches('.col-checkbox')) {
				results.push(last_checkbox = el);
			} else {
				results.push(void 0);
			}
		}
		return results;
	});
};

datagridShiftGroupSelection();

document.addEventListener('change', function(e) {
	var buttons, checked_inputs, counter, event, grid, i, ie, input, inputs, len, results, select, total;
	grid = e.target.getAttribute('data-check');
	if (grid) {
		checked_inputs = document.querySelectorAll('input[data-check-all-' + grid + ']:checked');
		// data-check nese plné jméno gridu, třída datagrid-{jméno} jen krátké - kořen gridu se proto hledá podle data-datagrid-name
		var root = '[data-datagrid-name="' + CSS.escape(grid) + '"]';
		select = document.querySelector(root + ' select[name="group_action[group_action]"]');
		buttons = document.querySelectorAll(root + ' .row-group-actions *[type="submit"]');
		counter = document.querySelector(root + ' .datagrid-selected-rows-count');

		if (checked_inputs.length) {
			if (buttons) {
				buttons.forEach(function (button) {
					button.disabled = false;
				});
			}
			if (select) {
				select.disabled = false;
			}
			total = document.querySelectorAll('input[data-check-all-' + grid + ']').length;
			if (counter) {
				counter.innerHTML = checked_inputs.length + '/' + total;
			}
		} else {
			if (buttons) {
				buttons.forEach(function (button) {
					button.disabled = true;
				});
			}
			if (select) {
				select.disabled = true;
				select.value = "";
			}
			if (counter) {
				counter.innerHTML = "";
			}
		}
		ie = window.navigator.userAgent.indexOf("MSIE ");
		if (ie) {
			event = document.createEvent('Event');
			event.initEvent('change', true, true);
		} else {
			event = new Event('change', {
				'bubbles': true
			});
		}
		if (select) {
			select.dispatchEvent(event);
		}
	}
	grid = e.target.getAttribute('data-check-all');
	if (grid) {
		inputs = document.querySelectorAll('input[type=checkbox][data-check-all-' + grid + ']');
		results = [];
		for (i = 0, len = inputs.length; i < len; i++) {
			input = inputs[i];
			input.checked = e.target.checked;
			ie = window.navigator.userAgent.indexOf("MSIE ");
			if (ie) {
				event = document.createEvent('Event');
				event.initEvent('change', true, true);
			} else {
				event = new Event('change', {
					'bubbles': true
				});
			}
			results.push(input.dispatchEvent(event));
		}
		return results;
	}
});


window.datagridSerializeUrl = function(obj, prefix) {
var str = [];
for(var p in obj) {
	if (obj.hasOwnProperty(p)) {
		var k = prefix ? prefix + "[" + p + "]" : p, v = obj[p];
		if (v !== null && v !== "") {
			if (typeof v == "object") {
				var r = window.datagridSerializeUrl(v, k);
					if (r) {
						str.push(r);
					}
			} else {
				str.push(encodeURIComponent(k) + "=" + encodeURIComponent(v));
			}
		}
	}
}
return str.join("&");
}
;

dataGridRegisterExtension('datagrid.happy', {
	success: function() {
		var c, checked_rows, class_selector, classes, event, grid, grids, i, ie, input, j, len, len1, results;
		if (window.happy) {
			window.happy.reset();
		}
		grids = document.querySelectorAll('.datagrid');
		results = [];
		for (i = 0, len = grids.length; i < len; i++) {
			grid = grids[i];
			classes = grid.classList;
			class_selector = '';
			for (j = 0, len1 = classes.length; j < len1; j++) {
				c = classes[j];
				class_selector = class_selector + '.' + c;
			}
			checked_rows = document.querySelectorAll(class_selector + ' ' + 'input[data-check]:checked');
			if (checked_rows.length === 1 && checked_rows[0].getAttribute('name') === 'toggle-all') {
				input = document.querySelector(class_selector + ' input[name=toggle-all]');
				if (input) {
					input.checked = false;
					ie = window.navigator.userAgent.indexOf("MSIE ");
					if (ie) {
						event = document.createEvent('Event');
						event.initEvent('change', true, true);
					} else {
						event = new Event('change', {
							'bubbles': true
						});
					}
					results.push(input.dispatchEvent(event));
				} else {
					results.push(void 0);
				}
			} else {
				results.push(void 0);
			}
		}
		return results;
	}
});

dataGridRegisterExtension('datagrid.forms', {
	success: function() {
		document.querySelectorAll('.datagrid form').forEach(function(form) {
			window.Nette?.initForm(form);
		});
	}
});

dataGridRegisterExtension('datagrid.url', {
	success: function(payload) {
		var host, path, query, url;
		if (payload._datagrid_url) {
			if (window.history.replaceState) {
				host = window.location.protocol + "//" + window.location.host;
				path = window.location.pathname;
				query = window.datagridSerializeUrl(payload.state).replace(/&+$/gm, '');
				if (query) {
					url = host + path + "?" + query.replace(/\&*$/, '');
				} else {
					url = host + path;
				}
				url += window.location.hash;
				if (window.location.href !== url) {
					// stav Naja zůstane, jinak by návrat zpět na tenhle záznam nic nenačetl
					return window.history.replaceState(Object.assign({}, window.history.state, {
						href: url
					}), '', url);
				}
			}
		}
	}
});

dataGridRegisterExtension('datagrid.sort', {
	success: function(payload) {
		var href, key, ref, results;
		if (payload._datagrid_sort) {
			ref = payload._datagrid_sort;
			results = [];
			for (key in ref) {
				href = ref[key];
				results.push(document.getElementById('datagrid-sort-' + key)?.setAttribute('href', href));
			}
			return results;
		}
	}
});

dataGridRegisterExtension('datargid.item_detail', {
	before: function(xhr, settings) {
		var id, row_detail, grid_fullname, content;
		if (settings.nette && settings.nette.el.getAttribute('data-toggle-detail')) {
			id = settings.nette.el.getAttribute('data-toggle-detail');
			grid_fullname = settings.nette.el.getAttribute('data-toggle-detail-grid-fullname');
			row_detail = document.querySelector('.item-detail-' + grid_fullname + '-id-' + id);
			if (row_detail?.classList.contains('loaded')) {
				content = row_detail.querySelector('.item-detail-content');
				if (!content) {
					row_detail.classList.remove('toggled');
					return true;
				}
				if (row_detail.classList.contains('toggled')) {
					slideToggle(content, function() {
						row_detail.classList.toggle('toggled');
					});
				} else {
					row_detail.classList.toggle('toggled');
					slideToggle(content);
				}
				return false;
			}
			row_detail?.classList.add('loaded');
		}
		return true;
	},
	success: function(payload) {
		var id, row_detail, grid_fullname, content;
		if (payload._datagrid_toggle_detail && payload._datagrid_name) {
			id = payload._datagrid_toggle_detail;
			grid_fullname = payload._datagrid_name;
			row_detail = document.querySelector('.item-detail-' + grid_fullname + '-id-' + id);
			if (row_detail) {
				row_detail.classList.toggle('toggled');
				content = row_detail.querySelector('.item-detail-content');
				if (content) {
					slideToggle(content);
				}
			}
		}
	}
});

dataGridRegisterExtension('datagrid.tree', {
	before: function(xhr, settings) {
		var children_block;
		if (settings.nette && settings.nette.el.getAttribute('data-toggle-tree')) {
			settings.nette.el.classList.toggle('toggle-rotate');
			children_block = settings.nette.el.closest('.datagrid-tree-item')?.querySelector('.datagrid-tree-item-children');
			if (children_block?.classList.contains('loaded')) {
				slideToggle(children_block);
				return false;
			}
		}
		return true;
	},
	success: function(payload) {
		var children_block, content, first, id, name, ref, template;
		if (payload._datagrid_tree) {
			id = payload._datagrid_tree;
			children_block = document.querySelector('.datagrid-tree-item[data-id="' + id + '"] .datagrid-tree-item-children');
			ref = children_block ? payload.snippets : null;
			for (name in ref) {
				content = parseHtml(ref[name]);
				first = content.firstChild;
				template = document.createElement('div');
				template.className = 'datagrid-tree-item';
				template.id = name;
				if (first instanceof Element && first.hasAttribute('data-id')) {
					template.setAttribute('data-id', first.getAttribute('data-id'));
				}
				if (first instanceof Element && dataValue(first, 'has-children')) {
					template.classList.add('has-children');
				}
				template.append(content);
				children_block.append(template);
			}
			if (children_block) {
				children_block.classList.add('loaded');
				slideToggle(children_block);
			}
			dataGridLoad();
		}
	}
});

// Stav poslední úpravy buňky; čte ho i odpověď na dřívější úpravu, která dorazí po dalším otevření buňky
var editableValues = new WeakMap();

// Atribut jako jQuery .attr(name, value): null odebere, u logických atributů i false
var setEditableAttr = function(el, name, value) {
	var bool = /^(?:checked|selected|async|autofocus|autoplay|controls|defer|disabled|hidden|ismap|loop|multiple|open|readonly|required|scoped)$/i.test(name);
	if (value === undefined) {
		return;
	}
	if (value === null || (bool && value === false)) {
		el.removeAttribute(name);
	} else {
		el.setAttribute(name, bool ? name : value + '');
	}
};

delegate('click', '[data-datagrid-editable-url]', function(event, cell) {
	var attr_name, attrs, cellValue, cell_height, cell_lines, cell_padding, cell_style, fields, input, listeners, setCellHtml, submit, type, valueToEdit;
	if (event.target.tagName.toLowerCase() === 'a') {
		return;
	}
	if (cell.classList.contains('datagrid-inline-edit')) {
		return;
	}
	if (!cell.classList.contains('editing')) {
		cell.classList.add('editing');
		cellValue = cell.innerHTML.trim().replace('<br>', '\n');
		if (cell.getAttribute('data-datagrid-editable-value')) {
			valueToEdit = String(dataValue(cell, 'datagrid-editable-value'));
		} else {
			valueToEdit = cellValue;
		}
		listeners = new AbortController();
		editableValues.set(cell, { originalValue: cellValue, valueToEdit: valueToEdit, listeners: listeners });
		type = dataValue(cell, 'datagrid-editable-type');
		if (type === 'textarea') {
			input = parseHtml('<textarea>' + valueToEdit + '</textarea>').firstElementChild;
			cell_style = getComputedStyle(cell);
			cell_padding = parseInt(cell_style.getPropertyValue('padding').replace(/[^-\d\.]/g, ''), 10);
			cell_height = cell.getBoundingClientRect().height;
			cell_lines = (cell_height - (2 * cell_padding)) / Math.round(parseFloat(cell_style.lineHeight));
			input.setAttribute('rows', Math.round(cell_lines));
		} else if (type === 'select') {
			input = parseHtml(String(dataValue(cell, 'datagrid-editable-element'))).firstElementChild;
			input.querySelectorAll("option[value='" + valueToEdit + "']").forEach(function(option) {
				option.selected = true;
			});
		} else {
			input = parseHtml('<input type="' + type + '">').firstElementChild;
			input.value = valueToEdit;
		}
		attrs = dataValue(cell, 'datagrid-editable-attrs');
		for (attr_name in attrs) {
			setEditableAttr(input, attr_name, attrs[attr_name]);
		}
		cell.classList.remove('edited');
		cell.replaceChildren(input);

		// jQuery .html() odebíral obsluhy nahrazovaných prvků - odebrané pole nesmí blur znovu odeslat
		setCellHtml = function(html) {
			editableValues.get(cell).listeners.abort();
			cell.innerHTML = html;
		};
		submit = function(cell, el) {
			var value;
			value = el.value;
			if (value !== editableValues.get(cell).valueToEdit) {
				dataGridRegisterAjaxCall({
					url: dataValue(cell, 'datagrid-editable-url'),
					data: {
						value: value
					},
					type: 'POST',
					success: function(payload) {
						var option;
						if (dataValue(cell, 'datagrid-editable-type') === 'select') {
							option = input.querySelector("option[value='" + value + "']");
							if (option) {
								setCellHtml(option.innerHTML);
							}
						} else {
							if (payload._datagrid_editable_new_value) {
								value = payload._datagrid_editable_new_value;
							}
							setCellHtml(value);
						}
						return cell.classList.add('edited');
					},
					error: function() {
						setCellHtml(editableValues.get(cell).originalValue);
						return cell.classList.add('edited-error');
					}
				});
			} else {
				setCellHtml(editableValues.get(cell).originalValue);
			}
			return setTimeout(function() {
				return cell.classList.remove('editing');
			}, 1200);
		};
		fields = cell.querySelectorAll('input,textarea,select');
		fields.forEach(function(field) {
			field.focus();
		});
		fields.forEach(function(field) {
			field.addEventListener('blur', function() {
				return submit(cell, field);
			}, { signal: listeners.signal });
			field.addEventListener('keydown', function(e) {
				if (dataValue(cell, 'datagrid-editable-type') !== 'textarea') {
					if (e.which === 13) {
						e.stopPropagation();
						e.preventDefault();
						return submit(cell, field);
					}
				}
				if (e.which === 27) {
					e.stopPropagation();
					e.preventDefault();
					cell.classList.remove('editing');
					return setCellHtml(editableValues.get(cell).originalValue);
				}
			}, { signal: listeners.signal });
		});
		cell.querySelectorAll('select').forEach(function(select) {
			select.addEventListener('change', function() {
				return submit(cell, select);
			}, { signal: listeners.signal });
		});
	}
});

var gridFind = function(name, selector) {
	return document.querySelectorAll('.datagrid-' + name + ' ' + selector);
};

dataGridRegisterExtension('datagrid.after_inline_edit', {
	success: function(payload) {
		var name = payload._datagrid_name;

		if (payload._datagrid_inline_edited) {
			gridFind(name, 'tr[data-id="' + payload._datagrid_inline_edited + '"] > td').forEach(function(td) {
				td.classList.add('edited');
			});
		}
		if (payload._datagrid_inline_edited || payload._datagrid_inline_edit_cancel) {
			gridFind(name, '.datagrid-inline-edit-trigger').forEach(function(trigger) {
				trigger.classList.remove('hidden');
			});
		}
	}
});

delegate('mouseup', '[data-datagrid-cancel-inline-add]', function(e) {
	if (e.button === 0) {
		e.stopPropagation();
		e.preventDefault();
		document.querySelectorAll('.datagrid-row-inline-add').forEach(function(row) {
			row.classList.add('datagrid-row-inline-add-hidden');
		});
	}
});

dataGridRegisterExtension('datagrid-toggle-inline-add', {
	success: function(payload) {
		var name = payload._datagrid_name;

		if (payload._datagrid_inline_adding) {
			gridFind(name, '.datagrid-row-inline-add').forEach(function(row) {
				row.classList.remove('datagrid-row-inline-add-hidden');
			});

			document.querySelector(
				'.datagrid-' + name + ' .datagrid-row-inline-add input:not([readonly]), .datagrid-' + name + ' .datagrid-row-inline-add textarea:not([readonly])'
			)?.focus();
		}
	}
});

dataGridRegisterExtension('datagrid.inline-editing', {
	success: function(payload) {
		if (payload._datagrid_inline_editing) {
			gridFind(payload._datagrid_name, '.datagrid-inline-edit-trigger').forEach(function(trigger) {
				trigger.classList.add('hidden');
			});
		}
	}
});

dataGridRegisterExtension('datagrid.redraw-item', {
	success: function(payload) {
		if (payload._datagrid_redraw_item_class) {
			document.querySelectorAll('tr[data-id="' + payload._datagrid_redraw_item_id + '"]').forEach(function(row) {
				row.setAttribute('class', payload._datagrid_redraw_item_class);
			});
		}
	}
});

dataGridRegisterExtension('datagrid.reset-filter-by-column', {
	success: function(payload) {
		var href, i, len, name, ref;
		name = payload._datagrid_name;
		if (!name) {
			return;
		}
		gridFind(name, '[data-datagrid-reset-filter-by-column]').forEach(function(link) {
			link.classList.add('hidden');
		});
		if (payload.non_empty_filters && payload.non_empty_filters.length) {
			ref = payload.non_empty_filters;
			for (i = 0, len = ref.length; i < len; i++) {
				gridFind(name, '[data-datagrid-reset-filter-by-column="' + ref[i] + '"]').forEach(function(link) {
					link.classList.remove('hidden');
				});
			}
			href = gridFind(name, '.reset-filter')[0]?.getAttribute('href');
			gridFind(name, '[data-datagrid-reset-filter-by-column]').forEach(function(link) {
				var new_href;
				new_href = href.replace('do=' + name + '-resetFilter', 'do=' + name + '-resetColumnFilter');
				new_href += '&' + name + '-key=' + link.getAttribute('data-datagrid-reset-filter-by-column');
				link.setAttribute('href', new_href);
			});
		}
	}
});

// Expose datagrid helpers as globals for ublaboo's inline scripts. Under webpack these
// top-level `var`s were implicit globals; ESM modules are scoped, so expose explicitly.
window.datagridShiftGroupSelection = datagridShiftGroupSelection;
window.getEventDomPath = getEventDomPath;
