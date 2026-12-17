import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-packages.js', import.meta.url),
	'utf8'
);
const enhancedMutationsSource = fs.readFileSync(
	new URL('../../assets/ran-booster-enhanced-mutations.js', import.meta.url),
	'utf8'
);

function loadFunction(name, dependencies = {}, scriptSource = source) {
	const signature = `\tfunction ${name}(`;
	const start = scriptSource.indexOf(signature);

	assert.notEqual(start, -1, `The ${name} function must exist.`);

	let depth = 0;
	let end = -1;
	for (
		let index = scriptSource.indexOf('{', start);
		index < scriptSource.length;
		index++
	) {
		if (scriptSource[index] === '{') {
			depth += 1;
		} else if (scriptSource[index] === '}') {
			depth -= 1;
			if (depth === 0) {
				end = index + 1;
				break;
			}
		}
	}

	assert.notEqual(end, -1, `The ${name} function must be complete.`);

	return Function(
		...Object.keys(dependencies),
		`"use strict"; return (${scriptSource.slice(start, end)});`
	)(...Object.values(dependencies));
}

function form({ action = '', canonical = true, enhanced = false } = {}) {
	const attributes = new Map([
		['action', action],
		['method', 'post'],
	]);
	if (enhanced) {
		attributes.set('data-ran-booster-enhanced-mutation', '');
		attributes.set('data-ran-booster-package-mutation', '');
		attributes.set('hx-post', action);
		attributes.set('hx-select', '#wpbody-content');
		attributes.set('hx-swap', 'outerHTML show:none');
		attributes.set('hx-sync', 'this:drop');
		attributes.set('hx-target', '#wpbody-content');
		attributes.set(
			'data-ran-booster-error-target',
			'#ran-booster-package-mutation-error'
		);
	} else if (canonical) {
		attributes.set('data-ran-booster-package-mutation', '');
	}

	return {
		attributes,
		getAttribute(name) {
			return attributes.get(name) ?? null;
		},
		hasAttribute(name) {
			return attributes.has(name);
		},
		querySelector(selector) {
			return canonical && selector === 'input[name="ran_booster[action]"]'
				? {}
				: null;
		},
		setAttribute(name, value) {
			attributes.set(name, String(value));
		},
	};
}

test('all canonical package operation forms inherit the shared HTMX contract', () => {
	const editForm = form();
	const adminPostForm = form({ action: '/wp-admin/admin-post.php' });
	const unrelatedForm = form({ canonical: false });
	const processed = [];
	const init = loadFunction('initPackageMutationForms', {
		document: {
			querySelectorAll(selector) {
				assert.equal(
					selector,
					'.ran-booster-admin form[method="post"][data-ran-booster-package-mutation]'
				);
				return [editForm, adminPostForm];
			},
		},
		window: {
			htmx: {
				process(candidate) {
					processed.push(candidate);
				},
			},
		},
	});

	init();

	for (const candidate of [editForm, adminPostForm]) {
		assert.equal(
			candidate.attributes.get('data-ran-booster-enhanced-mutation'),
			''
		);
		assert.equal(
			candidate.attributes.get('data-ran-booster-package-mutation'),
			''
		);
		assert.equal(candidate.attributes.get('hx-target'), '#wpbody-content');
		assert.equal(candidate.attributes.get('hx-select'), '#wpbody-content');
		assert.equal(
			candidate.attributes.get('hx-swap'),
			'outerHTML show:none'
		);
		assert.equal(candidate.attributes.get('hx-sync'), 'this:drop');
		assert.equal(
			candidate.attributes.get('data-ran-booster-error-target'),
			'#ran-booster-package-mutation-error'
		);
	}
	assert.equal(editForm.attributes.get('hx-post'), '');
	assert.equal(
		adminPostForm.attributes.get('hx-post'),
		'/wp-admin/admin-post.php'
	);
	assert.equal(
		unrelatedForm.attributes.has('data-ran-booster-enhanced-mutation'),
		false
	);
	assert.deepEqual(processed, [editForm, adminPostForm]);
});

