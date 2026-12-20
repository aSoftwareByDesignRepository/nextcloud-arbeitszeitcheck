/*
 * Check family — view components (canonical, copied verbatim).
 * window.CheckViewComponents — behaviour for the recipe surfaces in
 * view-components.css. Prefix-free: behaviour hangs off data attributes
 * and class hooks the caller passes in.
 *
 *   bindListFilter(form, onChange)
 *     Recipe-A filter panel (DESIGN-SYSTEM §3.6b): calls
 *     onChange(valuesObject) on submit, on change (selects/checkboxes),
 *     and debounced on text input; a button with type="reset" or
 *     [data-filter-clear] resets the form and re-applies. Returns the
 *     current values getter.
 *
 *   pillGroup(root, onSelect)
 *     Recipe-B quick filters (§3.6c): single-select pill bar. Children are
 *     <button type="button" class="{p}-filter" data-value="…">. Manages
 *     aria-pressed, ArrowLeft/Right + Home/End keyboard travel, and calls
 *     onSelect(value, button). Returns { value(), select(v) }.
 *   listFetch(host, opts)
 *     Six-state async surface (loading → populated | empty | error+retry).
 *     Renders a spinner while fetching, hands data to opts.render on success,
 *     and on failure shows an inline error panel (role="alert") with a retry
 *     button that re-runs the same fetch — a failed load never leaves a blank
 *     surface. Host carries aria-busy during the request; opts.emptyEl is
 *     hidden/shown alongside. Classes + strings are caller-provided so the
 *     helper stays prefix-free:
 *       opts.fetch()          → Promise<data>
 *       opts.render(data,host)→ paint rows into host
 *       opts.emptyEl          → element hidden while rows/error show
 *       opts.onError(err)     → e.g. toast/field-error handler (optional)
 *       opts.classes          → {loading, errorBox, errorTitle, errorText, retryBtn}
 *       opts.strings          → {loading, errorTitle, errorText, retry}
 */
