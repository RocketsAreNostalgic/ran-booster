import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const pickerSource = fs.readFileSync(
	new URL('../../assets/ran-booster-repository-picker.js', import.meta.url),
	'utf8'
);
const releaseManagementSource = fs.readFileSync(
	new URL('../../assets/ran-booster-release-management.js', import.meta.url),
	'utf8'
);
const enhancedMutationsSource = fs.readFileSync(
	new URL('../../assets/ran-booster-enhanced-mutations.js', import.meta.url),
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
		this.checked = false;
		this.required = false;
		this.isConnected = true;
		this.style = {};
		this.focusedCount = 0;
		this.customValidity = '';
		this._textContent = '';
	}

	get parentNode() {
		return this.parentElement;
	}

	get href() {
		return this.attributes.get('href') || '';
	}

	set href(val) {
		this.attributes.set('href', String(val));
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
		if (name.startsWith('data-')) {
			const camel = name
				.slice(5)
				.replace(/-([a-z])/g, (_m, ch) => ch.toUpperCase());
			this.dataset[camel] = String(val);
		}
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

	append(...nodes) {
		nodes.forEach((n) => {
			if (typeof n === 'string') {
				this._textContent += n;
			} else if (n) {
				this.appendChild(n);
			}
		});
	}

	contains(other) {
		let cur = other;
		while (cur) {
			if (cur === this) {
				return true;
			}
			cur = cur.parentElement;
		}
		return false;
	}

	scrollIntoView() {}

	click() {
		const ev = makeEvent('click', { bubbles: true });
		this.dispatchEvent(ev);
		return ev;
	}

	getClientRects() {
		return this.hidden ? [] : [{ width: 10, height: 10 }];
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

	removeEventListener(type, fn, opts) {
		const capture =
			typeof opts === 'boolean' ? opts : Boolean(opts?.capture);
		const list = this.listeners.get(type) || [];
		const idx = list.findIndex((e) => e.fn === fn && e.capture === capture);
		if (idx !== -1) {
			list.splice(idx, 1);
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
		if (this.ownerDocument?.defaultView) {
			chain.push(this.ownerDocument.defaultView);
		}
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
		listeners: new Map(),
		scrollY: 0,
		scrollTo(_x, y) {
			win.scrollY = y;
		},
		requestAnimationFrame(fn) {
			fn();
		},
		addEventListener(type, fn, opts) {
			const capture =
				typeof opts === 'boolean' ? opts : Boolean(opts?.capture);
			const list = win.listeners.get(type) || [];
			const entry = { fn, capture };
			list.push(entry);
			win.listeners.set(type, list);
			if (opts?.signal) {
				opts.signal.addEventListener('abort', () => {
					const arr = win.listeners.get(type) || [];
					const idx = arr.indexOf(entry);
					if (idx !== -1) {
						arr.splice(idx, 1);
					}
				});
			}
		},
		removeEventListener(type, fn, opts) {
			const capture =
				typeof opts === 'boolean' ? opts : Boolean(opts?.capture);
			const list = win.listeners.get(type) || [];
			const idx = list.findIndex(
				(e) => e.fn === fn && e.capture === capture
			);
			if (idx !== -1) {
				list.splice(idx, 1);
			}
		},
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

	doc.defaultView = win;
	doc.body = root;
	doc.documentElement = root;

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
		win,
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

test('create form allows provider-neutral opaque repository locator while still rejecting empty or control-char inputs', () => {
	const h = createHarness('create');

	h.repoInput.value = 'repository-42';
	const opaqueSubmit = makeEvent('submit');
	h.form.dispatchEvent(opaqueSubmit);
	assert.equal(opaqueSubmit.defaultPrevented, false);
	assert.equal(h.repoError.hidden, true);
	assert.equal(h.repoInput.getAttribute('aria-invalid'), null);

	for (const bad of ['', '   ', 'owner/repo\n', 'a'.repeat(513)]) {
		h.repoInput.value = bad;
		const badSubmit = makeEvent('submit');
		h.form.dispatchEvent(badSubmit);
		assert.equal(badSubmit.defaultPrevented, true);
		assert.equal(h.repoError.hidden, false);
		assert.equal(h.repoInput.getAttribute('aria-invalid'), 'true');
	}
});

test('create form prunes cleared field entries from the multi-field summary before hiding it', () => {
	const h = createHarness('create');
	h.repoInput.value = '';
	h.branchInput.value = 'bad..branch';
	h.subdirInput.value = '../escape';

	const submit = makeEvent('submit');
	h.form.dispatchEvent(submit);
	assert.equal(submit.defaultPrevented, true);

	const summary = h.doc.getElementById('ran-booster-package-error-summary');
	assert.ok(summary && !summary.hidden);
	assert.deepEqual(
		summary.querySelectorAll('a').map((a) => a.getAttribute('href')),
		[
			'#ran-booster-repository-name',
			'#ran-booster-repository-branch',
			'#ran-booster-repository-subdirectory',
		]
	);

	// Editing Repository removes its <li> from the summary while keeping the remaining two visible.
	h.repoInput.value = 'owner/demo';
	h.repoInput.dispatchEvent(makeEvent('input'));
	assert.equal(summary.hidden, false);
	assert.deepEqual(
		summary.querySelectorAll('a').map((a) => a.getAttribute('href')),
		[
			'#ran-booster-repository-branch',
			'#ran-booster-repository-subdirectory',
		]
	);

	// Editing Branch leaves <=1 invalid field, so the summary hides and aria-describedby clears.
	h.branchInput.value = 'main';
	h.branchInput.dispatchEvent(makeEvent('input'));
	assert.equal(summary.hidden, true);
	assert.equal(h.form.getAttribute('aria-describedby'), null);
});

test('create form switching to Releases ignores stale invalid Branch input in hidden Branch pane while still validating Repository', () => {
	const h = createHarness('create');
	const branchChoice = h.doc.createElement('button');
	branchChoice.type = 'button';
	branchChoice.setAttribute('data-ran-booster-source-choice', 'branch');
	branchChoice.setAttribute('aria-pressed', 'true');
	const releaseChoice = h.doc.createElement('button');
	releaseChoice.type = 'button';
	releaseChoice.setAttribute(
		'data-ran-booster-source-choice',
		'release_asset'
	);
	releaseChoice.setAttribute('aria-pressed', 'false');
	const branchPane = h.doc.createElement('div');
	branchPane.setAttribute('data-ran-booster-source-pane', 'branch');
	branchPane.appendChild(h.details.parentElement);
	h.form.append(branchChoice, releaseChoice, branchPane);

	// Enter an invalid branch while Branch is selected, then switch to Releases.
	h.repoInput.value = 'owner/demo';
	h.branchInput.value = 'bad..branch';
	const branchSubmit = makeEvent('submit');
	h.form.dispatchEvent(branchSubmit);
	assert.equal(branchSubmit.defaultPrevented, true);

	branchChoice.setAttribute('aria-pressed', 'false');
	releaseChoice.setAttribute('aria-pressed', 'true');
	branchPane.hidden = true;
	h.form.dispatchEvent(
		makeEvent('ran-booster:package-source-changed', {
			detail: { source: 'release_asset' },
		})
	);

	// Stale branch error is cleared and Releases submission succeeds.
	const branchErr = h.doc.getElementById(
		'ran-booster-repository-branch-error'
	);
	assert.equal(branchErr?.hidden, true);
	const releaseSubmit = makeEvent('submit');
	h.form.dispatchEvent(releaseSubmit);
	assert.equal(releaseSubmit.defaultPrevented, false);

	// Empty Repository is still rejected even when Releases is active.
	h.repoInput.value = '';
	const emptyRepoReleaseSubmit = makeEvent('submit');
	h.form.dispatchEvent(emptyRepoReleaseSubmit);
	assert.equal(emptyRepoReleaseSubmit.defaultPrevented, true);
	assert.equal(h.repoError.hidden, false);
});

test('two-asset load order: invalid Edit fields stop BEFORE #1680 preflight and busy state when release-management loads first, while valid branch switch still opens modal and submits', async () => {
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
		removeEventListener(type, fn, opts) {
			const capture =
				typeof opts === 'boolean' ? opts : Boolean(opts?.capture);
			const list = doc.listeners.get(type) || [];
			const idx = list.findIndex(
				(e) => e.fn === fn && e.capture === capture
			);
			if (idx !== -1) {
				list.splice(idx, 1);
			}
		},
	};
	root.ownerDocument = doc;
	doc.body = root;
	doc.documentElement = root;

	const form = doc.createElement('form');
	form.id = 'ran-booster-package-edit-form';
	form.elements = [];
	let confirmedSubmissions = 0;
	form.requestSubmit = () => {
		const submitEvent = makeEvent('submit', { bubbles: true });
		form.dispatchEvent(submitEvent);
		if (!submitEvent.defaultPrevented) {
			confirmedSubmissions += 1;
		}
	};
	form.submit = () => {
		confirmedSubmissions += 1;
	};

	const mkHidden = (name, value) => {
		const input = doc.createElement('input');
		input.name = name;
		input.setAttribute('name', name);
		input.value = value;
		input.form = form;
		form.elements.push(input);
		form.appendChild(input);
		return input;
	};
	mkHidden('ran_booster[provider]', 'gh');
	mkHidden('ran_booster[repository]', 'owner/repo');
	mkHidden('ran_booster[file]', 'example/example.php');
	mkHidden('ran_booster[expected_source_revision]', '4');

	const policySelect = doc.createElement('select');
	policySelect.className = 'ran-booster-deployment-policy-input';
	policySelect.name = 'ran_booster[deployment_policy]';
	policySelect.setAttribute('name', 'ran_booster[deployment_policy]');
	policySelect.value = 'manual';
	policySelect.form = form;
	form.elements.push(policySelect);
	form.appendChild(policySelect);

	const disclosureHost = doc.createElement('div');
	disclosureHost.setAttribute(
		'data-ran-booster-ui-disclosure',
		'package-branch-settings'
	);
	const details = doc.createElement('details');
	details.id = 'ran-booster-branch-settings-disclosure';
	details.open = false;
	disclosureHost.appendChild(details);

	const branchField = doc.createElement('div');
	branchField.className = 'ran-booster-settings-field';
	branchField.setAttribute('data-ran-booster-branch-field', '');
	branchField.setAttribute('data-ran-booster-branch-context', 'edit');
	branchField.setAttribute('data-ran-booster-branch-package-type', 'plugin');

	const branchInput = doc.createElement('input');
	branchInput.id = 'ran-booster-repository-branch';
	branchInput.className = 'regular-text ran-booster-branch-input';
	branchInput.name = 'ran_booster[branch]';
	branchInput.setAttribute('name', 'ran_booster[branch]');
	branchInput.setAttribute('form', form.id);
	branchInput.setAttribute(
		'aria-describedby',
		'ran-booster-repository-branch-help'
	);
	branchInput.form = form;
	branchInput.value = 'bad..branch';
	form.elements.push(branchInput);

	const branchHelp = doc.createElement('p');
	branchHelp.id = 'ran-booster-repository-branch-help';
	branchHelp.className = 'description';

	const preview = doc.createElement('div');
	preview.setAttribute('data-ran-booster-branch-change-preview', '');
	preview.setAttribute('data-ran-booster-saved-branch', 'main');
	preview.setAttribute('data-ran-booster-branch-paused', '0');
	preview.setAttribute('data-ran-booster-branch-working-copy', '0');
	preview.setAttribute('data-ran-booster-branch-policy-disabled', '0');

	const switchBtn = doc.createElement('button');
	switchBtn.type = 'submit';
	switchBtn.name = 'ran_booster[switch_branch]';
	switchBtn.setAttribute('name', 'ran_booster[switch_branch]');
	switchBtn.setAttribute('data-ran-booster-branch-switch-trigger', '');
	switchBtn.setAttribute('form', form.id);
	switchBtn.form = form;
	switchBtn.textContent = 'Switch branch';

	branchField.append(branchInput, branchHelp, preview, switchBtn);
	details.appendChild(branchField);

	const subdirField = doc.createElement('div');
	subdirField.className = 'ran-booster-settings-field';
	const subdirInput = doc.createElement('input');
	subdirInput.id = 'ran-booster-repository-subdirectory';
	subdirInput.className = 'regular-text ran-booster-subdirectory-input';
	subdirInput.name = 'ran_booster[subdirectory]';
	subdirInput.setAttribute('name', 'ran_booster[subdirectory]');
	subdirInput.setAttribute('form', form.id);
	subdirInput.setAttribute(
		'aria-describedby',
		'ran-booster-repository-subdirectory-help'
	);
	subdirInput.form = form;
	subdirInput.value = '';
	form.elements.push(subdirInput);
	const subdirHelp = doc.createElement('p');
	subdirHelp.id = 'ran-booster-repository-subdirectory-help';
	subdirHelp.className = 'description';
	subdirField.append(subdirInput, subdirHelp);
	details.appendChild(subdirField);

	const saveBtn = doc.createElement('button');
	saveBtn.type = 'submit';
	saveBtn.id = 'ran-booster-package-settings-save';
	saveBtn.setAttribute('data-ran-booster-package-settings-save', '');
	saveBtn.setAttribute('form', form.id);
	saveBtn.form = form;
	saveBtn.textContent = 'Save changes';

	const dialogHost = doc.createElement('div');
	dialogHost.hidden = true;
	dialogHost.setAttribute('data-ran-booster-branch-switch-dialog-host', '');

	root.append(form, disclosureHost, saveBtn, dialogHost);

	const fetchCalls = [];
	const dialogs = [];
	const win = {
		document: doc,
		listeners: new Map(),
		scrollY: 0,
		location: { href: 'https://example.test/wp-admin/admin.php' },
		addEventListener(type, fn, opts) {
			const capture =
				typeof opts === 'boolean' ? opts : Boolean(opts?.capture);
			const list = win.listeners.get(type) || [];
			const entry = { fn, capture };
			list.push(entry);
			win.listeners.set(type, list);
			if (opts?.signal) {
				opts.signal.addEventListener('abort', () => {
					const arr = win.listeners.get(type) || [];
					const idx = arr.indexOf(entry);
					if (idx !== -1) {
						arr.splice(idx, 1);
					}
				});
			}
		},
		removeEventListener(type, fn, opts) {
			const capture =
				typeof opts === 'boolean' ? opts : Boolean(opts?.capture);
			const list = win.listeners.get(type) || [];
			const idx = list.findIndex(
				(e) => e.fn === fn && e.capture === capture
			);
			if (idx !== -1) {
				list.splice(idx, 1);
			}
		},
		ranBoosterRepoPicker: {
			providers: [],
			ajaxUrl: '/wp-admin/admin-ajax.php',
			branchSwitchPreflightAction: 'ran_booster_branch_switch_preflight',
			branchNonce: 'branch-nonce',
		},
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
		ranBoosterOpenDialog(_trigger, body, options) {
			const handle = {
				closed: false,
				body,
				options,
				close() {
					this.closed = true;
					options.onClose?.();
				},
			};
			dialogs.push(handle);
			return handle;
		},
		async fetch(url, init) {
			fetchCalls.push({ url, init });
			return {
				ok: true,
				async json() {
					return {
						success: true,
						data: {
							current_branch: 'main',
							target_branch: branchInput.value.trim(),
							commit: 'abcdef1234567890abcdef1234567890abcdef12',
							short_commit: 'abcdef1',
							subdirectory: subdirInput.value.trim(),
							confirm_nonce: 'confirm-nonce-1',
							resets_to_manual: false,
							subdirectory_unverified: false,
						},
					};
				},
			};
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
		setTimeout,
		clearTimeout,
	};
	doc.defaultView = win;

	const wp = {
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
	};
	win.wp = wp;

	const context = vm.createContext({
		window: win,
		document: doc,
		wp,
		fetch: win.fetch,
		URL,
		URLSearchParams,
		FormData,
		AbortController,
		Event: win.Event,
		CustomEvent: win.CustomEvent,
		WeakMap,
		WeakSet,
		Map,
		Set,
		Promise,
		queueMicrotask,
		setTimeout,
		clearTimeout,
	});

	// Load in exact real-page order: release-management FIRST, repository-picker SECOND.
	vm.runInContext(releaseManagementSource, context);
	vm.runInContext(pickerSource, context);

	// 1. Save click with invalid Branch stops BEFORE #1680 preflight or busy state.
	const badSaveClick = saveBtn.click();
	assert.equal(badSaveClick.defaultPrevented, true);
	assert.equal(fetchCalls.length, 0);
	assert.equal(saveBtn.getAttribute('aria-busy'), null);
	assert.equal(details.open, true);
	assert.equal(branchInput.getAttribute('aria-invalid'), 'true');
	assert.equal(doc.activeElement, branchInput);

	// 2. Explicit Switch branch button click stops BEFORE #1680 preflight or busy state.
	const badSwitchClick = switchBtn.click();
	assert.equal(badSwitchClick.defaultPrevented, true);
	assert.equal(fetchCalls.length, 0);
	assert.equal(switchBtn.getAttribute('aria-busy'), null);

	// 3. htmx:beforeRequest on Save stops BEFORE #1680 preflight.
	const badHtmx = makeEvent('htmx:beforeRequest', {
		detail: { elt: saveBtn },
	});
	saveBtn.dispatchEvent(badHtmx);
	assert.equal(badHtmx.defaultPrevented, true);
	assert.equal(fetchCalls.length, 0);

	// 4. Direct form submit (including with explicit switch trigger submitter) stops BEFORE #1680 preflight.
	const badDirectSubmit = makeEvent('submit', { submitter: switchBtn });
	form.dispatchEvent(badDirectSubmit);
	assert.equal(badDirectSubmit.defaultPrevented, true);
	assert.equal(fetchCalls.length, 0);

	// 5. Invalid Subdirectory with valid changed Branch ALSO stops BEFORE #1680 preflight.
	branchInput.value = 'develop';
	branchInput.dispatchEvent(makeEvent('input'));
	subdirInput.value = '../escape';
	const badSubdirSaveClick = saveBtn.click();
	assert.equal(badSubdirSaveClick.defaultPrevented, true);
	assert.equal(fetchCalls.length, 0);
	assert.equal(subdirInput.getAttribute('aria-invalid'), 'true');
	assert.equal(doc.activeElement, subdirInput);

	// 6. Fixing Subdirectory lets a valid changed branch reach #1680 preflight, open modal, and submit on confirm.
	subdirInput.value = 'packages/plugin';
	subdirInput.dispatchEvent(makeEvent('input'));
	const validSaveClick = saveBtn.click();
	assert.equal(validSaveClick.defaultPrevented, true);
	await new Promise((resolve) => setTimeout(resolve, 0));
	assert.equal(fetchCalls.length, 1);
	assert.equal(dialogs.length, 1);

	const consent = dialogs[0].body.querySelector(
		'[data-ran-booster-switch-consent]'
	);
	const confirmBtn = dialogs[0].options.footer.querySelector(
		'[data-ran-booster-branch-switch-dialog-confirm]'
	);
	assert.ok(consent && confirmBtn);
	consent.checked = true;
	consent.dispatchEvent(makeEvent('change'));
	confirmBtn.click();
	await new Promise((resolve) => setTimeout(resolve, 0));
	assert.equal(confirmedSubmissions, 1);
});

test('enhanced mutations swaps HTTP 400 Edit field-validation errors, opens disclosure, moves focus to first invalid field, respects focus ownership, and keeps non-field 400 on notice path', () => {
	function runEnhancedEdit400({
		validationFailedAttr = true,
		focusOutsideBeforeSwap = false,
	} = {}) {
		const root = new FakeNode('div', null);
		const announcements = [];
		const doc = {
			readyState: 'complete',
			activeElement: null,
			listeners: new Map(),
			createElement(tag) {
				return new FakeNode(tag, doc);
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
				list.push({ fn, capture });
				doc.listeners.set(type, list);
			},
			removeEventListener() {},
			dispatchEvent() {
				return true;
			},
		};
		root.ownerDocument = doc;
		doc.body = root;
		doc.documentElement = root;

		const region = doc.createElement('div');
		region.id = 'ran-booster-package-edit-region';

		const errorNotice = doc.createElement('div');
		errorNotice.id = 'ran-booster-package-mutation-error';
		errorNotice.setAttribute('data-ran-booster-admin-mutation-error', '');
		errorNotice.setAttribute('data-ran-booster-ui-notice', '');
		errorNotice.hidden = true;
		const errorPrimary = doc.createElement('p');
		errorPrimary.setAttribute('data-ran-booster-ui-notice-primary', '');
		errorNotice.appendChild(errorPrimary);

		const outsideControl = doc.createElement('button');
		outsideControl.id = 'outside-nav-control';
		root.append(outsideControl, errorNotice, region);

		const makeEditForm = (withFieldError) => {
			const editForm = doc.createElement('form');
			editForm.id = 'ran-booster-package-edit-form';
			editForm.setAttribute('data-ran-booster-package-mutation', '');
			editForm.setAttribute('data-ran-booster-enhanced-mutation', '');
			editForm.setAttribute(
				'data-ran-booster-error-target',
				'#ran-booster-package-mutation-error'
			);
			if (withFieldError) {
				editForm.setAttribute('data-ran-booster-attempted', '');
				if (validationFailedAttr) {
					editForm.setAttribute(
						'data-ran-booster-package-form-validation-failed',
						'1'
					);
				}
			}
			const actionInput = doc.createElement('input');
			actionInput.name = 'ran_booster[action]';
			actionInput.value = 'edit-plugin';
			const fileInput = doc.createElement('input');
			fileInput.name = 'ran_booster[file]';
			fileInput.value = 'example/example.php';
			editForm.elements = [actionInput, fileInput];
			editForm.elements.namedItem = (name) =>
				editForm.elements.find((el) => el.name === name) || null;
			editForm.append(actionInput, fileInput);

			const details = doc.createElement('details');
			details.id = 'ran-booster-branch-settings-disclosure';
			details.setAttribute('data-ran-booster-package-disclosure', '');
			details.open = false;
			if (withFieldError && validationFailedAttr) {
				details.setAttribute('data-ran-booster-force-open', '');
			}

			const branchInput = doc.createElement('input');
			branchInput.id = 'ran-booster-repository-branch';
			branchInput.name = 'ran_booster[branch]';
			if (withFieldError && validationFailedAttr) {
				branchInput.setAttribute('aria-invalid', 'true');
				branchInput.setAttribute(
					'aria-describedby',
					'ran-booster-repository-branch-error ran-booster-repository-branch-help'
				);
			}
			details.appendChild(branchInput);

			if (withFieldError && validationFailedAttr) {
				const errP = doc.createElement('p');
				errP.id = 'ran-booster-repository-branch-error';
				errP.setAttribute('data-ran-booster-field-error', 'branch');
				const span = doc.createElement('span');
				span.textContent =
					'This branch name resembles a credential and cannot be used. Rename the branch in the repository.';
				errP.appendChild(span);
				details.appendChild(errP);
			}

			const saveBtn = doc.createElement('button');
			saveBtn.type = 'submit';
			saveBtn.id = 'ran-booster-package-settings-save';
			saveBtn.setAttribute('data-ran-booster-package-settings-save', '');
			saveBtn.setAttribute('data-ran-booster-enhanced-mutation', '');
			saveBtn.setAttribute('data-ran-booster-package-mutation', '');
			saveBtn.setAttribute(
				'data-ran-booster-error-target',
				'#ran-booster-package-mutation-error'
			);
			saveBtn.form = editForm;
			editForm.append(details, saveBtn);
			return { editForm, details, branchInput, saveBtn };
		};

		const initial = makeEditForm(false);
		region.appendChild(initial.editForm);

		const responseRegion = doc.createElement('div');
		responseRegion.id = 'ran-booster-package-edit-region';
		const responseFormParts = makeEditForm(true);
		responseRegion.appendChild(responseFormParts.editForm);
		const responseDoc = {
			getElementById(id) {
				if (id === responseRegion.id) {
					return responseRegion;
				}
				return responseRegion.querySelector('#' + id);
			},
			querySelector(selector) {
				if (selector === '#ran-booster-package-edit-region') {
					return responseRegion;
				}
				return responseRegion.querySelector(selector);
			},
			querySelectorAll(selector) {
				return responseRegion.querySelectorAll(selector);
			},
		};

		const win = {
			document: doc,
			listeners: new Map(),
			scrollY: 120,
			scrollTo(_x, y) {
				win.scrollY = y;
			},
			requestAnimationFrame(fn) {
				fn();
			},
			location: {
				href: 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example/example.php',
			},
			ranBoosterUI: {},
			ranBoosterAnnounce(message, politeness) {
				announcements.push({ message, politeness });
			},
			DOMParser: function DOMParser() {
				return {
					parseFromString() {
						return responseDoc;
					},
				};
			},
			addEventListener() {},
			removeEventListener() {},
			dispatchEvent() {
				return true;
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
		};
		doc.defaultView = win;

		const context = vm.createContext({
			window: win,
			document: doc,
			wp: {
				i18n: {
					__: (text) => text,
				},
			},
			CustomEvent: win.CustomEvent,
			Event: win.Event,
			URL,
			URLSearchParams,
			WeakMap,
			Map,
			Set,
			queueMicrotask,
		});

		vm.runInContext(enhancedMutationsSource, context);

		const xhr = {
			status: 400,
			responseText: '<div id="ran-booster-package-edit-region"></div>',
			getResponseHeader: () => null,
			addEventListener() {},
			removeEventListener() {},
		};

		initial.saveBtn.focus();
		initial.saveBtn.dispatchEvent(
			makeEvent('htmx:beforeRequest', {
				detail: {
					elt: initial.saveBtn,
					target: region,
					xhr,
					requestConfig: { elt: initial.saveBtn },
				},
			})
		);
		initial.saveBtn.dispatchEvent(
			makeEvent('htmx:beforeSend', {
				detail: {
					elt: initial.saveBtn,
					target: region,
					xhr,
					requestConfig: { elt: initial.saveBtn },
				},
			})
		);
		initial.saveBtn.dispatchEvent(
			makeEvent('htmx:beforeOnLoad', {
				detail: {
					elt: initial.saveBtn,
					target: region,
					xhr,
					requestConfig: { elt: initial.saveBtn },
				},
			})
		);

		const beforeSwapDetail = {
			elt: region,
			target: region,
			xhr,
			shouldSwap: false,
			requestConfig: { elt: initial.saveBtn },
		};
		region.dispatchEvent(
			makeEvent('htmx:beforeSwap', { detail: beforeSwapDetail })
		);

		if (beforeSwapDetail.shouldSwap) {
			// Simulate HTMX swapping #ran-booster-package-edit-region outerHTML.
			root.insertBefore(responseRegion, region);
			region.remove();
			region.isConnected = false;
			if (focusOutsideBeforeSwap) {
				outsideControl.focus();
			} else {
				doc.activeElement = doc.body;
			}
			responseRegion.dispatchEvent(
				makeEvent('htmx:afterSwap', {
					detail: {
						elt: responseRegion,
						target: responseRegion,
						xhr,
						requestConfig: { elt: initial.saveBtn },
					},
				})
			);
			responseRegion.dispatchEvent(
				makeEvent('htmx:afterSettle', {
					detail: {
						elt: responseRegion,
						target: responseRegion,
						xhr,
						requestConfig: { elt: initial.saveBtn },
					},
				})
			);
		}

		return {
			beforeSwapDetail,
			doc,
			win,
			errorNotice,
			errorPrimary,
			outsideControl,
			responseFormParts,
			announcements,
		};
	}

	// 1. Server-rendered HTTP 400 single-field validation failure swaps in, opens disclosure, and focuses invalid field.
	const swapped = runEnhancedEdit400({
		validationFailedAttr: true,
		focusOutsideBeforeSwap: false,
	});
	assert.equal(swapped.beforeSwapDetail.shouldSwap, true);
	assert.equal(swapped.errorNotice.hidden, true);
	assert.equal(swapped.errorPrimary.textContent, '');
	assert.equal(swapped.responseFormParts.details.open, true);
	assert.equal(
		swapped.doc.activeElement,
		swapped.responseFormParts.branchInput
	);
	assert.equal(swapped.announcements.length, 1);
	assert.match(
		swapped.announcements[0].message,
		/branch name resembles a credential/
	);

	// 2. Focus-ownership guard: if user moved focus outside the edit region, do not steal focus.
	const keptFocus = runEnhancedEdit400({
		validationFailedAttr: true,
		focusOutsideBeforeSwap: true,
	});
	assert.equal(keptFocus.beforeSwapDetail.shouldSwap, true);
	assert.equal(keptFocus.doc.activeElement, keptFocus.outsideControl);

	// 3. Non-field HTTP 400 response stays on the existing notice path (shouldSwap = false).
	const generic400 = runEnhancedEdit400({
		validationFailedAttr: false,
		focusOutsideBeforeSwap: false,
	});
	assert.equal(generic400.beforeSwapDetail.shouldSwap, false);
	assert.equal(generic400.errorNotice.hidden, false);
	assert.equal(
		generic400.errorPrimary.textContent,
		'We could not complete that request. Please try again.'
	);
});
