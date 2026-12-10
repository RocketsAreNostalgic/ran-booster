import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const pickerSource = fs.readFileSync(
	new URL('../../assets/ran-booster-repository-picker.js', import.meta.url),
	'utf8'
);

class FakeNode {
	constructor(tagName, doc) {
		this.tagName = tagName.toUpperCase();
		this.ownerDocument = doc;
		this.parentElement = null;
		this.children = [];
		this.attributes = new Map();
		this.dataset = {};
		this.listeners = new Map();
		this.hidden = false;
		this.disabled = false;
		this.readOnly = false;
		this.value = '';
		this.type = '';
		this.name = '';
		this.open = false;
		this.focusedCount = 0;
		this.customValidity = '';
		this._textContent = '';
	}

	get id() {
		return this.attributes.get('id') || '';
	}

	set id(val) {
		this.attributes.set('id', String(val));
	}

	get className() {
		return this.attributes.get('class') || '';
	}

	set className(val) {
		this.attributes.set('class', String(val));
	}

	get classList() {
		const self = this;
		const tokens = () =>
			(self.className || '').split(/\s+/).filter(Boolean);
		return {
			contains: (cls) => tokens().includes(cls),
			add: (...cls) => {
				const set = new Set(tokens());
				cls.forEach((c) => set.add(c));
				self.className = Array.from(set).join(' ');
			},
			remove: (...cls) => {
				self.className = tokens()
					.filter((c) => !cls.includes(c))
					.join(' ');
			},
			toggle: (cls, force) => {
				const has = tokens().includes(cls);
				const next = force !== undefined ? Boolean(force) : !has;
				if (next) {
					self.classList.add(cls);
				} else {
					self.classList.remove(cls);
				}
			},
		};
	}

	get firstChild() {
		return this.children[0] || null;
	}

	get textContent() {
		if (this.children.length === 0) {
			return this._textContent;
		}
		return this.children.map((c) => c.textContent).join('');
	}

	set textContent(val) {
		this.children = [];
		this._textContent = String(val ?? '');
	}

	getAttribute(name) {
		if (name === 'hidden') {
			return this.hidden ? '' : null;
		}
		if (name === 'open') {
			return this.open ? '' : null;
		}
		return this.attributes.has(name) ? this.attributes.get(name) : null;
	}

	setAttribute(name, val) {
		if (name === 'hidden') {
			this.hidden = true;
		}
		if (name === 'open') {
			this.open = true;
		}
		this.attributes.set(name, String(val));
	}

	removeAttribute(name) {
		if (name === 'hidden') {
			this.hidden = false;
		}
		if (name === 'open') {
			this.open = false;
		}
		this.attributes.delete(name);
	}

	hasAttribute(name) {
		if (name === 'hidden') {
			return this.hidden;
		}
		if (name === 'open') {
			return this.open;
		}
		return this.attributes.has(name);
	}

	appendChild(child) {
		if (child.parentElement) {
			child.remove();
		}
		child.parentElement = this;
		this.children.push(child);
		return child;
	}

	insertBefore(child, ref) {
		if (child.parentElement) {
			child.remove();
		}
		child.parentElement = this;
		const idx = ref ? this.children.indexOf(ref) : -1;
		if (idx === -1) {
			this.children.push(child);
		} else {
			this.children.splice(idx, 0, child);
		}
		return child;
	}

	remove() {
		if (!this.parentElement) {
			return;
		}
		const idx = this.parentElement.children.indexOf(this);
		if (idx !== -1) {
			this.parentElement.children.splice(idx, 1);
		}
		this.parentElement = null;
	}

	replaceChildren(...nodes) {
		this.children.forEach((c) => {
			c.parentElement = null;
		});
		this.children = [];
		this._textContent = '';
		nodes.forEach((n) => {
			if (typeof n === 'string') {
				this._textContent += n;
			} else if (n) {
				this.appendChild(n);
			}
		});
	}

	focus() {
		this.focusedCount += 1;
		this.ownerDocument.activeElement = this;
	}

	setCustomValidity(message) {
		this.customValidity = String(message || '');
	}