test('an add-on package form keeps its anchored swap while Core derives the rest', () => {
	const addOnForm = form({ action: '/wp-admin/admin-post.php' });
	addOnForm.setAttribute(
		'hx-swap',
		'outerHTML show:#ran-booster-advanced-source-settings:top'
	);
	const processed = [];
	const init = loadFunction('initPackageMutationForms', {
		document: {
			querySelectorAll() {
				return [addOnForm];
			},
		},
		window: {
			htmx: {
				process(candidate) {
					processed.push(candidate);
				},
			},
		},
	});

	init();

	assert.equal(
		addOnForm.getAttribute('hx-swap'),
		'outerHTML show:#ran-booster-advanced-source-settings:top'
	);
	assert.equal(addOnForm.getAttribute('hx-post'), '/wp-admin/admin-post.php');
	assert.equal(addOnForm.getAttribute('hx-target'), '#wpbody-content');
	assert.equal(addOnForm.getAttribute('hx-select'), '#wpbody-content');
	assert.equal(addOnForm.getAttribute('hx-sync'), 'this:drop');
	assert.deepEqual(processed, [addOnForm]);
});

test('an absolute native action becomes an origin-relative HTMX post target', () => {
	const absoluteAction = 'http://localhost:10008/wp-admin/admin-post.php';
	const mutationForm = form({ action: absoluteAction });
	const init = loadFunction('initPackageMutationForms', {
		document: {
			querySelectorAll() {
				return [mutationForm];
			},
		},
		window: {
			htmx: { process() {} },
		},
	});

	init();

	assert.equal(mutationForm.getAttribute('action'), absoluteAction);
	assert.equal(
		mutationForm.getAttribute('hx-post'),
		'/wp-admin/admin-post.php'
	);
});

test('an existing package mutation contract is not reprocessed', () => {
	const enhancedForm = form({ enhanced: true });
	let processCalls = 0;
	const init = loadFunction('initPackageMutationForms', {
		document: {
			querySelectorAll() {
				return [enhancedForm];
			},
		},
		window: {
			htmx: {
				process() {
					processCalls += 1;
				},
			},
		},
	});

	init();

	assert.equal(processCalls, 0);
});

test('a package operation can explicitly retain native submission', () => {
	const nativeForm = form();
	nativeForm.attributes.set('data-ran-booster-native-submit', '');
	let processCalls = 0;
	const init = loadFunction('initPackageMutationForms', {
		document: {
			querySelectorAll() {
				return [nativeForm];
			},
		},
		window: {
			htmx: {
				process() {
					processCalls += 1;
				},
			},
		},
	});

	init();

	assert.equal(
		nativeForm.attributes.has('data-ran-booster-enhanced-mutation'),
		false
	);
	assert.equal(processCalls, 0);
});

test('row update buttons only blur on pointer clicks so keyboard focus survives until HTMX captures it', () => {
	let blurs = 0;
	const button = {
		getAttribute: () => null,
		closest: (selector) =>
			selector === '.button-update-package' ? button : null,
		blur() {
			blurs += 1;
		},
	};
	const handleClick = loadFunction(
		'handlePackageReinstallClick',
		{
			confirmPackageReinstall: () => 'proceed',
			markPackageUpdateSubmitting: () => true,
		},
		enhancedMutationsSource
	);

	handleClick({ target: button, detail: 0 });
	assert.equal(blurs, 0);

	handleClick({ target: button, detail: 1 });
	assert.equal(blurs, 1);
});

