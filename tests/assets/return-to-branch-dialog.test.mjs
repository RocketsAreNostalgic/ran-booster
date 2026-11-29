import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-release-management.js', import.meta.url),
	'utf8'
);

const COMMIT_SHA = 'abcdef1234567890abcdef1234567890abcdef12';

function createFakeDom({
	hasSharedErrorHost = true,
	ariaDisabled = 'false',
	targetBranch = 'main',
} = {}) {
	const documentListeners = [];

	class FakeElement {
		constructor(tagName) {
			this.tagName = tagName.toUpperCase();
			this.children = [];
			this.parentNode = null;
			this.attributes = new Map();
			this.listeners = new Map();
			this.dataset = {};
			this.style = {};
			this.hidden = false;
			this.disabled = false;
			this.checked = false;
			this.type = '';
			this.name = '';
			this.value = '';
			this.href = '';
			this.id = '';
			this.className = '';
			this._textContent = '';
			this.focused = false;
			this.submittedWith = null;
			this.nativeSubmitted = 0;
		}

		get textContent() {
			if (this.children.length === 0) {
				return this._textContent;
			}
			return (
				this._textContent +
				this.children.map((child) => child.textContent).join('')
			);
		}

		set textContent(value) {
			this.children = [];
			this._textContent = String(value);
		}

		setAttribute(name, value) {
			this.attributes.set(name, String(value));
			if (name === 'id') {
				this.id = String(value);
			}
		}

		getAttribute(name) {
			if (name === 'id' && this.id) {
				return this.id;
			}
			return this.attributes.has(name) ? this.attributes.get(name) : null;
		}

		hasAttribute(name) {
			return this.attributes.has(name);
		}

		removeAttribute(name) {
			this.attributes.delete(name);
		}

		appendChild(node) {
			if (node.parentNode) {
				const idx = node.parentNode.children.indexOf(node);
				if (idx !== -1) {
					node.parentNode.children.splice(idx, 1);
				}
			}
			node.parentNode = this;
			this.children.push(node);
			return node;
		}

		append(...nodes) {
			for (const node of nodes) {
				this.appendChild(node);
			}
		}

		replaceChildren(...nodes) {
			for (const child of [...this.children]) {
				child.parentNode = null;
			}
			this.children = [];
			this._textContent = '';
			for (const node of nodes) {
				this.appendChild(node);
			}
		}

		after(node) {
			if (!this.parentNode) {
				return;
			}
			if (node.parentNode) {
				const oldIdx = node.parentNode.children.indexOf(node);
				if (oldIdx !== -1) {
					node.parentNode.children.splice(oldIdx, 1);
				}
			}
			const idx = this.parentNode.children.indexOf(this);
			node.parentNode = this.parentNode;
			this.parentNode.children.splice(idx + 1, 0, node);
		}

		prepend(node) {
			node.parentNode = this;
			this.children.unshift(node);
		}

		remove() {
			if (this.parentNode) {
				const idx = this.parentNode.children.indexOf(this);
				if (idx !== -1) {
					this.parentNode.children.splice(idx, 1);
				}
				this.parentNode = null;
			}
		}

		addEventListener(type, fn) {
			const list = this.listeners.get(type) || [];
			list.push(fn);
			this.listeners.set(type, list);
		}

		dispatchClick() {
			for (const fn of this.listeners.get('click') || []) {
				fn({ target: this });
			}
		}

		dispatchChange() {
			for (const fn of this.listeners.get('change') || []) {
				fn({ target: this });
			}
		}

		focus() {
			this.focused = true;
		}

		scrollIntoView() {}

		contains(node) {
			return (
				this === node ||
				this.children.some((child) => child.contains(node))
			);
		}

		matches(selector) {
			if (selector === '.ran-booster-release-return-form') {
				return this.className
					.split(/\s+/)
					.includes('ran-booster-release-return-form');
			}
			if (
				selector ===
				'.ran-booster-release-return-form[data-ran-booster-return-preflight-url]'
			) {
				return (
					this.className
						.split(/\s+/)
						.includes('ran-booster-release-return-form') &&
					this.hasAttribute('data-ran-booster-return-preflight-url')
				);
			}
			return false;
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
			if (selector === '[data-ran-booster-switch-preflight-error]') {
				return doc.body.findAll((el) =>
					el.hasAttribute('data-ran-booster-switch-preflight-error')
				);
			}
			if (selector === '[data-ran-booster-ui-notice-primary]') {
				return this.findAll((el) =>
					el.hasAttribute('data-ran-booster-ui-notice-primary')
				);
			}
			if (selector === '[data-ran-booster-switch-dialog-host]') {
				return this.findAll((el) =>
					el.hasAttribute('data-ran-booster-switch-dialog-host')
				);
			}
			if (selector === '[data-ran-booster-use-branch]') {
				return this.findAll((el) =>
					el.hasAttribute('data-ran-booster-use-branch')
				);
			}
			if (selector === 'button[type="submit"]') {
				return this.findAll(
					(el) => el.tagName === 'BUTTON' && el.type === 'submit'
				);
			}
			const hiddenMatch = selector.match(
				/^input\[type="hidden"\]\[name="([^"]+)"\]$/
			);
			if (hiddenMatch) {
				return this.findAll(
					(el) =>
						el.tagName === 'INPUT' &&
						el.type === 'hidden' &&
						el.name === hiddenMatch[1]
				);
			}
			const inputMatch = selector.match(/^input\[name="([^"]+)"\]$/);
			if (inputMatch) {
				return this.findAll(
					(el) => el.tagName === 'INPUT' && el.name === inputMatch[1]
				);
			}
			return [];
		}
	}

	const doc = {
		body: new FakeElement('body'),
		sharedErrorHost: null,
		createElement(tag) {
			return new FakeElement(tag);
		},
		createTextNode(text) {
			const node = new FakeElement('#text');
			node._textContent = String(text);
			return node;
		},
		getElementById(id) {
			if (
				hasSharedErrorHost &&
				id === 'ran-booster-package-mutation-error'
			) {
				return doc.sharedErrorHost;
			}
			return null;
		},
		querySelector() {
			return null;
		},
		querySelectorAll(selector) {
			if (selector === '[data-ran-booster-switch-preflight-error]') {
				return doc.body.querySelectorAll(selector);
			}
			return [];
		},
		addEventListener(type, listener, capture = false) {
			documentListeners.push({ type, listener, capture });
		},
	};

	if (hasSharedErrorHost) {
		const errorHost = new FakeElement('div');
		errorHost.id = 'ran-booster-package-mutation-error';
		errorHost.hidden = true;
		const primary = new FakeElement('p');
		primary.setAttribute('data-ran-booster-ui-notice-primary', '');
		errorHost.appendChild(primary);
		doc.body.appendChild(errorHost);
		doc.sharedErrorHost = errorHost;
	}

	const form = new FakeElement('form');
	form.className =
		'ran-booster-source-switch-bar ran-booster-release-return-form ran-booster-source-transition';
	form.setAttribute(
		'data-ran-booster-return-preflight-url',
		'/wp-admin/admin-ajax.php'
	);
	form.setAttribute(
		'data-ran-booster-return-preflight-action',
		'ran_booster_branch_return_preflight'
	);
	form.setAttribute('data-ran-booster-return-preflight-nonce', 'pf-ret-1');

	for (const [name, value] of [
		['action', 'ran_booster_release_return_to_branch'],
		['_wpnonce', 'initial-return-nonce'],
		['expected_type', 'plugin'],
		['expected_identifier', 'example/example.php'],
		['expected_source_revision', '4'],
	]) {
		const hidden = new FakeElement('input');
		hidden.type = 'hidden';
		hidden.name = name;
		hidden.value = value;
		form.appendChild(hidden);
	}

	const branchInput = new FakeElement('input');
	branchInput.type = 'text';
	branchInput.name = 'target_branch';
	branchInput.value = targetBranch;
	form.appendChild(branchInput);

	const submitButton = new FakeElement('button');
	submitButton.type = 'submit';
	submitButton.setAttribute('data-ran-booster-use-branch', '');
	submitButton.setAttribute('aria-disabled', ariaDisabled);
	submitButton.form = form;
	form.appendChild(submitButton);

	doc.body.appendChild(form);
	doc.form = form;

	return {
		doc,
		form,
		branchInput,
		submitButton,
		documentListeners,
	};
}