	addEventListener(type, fn, opts) {
		const capture =
			typeof opts === 'boolean' ? opts : Boolean(opts?.capture);
		const list = this.listeners.get(type) || [];
		const entry = { fn, capture };
		list.push(entry);
		this.listeners.set(type, list);
		if (opts?.signal) {
			opts.signal.addEventListener('abort', () => {
				const arr = this.listeners.get(type) || [];
				const idx = arr.indexOf(entry);
				if (idx !== -1) {
					arr.splice(idx, 1);
				}
			});
		}
	}

	dispatchEvent(event) {
		if (!event.target) {
			event.target = this;
		}
		const chain = [];
		let cur = this;
		while (cur) {
			chain.push(cur);
			cur = cur.parentElement;
		}
		chain.push(this.ownerDocument);
		const captureChain = [...chain].reverse();
		for (const node of captureChain) {
			if (event._stopped) {
				break;
			}
			const list = [...(node.listeners.get(event.type) || [])].filter(
				(e) => e.capture
			);
			for (const entry of list) {
				if (event._immediateStopped) {
					break;
				}
				entry.fn.call(node, event);
			}
		}
		for (const node of chain) {
			if (event._stopped) {
				break;
			}
			const list = [...(node.listeners.get(event.type) || [])].filter(
				(e) => !e.capture
			);
			for (const entry of list) {
				if (event._immediateStopped) {
					break;
				}
				entry.fn.call(node, event);
			}
			if (!event.bubbles) {
				break;
			}
		}
		return !event.defaultPrevented;
	}

	matches(selector) {
		return selector
			.split(',')
			.map((s) => s.trim())
			.filter(Boolean)
			.some((part) => this._matchesSimple(part));
	}