test('delegated confirm handler fires with only enhanced-mutations.js and never double-prompts', () => {
	function boot({ loadPackages = false, confirmImpl }) {
		const clicks = [];
		const doc = {
			readyState: 'loading',
			documentElement: { clientWidth: 1280 },
			addEventListener: (type, handler, capture) =>
				type === 'click' && capture && clicks.push(handler),
			getElementById: () => null,
			querySelector: () => null,
			querySelectorAll: () => [],
			dispatchEvent: () => true,
		};
		const win = {
			innerHeight: 800,
			confirm: confirmImpl,
			addEventListener() {},
			CustomEvent: class CustomEvent {},
		};
		const wp = {
			domReady(callback) {
				if (doc.readyState === 'loading') {
					doc.addEventListener('DOMContentLoaded', callback, {
						once: true,
					});
					return;
				}
				callback();
			},
			i18n: {
				__: (s) => s,
				_n: (a) => a,
				_x: (s) => s,
				sprintf: (s) => s,
			},
		};
		win.wp = wp;
		const ctx = vm.createContext({
			window: win,
			document: doc,
			wp,
			CustomEvent: win.CustomEvent,
			WeakMap,
			WeakSet,
			Map,
			Set,
			queueMicrotask,
		});
		vm.runInContext(enhancedMutationsSource, ctx);
		if (loadPackages) {
			vm.runInContext(source, ctx);
		}
		return {
			ctx,
			click(target, detail = 0) {
				const ev = {
					target,
					detail,
					defaultPrevented: false,
					stopped: false,
					preventDefault() {
						this.defaultPrevented = true;
					},
					stopPropagation() {
						this.stopped = true;
					},
				};
				clicks.forEach((fn) => fn(ev));
				return ev;
			},
		};
	}

	let answer = false;
	const prompts = [];
	const providerButton = {
		getAttribute: (name) =>
			name === 'data-reinstall-confirm-message'
				? 'Remove this webhook?'
				: null,
		closest: (sel) =>
			sel === 'button[data-reinstall-confirm-message]'
				? providerButton
				: null,
	};
	const providerOnly = boot({
		confirmImpl: (msg) => {
			prompts.push(msg);
			return answer;
		},
	});
	const cancelled = providerOnly.click(providerButton);
	assert.equal(cancelled.defaultPrevented, true);
	assert.equal(cancelled.stopped, true);
	answer = true;
	const accepted = providerOnly.click(providerButton);
	assert.equal(accepted.defaultPrevented, false);
	assert.equal(accepted.stopped, false);
	assert.deepEqual(prompts, ['Remove this webhook?', 'Remove this webhook?']);

	prompts.length = 0;
	const packageButton = {
		...providerButton,
		closest: (sel) =>
			sel === '.button-update-package' ||
			sel === 'button[data-reinstall-confirm-message]'
				? packageButton
				: null,
	};
	const bothScripts = boot({
		loadPackages: true,
		confirmImpl: (msg) => {
			prompts.push(msg);
			return true;
		},
	});
	bothScripts.click(packageButton, 1);
	vm.runInContext(enhancedMutationsSource, bothScripts.ctx);
	bothScripts.click(packageButton, 0);
	assert.deepEqual(prompts, ['Remove this webhook?', 'Remove this webhook?']);
});