function bootReturnRuntime({
	fetchImpl,
	openDialogImpl,
	hasSharedErrorHost = true,
	ariaDisabled = 'false',
	targetBranch = 'main',
} = {}) {
	const dom = createFakeDom({
		hasSharedErrorHost,
		ariaDisabled,
		targetBranch,
	});
	const win = {
		location: {
			href: 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins',
			origin: 'https://example.test',
		},
		wp: {
			i18n: {
				__(text) {
					return text;
				},
				sprintf(format, ...args) {
					let out = format.replace(/%(\d+)\$s/g, (_, idx) =>
						String(args[Number(idx) - 1] ?? '')
					);
					let i = 0;
					out = out.replace(/%s/g, () => String(args[i++] ?? ''));
					return out;
				},
			},
		},
		fetch: fetchImpl,
		ranBoosterOpenDialog: openDialogImpl,
	};

	const context = {
		window: win,
		document: dom.doc,
		wp: win.wp,
		URL,
		URLSearchParams,
		WeakSet,
		JSON,
		setTimeout,
	};
	vm.runInNewContext(source, context);

	const submitEntries = dom.documentListeners.filter(
		(entry) => entry.type === 'submit' && entry.capture === true
	);
	assert.ok(
		submitEntries.length > 0,
		'Expected capture-phase submit handler.'
	);

	async function triggerSubmit(submitter = dom.submitButton) {
		const event = {
			target: dom.form,
			submitter,
			defaultPrevented: false,
			propagationStopped: false,
			preventDefault() {
				this.defaultPrevented = true;
			},
			stopPropagation() {
				this.propagationStopped = true;
			},
		};
		for (const entry of submitEntries) {
			await entry.listener(event);
		}
		return event;
	}

	return { ...dom, win, triggerSubmit };
}

