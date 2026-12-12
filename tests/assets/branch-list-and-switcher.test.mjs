import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const pickerSource = fs.readFileSync(
	new URL('../../assets/ran-booster-repository-picker.js', import.meta.url),
	'utf8'
);
const releaseSource = fs.readFileSync(
	new URL('../../assets/ran-booster-release-management.js', import.meta.url),
	'utf8'
);

function createMiniDom() {
	class ClassList {
		constructor(el) {
			this.el = el;
		}
		_tokens() {
			return (this.el.className || '')
				.split(/\s+/)
				.map((t) => t.trim())
				.filter(Boolean);
		}
		contains(t) {
			return this._tokens().includes(t);
		}
		add(...tokens) {
			const set = new Set(this._tokens());
			tokens.forEach((t) => set.add(t));
			this.el.className = Array.from(set).join(' ');
		}
		remove(...tokens) {
			const set = new Set(this._tokens());
			tokens.forEach((t) => set.delete(t));
			this.el.className = Array.from(set).join(' ');
		}
	}

	function matchSingle(el, sel) {
		const trimmed = sel.trim();
		if (!trimmed) {
			return false;
		}
		// Handle descendant combinator (space) right-to-left.
		if (/\s+/.test(trimmed)) {
			const parts = trimmed.split(/\s+/);
			const last = parts.pop();
			if (!matchSingle(el, last)) {
				return false;
			}
			let cur = el.parentNode;
			const rest = parts.join(' ');
			while (cur) {
				if (matchSingle(cur, rest)) {
					return true;
				}
				cur = cur.parentNode;
			}
			return false;
		}
		const tokens =
			trimmed.match(
				/([.#]?[A-Za-z0-9_-]+|\[(?:[^\]"']|"[^"]*"|'[^']*')+\])/g
			) || [];
		if (tokens.length === 0) {
			return false;
		}
		for (const token of tokens) {
			if (token.startsWith('#')) {
				if (el.id !== token.slice(1)) {
					return false;
				}
			} else if (token.startsWith('.')) {
				if (!el.classList.contains(token.slice(1))) {
					return false;
				}
			} else if (token.startsWith('[')) {
				const inner = token.slice(1, -1);
				const eq = inner.indexOf('=');
				if (eq === -1) {
					if (!el.hasAttribute(inner)) {
						return false;
					}
				} else {
					const attr = inner.slice(0, eq).trim();
					const val = inner
						.slice(eq + 1)
						.trim()
						.replace(/^["']|["']$/g, '');
					if (el.getAttribute(attr) !== val) {
						return false;
					}
				}
			} else if (el.tagName.toLowerCase() !== token.toLowerCase()) {
				return false;
			}
		}
		return true;
	}

	class FakeElement {
		constructor(tagName) {
			this.tagName = tagName.toUpperCase();
			this.children = [];
			this.parentNode = null;
			this.attributes = new Map();
			this.listeners = new Map();
			this.dataset = {};
			this.style = {};
			this.className = '';
			this.classList = new ClassList(this);
			this.hidden = false;
			this.disabled = false;
			this.required = false;
			this.checked = false;
			this.value = '';
			this.id = '';
			this.name = '';
			this.type = '';
			this.focused = false;
			this._textContent = '';
			this.ownerDocument = null;
			this.options = null;
			this.selectedIndex = 0;
		}
		get isConnected() {
			let cur = this;
			while (cur) {
				if (cur === doc.body) {
					return true;
				}
				cur = cur.parentNode;
			}
			return false;
		}
		get form() {
			const formAttr = this.getAttribute('form');
			if (formAttr) {
				return doc.getElementById(formAttr);
			}
			return this.closest('form');
		}
		get textContent() {
			if (this.children.length === 0) {
				return this._textContent;
			}
			return (
				this._textContent +
				this.children.map((c) => c.textContent).join('')
			);
		}
		set textContent(val) {
			this.children = [];
			this._textContent = String(val ?? '');
		}
		setAttribute(name, value) {
			const str = String(value);
			this.attributes.set(name, str);
			if (name === 'id') {
				this.id = str;
			} else if (name === 'name') {
				this.name = str;
			} else if (name === 'class') {
				this.className = str;
			} else if (name === 'hidden') {
				this.hidden = true;
			} else if (name === 'required') {
				this.required = true;
			} else if (name === 'type') {
				this.type = str;
			}
		}
		getAttribute(name) {
			if (name === 'id' && this.id) {
				return this.id;
			}
			if (name === 'name' && this.name) {
				return this.name;
			}
			return this.attributes.has(name) ? this.attributes.get(name) : null;
		}
		hasAttribute(name) {
			if (name === 'hidden') {
				return this.hidden;
			}
			if (name === 'required') {
				return this.required;
			}
			return this.attributes.has(name);
		}
		removeAttribute(name) {
			this.attributes.delete(name);
			if (name === 'hidden') {
				this.hidden = false;
			} else if (name === 'required') {
				this.required = false;
			}
		}
		removeChild(child) {
			this.children = this.children.filter((c) => c !== child);
			if (child.parentNode === this) {
				child.parentNode = null;
			}
			return child;
		}
		remove() {
			if (this.parentNode) {
				this.parentNode.removeChild(this);
			}
		}
		appendChild(child) {
			if (child.parentNode) {
				child.parentNode.children = child.parentNode.children.filter(
					(c) => c !== child
				);
			}
			child.parentNode = this;
			child.ownerDocument = doc;
			this.children.push(child);
			return child;
		}
		append(...nodes) {
			nodes.forEach((n) => this.appendChild(n));
		}
		replaceChildren(...nodes) {
			this.children.forEach((c) => {
				c.parentNode = null;
			});
			this.children = [];
			this._textContent = '';
			nodes.forEach((n) => this.appendChild(n));
		}
		matches(selector) {
			return selector
				.split(',')
				.some((part) => matchSingle(this, part.trim()));
		}
		closest(selector) {
			let cur = this;
			while (cur) {
				if (cur.matches && cur.matches(selector)) {
					return cur;
				}
				cur = cur.parentNode;
			}
			return null;
		}
		findAll(predicate) {
			const out = [];
			for (const child of this.children) {
				if (predicate(child)) {
					out.push(child);
				}
				out.push(...child.findAll(predicate));
			}
			return out;
		}
		querySelector(selector) {
			return this.querySelectorAll(selector)[0] || null;
		}
		querySelectorAll(selector) {
			return this.findAll((el) => el.matches(selector));
		}
		addEventListener(type, fn) {
			if (!this.listeners.has(type)) {
				this.listeners.set(type, []);
			}
			this.listeners.get(type).push(fn);
		}
		dispatchEvent(event) {
			event.target = event.target || this;
			const path = [];
			let cur = this;
			while (cur) {
				path.push(cur);
				cur = cur.parentNode;
			}
			// Capture phase on document
			for (const entry of docListeners) {
				if (entry.type === event.type && entry.capture) {
					entry.fn(event);
					if (event.immediatePropagationStopped) {
						return !event.defaultPrevented;
					}
				}
			}
			if (event.propagationStopped) {
				return !event.defaultPrevented;
			}
			for (const node of path) {
				const list = node.listeners.get(event.type) || [];
				for (const fn of list) {
					fn(event);
					if (event.immediatePropagationStopped) {
						break;
					}
				}
				if (!event.bubbles || event.propagationStopped) {
					break;
				}
			}
			if (event.bubbles && !event.propagationStopped) {
				for (const entry of docListeners) {
					if (entry.type === event.type && !entry.capture) {
						entry.fn(event);
						if (event.immediatePropagationStopped) {
							break;
						}
					}
				}
			}
			return !event.defaultPrevented;
		}
		focus() {
			this.focused = true;
		}
		click() {
			const ev = makeEvent('click', { bubbles: true, cancelable: true });
			this.dispatchEvent(ev);
			return ev;
		}
		contains(node) {
			let cur = node;
			while (cur) {
				if (cur === this) {
					return true;
				}
				cur = cur.parentNode;
			}
			return false;
		}
	}

	function makeEvent(type, extra = {}) {
		return {
			type,
			bubbles: true,
			cancelable: true,
			defaultPrevented: false,
			propagationStopped: false,
			immediatePropagationStopped: false,
			preventDefault() {
				this.defaultPrevented = true;
			},
			stopPropagation() {
				this.propagationStopped = true;
			},
			stopImmediatePropagation() {
				this.immediatePropagationStopped = true;
				this.propagationStopped = true;
			},
			...extra,
		};
	}

	const docListeners = [];
	const doc = {
		readyState: 'complete',
		body: null,
		createElement(tag) {
			const el = new FakeElement(tag);
			el.ownerDocument = doc;
			return el;
		},
		createTextNode(text) {
			const node = new FakeElement('#text');
			node._textContent = String(text ?? '');
			node.ownerDocument = doc;
			return node;
		},
		getElementById(id) {
			return doc.body.findAll((el) => el.id === id)[0] || null;
		},
		querySelector(sel) {
			return doc.body.querySelector(sel);
		},
		querySelectorAll(sel) {
			return doc.body.querySelectorAll(sel);
		},
		addEventListener(type, fn, opts) {
			const capture =
				typeof opts === 'boolean' ? opts : Boolean(opts?.capture);
			docListeners.push({ type, fn, capture });
		},
		removeEventListener() {},
	};
	doc.body = new FakeElement('body');
	doc.body.ownerDocument = doc;

	return { doc, makeEvent, FakeElement, docListeners };
}

function makeWpI18n() {
	return {
		__(s) {
			return s;
		},
		_n(s, p, n) {
			return n === 1 ? s : p;
		},
		_x(s) {
			return s;
		},
		sprintf(fmt, ...args) {
			let out = fmt.replace(/%(\d+)\$[sd]/g, (_, idx) =>
				String(args[Number(idx) - 1] ?? '')
			);
			let i = 0;
			out = out.replace(/%[sd]/g, () => String(args[i++] ?? ''));
			return out;
		},
	};
}

test('repository-picker branch tools list names only with Default badge, filter live, and fill branch input', async () => {
	const { doc, makeEvent } = createMiniDom();
	const form = doc.createElement('form');
	form.id = 'ran-booster-package-create-form';
	const providerInput = doc.createElement('input');
	providerInput.className = 'ran-booster-provider-input';
	providerInput.name = 'ran_booster[provider]';
	providerInput.value = 'gh';
	const repoInput = doc.createElement('input');
	repoInput.className = 'ran-booster-repository-input';
	repoInput.name = 'ran_booster[repository]';
	repoInput.value = 'owner/repo';

	const field = doc.createElement('div');
	field.setAttribute('data-ran-booster-branch-field', '');
	field.setAttribute('data-ran-booster-branch-context', 'create');
	field.setAttribute('data-ran-booster-branch-package-type', 'plugin');

	const branchInput = doc.createElement('input');
	branchInput.id = 'ran-booster-repository-branch';
	branchInput.className = 'ran-booster-branch-input';
	branchInput.name = 'ran_booster[branch]';

	const lookupBtn = doc.createElement('button');
	lookupBtn.setAttribute('data-ran-booster-branch-lookup', '');
	lookupBtn.textContent = 'Look up';

	const listBtn = doc.createElement('button');
	listBtn.setAttribute('data-ran-booster-branch-list', '');
	listBtn.textContent = 'List branches';

	const lookupStatus = doc.createElement('p');
	lookupStatus.setAttribute('data-ran-booster-branch-lookup-status', '');
	lookupStatus.hidden = true;

	const panel = doc.createElement('div');
	panel.setAttribute('data-ran-booster-branch-picker-panel', '');
	panel.hidden = true;
	const filterInput = doc.createElement('input');
	filterInput.setAttribute('data-ran-booster-branch-picker-filter', '');
	const closeBtn = doc.createElement('button');
	closeBtn.setAttribute('data-ran-booster-branch-picker-close', '');
	const listStatus = doc.createElement('div');
	listStatus.setAttribute('data-ran-booster-branch-picker-status', '');
	listStatus.hidden = true;
	const listEl = doc.createElement('ul');
	listEl.setAttribute('data-ran-booster-branch-picker-list', '');
	listEl.hidden = true;
	panel.append(filterInput, closeBtn, listStatus, listEl);

	field.append(branchInput, lookupBtn, listBtn, lookupStatus, panel);
	form.append(providerInput, repoInput, field);
	doc.body.appendChild(form);

	const fetchCalls = [];
	const win = {
		wp: { i18n: makeWpI18n() },
		ranBoosterRepoPicker: {
			ajaxUrl: '/wp-admin/admin-ajax.php',
			action: 'ran_booster_repository_picker',
			nonce: 'picker-nonce',
			branchListAction: 'ran_booster_list_branches',
			branchLookupAction: 'ran_booster_lookup_branch',
			branchSwitchPreflightAction: 'ran_booster_branch_switch_preflight',
			branchNonce: 'branch-nonce',
			defaultProvider: 'gh',
			providers: [{ code: 'gh', label: 'GitHub', list_branches: true }],
		},
		location: { href: 'https://example.test/wp-admin/admin.php' },
		addEventListener() {},
		removeEventListener() {},
		async fetch(url, init) {
			fetchCalls.push({ url, body: new URLSearchParams(init.body) });
			const action = new URLSearchParams(init.body).get('action');
			if (action === 'ran_booster_list_branches') {
				return {
					ok: true,
					async json() {
						return {
							success: true,
							data: {
								branches: ['main', 'develop', 'release/1.0'],
								default_branch: 'main',
								partial: true,
								message:
									'Showing the first part of the branch list.',
							},
						};
					},
				};
			}
			return {
				ok: true,
				async json() {
					return {
						success: true,
						data: {
							branch: 'main',
							short_commit: 'abcdef1',
							message: 'Default branch main found @ abcdef1.',
						},
					};
				},
			};
		},
	};

	vm.runInNewContext(pickerSource, {
		window: win,
		document: doc,
		wp: win.wp,
		URL,
		URLSearchParams,
		AbortController,
		Event: class {
			constructor(type, init = {}) {
				this.type = type;
				this.bubbles = Boolean(init.bubbles);
			}
		},
		CustomEvent: class {
			constructor(type, init = {}) {
				this.type = type;
				this.detail = init.detail;
				this.bubbles = Boolean(init.bubbles);
			}
		},
	});

	// 1. List branches renders names only + Default badge + partial notice.
	listBtn.click();
	await new Promise((r) => setTimeout(r, 0));

	assert.equal(fetchCalls.length, 1);
	assert.equal(fetchCalls[0].body.get('action'), 'ran_booster_list_branches');
	assert.equal(panel.hidden, false);
	assert.equal(listEl.children.length, 3);
	assert.equal(listStatus.hidden, false);
	assert.match(listStatus.textContent, /first part/);
	const firstItem = listEl.querySelector(
		'[data-ran-booster-branch-option="main"]'
	);
	assert.ok(firstItem);
	assert.ok(firstItem.querySelector('.ran-booster-branch-picker__default'));
	const devItem = listEl.querySelector(
		'[data-ran-booster-branch-option="develop"]'
	);
	assert.ok(devItem);
	assert.equal(
		devItem.querySelector('.ran-booster-branch-picker__default'),
		null
	);

	// 2. Live filter narrows list and handles no-match cleanly.
	filterInput.value = 'zzz';
	filterInput.dispatchEvent(makeEvent('input'));
	assert.equal(listEl.hidden, true);
	assert.match(listStatus.textContent, /No listed branches match/);

	filterInput.value = 'rel';
	filterInput.dispatchEvent(makeEvent('input'));
	assert.equal(listEl.hidden, false);
	assert.equal(listEl.children.length, 1);

	// 3. Picking a branch fills input and closes panel.
	const relBtn = listEl.querySelector(
		'[data-ran-booster-branch-option="release/1.0"]'
	);
	relBtn.click();
	assert.equal(branchInput.value, 'release/1.0');
	assert.equal(panel.hidden, true);

	// 4. Look up verifies branch inline.
	branchInput.value = '';
	lookupBtn.click();
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(branchInput.value, 'main');
	assert.equal(lookupStatus.hidden, false);
	assert.equal(
		lookupStatus.textContent,
		'Default branch main found @ abcdef1.'
	);
});

test('Option B direct branch switch opens mounted shared Dialog outside form, gates on consent, resets Automatic to Manual, and fails closed without Dialog', async () => {
	function setupEditRuntime({
		dialogImpl,
		fetchImpl,
		mountHost = true,
		detachedHost = false,
		initialPolicy = 'automatic',
		nextBranch = 'develop',
	}) {
		const { doc, makeEvent } = createMiniDom();
		const form = doc.createElement('form');
		form.id = 'ran-booster-package-edit-form';
		let submitted = 0;
		form.requestSubmit = () => {
			submitted += 1;
			form.dispatchEvent(
				makeEvent('submit', { bubbles: true, cancelable: true })
			);
		};
		form.submit = () => {
			submitted += 1;
		};

		const providerInput = doc.createElement('input');
		providerInput.name = 'ran_booster[provider]';
		providerInput.value = 'gh';
		const repoInput = doc.createElement('input');
		repoInput.name = 'ran_booster[repository]';
		repoInput.value = 'owner/repo';
		const fileInput = doc.createElement('input');
		fileInput.name = 'ran_booster[file]';
		fileInput.value = 'example/example.php';
		const revInput = doc.createElement('input');
		revInput.name = 'ran_booster[expected_source_revision]';
		revInput.value = '4';
		const policySelect = doc.createElement('select');
		policySelect.className = 'ran-booster-deployment-policy-input';
		policySelect.name = 'ran_booster[deployment_policy]';
		policySelect.value = initialPolicy;
		form.append(
			providerInput,
			repoInput,
			fileInput,
			revInput,
			policySelect
		);

		const field = doc.createElement('div');
		field.setAttribute('data-ran-booster-branch-field', '');
		field.setAttribute('data-ran-booster-branch-context', 'edit');
		field.setAttribute('data-ran-booster-branch-package-type', 'plugin');

		const branchInput = doc.createElement('input');
		branchInput.className = 'ran-booster-branch-input';
		branchInput.name = 'ran_booster[branch]';
		branchInput.setAttribute('form', form.id);
		branchInput.value = nextBranch;

		const preview = doc.createElement('div');
		preview.setAttribute('data-ran-booster-branch-change-preview', '');
		preview.setAttribute('data-ran-booster-saved-branch', 'main');
		preview.setAttribute('data-ran-booster-branch-paused', '0');
		preview.setAttribute('data-ran-booster-branch-working-copy', '0');
		preview.setAttribute('data-ran-booster-branch-policy-disabled', '0');

		const errorBox = doc.createElement('div');
		errorBox.setAttribute('data-ran-booster-branch-switch-error', '');
		errorBox.hidden = true;
		const errorMsg = doc.createElement('p');
		errorMsg.setAttribute(
			'data-ran-booster-branch-switch-error-message',
			''
		);
		errorBox.appendChild(errorMsg);

		const switchBtn = doc.createElement('button');
		switchBtn.setAttribute('data-ran-booster-branch-switch-trigger', '');
		switchBtn.setAttribute('form', form.id);
		switchBtn.textContent = 'Switch branch';

		field.append(branchInput, preview, errorBox, switchBtn);
		doc.body.append(form, field);

		let dialogHost = null;
		if (mountHost) {
			dialogHost = doc.createElement('div');
			dialogHost.hidden = true;
			dialogHost.setAttribute(
				'data-ran-booster-branch-switch-dialog-host',
				''
			);
			if (!detachedHost) {
				doc.body.appendChild(dialogHost);
			}
		}

		const dialogs = [];
		const win = {
			scrollY: 120,
			wp: { i18n: makeWpI18n() },
			ranBoosterRepoPicker: {
				ajaxUrl: '/wp-admin/admin-ajax.php',
				branchSwitchPreflightAction:
					'ran_booster_branch_switch_preflight',
				branchNonce: 'branch-nonce',
			},
			ranBoosterOpenDialog: dialogImpl
				? (trigger, body, options) =>
						dialogImpl(trigger, body, options, dialogs)
				: undefined,
			ranBoosterNotice: {
				create(intent) {
					const host = doc.createElement('div');
					host.setAttribute(
						'data-ran-booster-ui-notice-intent',
						intent
					);
					const content = doc.createElement('div');
					host.appendChild(content);
					return { host, content };
				},
			},
			addEventListener() {},
			removeEventListener() {},
			async fetch(...args) {
				if (typeof fetchImpl === 'function') {
					return fetchImpl(...args);
				}
				return {
					ok: true,
					async json() {
						return {
							success: true,
							data: {
								current_branch: 'main',
								target_branch: nextBranch,
								commit: 'abcdef1234567890abcdef1234567890abcdef12',
								short_commit: 'abcdef1',
								subdirectory: 'packages/plugin',
								confirm_nonce: 'confirm-nonce-1',
								resets_to_manual: initialPolicy === 'automatic',
								subdirectory_unverified: false,
							},
						};
					},
				};
			},
		};

		vm.runInNewContext(releaseSource, {
			window: win,
			document: doc,
			wp: win.wp,
			URL,
			URLSearchParams,
			WeakSet,
			WeakMap,
			Set,
			JSON,
			setTimeout,
			Event: class {
				constructor(type, init = {}) {
					this.type = type;
					this.bubbles = Boolean(init.bubbles);
				}
			},
			CustomEvent: class {
				constructor(type, init = {}) {
					this.type = type;
					this.bubbles = Boolean(init.bubbles);
				}
			},
		});

		return {
			doc,
			form,
			policySelect,
			branchInput,
			switchBtn,
			errorBox,
			errorMsg,
			dialogHost,
			dialogs,
			makeEvent,
			getSubmitted: () => submitted,
		};
	}

	// 1. Happy path: connected host outside <form>, consent checkbox gate, Automatic -> Manual reset, canClose guarded while submitting.
	let sawMountedInHost = false;
	const okEnv = setupEditRuntime({
		dialogImpl(trigger, body, options, dialogs) {
			// Verify body & footer are already mounted in the connected hidden host outside <form>.
			sawMountedInHost =
				body.parentNode !== null &&
				body.isConnected &&
				!body.closest('form') &&
				options.footer.parentNode === body.parentNode;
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
	});

	const submitEv = okEnv.makeEvent('submit', {
		submitter: okEnv.switchBtn,
		bubbles: true,
		cancelable: true,
	});
	okEnv.form.dispatchEvent(submitEv);
	assert.equal(submitEv.defaultPrevented, true);
	// Direct branch switch preflight keeps trigger focusable via aria-disabled/aria-busy.
	assert.equal(okEnv.switchBtn.disabled, false);
	assert.equal(okEnv.switchBtn.getAttribute('aria-disabled'), 'true');
	assert.equal(okEnv.switchBtn.getAttribute('aria-busy'), 'true');
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(okEnv.switchBtn.disabled, false);
	assert.equal(okEnv.switchBtn.getAttribute('aria-disabled'), null);
	assert.equal(okEnv.switchBtn.getAttribute('aria-busy'), null);

	assert.equal(okEnv.dialogs.length, 1);
	assert.equal(
		sawMountedInHost,
		true,
		'Dialog body and footer must be mounted in a connected hidden host outside <form> before ranBoosterOpenDialog is called.'
	);
	const dlg = okEnv.dialogs[0];
	assert.equal(dlg.options.canClose(), true);

	const confirmBtn = dlg.options.footer.querySelector(
		'[data-ran-booster-branch-switch-dialog-confirm]'
	);
	const cancelBtn = dlg.options.footer.querySelector(
		'[data-ran-booster-switch-dialog-cancel]'
	);
	const consentBox = dlg.body.querySelector(
		'[data-ran-booster-switch-consent]'
	);
	assert.ok(confirmBtn);
	assert.ok(cancelBtn);
	assert.ok(cancelBtn.classList.contains('is-neutral'));
	assert.ok(cancelBtn.classList.contains('is-outline'));
	assert.equal(cancelBtn.classList.contains('is-minimal'), false);
	assert.ok(confirmBtn.classList.contains('ran-wp-ui-reset-button'));
	assert.ok(confirmBtn.classList.contains('is-brand'));
	assert.ok(confirmBtn.classList.contains('is-solid'));
	assert.ok(consentBox);
	assert.equal(confirmBtn.disabled, true);

	consentBox.checked = true;
	consentBox.dispatchEvent(okEnv.makeEvent('change'));
	assert.equal(confirmBtn.disabled, false);

	confirmBtn.click();
	assert.equal(
		dlg.options.canClose(),
		false,
		'Dialog must lock canClose while submitting.'
	);
	assert.equal(okEnv.policySelect.value, 'manual');
	const confirmHidden = okEnv.form.querySelector(
		'input[name="ran_booster[confirm_branch_switch]"]'
	);
	assert.ok(confirmHidden);
	assert.equal(confirmHidden.value, '1');
	assert.equal(
		okEnv.form.querySelector('input[name="ran_booster[confirmed_branch]"]')
			?.value,
		'develop'
	);
	assert.equal(
		okEnv.form.querySelector('input[name="ran_booster[confirmed_commit]"]')
			?.value,
		'abcdef1234567890abcdef1234567890abcdef12'
	);
	assert.equal(
		okEnv.form.querySelector(
			'input[name="ran_booster[confirmed_subdirectory]"]'
		)?.value,
		'packages/plugin'
	);
	assert.equal(
		okEnv.form.querySelector(
			'input[name="ran_booster[confirmed_branch_switch_nonce]"]'
		)?.value,
		'confirm-nonce-1'
	);
	assert.equal(okEnv.getSubmitted(), 1);
	// Flushing the recovery timer after a valid submit MUST keep the dialog locked and busy while navigating.
	await new Promise((r) => setTimeout(r, 10));
	assert.equal(
		dlg.options.canClose(),
		false,
		'Dialog must remain locked after recovery timer ticks during a valid confirmed submission.'
	);
	assert.equal(
		confirmBtn.getAttribute('aria-busy'),
		'true',
		'Confirm button must stay busy while the confirmed switch submission is in flight.'
	);

	// 1b. Clicking normal Save button or firing htmx:beforeRequest with a changed branch intercepts into Dialog.
	const saveInterceptEnv = setupEditRuntime({
		dialogImpl(trigger, body, options, dialogs) {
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
		nextBranch: 'develop',
	});
	const editSaveBtn = saveInterceptEnv.doc.createElement('button');
	editSaveBtn.id = 'ran-booster-package-settings-save';
	editSaveBtn.setAttribute('data-ran-booster-package-settings-save', '');
	editSaveBtn.setAttribute('form', saveInterceptEnv.form.id);
	saveInterceptEnv.doc.body.appendChild(editSaveBtn);

	const clickEv = editSaveBtn.click();
	assert.equal(
		clickEv.defaultPrevented,
		true,
		'Save button click with changed branch must be intercepted.'
	);
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(saveInterceptEnv.dialogs.length, 1);
	// Cancelling clears confirmation state and leaves submitted count at 0.
	saveInterceptEnv.dialogs[0].close();
	assert.equal(saveInterceptEnv.getSubmitted(), 0);
	assert.equal(
		saveInterceptEnv.form.querySelector(
			'input[name="ran_booster[confirmed_commit]"]'
		),
		null
	);

	// Direct htmx:beforeRequest on Save button is also intercepted in capture phase BEFORE any bubble-phase listener runs.
	let bubbleHtmxCalls = 0;
	saveInterceptEnv.doc.addEventListener('htmx:beforeRequest', () => {
		bubbleHtmxCalls += 1;
	});
	const htmxEv = saveInterceptEnv.makeEvent('htmx:beforeRequest', {
		bubbles: true,
		cancelable: true,
	});
	editSaveBtn.dispatchEvent(htmxEv);
	assert.equal(
		htmxEv.defaultPrevented,
		true,
		'htmx:beforeRequest from Save button with changed branch must be intercepted.'
	);
	assert.equal(
		bubbleHtmxCalls,
		0,
		'Capture-phase htmx:beforeRequest guard must stop propagation before bubble-phase busy handlers run.'
	);
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(saveInterceptEnv.dialogs.length, 2);

	// 1c. Server-rendered inline confirmation with unchecked required checkbox + stale hidden fields
	// does NOT duplicate inputs or stall requestSubmit() when confirming via modal after a moved-HEAD refusal.
	const movedHeadEnv = setupEditRuntime({
		dialogImpl(trigger, body, options, dialogs) {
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
		nextBranch: 'develop',
	});
	const fieldEl = movedHeadEnv.doc.querySelector(
		'[data-ran-booster-branch-field]'
	);
	const inlineConfirm = movedHeadEnv.doc.createElement('div');
	inlineConfirm.setAttribute('data-ran-booster-branch-switch-confirm', '');
	for (const [name, val] of [
		['ran_booster[confirmed_branch]', 'develop'],
		[
			'ran_booster[confirmed_commit]',
			'1111111111111111111111111111111111111111',
		],
		['ran_booster[confirmed_subdirectory]', 'packages/old'],
		['ran_booster[confirmed_branch_switch_nonce]', 'stale-nonce'],
	]) {
		const staleHidden = movedHeadEnv.doc.createElement('input');
		staleHidden.setAttribute('type', 'hidden');
		staleHidden.setAttribute('name', name);
		staleHidden.setAttribute('form', movedHeadEnv.form.id);
		staleHidden.value = val;
		inlineConfirm.appendChild(staleHidden);
	}
	const inlineCheckbox = movedHeadEnv.doc.createElement('input');
	inlineCheckbox.setAttribute('type', 'checkbox');
	inlineCheckbox.setAttribute('name', 'ran_booster[confirm_branch_switch]');
	inlineCheckbox.setAttribute('required', '');
	inlineCheckbox.setAttribute('form', movedHeadEnv.form.id);
	inlineCheckbox.checked = false;
	inlineConfirm.appendChild(inlineCheckbox);
	fieldEl.appendChild(inlineConfirm);

	const movedSaveBtn = movedHeadEnv.doc.createElement('button');
	movedSaveBtn.id = 'ran-booster-package-settings-save';
	movedSaveBtn.setAttribute('data-ran-booster-package-settings-save', '');
	movedSaveBtn.setAttribute('form', movedHeadEnv.form.id);
	movedHeadEnv.doc.body.appendChild(movedSaveBtn);

	const checkFormValidity = (formEl, docEl) => {
		const allInputs = docEl.body.findAll(
			(el) =>
				el.tagName === 'INPUT' &&
				!el.disabled &&
				(formEl.contains(el) || el.getAttribute('form') === formEl.id)
		);
		return allInputs.every((el) => {
			if (!el.required) {
				return true;
			}
			return el.type === 'checkbox'
				? Boolean(el.checked)
				: Boolean(el.value);
		});
	};
	movedHeadEnv.form.checkValidity = () =>
		checkFormValidity(movedHeadEnv.form, movedHeadEnv.doc);
	let movedSubmits = 0;
	movedHeadEnv.form.requestSubmit = () => {
		if (!movedHeadEnv.form.checkValidity()) {
			return;
		}
		movedSubmits += 1;
		movedHeadEnv.form.dispatchEvent(
			movedHeadEnv.makeEvent('submit', {
				bubbles: true,
				cancelable: true,
			})
		);
	};

	movedSaveBtn.click();
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(movedHeadEnv.dialogs.length, 1);
	assert.equal(inlineConfirm.hidden, true);

	const movedDlg = movedHeadEnv.dialogs[0];
	const movedConsent = movedDlg.body.querySelector(
		'[data-ran-booster-switch-consent]'
	);
	const movedConfirm = movedDlg.options.footer.querySelector(
		'[data-ran-booster-branch-switch-dialog-confirm]'
	);
	movedConsent.checked = true;
	movedConsent.dispatchEvent(movedHeadEnv.makeEvent('change'));
	movedConfirm.click();

	assert.equal(
		movedSubmits,
		1,
		'Modal confirm must submit cleanly after neutralizing stale inline confirmation.'
	);
	for (const fieldName of [
		'ran_booster[confirm_branch_switch]',
		'ran_booster[confirmed_branch]',
		'ran_booster[confirmed_commit]',
		'ran_booster[confirmed_subdirectory]',
		'ran_booster[confirmed_branch_switch_nonce]',
	]) {
		const matches = movedHeadEnv.doc.body.findAll(
			(el) =>
				el.tagName === 'INPUT' && el.name === fieldName && !el.disabled
		);
		assert.equal(
			matches.length,
			1,
			`Expected strictly one active input for ${fieldName}`
		);
	}
	assert.equal(
		movedHeadEnv.form.querySelector(
			'input[name="ran_booster[confirmed_commit]"]'
		)?.value,
		'abcdef1234567890abcdef1234567890abcdef12'
	);

	// 1d. If another invalid required field blocks validity during modal confirm,
	// the dialog closes and does NOT lock permanently in busy state.
	const invalidFieldEnv = setupEditRuntime({
		dialogImpl(trigger, body, options, dialogs) {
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
		nextBranch: 'develop',
	});
	const brokenInput = invalidFieldEnv.doc.createElement('input');
	brokenInput.setAttribute('type', 'text');
	brokenInput.setAttribute('required', '');
	brokenInput.value = '';
	invalidFieldEnv.form.appendChild(brokenInput);
	let reportedInvalid = 0;
	invalidFieldEnv.form.checkValidity = () =>
		checkFormValidity(invalidFieldEnv.form, invalidFieldEnv.doc);
	invalidFieldEnv.form.reportValidity = () => {
		reportedInvalid += 1;
		return false;
	};
	invalidFieldEnv.form.dispatchEvent(
		invalidFieldEnv.makeEvent('submit', {
			submitter: invalidFieldEnv.switchBtn,
		})
	);
	await new Promise((r) => setTimeout(r, 0));
	const invalidDlg = invalidFieldEnv.dialogs[0];
	const invalidConsent = invalidDlg.body.querySelector(
		'[data-ran-booster-switch-consent]'
	);
	const invalidConfirm = invalidDlg.options.footer.querySelector(
		'[data-ran-booster-branch-switch-dialog-confirm]'
	);
	invalidConsent.checked = true;
	invalidConsent.dispatchEvent(invalidFieldEnv.makeEvent('change'));
	invalidConfirm.click();

	assert.equal(reportedInvalid, 1);
	assert.equal(invalidDlg.closed, true);
	assert.equal(
		invalidDlg.options.canClose(),
		true,
		'Dialog must never stay locked in busy state when form validity fails.'
	);
	assert.equal(invalidFieldEnv.getSubmitted(), 0);

	// 1e. Even if requestSubmit() throws or silently fails to dispatch submit,
	// busy progress is released so the dialog stays dismissible.
	const stalledEnv = setupEditRuntime({
		dialogImpl(trigger, body, options, dialogs) {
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
		nextBranch: 'develop',
	});
	stalledEnv.form.requestSubmit = () => {
		// Simulates a browser silently refusing to dispatch submit without throwing.
	};
	stalledEnv.form.dispatchEvent(
		stalledEnv.makeEvent('submit', { submitter: stalledEnv.switchBtn })
	);
	await new Promise((r) => setTimeout(r, 0));
	const stalledDlg = stalledEnv.dialogs[0];
	const stalledConsent = stalledDlg.body.querySelector(
		'[data-ran-booster-switch-consent]'
	);
	const stalledConfirm = stalledDlg.options.footer.querySelector(
		'[data-ran-booster-branch-switch-dialog-confirm]'
	);
	stalledConsent.checked = true;
	stalledConsent.dispatchEvent(stalledEnv.makeEvent('change'));
	stalledConfirm.click();
	await new Promise((r) => setTimeout(r, 10));
	assert.equal(
		stalledDlg.options.canClose(),
		true,
		'Dialog must release busy lock when requestSubmit does not dispatch a submit event.'
	);

	// 1f. If a confirmed submit event is prevented by another listener, busy progress releases.
	const preventedEnv = setupEditRuntime({
		dialogImpl(trigger, body, options, dialogs) {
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
		nextBranch: 'develop',
	});
	preventedEnv.form.addEventListener('submit', (ev) => {
		ev.preventDefault();
	});
	preventedEnv.form.dispatchEvent(
		preventedEnv.makeEvent('submit', { submitter: preventedEnv.switchBtn })
	);
	await new Promise((r) => setTimeout(r, 0));
	const preventedDlg = preventedEnv.dialogs[0];
	const preventedConsent = preventedDlg.body.querySelector(
		'[data-ran-booster-switch-consent]'
	);
	const preventedConfirm = preventedDlg.options.footer.querySelector(
		'[data-ran-booster-branch-switch-dialog-confirm]'
	);
	preventedConsent.checked = true;
	preventedConsent.dispatchEvent(preventedEnv.makeEvent('change'));
	preventedConfirm.click();
	await new Promise((r) => setTimeout(r, 10));
	assert.equal(
		preventedDlg.options.canClose(),
		true,
		'Dialog must release busy lock when a downstream submit listener prevents submission.'
	);

	// 2. Fail closed when ranBoosterOpenDialog is missing (never submits unconfirmed!).
	const missingDialogEnv = setupEditRuntime({ dialogImpl: null });
	const evMissing = missingDialogEnv.makeEvent('submit', {
		submitter: missingDialogEnv.switchBtn,
	});
	missingDialogEnv.form.dispatchEvent(evMissing);
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(evMissing.defaultPrevented, true);
	assert.equal(missingDialogEnv.getSubmitted(), 0);
	assert.equal(missingDialogEnv.errorBox.hidden, false);

	// 3. Fail closed when ranBoosterOpenDialog returns null (never submits unconfirmed!).
	const nullDialogEnv = setupEditRuntime({ dialogImpl: () => null });
	const evNull = nullDialogEnv.makeEvent('submit', {
		submitter: nullDialogEnv.switchBtn,
	});
	nullDialogEnv.form.dispatchEvent(evNull);
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(evNull.defaultPrevented, true);
	assert.equal(nullDialogEnv.getSubmitted(), 0);
	assert.equal(nullDialogEnv.errorBox.hidden, false);

	// 4. Subdirectory-only edit (same branch main) does NOT open modal or intercept normal save or htmx:beforeRequest!
	const subEnv = setupEditRuntime({
		dialogImpl: (_t, _b, _o, dialogs) => {
			dialogs.push({});
			return { close() {} };
		},
		nextBranch: 'main',
	});
	const saveBtn = subEnv.doc.createElement('button');
	saveBtn.id = 'ran-booster-package-settings-save';
	saveBtn.setAttribute('data-ran-booster-package-settings-save', '');
	saveBtn.setAttribute('form', subEnv.form.id);
	subEnv.doc.body.appendChild(saveBtn);
	const saveClickEv = saveBtn.click();
	assert.equal(saveClickEv.defaultPrevented, false);
	const saveHtmxEv = subEnv.makeEvent('htmx:beforeRequest', {
		bubbles: true,
		cancelable: true,
	});
	saveBtn.dispatchEvent(saveHtmxEv);
	assert.equal(saveHtmxEv.defaultPrevented, false);
	const evSub = subEnv.makeEvent('submit', { submitter: saveBtn });
	subEnv.form.dispatchEvent(evSub);
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(evSub.defaultPrevented, false);
	assert.equal(subEnv.dialogs.length, 0);

	// 5. Pending preflight blocks Package Save even if the user restores the saved branch before preflight settles,
	//    and discards the stale preflight response without opening a confirmation modal for the abandoned branch.
	let resolvePendingPreflight;
	const pendingPreflight = new Promise((resolve) => {
		resolvePendingPreflight = resolve;
	});
	const staleEnv = setupEditRuntime({
		dialogImpl(_trigger, body, options, dialogs) {
			const handle = { body, options, close() {} };
			dialogs.push(handle);
			return handle;
		},
		fetchImpl: () => pendingPreflight,
		nextBranch: 'develop',
	});
	const staleSaveBtn = staleEnv.doc.createElement('button');
	staleSaveBtn.id = 'ran-booster-package-settings-save';
	staleSaveBtn.setAttribute('data-ran-booster-package-settings-save', '');
	staleSaveBtn.setAttribute('form', staleEnv.form.id);
	staleEnv.doc.body.appendChild(staleSaveBtn);

	const initialSaveClick = staleSaveBtn.click();
	assert.equal(initialSaveClick.defaultPrevented, true);
	assert.equal(staleEnv.form.dataset.ranBoosterBranchSwitchChecking, '1');
	assert.equal(staleSaveBtn.getAttribute('aria-disabled'), 'true');
	assert.equal(staleSaveBtn.getAttribute('aria-busy'), 'true');

	// Restore the saved branch while preflight for "develop" is still in flight.
	staleEnv.branchInput.value = 'main';
	const busyClickEv = staleSaveBtn.click();
	assert.equal(
		busyClickEv.defaultPrevented,
		true,
		'Restoring the saved branch while preflight is pending must not bypass the busy click guard.'
	);
	const busyHtmxEv = staleEnv.makeEvent('htmx:beforeRequest', {
		bubbles: true,
		cancelable: true,
	});
	staleSaveBtn.dispatchEvent(busyHtmxEv);
	assert.equal(
		busyHtmxEv.defaultPrevented,
		true,
		'Restoring the saved branch while preflight is pending must still block htmx:beforeRequest.'
	);
	const busySubmitEv = staleEnv.makeEvent('submit', {
		submitter: staleSaveBtn,
	});
	staleEnv.form.dispatchEvent(busySubmitEv);
	assert.equal(
		busySubmitEv.defaultPrevented,
		true,
		'Restoring the saved branch while preflight is pending must still block form submit.'
	);
	assert.equal(staleEnv.getSubmitted(), 0);

	// Resolve the abandoned "develop" preflight response; it must be discarded silently and clear busy state.
	resolvePendingPreflight({
		ok: true,
		async json() {
			return {
				success: true,
				data: {
					current_branch: 'main',
					target_branch: 'develop',
					commit: 'abcdef1234567890abcdef1234567890abcdef12',
					short_commit: 'abcdef1',
					subdirectory: 'packages/plugin',
					confirm_nonce: 'confirm-nonce-stale',
					resets_to_manual: true,
					subdirectory_unverified: false,
				},
			};
		},
	});
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(
		staleEnv.dialogs.length,
		0,
		'Stale preflight response for an abandoned branch must not open a confirmation modal.'
	);
	assert.equal(staleEnv.errorBox.hidden, true);
	assert.equal(
		staleEnv.form.dataset.ranBoosterBranchSwitchChecking,
		undefined
	);
	assert.equal(staleSaveBtn.getAttribute('aria-disabled'), null);
	assert.equal(staleSaveBtn.getAttribute('aria-busy'), null);

	// Once preflight settles and busy state clears, saving on the restored branch proceeds normally.
	const afterSettleSubmitEv = staleEnv.makeEvent('submit', {
		submitter: staleSaveBtn,
	});
	staleEnv.form.dispatchEvent(afterSettleSubmitEv);
	assert.equal(afterSettleSubmitEv.defaultPrevented, false);
});

test('repository-picker branch tools discard slow lookup and list responses after repository context changes', async () => {
	const { doc, makeEvent } = createMiniDom();
	const form = doc.createElement('form');
	form.id = 'ran-booster-package-create-form';
	const providerInput = doc.createElement('input');
	providerInput.className = 'ran-booster-provider-input';
	providerInput.name = 'ran_booster[provider]';
	providerInput.value = 'gh';
	const repoInput = doc.createElement('input');
	repoInput.className = 'ran-booster-repository-input';
	repoInput.name = 'ran_booster[repository]';
	repoInput.value = 'owner/old-repo';

	const field = doc.createElement('div');
	field.setAttribute('data-ran-booster-branch-field', '');
	field.setAttribute('data-ran-booster-branch-context', 'create');
	field.setAttribute('data-ran-booster-branch-package-type', 'plugin');

	const branchInput = doc.createElement('input');
	branchInput.className = 'ran-booster-branch-input';
	branchInput.name = 'ran_booster[branch]';
	branchInput.value = '';

	const lookupBtn = doc.createElement('button');
	lookupBtn.setAttribute('data-ran-booster-branch-lookup', '');
	lookupBtn.textContent = 'Look up';

	const listBtn = doc.createElement('button');
	listBtn.setAttribute('data-ran-booster-branch-list', '');
	listBtn.textContent = 'List branches';

	const lookupStatus = doc.createElement('p');
	lookupStatus.setAttribute('data-ran-booster-branch-lookup-status', '');
	lookupStatus.hidden = true;

	const panel = doc.createElement('div');
	panel.setAttribute('data-ran-booster-branch-picker-panel', '');
	panel.hidden = true;
	const filterInput = doc.createElement('input');
	filterInput.setAttribute('data-ran-booster-branch-picker-filter', '');
	const listStatus = doc.createElement('div');
	listStatus.setAttribute('data-ran-booster-branch-picker-status', '');
	listStatus.hidden = true;
	const listEl = doc.createElement('ul');
	listEl.setAttribute('data-ran-booster-branch-picker-list', '');
	listEl.hidden = true;
	panel.append(filterInput, listStatus, listEl);

	field.append(branchInput, lookupBtn, listBtn, lookupStatus, panel);
	form.append(providerInput, repoInput, field);
	doc.body.appendChild(form);

	let resolveList;
	let resolveLookup;
	const win = {
		wp: { i18n: makeWpI18n() },
		ranBoosterRepoPicker: {
			ajaxUrl: '/wp-admin/admin-ajax.php',
			action: 'ran_booster_repository_picker',
			nonce: 'picker-nonce',
			branchListAction: 'ran_booster_list_branches',
			branchLookupAction: 'ran_booster_lookup_branch',
			branchNonce: 'branch-nonce',
			defaultProvider: 'gh',
			providers: [{ code: 'gh', label: 'GitHub', list_branches: true }],
		},
		location: { href: 'https://example.test/wp-admin/admin.php' },
		addEventListener() {},
		removeEventListener() {},
		fetch(_url, init) {
			const action = new URLSearchParams(init.body).get('action');
			if (action === 'ran_booster_list_branches') {
				return new Promise((resolve) => {
					resolveList = resolve;
				});
			}
			return new Promise((resolve) => {
				resolveLookup = resolve;
			});
		},
	};

	vm.runInNewContext(pickerSource, {
		window: win,
		document: doc,
		wp: win.wp,
		URL,
		URLSearchParams,
		AbortController,
		Event: class {
			constructor(type, init = {}) {
				this.type = type;
				this.bubbles = Boolean(init.bubbles);
			}
		},
		CustomEvent: class {
			constructor(type, init = {}) {
				this.type = type;
				this.detail = init.detail;
				this.bubbles = Boolean(init.bubbles);
			}
		},
	});

	listBtn.click();
	lookupBtn.click();
	// Branch triggers keep focusability via aria-disabled/aria-busy instead of native disabled.
	assert.equal(listBtn.disabled, false);
	assert.equal(listBtn.getAttribute('aria-disabled'), 'true');
	assert.equal(listBtn.getAttribute('aria-busy'), 'true');
	assert.equal(lookupBtn.disabled, false);
	assert.equal(lookupBtn.getAttribute('aria-disabled'), 'true');
	assert.equal(lookupBtn.getAttribute('aria-busy'), 'true');

	// Repository changes while both requests are still in flight.
	repoInput.value = 'owner/new-repo';
	form.dispatchEvent(
		makeEvent('ran-booster:repository-context-changed', {
			detail: { reason: 'repository' },
		})
	);
	assert.equal(listBtn.disabled, false);
	assert.equal(listBtn.getAttribute('aria-disabled'), null);
	assert.equal(listBtn.getAttribute('aria-busy'), null);
	assert.equal(listBtn.textContent, 'List branches');
	assert.equal(lookupBtn.disabled, false);
	assert.equal(lookupBtn.getAttribute('aria-disabled'), null);
	assert.equal(lookupBtn.getAttribute('aria-busy'), null);
	assert.equal(lookupBtn.textContent, 'Look up');
	assert.equal(panel.hidden, true);

	// Now resolve the stale responses; neither may touch the form or UI.
	resolveList({
		ok: true,
		async json() {
			return {
				success: true,
				data: { branches: ['old-main'], default_branch: 'old-main' },
			};
		},
	});
	resolveLookup({
		ok: true,
		async json() {
			return {
				success: true,
				data: {
					branch: 'old-main',
					short_commit: '1234567',
					message: 'Default branch old-main found @ 1234567.',
				},
			};
		},
	});
	await new Promise((r) => setTimeout(r, 0));

	assert.equal(branchInput.value, '');
	assert.equal(lookupStatus.hidden, true);
	assert.equal(panel.hidden, true);
	assert.equal(listEl.children.length, 0);
});

test('Switch to branch List branches renders tinted names-only list with Default badge, filters live, and populates target_branch', async () => {
	const { doc, makeEvent } = createMiniDom();
	const panel = doc.createElement('div');
	panel.setAttribute('data-ran-booster-switch-to-branch-panel', '');
	const form = doc.createElement('form');
	form.className = 'ran-booster-release-return-form';
	form.setAttribute(
		'data-ran-booster-return-preflight-url',
		'/wp-admin/admin-ajax.php'
	);
	form.setAttribute(
		'data-ran-booster-return-list-action',
		'ran_booster_branch_return_list'
	);
	form.setAttribute('data-ran-booster-return-preflight-nonce', 'ret-nonce');

	const expectedType = doc.createElement('input');
	expectedType.name = 'expected_type';
	expectedType.value = 'plugin';
	const expectedId = doc.createElement('input');
	expectedId.name = 'expected_identifier';
	expectedId.value = 'example/example.php';
	const expectedRev = doc.createElement('input');
	expectedRev.name = 'expected_source_revision';
	expectedRev.value = '3';

	const targetInput = doc.createElement('input');
	targetInput.name = 'target_branch';
	const listBtn = doc.createElement('button');
	listBtn.setAttribute('data-ran-booster-return-branch-list', '');
	listBtn.textContent = 'List branches';

	const pickerPanel = doc.createElement('div');
	pickerPanel.setAttribute('data-ran-booster-return-branch-picker-panel', '');
	pickerPanel.hidden = true;
	const filterInput = doc.createElement('input');
	filterInput.setAttribute('data-ran-booster-branch-picker-filter', '');
	const statusEl = doc.createElement('div');
	statusEl.setAttribute('data-ran-booster-branch-picker-status', '');
	statusEl.hidden = true;
	const listEl = doc.createElement('ul');
	listEl.setAttribute('data-ran-booster-branch-picker-list', '');
	listEl.hidden = true;
	pickerPanel.append(filterInput, statusEl, listEl);

	form.append(
		expectedType,
		expectedId,
		expectedRev,
		targetInput,
		listBtn,
		pickerPanel
	);
	panel.appendChild(form);
	doc.body.appendChild(panel);

	const fetchCalls = [];
	const win = {
		wp: { i18n: makeWpI18n() },
		addEventListener() {},
		removeEventListener() {},
		async fetch(url, init) {
			fetchCalls.push(new URLSearchParams(init.body));
			return {
				ok: true,
				async json() {
					return {
						successful: true,
						code: 'ready',
						data: {
							branches: ['main', 'staging', 'feature/a'],
							default_branch: 'main',
							partial: false,
							message: '',
						},
					};
				},
			};
		},
	};

	vm.runInNewContext(releaseSource, {
		window: win,
		document: doc,
		wp: win.wp,
		URL,
		URLSearchParams,
		WeakSet,
		WeakMap,
		Set,
		JSON,
		setTimeout,
		Event: class {
			constructor(type, init = {}) {
				this.type = type;
				this.bubbles = Boolean(init.bubbles);
			}
		},
		CustomEvent: class {
			constructor(type, init = {}) {
				this.type = type;
				this.bubbles = Boolean(init.bubbles);
			}
		},
	});

	const submitEv = makeEvent('submit', { submitter: listBtn });
	form.dispatchEvent(submitEv);
	assert.equal(submitEv.defaultPrevented, true);
	// Trigger stays focusable via aria-disabled/aria-busy while listing branches.
	assert.equal(listBtn.disabled, false);
	assert.equal(listBtn.getAttribute('aria-disabled'), 'true');
	assert.equal(listBtn.getAttribute('aria-busy'), 'true');
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(listBtn.disabled, false);
	assert.equal(listBtn.getAttribute('aria-disabled'), null);
	assert.equal(listBtn.getAttribute('aria-busy'), null);

	assert.equal(fetchCalls.length, 1);
	assert.equal(fetchCalls[0].get('action'), 'ran_booster_branch_return_list');
	assert.equal(pickerPanel.hidden, false);
	assert.equal(listEl.children.length, 3);
	assert.ok(
		listEl.querySelector(
			'[data-ran-booster-branch-option="main"] .ran-booster-branch-picker__default'
		)
	);

	filterInput.value = 'stag';
	filterInput.dispatchEvent(makeEvent('input'));
	assert.equal(listEl.children.length, 1);

	const stagBtn = listEl.querySelector(
		'[data-ran-booster-branch-option="staging"]'
	);
	stagBtn.click();
	assert.equal(targetInput.value, 'staging');
	assert.equal(pickerPanel.hidden, true);
});

test('repository-picker branch lookup and list errors render same-origin credential_link via DOM APIs and reject unsafe URLs', async () => {
	const { doc, makeEvent } = createMiniDom();
	const form = doc.createElement('form');
	const providerInput = doc.createElement('input');
	providerInput.name = 'ran_booster[provider]';
	providerInput.className = 'ran-booster-provider-input';
	providerInput.value = 'gh';
	const repoInput = doc.createElement('input');
	repoInput.name = 'ran_booster[repository]';
	repoInput.className = 'ran-booster-repository-input';
	repoInput.value = 'owner/repo';

	const field = doc.createElement('div');
	field.setAttribute('data-ran-booster-branch-field', '');
	field.setAttribute('data-ran-booster-branch-context', 'edit');
	field.setAttribute('data-ran-booster-branch-package-type', 'plugin');

	const branchInput = doc.createElement('input');
	branchInput.className = 'ran-booster-branch-input';
	branchInput.value = 'main';
	const lookupBtn = doc.createElement('button');
	lookupBtn.setAttribute('data-ran-booster-branch-lookup', '');
	lookupBtn.textContent = 'Look up';
	const listBtn = doc.createElement('button');
	listBtn.setAttribute('data-ran-booster-branch-list', '');
	listBtn.textContent = 'List branches';
	const lookupStatus = doc.createElement('p');
	lookupStatus.setAttribute('data-ran-booster-branch-lookup-status', '');
	lookupStatus.hidden = true;

	const panel = doc.createElement('div');
	panel.setAttribute('data-ran-booster-branch-picker-panel', '');
	panel.hidden = true;
	const listStatus = doc.createElement('div');
	listStatus.setAttribute('data-ran-booster-branch-picker-status', '');
	listStatus.hidden = true;
	const listEl = doc.createElement('ul');
	listEl.setAttribute('data-ran-booster-branch-picker-list', '');
	listEl.hidden = true;
	panel.append(listStatus, listEl);

	field.append(branchInput, lookupBtn, listBtn, lookupStatus, panel);
	form.append(providerInput, repoInput, field);
	doc.body.appendChild(form);

	let nextPayload = {
		success: false,
		data: {
			reason: 'credential_rejected',
			message:
				'The Git provider rejected the selected credential. Replace or update it.',
			credential_link: {
				url: 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&replace_credential=cred-42',
				label: 'Check saved credentials',
			},
		},
	};

	const win = {
		location: {
			href: 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php',
			origin: 'https://example.test',
		},
		ranBoosterRepoPicker: {
			ajaxUrl: 'https://example.test/wp-admin/admin-ajax.php',
			branchNonce: 'nonce-1',
			branchLookupAction: 'ran_booster_lookup_branch',
			branchListAction: 'ran_booster_list_branches',
		},
		wp: { i18n: makeWpI18n() },
		addEventListener() {},
		removeEventListener() {},
		async fetch() {
			return {
				ok: false,
				async json() {
					return nextPayload;
				},
			};
		},
	};

	vm.runInNewContext(pickerSource, {
		window: win,
		document: doc,
		wp: win.wp,
		URL,
		URLSearchParams,
		AbortController,
		Event: class {
			constructor(type, init = {}) {
				this.type = type;
				this.bubbles = Boolean(init.bubbles);
			}
		},
	});

	// 1. Authorized same-origin link on Look up error.
	lookupBtn.click();
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(lookupStatus.hidden, false);
	assert.equal(lookupStatus.classList.contains('is-error'), true);
	const lookupAnchor = lookupStatus.querySelector('a');
	assert.ok(lookupAnchor);
	assert.equal(
		lookupAnchor.getAttribute('href'),
		'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&replace_credential=cred-42'
	);
	assert.equal(lookupAnchor.textContent, 'Check saved credentials');
	assert.equal(
		lookupStatus.textContent,
		'The Git provider rejected the selected credential. Replace or update it. Check saved credentials'
	);

	// 2. Authorized same-origin link on List branches error.
	listBtn.click();
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(listStatus.hidden, false);
	assert.equal(listStatus.classList.contains('is-error'), true);
	const listAnchor = listStatus.querySelector('a');
	assert.ok(listAnchor);
	assert.equal(
		listAnchor.getAttribute('href'),
		'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&replace_credential=cred-42'
	);

	// 3. Cross-origin and javascript: URLs are dropped; plain text remains intact.
	for (const unsafeUrl of [
		'https://evil.example/wp-admin/admin.php?page=ran-booster',
		'javascript:alert(1)',
		'data:text/html,<script>alert(1)</script>',
	]) {
		nextPayload = {
			success: false,
			data: {
				reason: 'credential_rejected',
				message:
					'The Git provider rejected the selected credential. Replace or update it.',
				credential_link: {
					url: unsafeUrl,
					label: 'Check saved credentials',
				},
			},
		};
		lookupBtn.click();
		await new Promise((r) => setTimeout(r, 0));
		assert.equal(lookupStatus.querySelector('a'), null);
		assert.equal(
			lookupStatus.textContent,
			'The Git provider rejected the selected credential. Replace or update it.'
		);
	}

	// 4. Unauthorized payload omitting credential_link renders plain text with no link.
	nextPayload = {
		success: false,
		data: {
			reason: 'credential_expired',
			message:
				'The selected credential has expired. Replace or update it.',
		},
	};
	listBtn.click();
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(listStatus.querySelector('a'), null);
	assert.equal(
		listStatus.textContent,
		'The selected credential has expired. Replace or update it.'
	);

	// Make sure makeEvent stays used cleanly.
	assert.equal(makeEvent('click').type, 'click');
});

test('Switch to branch List branches renders same-origin credential_link on error and drops unsafe URLs', async () => {
	const { doc, makeEvent } = createMiniDom();
	const panel = doc.createElement('div');
	panel.setAttribute('data-ran-booster-switch-to-branch-panel', '');
	const form = doc.createElement('form');
	form.className = 'ran-booster-release-return-form';
	form.setAttribute(
		'data-ran-booster-return-preflight-url',
		'https://example.test/wp-admin/admin-ajax.php'
	);
	form.setAttribute('data-ran-booster-return-preflight-nonce', 'ret-nonce');
	form.setAttribute(
		'data-ran-booster-return-list-action',
		'ran_booster_branch_return_list'
	);
	const expectedType = doc.createElement('input');
	expectedType.name = 'expected_type';
	expectedType.value = 'plugin';
	const expectedId = doc.createElement('input');
	expectedId.name = 'expected_identifier';
	expectedId.value = 'example/example.php';
	const expectedRev = doc.createElement('input');
	expectedRev.name = 'expected_source_revision';
	expectedRev.value = '3';
	const listBtn = doc.createElement('button');
	listBtn.setAttribute('data-ran-booster-return-branch-list', '');
	listBtn.textContent = 'List branches';

	const pickerPanel = doc.createElement('div');
	pickerPanel.setAttribute('data-ran-booster-return-branch-picker-panel', '');
	pickerPanel.hidden = true;
	const statusEl = doc.createElement('div');
	statusEl.setAttribute('data-ran-booster-branch-picker-status', '');
	statusEl.hidden = true;
	const listEl = doc.createElement('ul');
	listEl.setAttribute('data-ran-booster-branch-picker-list', '');
	listEl.hidden = true;
	pickerPanel.append(statusEl, listEl);
	form.append(expectedType, expectedId, expectedRev, listBtn, pickerPanel);
	panel.appendChild(form);
	doc.body.appendChild(panel);

	let responsePayload = {
		successful: false,
		code: 'credential_rejected',
		data: {
			reason: 'credential_rejected',
			message:
				'The Git provider rejected the selected credential. Replace or update it.',
			credential_link: {
				url: 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&replace_credential=cred-55',
				label: 'Check saved credentials',
			},
		},
	};

	const win = {
		location: {
			href: 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php',
			origin: 'https://example.test',
		},
		wp: { i18n: makeWpI18n() },
		addEventListener() {},
		removeEventListener() {},
		async fetch() {
			return {
				ok: true,
				async json() {
					return responsePayload;
				},
			};
		},
	};

	vm.runInNewContext(releaseSource, {
		window: win,
		document: doc,
		wp: win.wp,
		URL,
		URLSearchParams,
		WeakSet,
		WeakMap,
		Set,
		JSON,
		setTimeout,
		Event: class {
			constructor(type, init = {}) {
				this.type = type;
				this.bubbles = Boolean(init.bubbles);
			}
		},
		CustomEvent: class {
			constructor(type, init = {}) {
				this.type = type;
				this.bubbles = Boolean(init.bubbles);
			}
		},
	});

	form.dispatchEvent(makeEvent('submit', { submitter: listBtn }));
	await new Promise((r) => setTimeout(r, 0));
	const anchor = statusEl.querySelector('a');
	assert.ok(anchor);
	assert.equal(
		anchor.getAttribute('href'),
		'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&replace_credential=cred-55'
	);
	assert.equal(anchor.textContent, 'Check saved credentials');

	// Cross-origin URL is dropped.
	responsePayload = {
		successful: false,
		code: 'credential_rejected',
		data: {
			reason: 'credential_rejected',
			message:
				'The Git provider rejected the selected credential. Replace or update it.',
			credential_link: {
				url: 'https://attacker.example/wp-admin/admin.php',
				label: 'Check saved credentials',
			},
		},
	};
	form.dispatchEvent(makeEvent('submit', { submitter: listBtn }));
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(statusEl.querySelector('a'), null);
});