test('enhanced-mutations boots via wp.domReady to produce submitter and announcement feedback and rejects a disabled ready callback', () => {
	function runStartup(readyEnabled) {
		const docListeners = new Map();
		const busyStatus = { textContent: '' };
		const attrs = new Map([
			['data-ran-booster-busy-label', 'Saving…'],
			['data-ran-booster-busy-message', 'Saving package settings.'],
		]);
		const submitter = {
			disabled: false,
			isConnected: true,
			style: { minInlineSize: '' },
			classList: {
				names: new Set(),
				add(...list) {
					list.forEach((name) => this.names.add(name));
				},
				remove(...list) {
					list.forEach((name) => this.names.delete(name));
				},
				contains(name) {
					return this.names.has(name);
				},
			},
			_text: 'Save',
			children: [],
			get textContent() {
				return this.children.length
					? this.children.map((c) => c.textContent).join('')
					: this._text;
			},
			set textContent(value) {
				this._text = value;
				this.children = [];
			},
			get childNodes() {
				return this.children.length
					? [...this.children]
					: [{ textContent: this._text }];
			},
			replaceChildren(...nodes) {
				this._text = '';
				this.children = nodes;
			},
			append(child) {
				this.children.push(child);
			},
			getAttribute: (name) => (attrs.has(name) ? attrs.get(name) : null),
			hasAttribute: (name) => attrs.has(name),
			setAttribute: (name, value) => attrs.set(name, String(value)),
			removeAttribute: (name) => attrs.delete(name),
			getBoundingClientRect: () => ({ width: 88 }),
			closest: () => null,
			matches: () => false,
		};
		const formAttrs = new Map([
			['data-ran-booster-enhanced-mutation', ''],
			['data-ran-booster-package-mutation', ''],
		]);
		const targetForm = {
			isConnected: true,
			dataset: {},
			elements: Object.assign([submitter], { namedItem: () => null }),
			classList: { add() {}, remove() {}, contains: () => false },
			getAttribute: (name) =>
				formAttrs.has(name) ? formAttrs.get(name) : null,
			hasAttribute: (name) => formAttrs.has(name),
			setAttribute: (name, value) => formAttrs.set(name, String(value)),
			removeAttribute: (name) => formAttrs.delete(name),
			getElementById: () => null,
			querySelector: (selector) => {
				if (selector === '[type="submit"]:not([disabled])') {
					return submitter;
				}
				if (selector === '[data-ran-booster-submit-busy-status]') {
					return busyStatus;
				}
				return null;
			},
			querySelectorAll: () => [],
			closest: (selector) =>
				selector.includes('data-ran-booster-enhanced-mutation')
					? targetForm
					: null,
			contains: (node) => node === submitter,
			matches: (selector) =>
				selector.includes('data-ran-booster-enhanced-mutation'),
		};
		submitter.form = targetForm;
		const doc = {
			readyState: 'loading',
			activeElement: submitter,
			documentElement: { clientWidth: 1280 },
			addEventListener(type, fn) {
				const list = docListeners.get(type) ?? [];
				list.push(fn);
				docListeners.set(type, list);
			},
			createElement: () => ({
				attrs: new Map(),
				textContent: '',
				classList: { add() {}, remove() {} },
				setAttribute(name, value) {
					this.attrs.set(name, String(value));
				},
				append(child) {
					this.textContent += child.textContent ?? '';
				},
			}),
			getElementById: () => null,
			querySelector: () => null,
			querySelectorAll: () => [],
			dispatchEvent: () => true,
		};
		const wp = {
			domReady(callback) {
				if (!readyEnabled) {
					return;
				}
				if (doc.readyState === 'loading') {
					doc.addEventListener('DOMContentLoaded', callback, {
						once: true,
					});
					return;
				}
				callback();
			},
			i18n: { __: (s) => s, sprintf: (s) => s },
		};
		const win = {
			wp,
			innerHeight: 800,
			addEventListener() {},
			CustomEvent: class CustomEvent {
				constructor(type, init = {}) {
					this.type = type;
					this.detail = init.detail;
				}
			},
		};
		const ctx = vm.createContext({
			window: win,
			document: doc,
			wp,
			CustomEvent: win.CustomEvent,
			WeakMap,
			WeakSet,
			Map,
			Set,
			queueMicrotask,
		});
		vm.runInContext(enhancedMutationsSource, ctx);
		assert.equal(
			win.ranBoosterEnhancedMutationFeedbackInitialized,
			undefined,
			'Must wait for wp.domReady before registering HTMX mutation feedback.'
		);
		doc.readyState = 'interactive';
		(docListeners.get('DOMContentLoaded') ?? []).forEach((fn) => fn());
		const xhr = { addEventListener() {} };
		const detail = {
			elt: targetForm,
			target: targetForm,
			xhr,
			requestConfig: { elt: targetForm, triggerEvent: { submitter } },
		};
		(docListeners.get('htmx:beforeRequest') ?? []).forEach((fn) =>
			fn({ target: targetForm, detail })
		);
		(docListeners.get('htmx:beforeSend') ?? []).forEach((fn) =>
			fn({ target: targetForm, detail })
		);
		return { win, submitter, busyStatus };
	}

	const booted = runStartup(true);
	assert.equal(
		booted.win.ranBoosterEnhancedMutationFeedbackInitialized,
		true
	);
	assert.equal(booted.submitter.textContent, 'Saving…');
	assert.equal(booted.busyStatus.textContent, 'Saving package settings.');

	const disabled = runStartup(false);
	assert.equal(
		disabled.win.ranBoosterEnhancedMutationFeedbackInitialized,
		undefined
	);
	assert.equal(disabled.submitter.textContent, 'Save');
	assert.equal(disabled.busyStatus.textContent, '');
});
