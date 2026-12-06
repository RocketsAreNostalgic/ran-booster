import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-release-management.js', import.meta.url),
	'utf8'
);

function createChannelDom({
	current = 'stable',
	policy = 'manual',
	installedPreview = '',
	goBackVersion = '',
} = {}) {
	const documentListeners = [];

	class FakeElement {
		constructor(tagName) {
			this.tagName = tagName.toUpperCase();
			this.children = [];
			this.parentNode = null;
			this.attributes = new Map();
			this.dataset = {};
			this.hidden = false;
			this.disabled = false;
			this.checked = false;
			this.type = '';
			this.name = '';
			this.value = '';
			this.id = '';
			this.className = '';
			this.isConnected = true;
			this.events = [];
			this.submissions = 0;
		}

		setAttribute(name, value) {
			this.attributes.set(name, String(value));
		}

		getAttribute(name) {
			return this.attributes.has(name) ? this.attributes.get(name) : null;
		}

		hasAttribute(name) {
			return this.attributes.has(name);
		}

		appendChild(node) {
			node.parentNode = this;
			this.children.push(node);
			return node;
		}

		dispatchEvent(event) {
			this.events.push(event);
			return true;
		}

		matches(selector) {
			if (selector === 'form.ran-booster-release-channel-form') {
				return (
					this.tagName === 'FORM' &&
					this.className
						.split(/\s+/)
						.includes('ran-booster-release-channel-form')
				);
			}
			if (selector === '[data-ran-booster-managed-release-channel]') {
				return this.hasAttribute(
					'data-ran-booster-managed-release-channel'
				);
			}
			return false;
		}

		closest(selector) {
			let node = this;
			while (node) {
				if (node.matches(selector)) {
					return node;
				}
				node = node.parentNode;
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
			if (selector === 'form.ran-booster-release-channel-form') {
				return this.findAll((el) =>
					el.matches('form.ran-booster-release-channel-form')
				);
			}
			if (selector === '[data-ran-booster-toggle-save]') {
				return this.findAll((el) =>
					el.hasAttribute('data-ran-booster-toggle-save')
				);
			}
			if (selector === '[data-ran-booster-managed-release-channel]') {
				return this.findAll((el) =>
					el.hasAttribute('data-ran-booster-managed-release-channel')
				);
			}
			if (selector === 'input[name="confirm_channel_change"]') {
				return this.findAll(
					(el) =>
						el.tagName === 'INPUT' &&
						el.name === 'confirm_channel_change'
				);
			}
			if (
				selector ===
				'[data-ran-booster-ui-switch="release-channel"] button[role="switch"]'
			) {
				return this.findAll(
					(el) =>
						el.tagName === 'BUTTON' &&
						el.getAttribute('role') === 'switch'
				);
			}
			return [];
		}

		requestSubmit() {
			this.submissions += 1;
		}

		submit() {
			this.submissions += 1;
		}
	}

	const body = new FakeElement('body');
	const form = new FakeElement('form');
	form.id = 'ran-booster-release-track-form';
	form.className = 'ran-booster-release-channel-form';
	form.dataset.ranBoosterReleaseChannelCurrent = current;
	form.dataset.ranBoosterReleaseChannelPolicy = policy;
	if (installedPreview) {
		form.dataset.ranBoosterReleaseChannelInstalledPreview =
			installedPreview;
	}
	if (goBackVersion) {
		form.dataset.ranBoosterGoBackVersion = goBackVersion;
	}

	const confirmInput = new FakeElement('input');
	confirmInput.type = 'hidden';
	confirmInput.name = 'confirm_channel_change';
	confirmInput.value = '0';
	form.appendChild(confirmInput);

	const input = new FakeElement('input');
	input.type = 'checkbox';
	input.name = 'release_channel';
	input.value = 'prerelease';
	input.checked = current === 'prerelease';
	input.setAttribute('data-ran-booster-managed-release-channel', '');
	form.appendChild(input);

	const saveButton = new FakeElement('button');
	saveButton.type = 'submit';
	saveButton.setAttribute('data-ran-booster-toggle-save', '');
	form.appendChild(saveButton);

	body.appendChild(form);

	const doc = {
		body,
		documentElement: body,
		querySelector: (selector) => body.querySelector(selector),
		querySelectorAll: (selector) => body.querySelectorAll(selector),
		addEventListener(type, listener, capture = false) {
			documentListeners.push({ type, listener, capture });
		},
		dispatch(type, event) {
			for (const entry of documentListeners) {
				if (entry.type === type) {
					entry.listener(event);
				}
			}
		},
	};

	return { doc, form, input, confirmInput, saveButton };
}

function bootChannelRuntime(domOptions = {}, runtimeOptions = {}) {
	const dom = createChannelDom(domOptions);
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
					let i = 0;
					return format.replace(/%s/g, () => String(args[i++] ?? ''));
				},
			},
		},
		ranBoosterOpenDialog: runtimeOptions.openDialog,
		confirm: runtimeOptions.nativeConfirm,
	};
	class FakeCustomEvent {
		constructor(type, init = {}) {
			this.type = type;
			this.bubbles = Boolean(init.bubbles);
		}
	}
	vm.runInNewContext(source, {
		window: win,
		document: dom.doc,
		wp: win.wp,
		CustomEvent: FakeCustomEvent,
		URL,
		URLSearchParams,
		WeakSet,
		JSON,
		setTimeout,
	});
	return { ...dom, win };
}