	_matchesSimple(selector) {
		if (selector.startsWith(':scope > ')) {
			return this._matchesSimple(selector.slice(':scope > '.length));
		}
		let rest = selector;
		const tagMatch = rest.match(/^[a-zA-Z0-9-]+/);
		if (tagMatch) {
			if (this.tagName !== tagMatch[0].toUpperCase()) {
				return false;
			}
			rest = rest.slice(tagMatch[0].length);
		}
		while (rest.length > 0) {
			if (rest.startsWith('#')) {
				const m = rest.match(/^#([A-Za-z0-9_-]+)/);
				if (!m || this.id !== m[1]) {
					return false;
				}
				rest = rest.slice(m[0].length);
			} else if (rest.startsWith('.')) {
				const m = rest.match(/^\.([A-Za-z0-9_-]+)/);
				if (!m || !this.classList.contains(m[1])) {
					return false;
				}
				rest = rest.slice(m[0].length);
			} else if (rest.startsWith('[')) {
				const m = rest.match(/^\[([^=\]]+)(?:="([^"]*)")?\]/);
				if (!m) {
					return false;
				}
				const attr = m[1];
				const expected = m[2];
				if (expected === undefined) {
					if (!this.hasAttribute(attr)) {
						return false;
					}
				} else if (this.getAttribute(attr) !== expected) {
					return false;
				}
				rest = rest.slice(m[0].length);
			} else if (rest.startsWith(':not(')) {
				const close = rest.indexOf(')');
				const inner = rest.slice(5, close);
				if (this._matchesSimple(inner)) {
					return false;
				}
				rest = rest.slice(close + 1);
			} else {
				return false;
			}
		}
		return true;
	}

	closest(selector) {
		let cur = this;
		while (cur) {
			if (cur.matches(selector)) {
				return cur;
			}
			cur = cur.parentElement;
		}
		return null;
	}

	querySelectorAll(selector) {
		const results = [];
		const walk = (node) => {
			for (const child of node.children) {
				if (child.matches(selector)) {
					results.push(child);
				}
				walk(child);
			}
		};
		walk(this);
		return results;
	}

	querySelector(selector) {
		return this.querySelectorAll(selector)[0] || null;
	}
}

function makeEvent(
	type,
	{ bubbles = true, submitter = null, detail = null } = {}
) {
	return {
		type,
		bubbles,
		submitter,
		detail,
		defaultPrevented: false,
		_stopped: false,
		_immediateStopped: false,
		preventDefault() {
			this.defaultPrevented = true;
		},
		stopPropagation() {
			this._stopped = true;
		},
		stopImmediatePropagation() {
			this._immediateStopped = true;
		},
	};
}

function createHarness(mode) {
	const root = new FakeNode('div', null);
	const announcements = [];
	const doc = {
		readyState: 'complete',
		activeElement: null,
		listeners: new Map(),
		createElement(tag) {
			return new FakeNode(tag, doc);
		},
		createElementNS(_ns, tag) {
			return new FakeNode(tag, doc);
		},
		createTextNode(text) {
			const node = new FakeNode('#text', doc);
			node._textContent = String(text);
			return node;
		},
		getElementById(id) {
			return root.querySelector('#' + id);
		},
		querySelector(selector) {
			return root.querySelector(selector);
		},
		querySelectorAll(selector) {
			return root.querySelectorAll(selector);
		},
		addEventListener(type, fn, opts) {
			const capture =
				typeof opts === 'boolean' ? opts : Boolean(opts?.capture);
			const list = doc.listeners.get(type) || [];
			const entry = { fn, capture };
			list.push(entry);
			doc.listeners.set(type, list);
			if (opts?.signal) {
				opts.signal.addEventListener('abort', () => {
					const arr = doc.listeners.get(type) || [];
					const idx = arr.indexOf(entry);
					if (idx !== -1) {
						arr.splice(idx, 1);
					}
				});
			}
		},
	};
	root.ownerDocument = doc;

	const form = doc.createElement('form');
	form.id =
		mode === 'create'
			? 'ran-booster-package-create-form'
			: 'ran-booster-package-edit-form';
	if (mode === 'create') {
		form.setAttribute('novalidate', '');
		form.setAttribute('data-ran-booster-package-create', '1');
	}
	form.elements = [];
	root.appendChild(form);

	const repoField = doc.createElement('div');
	repoField.className = 'ran-booster-settings-field';
	const repoInput = doc.createElement('input');
	repoInput.id = 'ran-booster-repository-name';
	repoInput.className = 'regular-text ran-booster-repository-input';
	repoInput.setAttribute('name', 'ran_booster[repository]');
	repoInput.setAttribute(
		'aria-describedby',
		mode === 'create'
			? 'ran-booster-repository-name-help'
			: 'ran-booster-repository-fixed-description'
	);
	repoInput.form = form;
	repoInput.readOnly = mode === 'edit';
	repoInput.value = mode === 'edit' ? 'owner/example' : '';
	form.elements.push(repoInput);
	repoField.appendChild(repoInput);

	let repoError = null;
	let repoHelp = null;
	let lookupBtn = null;
	if (mode === 'create') {
		lookupBtn = doc.createElement('button');
		lookupBtn.type = 'submit';
		lookupBtn.setAttribute('data-ran-booster-repository-lookup', '');
		lookupBtn.form = form;
		repoField.appendChild(lookupBtn);

		repoError = doc.createElement('p');
		repoError.id = 'ran-booster-repository-name-error';
		repoError.className =
			'ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid';
		repoError.setAttribute('data-ran-booster-field-error', 'repository');
		repoError.hidden = true;
		repoError.appendChild(doc.createElement('span'));
		repoField.appendChild(repoError);

		repoHelp = doc.createElement('p');
		repoHelp.id = 'ran-booster-repository-name-help';
		repoHelp.className = 'description';
		repoField.appendChild(repoHelp);
	}
	form.appendChild(repoField);

	// Branch & Subdirectory inside disclosure (outside form on Edit, linked via form attribute).
	const disclosureHost = doc.createElement('div');
	disclosureHost.setAttribute(
		'data-ran-booster-ui-disclosure',
		mode === 'create'
			? 'package-branch-advanced'
			: 'package-branch-settings'
	);
	const details = doc.createElement('details');
	details.id =
		mode === 'create'
			? 'ran-booster-branch-advanced-disclosure'
			: 'ran-booster-branch-settings-disclosure';
	details.open = false;
	disclosureHost.appendChild(details);

	const branchField = doc.createElement('div');
	branchField.className = 'ran-booster-settings-field';
	branchField.setAttribute('data-ran-booster-branch-field', '');
	const branchRow = doc.createElement('div');
	branchRow.className = 'ran-booster-branch-field__row';
	const branchInput = doc.createElement('input');
	branchInput.id = 'ran-booster-repository-branch';
	branchInput.className = 'regular-text ran-booster-branch-input';
	branchInput.setAttribute('name', 'ran_booster[branch]');
	branchInput.setAttribute(
		'aria-describedby',
		'ran-booster-repository-branch-help'
	);
	branchInput.form = form;
	if (mode === 'edit') {
		branchInput.setAttribute('form', 'ran-booster-package-edit-form');
		branchInput.value = 'main';
	}
	form.elements.push(branchInput);
	branchRow.appendChild(branchInput);
	const branchLookupBtn = doc.createElement('button');
	branchLookupBtn.type = 'submit';
	branchLookupBtn.setAttribute('data-ran-booster-branch-lookup', '');
	branchLookupBtn.form = form;
	branchRow.appendChild(branchLookupBtn);
	branchField.appendChild(branchRow);

	const branchHelp = doc.createElement('p');
	branchHelp.id = 'ran-booster-repository-branch-help';
	branchHelp.className = 'description';
	branchField.appendChild(branchHelp);

	if (mode === 'edit') {
		const preview = doc.createElement('div');
		preview.setAttribute('data-ran-booster-branch-change-preview', '');
		preview.setAttribute('data-ran-booster-saved-branch', 'main');
		preview.setAttribute('data-ran-booster-saved-subdirectory', '');
		preview.hidden = true;
		branchField.appendChild(preview);
	}
	details.appendChild(branchField);

	const subdirField = doc.createElement('div');
	subdirField.className = 'ran-booster-settings-field';
	const subdirInput = doc.createElement('input');
	subdirInput.id = 'ran-booster-repository-subdirectory';
	subdirInput.className = 'regular-text ran-booster-subdirectory-input';
	subdirInput.setAttribute('name', 'ran_booster[subdirectory]');
	subdirInput.setAttribute(
		'aria-describedby',
		'ran-booster-repository-subdirectory-help'
	);
	subdirInput.form = form;
	if (mode === 'edit') {
		subdirInput.setAttribute('form', 'ran-booster-package-edit-form');
	}
	form.elements.push(subdirInput);
	subdirField.appendChild(subdirInput);

	const subdirHelp = doc.createElement('p');
	subdirHelp.id = 'ran-booster-repository-subdirectory-help';
	subdirHelp.className = 'description';
	subdirField.appendChild(subdirHelp);
	details.appendChild(subdirField);

	if (mode === 'create') {
		form.appendChild(disclosureHost);
	} else {
		root.appendChild(disclosureHost);
	}

	const saveBtn = doc.createElement('button');
	saveBtn.type = 'submit';
	saveBtn.id = 'ran-booster-package-settings-save';
	saveBtn.setAttribute('data-ran-booster-package-settings-save', '');
	saveBtn.setAttribute('form', 'ran-booster-package-edit-form');
	saveBtn.form = form;
	if (mode === 'edit') {
		root.appendChild(saveBtn);
	}

	const win = {
		document: doc,
		location: { href: 'https://example.test/wp-admin/admin.php' },
		ranBoosterRepoPicker: { providers: [] },
		ranBoosterAnnounce(message, politeness) {
			announcements.push({ message, politeness });
		},
		ranBoosterNotice: {
			create(intent) {
				const host = doc.createElement('div');
				host.className = `notice notice-${intent} inline ran-wp-ui-notice is-${intent}`;
				const content = doc.createElement('div');
				content.setAttribute('data-ran-booster-ui-notice-content', '');
				host.appendChild(content);
				return { host, content };
			},
		},
		CustomEvent: function CustomEvent(type, init) {
			return makeEvent(type, {
				bubbles: Boolean(init?.bubbles),
				detail: init?.detail ?? null,
			});
		},
		Event: function Event(type, init) {
			return makeEvent(type, { bubbles: Boolean(init?.bubbles) });
		},
		URL,
		URLSearchParams,
		AbortController,
		queueMicrotask,
	};

	const context = vm.createContext({
		window: win,
		document: doc,
		wp: {
			i18n: {
				__: (text) => text,
				_n: (s, p, n) => (n === 1 ? s : p),
				_x: (text) => text,
				sprintf: (fmt, ...args) => {
					let i = 0;
					return fmt.replace(/%(?:\d+\$)?[sd]/g, () =>
						String(args[i++] ?? '')
					);
				},
			},
		},
		URL,
		URLSearchParams,
		AbortController,
		Event: win.Event,
		CustomEvent: win.CustomEvent,
		WeakMap,
	});

	vm.runInContext(pickerSource, context);

	return {
		doc,
		root,
		form,
		repoInput,
		repoError,
		repoHelp,
		lookupBtn,
		details,
		branchField,
		branchInput,
		branchHelp,
		branchLookupBtn,
		subdirField,
		subdirInput,
		subdirHelp,
		saveBtn,
		announcements,
	};
}

test('create form empty repository submit blocks submit, shows ValidityIndicator above help, focuses Repository, and clears on input', () => {
	const h = createHarness('create');
	const submit = makeEvent('submit');
	h.form.dispatchEvent(submit);

	assert.equal(submit.defaultPrevented, true);
	assert.equal(h.repoError.hidden, false);
	assert.equal(
		h.repoError.textContent,
		'Enter a repository in owner/repo format.'
	);
	assert.equal(h.repoInput.getAttribute('aria-invalid'), 'true');
	assert.equal(
		h.repoInput.getAttribute('aria-describedby'),
		'ran-booster-repository-name-error ran-booster-repository-name-help'
	);
	assert.equal(h.doc.activeElement, h.repoInput);
	assert.equal(h.announcements.length, 1);
	assert.equal(h.announcements[0].politeness, 'assertive');

	// Typing into Repository clears the error and restores help aria-describedby.
	h.repoInput.value = 'owner/demo';
	h.repoInput.dispatchEvent(makeEvent('input'));
	assert.equal(h.repoError.hidden, true);
	assert.equal(h.repoInput.getAttribute('aria-invalid'), null);
	assert.equal(
		h.repoInput.getAttribute('aria-describedby'),
		'ran-booster-repository-name-help'
	);
});

test('create form invalid Branch and Subdirectory submit opens disclosure, renders ValidityIndicators above help, shows multi-field summary, focuses first invalid field, and clears on input', () => {
	const h = createHarness('create');
	h.repoInput.value = 'owner/demo';
	h.branchInput.value = 'bad..branch';
	h.subdirInput.value = '../escape';

	const submit = makeEvent('submit');
	h.form.dispatchEvent(submit);

	assert.equal(submit.defaultPrevented, true);
	assert.equal(h.details.open, true);

	const branchErr = h.doc.getElementById(
		'ran-booster-repository-branch-error'
	);
	const subdirErr = h.doc.getElementById(
		'ran-booster-repository-subdirectory-error'
	);
	assert.ok(branchErr);
	assert.ok(subdirErr);
	assert.equal(branchErr.hidden, false);
	assert.equal(subdirErr.hidden, false);
	assert.equal(branchErr.textContent, 'Enter a valid branch name.');
	assert.match(subdirErr.textContent, /repository-relative subdirectory/);

	// Both ValidityIndicators sit directly above their respective help text.
	assert.ok(
		h.branchField.children.indexOf(branchErr) <
			h.branchField.children.indexOf(h.branchHelp)
	);
	assert.ok(
		h.subdirField.children.indexOf(subdirErr) <
			h.subdirField.children.indexOf(h.subdirHelp)
	);

	assert.equal(h.branchInput.getAttribute('aria-invalid'), 'true');
	assert.equal(
		h.branchInput.getAttribute('aria-describedby'),
		'ran-booster-repository-branch-error ran-booster-repository-branch-help'
	);
	assert.equal(h.subdirInput.getAttribute('aria-invalid'), 'true');
	assert.equal(
		h.subdirInput.getAttribute('aria-describedby'),
		'ran-booster-repository-subdirectory-error ran-booster-repository-subdirectory-help'
	);

	// Focus lands on the first invalid field (Branch) and summary notice lists both fields.
	assert.equal(h.doc.activeElement, h.branchInput);
	const summary = h.doc.getElementById('ran-booster-package-error-summary');
	assert.ok(summary);
	assert.equal(summary.hidden, false);
	const links = summary.querySelectorAll('a');
	assert.equal(links.length, 2);
	assert.equal(links[0].href, '#ran-booster-repository-branch');
	assert.equal(links[1].href, '#ran-booster-repository-subdirectory');

	// Editing Branch clears Branch error and hides multi-field summary (<=1 remaining).
	h.branchInput.value = 'main';
	h.branchInput.dispatchEvent(makeEvent('input'));
	assert.equal(branchErr.hidden, true);
	assert.equal(h.branchInput.getAttribute('aria-invalid'), null);
	assert.equal(
		h.branchInput.getAttribute('aria-describedby'),
		'ran-booster-repository-branch-help'
	);
	assert.equal(summary.hidden, true);

	// Editing Subdirectory clears Subdirectory error too.
	h.subdirInput.value = 'plugins/demo';
	h.subdirInput.dispatchEvent(makeEvent('change'));
	assert.equal(subdirErr.hidden, true);
	assert.equal(h.subdirInput.getAttribute('aria-invalid'), null);
	assert.equal(
		h.subdirInput.getAttribute('aria-describedby'),
		'ran-booster-repository-subdirectory-help'
	);
});

test('create form lookup and branch-lookup submitters bypass form submit validation', () => {
	const h = createHarness('create');
	h.repoInput.value = '';
	const lookupSubmit = makeEvent('submit', { submitter: h.lookupBtn });
	h.form.dispatchEvent(lookupSubmit);
	assert.equal(lookupSubmit.defaultPrevented, false);

	const branchLookupSubmit = makeEvent('submit', {
		submitter: h.branchLookupBtn,
	});
	h.form.dispatchEvent(branchLookupSubmit);
	assert.equal(branchLookupSubmit.defaultPrevented, false);
});

test('edit form Save click and htmx:beforeRequest validate Branch and Subdirectory, open disclosure, render ValidityIndicators, and leave valid branch switches untouched', () => {
	const h = createHarness('edit');
	h.branchInput.value = 'bad branch';
	h.subdirInput.value = '/leading/slash';

	const click = makeEvent('click');
	h.saveBtn.dispatchEvent(click);

	assert.equal(click.defaultPrevented, true);
	assert.equal(h.details.open, true);
	const branchErr = h.doc.getElementById(
		'ran-booster-repository-branch-error'
	);
	const subdirErr = h.doc.getElementById(
		'ran-booster-repository-subdirectory-error'
	);
	assert.ok(branchErr && !branchErr.hidden);
	assert.ok(subdirErr && !subdirErr.hidden);
	assert.equal(h.branchInput.getAttribute('aria-invalid'), 'true');
	assert.equal(h.subdirInput.getAttribute('aria-invalid'), 'true');
	assert.equal(h.doc.activeElement, h.branchInput);

	// htmx:beforeRequest is also blocked while invalid.
	const htmxBefore = makeEvent('htmx:beforeRequest', {
		detail: { elt: h.saveBtn },
	});
	h.saveBtn.dispatchEvent(htmxBefore);
	assert.equal(htmxBefore.defaultPrevented, true);

	// Fixing to a valid changed branch + valid subdirectory allows Save & #1680 flow to proceed.
	h.branchInput.value = 'develop';
	h.branchInput.dispatchEvent(makeEvent('input'));
	h.subdirInput.value = 'plugins/demo';
	h.subdirInput.dispatchEvent(makeEvent('input'));

	const validClick = makeEvent('click');
	h.saveBtn.dispatchEvent(validClick);
	assert.equal(validClick.defaultPrevented, false);

	const validHtmx = makeEvent('htmx:beforeRequest', {
		detail: { elt: h.saveBtn },
	});
	h.saveBtn.dispatchEvent(validHtmx);
	assert.equal(validHtmx.defaultPrevented, false);
});