test('newer branch return preflight opens dialog and submits confirmed hidden inputs', async () => {
	const fetchCalls = [];
	const events = [];
	let dialogCall = null;

	const env = bootReturnRuntime({
		targetBranch: 'develop',
		async fetchImpl(url, init) {
			fetchCalls.push({ url, body: String(init.body) });
			return {
				ok: true,
				async json() {
					return {
						successful: true,
						data: {
							branch: 'develop',
							commit: COMMIT_SHA,
							short_commit: 'abcdef1',
							branch_version: '1.2.0',
							installed_version: '1.0.0',
							relationship: 'newer',
							confirmed_return_nonce: 'signed-ret-1',
							return_nonce: 'fresh-return-nonce',
						},
					};
				},
			};
		},
		openDialogImpl(trigger, content, options) {
			dialogCall = { trigger, content, options };
			return {
				teardown() {
					events.push('teardown');
				},
				close() {
					events.push('close');
				},
			};
		},
	});
	env.form.requestSubmit = (submitter) => {
		events.push('requestSubmit');
		env.form.submittedWith = submitter;
	};

	const ev = await env.triggerSubmit();
	assert.equal(ev.defaultPrevented, true);
	assert.equal(ev.propagationStopped, true);
	assert.equal(fetchCalls.length, 1);

	const params = new URLSearchParams(fetchCalls[0].body);
	assert.equal(params.get('action'), 'ran_booster_branch_return_preflight');
	assert.equal(params.get('_wpnonce'), 'pf-ret-1');
	assert.equal(params.get('expected_type'), 'plugin');
	assert.equal(params.get('expected_identifier'), 'example/example.php');
	assert.equal(params.get('expected_source_revision'), '4');
	assert.equal(params.get('target_branch'), 'develop');

	assert.ok(dialogCall, 'Expected ranBoosterOpenDialog call.');
	assert.equal(dialogCall.options.title, 'Switch to Branch?');
	assert.match(
		dialogCall.content.textContent,
		/Installed: 1\.0\.0 → Branch develop @ abcdef1 \(1\.2\.0\)\./
	);
	assert.match(
		dialogCall.content.textContent,
		/Installs immediately\. After switching, Updates will be set to Manual\. Existing repository webhook configuration is unchanged\./
	);

	const confirmBtn = dialogCall.options.footer.findAll((el) =>
		el.hasAttribute('data-ran-booster-return-confirm')
	)[0];
	assert.ok(confirmBtn);
	assert.equal(confirmBtn.textContent, 'Switch and update to 1.2.0');
	assert.equal(confirmBtn.disabled, false);

	confirmBtn.dispatchClick();
	assert.deepEqual(events, ['teardown', 'requestSubmit']);
	assert.equal(env.form.dataset.ranBoosterReturnConfirmed, '1');
	assert.equal(
		env.form.querySelector('input[type="hidden"][name="_wpnonce"]')?.value,
		'fresh-return-nonce'
	);
	assert.equal(
		env.form.querySelector('input[type="hidden"][name="confirm_return"]')
			?.value,
		'1'
	);
	assert.equal(
		env.form.querySelector('input[type="hidden"][name="confirmed_branch"]')
			?.value,
		'develop'
	);
	assert.equal(
		env.form.querySelector('input[type="hidden"][name="confirmed_commit"]')
			?.value,
		COMMIT_SHA
	);
	assert.equal(
		env.form.querySelector(
			'input[type="hidden"][name="confirmed_branch_version"]'
		)?.value,
		'1.2.0'
	);
	assert.equal(
		env.form.querySelector(
			'input[type="hidden"][name="confirmed_installed_version"]'
		)?.value,
		'1.0.0'
	);
	assert.equal(
		env.form.querySelector(
			'input[type="hidden"][name="confirmed_branch_older"]'
		)?.value,
		'0'
	);
	assert.equal(
		env.form.querySelector(
			'input[type="hidden"][name="confirmed_return_nonce"]'
		)?.value,
		'signed-ret-1'
	);
	assert.equal(
		env.form.querySelector(
			'input[type="hidden"][name="confirm_older_branch"]'
		),
		null
	);
});