test('managed release channel switch hides Save setting on mount and saves immediately when no ask-first condition applies', () => {
	let dialogCalls = 0;
	const env = bootChannelRuntime(
		{ current: 'stable', policy: 'manual' },
		{
			openDialog: {
				confirm() {
					dialogCalls += 1;
					return true;
				},
			},
		}
	);

	assert.equal(env.saveButton.hidden, true);

	env.input.checked = true;
	env.doc.dispatch('change', { target: env.input });

	assert.equal(dialogCalls, 0);
	assert.equal(env.confirmInput.value, '0');
	assert.equal(env.form.submissions, 1);
});

test('managed release channel switch asks first when Automatic resets to Manual, reverts on Cancel, and submits on Confirm', () => {
	const calls = [];
	const env = bootChannelRuntime(
		{ current: 'stable', policy: 'automatic' },
		{
			openDialog: {
				confirm(
					trigger,
					title,
					description,
					onConfirm,
					onCancel,
					options
				) {
					calls.push({
						trigger,
						title,
						description,
						onConfirm,
						onCancel,
						options,
					});
					return true;
				},
			},
		}
	);

	env.input.checked = true;
	env.doc.dispatch('change', { target: env.input });

	assert.equal(calls.length, 1);
	assert.equal(env.form.submissions, 0);
	assert.equal(calls[0].title, 'Include preview releases?');
	assert.equal(
		calls[0].description,
		'Changing the release track resets Updates from Automatic to Manual.'
	);
	assert.deepEqual([...calls[0].options.details], []);
	assert.equal(
		calls[0].options.confirmButtonText,
		'Include preview releases'
	);
	assert.equal(calls[0].options.cancelButtonText, 'Cancel');

	// Cancel reverts switch cleanly and emits ran-booster:ui-switch-update without submitting.
	calls[0].onCancel();
	assert.equal(env.input.checked, false);
	assert.equal(env.confirmInput.value, '0');
	assert.equal(env.form.submissions, 0);
	assert.equal(
		env.input.events.some(
			(evt) => evt.type === 'ran-booster:ui-switch-update'
		),
		true
	);

	// Re-toggle and confirm sets confirm_channel_change=1 and submits.
	env.input.checked = true;
	env.doc.dispatch('change', { target: env.input });
	assert.equal(calls.length, 2);
	calls[1].onConfirm();
	assert.equal(env.confirmInput.value, '1');
	assert.equal(env.form.submissions, 1);
});

test('turning previews off with an installed preview on Automatic includes both consequences and go-back version', () => {
	const calls = [];
	const env = bootChannelRuntime(
		{
			current: 'prerelease',
			policy: 'automatic',
			installedPreview: '1.3.0-beta.1',
			goBackVersion: '1.2.0',
		},
		{
			openDialog: {
				confirm(
					trigger,
					title,
					description,
					onConfirm,
					onCancel,
					options
				) {
					calls.push({
						title,
						description,
						options,
						onConfirm,
						onCancel,
					});
					return true;
				},
			},
		}
	);

	env.input.checked = false;
	env.doc.dispatch('change', { target: env.input });

	assert.equal(calls.length, 1);
	assert.equal(calls[0].title, 'Turn off preview releases?');
	assert.equal(
		calls[0].description,
		'v1.3.0-beta.1 is a preview. It stays installed until a Stable release newer than it is published.'
	);
	assert.deepEqual(
		[...calls[0].options.details],
		[
			'To go back sooner, choose v1.2.0 below.',
			'Changing the release track resets Updates from Automatic to Manual.',
		]
	);
	assert.equal(
		calls[0].options.confirmButtonText,
		'Turn off preview releases'
	);
});

test('falls back to window.confirm when AlertDialog runtime is unavailable and reveals Save setting on failed save', () => {
	const messages = [];
	let confirmResult = false;
	const env = bootChannelRuntime(
		{
			current: 'prerelease',
			policy: 'manual',
			installedPreview: '1.3.0-beta.1',
		},
		{
			nativeConfirm(message) {
				messages.push(message);
				return confirmResult;
			},
		}
	);

	env.input.checked = false;
	env.doc.dispatch('change', { target: env.input });
	assert.equal(messages.length, 1);
	assert.match(messages[0], /Turn off preview releases\?/);
	assert.match(messages[0], /v1\.3\.0-beta\.1 is a preview\./);
	assert.equal(env.input.checked, true);
	assert.equal(env.form.submissions, 0);

	confirmResult = true;
	env.input.checked = false;
	env.doc.dispatch('change', { target: env.input });
	assert.equal(env.confirmInput.value, '1');
	assert.equal(env.form.submissions, 1);

	// Failed HTMX response reveals Save setting so the user can retry.
	env.doc.dispatch('htmx:responseError', { detail: { elt: env.form } });
	assert.equal(env.saveButton.hidden, false);
	assert.equal(env.form.dataset.ranBoosterChannelFailed, '1');
});