(function () {
	'use strict';

	function formValues(form) {
		var out = {};
		var fd = new FormData(form);
		fd.forEach(function (v, k) { out[k] = typeof v === 'string' ? v : ''; });
		return out;
	}

	function bindListFilter(form, onChange) {
		if (!form) { return function () { return {}; }; }
		var deb = null;
		var fire = function () { onChange(formValues(form)); };
		form.addEventListener('submit', function (e) { e.preventDefault(); fire(); });
		form.addEventListener('input', function (e) {
			if (e.target && (e.target.type === 'text' || e.target.type === 'search' || e.target.tagName === 'TEXTAREA')) {
				clearTimeout(deb);
				deb = setTimeout(fire, 200);
				return;
			}
			fire();
		});
		form.addEventListener('change', fire);
		form.addEventListener('reset', function () {
			// let the browser reset the controls first, then re-apply
			setTimeout(fire, 0);
		});
		return function () { return formValues(form); };
	}

	function pillGroup(root, onSelect) {
		if (!root) { return { value: function () { return ''; }, select: function () {} }; }
		var buttons = function () {
			return Array.prototype.slice.call(root.querySelectorAll('button[data-value]'));
		};
		if (!root.hasAttribute('role')) { root.setAttribute('role', 'radiogroup'); }
		function activate(btn, focus) {
			buttons().forEach(function (b) {
				b.setAttribute('aria-pressed', b === btn ? 'true' : 'false');
				b.tabIndex = b === btn ? 0 : -1;
			});
			if (focus) { btn.focus(); }
			onSelect(btn.dataset.value, btn);
		}
		root.addEventListener('click', function (e) {
			var b = e.target.closest('button[data-value]');
			if (b && root.contains(b)) { activate(b, false); }
		});
		root.addEventListener('keydown', function (e) {
			var list = buttons();
			var cur = list.indexOf(document.activeElement);
			if (cur < 0) { return; }
			var next = null;
			if (e.key === 'ArrowRight' || e.key === 'ArrowDown') { next = list[(cur + 1) % list.length]; }
			else if (e.key === 'ArrowLeft' || e.key === 'ArrowUp') { next = list[(cur - 1 + list.length) % list.length]; }
			else if (e.key === 'Home') { next = list[0]; }
			else if (e.key === 'End') { next = list[list.length - 1]; }
			if (next) { e.preventDefault(); activate(next, true); }
		});
		var initial = buttons().filter(function (b) { return b.getAttribute('aria-pressed') === 'true'; })[0] || buttons()[0];
		if (initial) { activate(initial, false); }
		return {
			value: function () {
				var b = buttons().filter(function (x) { return x.getAttribute('aria-pressed') === 'true'; })[0];
				return b ? b.dataset.value : '';
			},
			select: function (v) {
				var b = buttons().filter(function (x) { return x.dataset.value === v; })[0];
				if (b) { activate(b, false); }
			},
		};
	}


	/* el: minimal builder — text/attrs only, mirrors the pack's DOM style. */
	function mkEl(tag, attrs, children) {
		var n = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function (k) {
			if (k === 'class') { n.className = attrs[k]; }
			else if (k === 'text') { n.textContent = attrs[k]; }
			else { n.setAttribute(k, attrs[k]); }
		});
		(children || []).forEach(function (c) { if (c) { n.appendChild(c); } });
		return n;
	}

	function listFetch(host, opts) {
		if (!host) { return function () { return Promise.resolve(); }; }
		var o = opts || {};
		var cls = o.classes || {};
		var str = o.strings || {};
		function run() {
			host.setAttribute('aria-busy', 'true');
			host.innerHTML = '';
			var ld = mkEl('div', { 'class': cls.loading || '', role: 'status', 'aria-busy': 'true' });
			ld.textContent = str.loading || 'Loading…';
			host.appendChild(ld);
			return o.fetch().then(function (data) {
				host.removeAttribute('aria-busy');
				host.innerHTML = '';
				o.render(data, host);
				if (o.emptyEl) { o.emptyEl.hidden = host.children.length > 0; }
			}, function (err) {
				host.removeAttribute('aria-busy');
				host.innerHTML = '';
				var retry = mkEl('button', { type: 'button', 'class': cls.retryBtn || '' });
				retry.textContent = str.retry || 'Retry';
				retry.addEventListener('click', run);
				host.appendChild(mkEl('div', { 'class': cls.errorBox || '' }, [
					mkEl('p', { 'class': cls.errorTitle || '', role: 'alert', text: str.errorTitle || 'Could not load this list.' }),
					mkEl('p', { 'class': cls.errorText || '', text: str.errorText || 'Check your connection and try again.' }),
					retry,
				]));
				if (o.emptyEl) { o.emptyEl.hidden = true; }
				if (o.onError) { o.onError(err); }
			});
		}
		return run;
	}

	
	/* Row-action kebab (UX-02 recipe): a \u22ee button + role=menu popover.
	   CSS does the hover-reveal ({p}-kebab opacity 0 until the row is
	   hovered/focused-within on pointer:fine; always visible on touch);
	   this helper only owns behaviour: open/close, Esc, focus restore,
	   click-outside, and per-item pick callbacks. ≥44×44 is CSS-enforced.
	   items: [{id,label,danger?,onPick}] — labels are caller-translated. */
	function kebabMenu(opts) {
		var o = opts || {};
		var host = document.createElement('span');
		host.className = (o.className || 'kebab') + '__host';
		var btn = document.createElement('button');
		btn.type = 'button';
		btn.className = o.className || 'kebab';
		btn.setAttribute('aria-haspopup', 'menu');
		btn.setAttribute('aria-expanded', 'false');
		btn.setAttribute('aria-label', o.label || 'Actions');
		btn.title = o.label || 'Actions';
		btn.textContent = '\u22ee';
		var menu = document.createElement('div');
		menu.className = (o.className || 'kebab') + '-menu';
		menu.setAttribute('role', 'menu');
		menu.hidden = true;
		(o.items || []).forEach(function (it) {
			var mi = document.createElement('button');
			mi.type = 'button';
			mi.className = (o.className || 'kebab') + '-menu__item' + (it.danger ? ' ' + (o.className || 'kebab') + '-menu__item--danger' : '');
			mi.setAttribute('role', 'menuitem');
			mi.textContent = it.label;
			mi.addEventListener('click', function () {
				close();
				if (it.onPick) { it.onPick(); }
			});
			menu.appendChild(mi);
		});
		var open = false;
		function outside(e) { if (!host.contains(e.target)) { close(); } }
		function close() {
			if (!open) { return; }
			open = false;
			menu.hidden = true;
			btn.setAttribute('aria-expanded', 'false');
			document.removeEventListener('mousedown', outside);
			document.removeEventListener('focusin', outside);
		}
		function openMenu() {
			if (open) { return; }
			open = true;
			menu.hidden = false;
			btn.setAttribute('aria-expanded', 'true');
			document.addEventListener('mousedown', outside);
			document.addEventListener('focusin', outside);
			var first = menu.querySelector('[role="menuitem"]');
			if (first) { first.focus(); }
		}
		btn.addEventListener('click', function () { open ? close() : openMenu(); });
		host.addEventListener('keydown', function (e) {
			if (e.key === 'Escape') {
				e.preventDefault();
				e.stopPropagation();
				close();
				btn.focus();
			}
			if (open && (e.key === 'ArrowDown' || e.key === 'ArrowUp')) {
				e.preventDefault();
				var its = Array.prototype.slice.call(menu.querySelectorAll('[role="menuitem"]'));
				var i = its.indexOf(document.activeElement);
				var n = e.key === 'ArrowDown' ? (i + 1) % its.length : (i - 1 + its.length) % its.length;
				if (its[n]) { its[n].focus(); }
			}
		});
		host.appendChild(btn);
		host.appendChild(menu);
		return { el: host, close: close };
	}

	/* Forgiving multi-value field: the visible text input is the no-JS source
	   of truth; with JS the committed values move to a hidden input and render
	   as removable chips. Commits on Add, Enter, comma, blur and on the owning
	   form's submit, so typed text is never lost. Prefix-free: classes and
	   messages come from the caller.
	   cfg = {input, list, addButton, live?, error?, validate?(term)->bool,
	          messages:{invalid(term), selected(count), remove(term)},
	          classes?:{chip,label,remove}} */
	function chipsField(cfg) {
		var input = cfg.input;
		var list = cfg.list;
		var addBtn = cfg.addButton;
		var noop = { values: function () { return []; }, commit: function () { return []; } };
		if (!input || !list || !addBtn) { return noop; }
		var cls = cfg.classes || {};
		var chipClass = cls.chip || 'chip';
		var labelClass = cls.label || 'chip__label';
		var removeClass = cls.remove || 'chip__remove';
		var messages = cfg.messages || {};
		var validate = cfg.validate || function () { return true; };
		function msg(name, arg) {
			return typeof messages[name] === 'function' ? messages[name](arg) : (messages[name] || '');
		}

		function parse(value) {
			var seen = {};
			var out = [];
			String(value || '').split(/[\s,]+/).forEach(function (term) {
				term = term.trim();
				if (!term) { return; }
				var key = term.toLowerCase();
				if (seen[key]) { return; }
				seen[key] = true;
				out.push(term);
			});
			return out;
		}

		var values = parse(input.value);
		var hidden = document.createElement('input');
		hidden.type = 'hidden';
		hidden.name = input.name;
		hidden.value = values.join(', ');
		input.removeAttribute('name');
		input.value = '';
		input.parentNode.insertBefore(hidden, input);

		function say() {
			if (cfg.live) { cfg.live.textContent = msg('selected', values.length); }
		}

		function showError(invalid) {
			if (!cfg.error) { return; }
			if (!invalid.length) {
				cfg.error.hidden = true;
				cfg.error.textContent = '';
				input.removeAttribute('aria-invalid');
				return;
			}
			cfg.error.hidden = false;
			cfg.error.textContent = msg('invalid', invalid[0]);
			input.setAttribute('aria-invalid', 'true');
		}

		function render(focusIndex) {
			list.textContent = '';
			values.forEach(function (value, index) {
				var chip = document.createElement('li');
				chip.className = chipClass;
				var label = document.createElement('span');
				label.className = labelClass;
				label.textContent = value;
				var remove = document.createElement('button');
				remove.type = 'button';
				remove.className = removeClass;
				remove.setAttribute('aria-label', msg('remove', value));
				remove.textContent = '\u00d7';
				remove.addEventListener('click', function () {
					values = values.filter(function (v) { return v !== value; });
					hidden.value = values.join(', ');
					render(index);
					say();
				});
				chip.appendChild(label);
				chip.appendChild(remove);
				list.appendChild(chip);
			});
			if (focusIndex !== undefined) {
				var buttons = list.querySelectorAll('.' + removeClass);
				if (buttons[focusIndex]) { buttons[focusIndex].focus(); } else { input.focus(); }
			}
		}

		function commit(text) {
			var invalid = [];
			var known = {};
			values.forEach(function (v) { known[v.toLowerCase()] = true; });
			parse(text).forEach(function (term) {
				if (!validate(term)) { invalid.push(term); return; }
				if (!known[term.toLowerCase()]) {
					known[term.toLowerCase()] = true;
					values.push(term);
				}
			});
			hidden.value = values.join(', ');
			render();
			say();
			showError(invalid);
			hidden.dispatchEvent(new Event('change', { bubbles: true }));
			return invalid;
		}

		function takeInput() {
			var invalid = commit(input.value);
			input.value = invalid.join(', ');
			input.focus();
		}

		addBtn.addEventListener('click', takeInput);
		input.addEventListener('keydown', function (ev) {
			if (ev.key === 'Enter') { ev.preventDefault(); takeInput(); }
		});
		input.addEventListener('input', function () {
			if (input.value.indexOf(',') === -1) { return; }
			var parts = input.value.split(',');
			var tail = parts.pop();
			commit(parts.join(','));
			input.value = tail.replace(/^\s+/, '');
		});
		input.addEventListener('blur', function () {
			if (input.value.trim() !== '') { takeInput(); }
		});
		if (hidden.form) {
			hidden.form.addEventListener('submit', function (ev) {
				var invalid = commit(input.value);
				input.value = invalid.join(', ');
				if (invalid.length) { ev.preventDefault(); input.focus(); }
			});
		}
		render();
		return { values: function () { return values.slice(); }, commit: commit };
	}

	window.CheckViewComponents = { bindListFilter: bindListFilter, pillGroup: pillGroup, listFetch: listFetch, kebabMenu: kebabMenu, chipsField: chipsField };
}());