test('same branch version shows reinstall copy and allows confirm without checkbox', async () => {
	let dialogCall = null;
	const env = bootReturnRuntime({
		targetBranch: '',
		async fetchImpl(url, init) {
			const params = new URLSearchParams(String(init.body));
			assert.equal(params.get('target_branch'), '');
			return {
				ok: true,
				async json() {
					return {
						successful: true,
						data: {
							branch: 'main',
							commit: COMMIT_SHA,
							short_commit: 'abcdef1',
							branch_version: '1.0.0',
							installed_version: '1.0.0',
							relationship: 'same',
							confirmed_return_nonce: 'signed-same',
							return_nonce: 'ret-same',
						},
					};
				},
			};
		},
		openDialogImpl(trigger, content, options) {
			dialogCall = { trigger, content, options };
			return { teardown() {}, close() {} };
		},
	});

	await env.triggerSubmit();
	assert.ok(dialogCall);
	assert.match(
		dialogCall.content.textContent,
		/Same version: this replaces the installed files with the branch code\./
	);
	const checkbox = dialogCall.content.findAll((el) =>
		el.hasAttribute('data-ran-booster-return-older-consent')
	)[0];
	assert.equal(checkbox, undefined);
	const confirmBtn = dialogCall.options.footer.findAll((el) =>
		el.hasAttribute('data-ran-booster-return-confirm')
	)[0];
	assert.equal(confirmBtn.textContent, 'Switch and reinstall 1.0.0');
	assert.equal(confirmBtn.disabled, false);
});

test('older branch requires consent checkbox before enabling downgrade submit', async () => {
	let dialogCall = null;
	let submitted = 0;
	const env = bootReturnRuntime({
		async fetchImpl() {
			return {
				ok: true,
				async json() {
					return {
						successful: true,
						data: {
							branch: 'legacy',
							commit: COMMIT_SHA,
							short_commit: 'abcdef1',
							branch_version: '0.9.0',
							installed_version: '1.0.0',
							relationship: 'older',
							confirmed_return_nonce: 'signed-older',
							return_nonce: 'ret-older',
						},
					};
				},
			};
		},
		openDialogImpl(trigger, content, options) {
			dialogCall = { trigger, content, options };
			return { teardown() {}, close() {} };
		},
	});
	env.form.requestSubmit = () => {
		submitted += 1;
	};

	await env.triggerSubmit();
	assert.ok(dialogCall);
	assert.match(
		dialogCall.content.textContent,
		/This branch version is older than what's installed\. Switching replaces the code but cannot roll back database changes\. Have a recent database backup ready\./
	);
	assert.match(
		dialogCall.content.textContent,
		/I understand the database won't be rolled back\./
	);

	const checkbox = dialogCall.content.findAll((el) =>
		el.hasAttribute('data-ran-booster-return-older-consent')
	)[0];
	const confirmBtn = dialogCall.options.footer.findAll((el) =>
		el.hasAttribute('data-ran-booster-return-confirm')
	)[0];
	assert.ok(checkbox);
	assert.equal(confirmBtn.textContent, 'Switch and downgrade to 0.9.0');
	assert.equal(confirmBtn.disabled, true);

	// Clicking confirm before checking does nothing.
	confirmBtn.dispatchClick();
	assert.equal(submitted, 0);

	// Checking consent enables confirm and sets confirm_older_branch=1 on submit.
	checkbox.checked = true;
	checkbox.dispatchChange();
	assert.equal(confirmBtn.disabled, false);

	confirmBtn.dispatchClick();
	assert.equal(submitted, 1);
	assert.equal(
		env.form.querySelector(
			'input[type="hidden"][name="confirmed_branch_older"]'
		)?.value,
		'1'
	);
	assert.equal(
		env.form.querySelector(
			'input[type="hidden"][name="confirm_older_branch"]'
		)?.value,
		'1'
	);
});

test('cancelling return dialog closes without submitting or setting confirmation inputs', async () => {
	let closed = 0;
	let submitted = 0;
	let dialogCall = null;
	const env = bootReturnRuntime({
		async fetchImpl() {
			return {
				ok: true,
				async json() {
					return {
						successful: true,
						data: {
							branch: 'main',
							commit: COMMIT_SHA,
							short_commit: 'abcdef1',
							branch_version: '1.1.0',
							installed_version: '1.0.0',
							relationship: 'newer',
							confirmed_return_nonce: 'signed-cancel',
							return_nonce: 'ret-cancel',
						},
					};
				},
			};
		},
		openDialogImpl(trigger, content, options) {
			dialogCall = { trigger, content, options };
			return {
				close() {
					closed += 1;
				},
				teardown() {},
			};
		},
	});
	env.form.requestSubmit = () => {
		submitted += 1;
	};

	await env.triggerSubmit();
	const cancelBtn = dialogCall.options.footer.findAll((el) =>
		el.hasAttribute('data-ran-booster-return-cancel')
	)[0];
	assert.ok(cancelBtn);
	cancelBtn.dispatchClick();
	assert.equal(closed, 1);
	assert.equal(submitted, 0);
	assert.equal(
		env.form.querySelector('input[type="hidden"][name="confirm_return"]'),
		null
	);
});

test('preflight failure displays inline error in shared error host without opening dialog', async () => {
	let opened = 0;
	const env = bootReturnRuntime({
		async fetchImpl() {
			return {
				ok: true,
				async json() {
					return {
						successful: false,
						data: {
							message: 'The chosen branch could not be found.',
						},
					};
				},
			};
		},
		openDialogImpl() {
			opened += 1;
			return null;
		},
	});

	await env.triggerSubmit();
	assert.equal(opened, 0);
	assert.equal(env.doc.sharedErrorHost.hidden, false);
	assert.equal(
		env.doc.sharedErrorHost.querySelector(
			'[data-ran-booster-ui-notice-primary]'
		).textContent,
		'The chosen branch could not be found.'
	);
});

test('missing dialog runtime falls back to native server-side confirmation submit', async () => {
	let fetchCalled = 0;
	const env = bootReturnRuntime({
		async fetchImpl() {
			fetchCalled += 1;
			return { ok: true, async json() {} };
		},
		openDialogImpl: undefined,
	});

	const ev = await env.triggerSubmit();
	assert.equal(fetchCalled, 0);
	assert.equal(ev.defaultPrevented, false);
});

test('blocked Use branch button cancels submit without running preflight', async () => {
	let fetchCalled = 0;
	const env = bootReturnRuntime({
		ariaDisabled: 'true',
		async fetchImpl() {
			fetchCalled += 1;
			return { ok: true, async json() {} };
		},
		openDialogImpl() {
			return null;
		},
	});

	const ev = await env.triggerSubmit();
	assert.equal(fetchCalled, 0);
	assert.equal(ev.defaultPrevented, true);
});
