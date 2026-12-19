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
			this.submitters = [];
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
			if (selector === '.ran-booster-settings__switch-row') {
				return this.className
					.split(/\s+/)
					.includes('ran-booster-settings__switch-row');
			}
			if (selector === '[data-ran-booster-toggle-status]') {
				return this.hasAttribute('data-ran-booster-toggle-status');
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
			if (selector === '[data-ran-booster-toggle-status]') {
				return this.findAll((el) =>
					el.hasAttribute('data-ran-booster-toggle-status')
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

		requestSubmit(submitter = null) {
			this.submissions += 1;
			this.submitters.push(submitter);
		}

		submit() {
			this.submissions += 1;
			this.submitters.push(null);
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

	const switchRow = new FakeElement('div');
	switchRow.className = 'ran-booster-settings__switch-row';
	const input = new FakeElement('input');
	input.type = 'checkbox';
	input.name = 'release_channel';
	input.value = 'prerelease';
	input.checked = current === 'prerelease';
	input.setAttribute('data-ran-booster-managed-release-channel', '');
	switchRow.appendChild(input);

	const initialIntent = current === 'prerelease' ? 'stable' : 'none';
	const toggleStatus = new FakeElement('span');
	toggleStatus.className = `ran-wp-ui-text is-body-sm ran-wp-ui-badge is-${initialIntent}-intent`;
	toggleStatus.textContent = current === 'prerelease' ? 'On' : 'Off';
	toggleStatus.setAttribute('data-ran-booster-badge', '');
	toggleStatus.setAttribute('data-ran-booster-badge-intent', initialIntent);
	toggleStatus.setAttribute('data-ran-booster-toggle-status', '');
	toggleStatus.setAttribute('role', 'status');
	switchRow.appendChild(toggleStatus);
	form.appendChild(switchRow);

	const saveButton = new FakeElement('button');
	saveButton.type = 'submit';
	saveButton.form = form;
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

	return { doc, form, input, toggleStatus, confirmInput, saveButton };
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
		ranBoosterBadge: runtimeOptions.ranBoosterBadge,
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

test('managed release channel switch hides Save setting on mount, syncs controlled Switch, and submits with Save setting as submitter', () => {
	let dialogCalls = 0;
	const observed = [];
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
	let mountedChecked = env.input.checked;
	const originalDispatch = env.input.dispatchEvent.bind(env.input);
	env.input.dispatchEvent = (event) => {
		if (event.type === 'ran-booster:ui-switch-update') {
			mountedChecked = env.input.checked;
			observed.push(`update:${mountedChecked}`);
		}
		return originalDispatch(event);
	};
	const originalRequestSubmit = env.form.requestSubmit.bind(env.form);
	env.form.requestSubmit = (submitter = null) => {
		observed.push(`submit:${mountedChecked}`);
		return originalRequestSubmit(submitter);
	};

	assert.equal(env.saveButton.hidden, true);

	env.input.checked = true;
	env.doc.dispatch('change', { target: env.input });

	assert.equal(dialogCalls, 0);
	assert.equal(env.confirmInput.value, '0');
	assert.equal(env.form.submissions, 1);
	assert.equal(
		env.form.submitters[0],
		env.saveButton,
		'requestSubmit must pass the Save setting button as submitter so initSubmitBusy runs.'
	);
	assert.deepEqual(
		observed,
		['update:true', 'submit:true'],
		'Controlled Switch must receive ran-booster:ui-switch-update before submit.'
	);

	// Failed enhanced save reveals Save setting while keeping mounted Switch aligned at checked: true.
	env.doc.dispatch('htmx:responseError', { detail: { elt: env.form } });
	assert.equal(env.saveButton.hidden, false);
	assert.equal(env.input.checked, true);
	assert.equal(mountedChecked, true);

	// Toggling back to saved Stable before retrying keeps the controlled Switch visually in sync.
	env.input.checked = false;
	env.doc.dispatch('change', { target: env.input });
	assert.equal(mountedChecked, false);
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
	assert.equal(
		env.input.events.some(
			(evt) => evt.type === 'ran-booster:ui-switch-update'
		),
		true
	);
	assert.equal(calls[0].title, 'Include preview releases?');
	assert.equal(
		calls[0].description,
		'Updates will change from Automatic to Manual.'
	);
	assert.deepEqual([...calls[0].options.details], []);
	assert.equal(
		calls[0].options.confirmButtonText,
		'Include preview releases'
	);
	assert.equal(calls[0].options.cancelButtonText, 'Cancel');

	// Cancel reverts switch cleanly and emits ran-booster:ui-switch-update without submitting.
	const updatesBeforeCancel = env.input.events.filter(
		(evt) => evt.type === 'ran-booster:ui-switch-update'
	).length;
	calls[0].onCancel();
	assert.equal(env.input.checked, false);
	assert.equal(env.confirmInput.value, '0');
	assert.equal(env.form.submissions, 0);
	assert.equal(
		env.input.events.filter(
			(evt) => evt.type === 'ran-booster:ui-switch-update'
		).length,
		updatesBeforeCancel + 1
	);

	// Re-toggle and confirm sets confirm_channel_change=1 and submits with Save setting as submitter.
	env.input.checked = true;
	env.doc.dispatch('change', { target: env.input });
	assert.equal(calls.length, 2);
	calls[1].onConfirm();
	assert.equal(env.confirmInput.value, '1');
	assert.equal(env.form.submissions, 1);
	assert.equal(env.form.submitters[0], env.saveButton);
});

test('turning previews off with an installed preview on Automatic puts Automatic-to-Manual first and uses the D2 go-back sentence', () => {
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
		'Updates will change from Automatic to Manual.'
	);
	assert.deepEqual(
		[...calls[0].options.details],
		[
			'v1.3.0-beta.1 is a preview. It stays installed until a Stable release newer than it is published.',
			'To go back sooner, install v1.2.0 from Releases after saving.',
		]
	);
	assert.equal(
		calls[0].options.confirmButtonText,
		'Turn off preview releases'
	);
});

test('turning previews off with an installed preview on Manual includes the D2 go-back sentence and Disabled omits it', () => {
	const manualCalls = [];
	const manualEnv = bootChannelRuntime(
		{
			current: 'prerelease',
			policy: 'manual',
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
					manualCalls.push({ title, description, options });
					return true;
				},
			},
		}
	);

	manualEnv.input.checked = false;
	manualEnv.doc.dispatch('change', { target: manualEnv.input });

	assert.equal(manualCalls.length, 1);
	assert.equal(
		manualCalls[0].description,
		'v1.3.0-beta.1 is a preview. It stays installed until a Stable release newer than it is published.'
	);
	assert.deepEqual(
		[...manualCalls[0].options.details],
		['To go back sooner, install v1.2.0 from Releases after saving.']
	);

	const disabledCalls = [];
	const disabledEnv = bootChannelRuntime(
		{
			current: 'prerelease',
			policy: 'disabled',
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
					disabledCalls.push({ title, description, options });
					return true;
				},
			},
		}
	);

	disabledEnv.input.checked = false;
	disabledEnv.doc.dispatch('change', { target: disabledEnv.input });

	assert.equal(disabledCalls.length, 1);
	assert.equal(
		disabledCalls[0].description,
		'v1.3.0-beta.1 is a preview. It stays installed until a Stable release newer than it is published.'
	);
	assert.deepEqual([...disabledCalls[0].options.details], []);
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

test('managed release channel switch updates the On/Off status pill through Saving, failure restore, retry, and dialog cancel', () => {
	// With window.ranBoosterBadge available.
	const badgeCalls = [];
	const withHelper = bootChannelRuntime(
		{ current: 'stable', policy: 'manual' },
		{
			ranBoosterBadge: {
				update(badge, label, intent) {
					badgeCalls.push({ badge, label, intent });
					badge.className = `ran-wp-ui-text is-body-sm ran-wp-ui-badge is-${intent}-intent`;
					badge.setAttribute('data-ran-booster-badge-intent', intent);
					badge.textContent = label;
				},
			},
		}
	);

	withHelper.input.checked = true;
	withHelper.doc.dispatch('change', { target: withHelper.input });
	assert.equal(withHelper.toggleStatus.textContent, 'Saving…');
	assert.equal(
		withHelper.toggleStatus.getAttribute('data-ran-booster-badge-intent'),
		'informational'
	);
	assert.equal(badgeCalls.length, 1);

	// Failure restores confirmed Off state so the pill is never stuck on Saving….
	withHelper.doc.dispatch('htmx:responseError', {
		detail: { elt: withHelper.form },
	});
	assert.equal(withHelper.toggleStatus.textContent, 'Off');
	assert.equal(
		withHelper.toggleStatus.getAttribute('data-ran-booster-badge-intent'),
		'none'
	);

	// Manual retry via Save setting shows Saving… again.
	withHelper.doc.dispatch('submit', {
		target: withHelper.form,
		defaultPrevented: false,
		preventDefault() {
			this.defaultPrevented = true;
		},
	});
	assert.equal(withHelper.toggleStatus.textContent, 'Saving…');
	assert.equal(
		withHelper.toggleStatus.getAttribute('data-ran-booster-badge-intent'),
		'informational'
	);

	// Non-swapping htmx:afterRequest on a connected form also restores confirmed Off.
	withHelper.doc.dispatch('htmx:afterRequest', {
		detail: { elt: withHelper.form },
	});
	assert.equal(withHelper.toggleStatus.textContent, 'Off');
	assert.equal(
		withHelper.toggleStatus.getAttribute('data-ran-booster-badge-intent'),
		'none'
	);

	// Fallback path (no window.ranBoosterBadge) and cancelling the Go-back confirmation dialog keeps On (stable).
	const dialogCalls = [];
	const leavingPreview = bootChannelRuntime(
		{
			current: 'prerelease',
			policy: 'manual',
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
					dialogCalls.push({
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

	leavingPreview.input.checked = false;
	leavingPreview.doc.dispatch('change', { target: leavingPreview.input });
	assert.equal(dialogCalls.length, 1);
	assert.equal(leavingPreview.toggleStatus.textContent, 'On');
	assert.equal(
		leavingPreview.toggleStatus.getAttribute(
			'data-ran-booster-badge-intent'
		),
		'stable'
	);

	// Cancelling the dialog reverts both the switch and the pill cleanly to On (stable).
	dialogCalls[0].onCancel();
	assert.equal(leavingPreview.input.checked, true);
	assert.equal(leavingPreview.toggleStatus.textContent, 'On');
	assert.equal(
		leavingPreview.toggleStatus.getAttribute(
			'data-ran-booster-badge-intent'
		),
		'stable'
	);
	assert.equal(
		leavingPreview.toggleStatus.className,
		'ran-wp-ui-text is-body-sm ran-wp-ui-badge is-stable-intent'
	);

	// Confirming the dialog transitions the pill to Saving… (informational).
	leavingPreview.input.checked = false;
	leavingPreview.doc.dispatch('change', { target: leavingPreview.input });
	dialogCalls[1].onConfirm();
	assert.equal(leavingPreview.toggleStatus.textContent, 'Saving…');
	assert.equal(
		leavingPreview.toggleStatus.getAttribute(
			'data-ran-booster-badge-intent'
		),
		'informational'
	);
	assert.equal(
		leavingPreview.toggleStatus.className,
		'ran-wp-ui-text is-body-sm ran-wp-ui-badge is-informational-intent'
	);
});

test('managed release channel switch holds Saving… across 2xx HX-Location redirect until follow-up GET finishes or fails', () => {
	const hxLocationXhr = {
		status: 200,
		getResponseHeader(name) {
			return name === 'HX-Location'
				? JSON.stringify({
						path: '/wp-admin/admin.php?page=ran-booster-plugins&package=acme/plugin.php',
						target: '#wpbody-content',
					})
				: null;
		},
	};

	// Happy path: 2xx HX-Location holds Saving… until swap disconnects the old form.
	const happy = bootChannelRuntime({ current: 'stable', policy: 'manual' });
	happy.input.checked = true;
	happy.doc.dispatch('change', { target: happy.input });
	assert.equal(happy.toggleStatus.textContent, 'Saving…');
	assert.equal(happy.form.dataset.ranBoosterChannelSubmitting, '1');

	happy.doc.dispatch('htmx:afterRequest', {
		detail: { elt: happy.form, xhr: hxLocationXhr },
	});
	assert.equal(
		happy.toggleStatus.textContent,
		'Saving…',
		'2xx HX-Location must keep Saving… instead of flashing back to Off.'
	);
	assert.equal(
		happy.toggleStatus.getAttribute('data-ran-booster-badge-intent'),
		'informational'
	);
	assert.equal(happy.form.dataset.ranBoosterChannelSubmitting, '1');

	// Swap disconnects the old form, then body htmx:afterRequest clears pending tracking cleanly.
	happy.form.isConnected = false;
	happy.doc.dispatch('htmx:afterRequest', {
		detail: { elt: happy.doc.body },
	});
	assert.equal(happy.toggleStatus.textContent, 'Saving…');

	// Failure path: follow-up GET on document.body fails while form is still connected.
	const failedFollowUp = bootChannelRuntime({
		current: 'stable',
		policy: 'manual',
	});
	failedFollowUp.input.checked = true;
	failedFollowUp.doc.dispatch('change', { target: failedFollowUp.input });
	failedFollowUp.doc.dispatch('htmx:afterRequest', {
		detail: { elt: failedFollowUp.form, xhr: hxLocationXhr },
	});
	assert.equal(failedFollowUp.toggleStatus.textContent, 'Saving…');

	failedFollowUp.doc.dispatch('htmx:responseError', {
		detail: { elt: failedFollowUp.doc.body },
	});
	assert.equal(failedFollowUp.toggleStatus.textContent, 'Off');
	assert.equal(
		failedFollowUp.toggleStatus.getAttribute(
			'data-ran-booster-badge-intent'
		),
		'none'
	);
	assert.equal(failedFollowUp.saveButton.hidden, false);
	assert.equal(
		failedFollowUp.form.dataset.ranBoosterChannelSubmitting,
		undefined
	);

	// Non-swapping follow-up GET on document.body also restores confirmed state without getting stuck.
	const noSwapFollowUp = bootChannelRuntime({
		current: 'prerelease',
		policy: 'manual',
	});
	noSwapFollowUp.input.checked = false;
	noSwapFollowUp.doc.dispatch('change', { target: noSwapFollowUp.input });
	noSwapFollowUp.doc.dispatch('htmx:afterRequest', {
		detail: { elt: noSwapFollowUp.form, xhr: hxLocationXhr },
	});
	assert.equal(noSwapFollowUp.toggleStatus.textContent, 'Saving…');

	noSwapFollowUp.doc.dispatch('htmx:afterRequest', {
		detail: {
			elt: noSwapFollowUp.doc.body,
			successful: true,
			xhr: { status: 204 },
		},
	});
	assert.equal(noSwapFollowUp.toggleStatus.textContent, 'On');
	assert.equal(
		noSwapFollowUp.toggleStatus.getAttribute(
			'data-ran-booster-badge-intent'
		),
		'stable'
	);
	assert.equal(noSwapFollowUp.saveButton.hidden, true);
	assert.equal(
		noSwapFollowUp.form.dataset.ranBoosterChannelSubmitting,
		undefined
	);

	// Network/timeout/abort failure on follow-up GET fires htmx:afterRequest (status 0) BEFORE htmx:sendError.
	const sendErrorFollowUp = bootChannelRuntime({
		current: 'stable',
		policy: 'manual',
	});
	sendErrorFollowUp.input.checked = true;
	sendErrorFollowUp.doc.dispatch('change', {
		target: sendErrorFollowUp.input,
	});
	sendErrorFollowUp.doc.dispatch('htmx:afterRequest', {
		detail: { elt: sendErrorFollowUp.form, xhr: hxLocationXhr },
	});
	assert.equal(sendErrorFollowUp.toggleStatus.textContent, 'Saving…');

	sendErrorFollowUp.doc.dispatch('htmx:afterRequest', {
		detail: {
			elt: sendErrorFollowUp.doc.body,
			successful: false,
			failed: true,
			xhr: { status: 0 },
		},
	});
	sendErrorFollowUp.doc.dispatch('htmx:sendError', {
		detail: { elt: sendErrorFollowUp.doc.body, xhr: { status: 0 } },
	});
	assert.equal(sendErrorFollowUp.toggleStatus.textContent, 'Off');
	assert.equal(
		sendErrorFollowUp.toggleStatus.getAttribute(
			'data-ran-booster-badge-intent'
		),
		'none'
	);
	assert.equal(sendErrorFollowUp.saveButton.hidden, false);
	assert.equal(sendErrorFollowUp.form.dataset.ranBoosterChannelFailed, '1');
	assert.equal(
		sendErrorFollowUp.form.dataset.ranBoosterChannelSubmitting,
		undefined
	);
});

function extractReleaseManagementFunction(name) {
	const signature = `\tfunction ${name}(`;
	const start = source.indexOf(signature);
	assert.notEqual(start, -1, `${name} must exist in release-management.js`);
	let depth = 0;
	let end = -1;
	for (
		let index = source.indexOf('{', start);
		index < source.length;
		index++
	) {
		if (source[index] === '{') {
			depth += 1;
		} else if (source[index] === '}') {
			depth -= 1;
			if (depth === 0) {
				end = index + 1;
				break;
			}
		}
	}
	assert.notEqual(end, -1, `${name} body must be balanced`);
	return source.slice(start, end);
}

test('Switch to releases radio toggle keeps submit CTA unblocked after consent and toggles cleanly back to latest', () => {
	const heldSubmissions = [];
	const wireSwitchDialogForms = Function(
		'switchProgress',
		'holdSwitchProgress',
		'closeDialogOnEnd',
		`"use strict";
		${extractReleaseManagementFunction('gateSwitchConsent')}
		${extractReleaseManagementFunction('wireSwitchDialogForms')}
		return wireSwitchDialogForms;`
	)(
		new WeakSet(),
		(form, submitBtn, options) => {
			heldSubmissions.push({ form, submitBtn, options });
		},
		() => {}
	);

	class SwitchEl {
		constructor(tagName, attrs = {}) {
			this.tagName = tagName.toUpperCase();
			this.attrs = new Map(
				Object.entries(attrs).map(([k, v]) => [k, String(v)])
			);
			this.children = [];
			this.listeners = new Map();
			this.disabled = false;
			this.checked = false;
			this.id = attrs.id || '';
			this.value = attrs.value || '';
			this.textContent = '';
			const classes = new Set(
				(attrs.class || '').split(/\s+/).filter(Boolean)
			);
			this.classList = {
				add: (...names) => names.forEach((n) => classes.add(n)),
				remove: (...names) => names.forEach((n) => classes.delete(n)),
				toggle: (name, force) =>
					force ? classes.add(name) : classes.delete(name),
				contains: (name) => classes.has(name),
			};
		}

		setAttribute(name, value) {
			this.attrs.set(name, String(value));
		}

		getAttribute(name) {
			return this.attrs.has(name) ? this.attrs.get(name) : null;
		}

		removeAttribute(name) {
			this.attrs.delete(name);
		}

		appendChild(node) {
			this.children.push(node);
			return node;
		}

		replaceChildren(...nodes) {
			this.children = nodes.flatMap((n) => {
				if (n?.isFragment) {
					return n.children;
				}
				return n ? [n] : [];
			});
		}

		cloneNode() {
			const copy = new SwitchEl(
				this.tagName,
				Object.fromEntries(this.attrs.entries())
			);
			copy.textContent = this.textContent;
			copy.children = this.children.map((child) => child.cloneNode(true));
			return copy;
		}

		addEventListener(type, fn) {
			this.listeners.set(type, [...(this.listeners.get(type) || []), fn]);
		}

		dispatch(type, event = {}) {
			event.defaultPrevented = false;
			event.preventDefault = () => {
				event.defaultPrevented = true;
			};
			event.stopPropagation = () => {};
			(this.listeners.get(type) || []).forEach((fn) => fn(event));
			return event;
		}

		findAll(predicate) {
			return this.children.flatMap((child) => [
				...(predicate(child) ? [child] : []),
				...child.findAll(predicate),
			]);
		}

		querySelector(selector) {
			return this.querySelectorAll(selector)[0] || null;
		}

		querySelectorAll(selector) {
			if (selector === 'form.ran-booster-switch-confirmation__form') {
				return this.findAll(
					(el) =>
						el.tagName === 'FORM' &&
						el.classList.contains(
							'ran-booster-switch-confirmation__form'
						)
				);
			}
			const bareAttr = selector.match(/^\[([a-z0-9-]+)\]$/i);
			if (bareAttr) {
				return this.findAll(
					(el) => el.getAttribute(bareAttr[1]) !== null
				);
			}
			const submitMatch = selector.match(
				/^button\[type="submit"\]\[form="([^"]+)"\]$/
			);
			if (submitMatch) {
				return this.findAll(
					(el) =>
						el.tagName === 'BUTTON' &&
						el.getAttribute('type') === 'submit' &&
						el.getAttribute('form') === submitMatch[1]
				);
			}
			const tplMatch = selector.match(
				/^template\[([a-z0-9-]+)="([^"]+)"\]$/i
			);
			if (tplMatch) {
				return this.findAll(
					(el) =>
						el.tagName === 'TEMPLATE' &&
						el.getAttribute(tplMatch[1]) === tplMatch[2]
				);
			}
			return [];
		}
	}

	const makeTemplate = (attr, idx, nodes) => {
		const tpl = new SwitchEl('template', { [attr]: idx });
		tpl.content = {
			children: nodes,
			cloneNode: () => ({
				isFragment: true,
				children: nodes.map((n) => n.cloneNode(true)),
			}),
		};
		return tpl;
	};

	const hiddenInput = (name, value) =>
		new SwitchEl('input', { type: 'hidden', name, value });
	const hiddenMap = (host) =>
		Object.fromEntries(
			host.children.map((el) => [
				el.getAttribute('name'),
				el.getAttribute('value'),
			])
		);

	const body = new SwitchEl('div');
	const footer = new SwitchEl('div');
	const card = new SwitchEl('div', {
		'data-ran-booster-transition-card': '',
		'data-ran-booster-transition-tone': 'mist',
		class: 'ran-booster-transition-card is-tone-mist',
	});
	const radioLatest = new SwitchEl('input', {
		type: 'radio',
		value: '0',
		'data-ran-booster-switch-target-radio': '0',
		'data-choice-label': 'Switch to releases',
		'data-choice-tone': 'mist',
		'data-choice-older-field': '',
		'data-choice-consent-label': 'I understand (latest).',
	});
	radioLatest.checked = true;
	const radioOlder = new SwitchEl('input', {
		type: 'radio',
		value: '1',
		'data-ran-booster-switch-target-radio': '1',
		'data-choice-label': 'Switch to v1.3.0',
		'data-choice-tone': 'amber',
		'data-choice-older-field': 'confirm_older_release',
		'data-choice-consent-label': 'I understand (older).',
	});
	card.appendChild(radioLatest);
	card.appendChild(radioOlder);
	body.appendChild(card);

	const noticeSlot = new SwitchEl('div', {
		'data-ran-booster-switch-notice-slot': '',
		'aria-live': 'polite',
	});
	body.appendChild(noticeSlot);

	const form = new SwitchEl('form', {
		id: 'ran-booster-switch-form-1',
		class: 'ran-booster-switch-confirmation__form',
	});
	const hiddenHost = new SwitchEl('div', {
		'data-ran-booster-switch-choice-hidden': '',
	});
	hiddenHost.appendChild(hiddenInput('confirmed_release_tag', 'v2.0.0'));
	hiddenHost.appendChild(hiddenInput('artifact_identity', 'sha256:latest'));
	hiddenHost.appendChild(
		hiddenInput('confirmed_release_nonce', 'nonce-latest')
	);
	const consent = new SwitchEl('input', {
		type: 'checkbox',
		'data-ran-booster-switch-consent': '',
	});
	const consentLabel = new SwitchEl('span', {
		'data-ran-booster-switch-consent-label': '',
	});
	form.appendChild(hiddenHost);
	form.appendChild(consent);
	form.appendChild(consentLabel);
	body.appendChild(form);

	body.appendChild(
		makeTemplate('data-ran-booster-switch-choice-fields', '0', [
			hiddenInput('confirmed_release_tag', 'v2.0.0'),
			hiddenInput('artifact_identity', 'sha256:latest'),
			hiddenInput('confirmed_release_nonce', 'nonce-latest'),
		])
	);
	body.appendChild(
		makeTemplate('data-ran-booster-switch-choice-fields', '1', [
			hiddenInput('confirmed_release_tag', 'v1.3.0'),
			hiddenInput('artifact_identity', 'sha256:older'),
			hiddenInput('confirmed_release_nonce', 'nonce-older'),
			hiddenInput('confirmed_release_older', '1'),
		])
	);
	body.appendChild(
		makeTemplate('data-ran-booster-switch-choice-notice', '0', [])
	);
	body.appendChild(
		makeTemplate('data-ran-booster-switch-choice-notice', '1', [
			new SwitchEl('div', {
				'data-ran-booster-ui-notice-intent': 'warning',
			}),
		])
	);

	const cancelBtn = new SwitchEl('button', {
		type: 'button',
		'data-ran-booster-switch-dialog-cancel': '',
	});
	const submitBtn = new SwitchEl('button', {
		type: 'submit',
		form: 'ran-booster-switch-form-1',
	});
	submitBtn.disabled = true;
	footer.appendChild(cancelBtn);
	footer.appendChild(submitBtn);

	const appliedTones = [];
	wireSwitchDialogForms({
		body,
		footer,
		handle: {
			setTone(tone) {
				appliedTones.push(tone);
			},
			close() {},
		},
	});

	// 1. Toggle to the matching/older release choice.
	radioLatest.checked = false;
	radioOlder.checked = true;
	radioOlder.dispatch('change');

	assert.equal(submitBtn.disabled, true);
	assert.equal(submitBtn.getAttribute('aria-disabled'), null);
	assert.equal(submitBtn.textContent, 'Switch to v1.3.0');
	assert.equal(
		submitBtn.classList.contains('ran-booster-button--caution'),
		true
	);
	assert.equal(consent.checked, false);
	assert.equal(consent.getAttribute('name'), 'confirm_older_release');
	assert.equal(consent.getAttribute('value'), '1');
	assert.equal(noticeSlot.children.length, 1);
	assert.deepEqual(hiddenMap(hiddenHost), {
		confirmed_release_tag: 'v1.3.0',
		artifact_identity: 'sha256:older',
		confirmed_release_nonce: 'nonce-older',
		confirmed_release_older: '1',
	});

	// 2. Check consent and verify CTA is genuinely enabled and submits cleanly.
	consent.checked = true;
	consent.dispatch('change');
	assert.equal(submitBtn.disabled, false);
	assert.equal(submitBtn.getAttribute('aria-disabled'), null);

	const olderSubmit = form.dispatch('submit');
	assert.equal(olderSubmit.defaultPrevented, false);
	assert.equal(heldSubmissions.length, 1);
	assert.equal(heldSubmissions[0].submitBtn, submitBtn);

	// 3. Toggle back to latest release, re-check consent, and verify clean submit.
	radioOlder.checked = false;
	radioLatest.checked = true;
	radioLatest.dispatch('change');

	assert.equal(submitBtn.disabled, true);
	assert.equal(submitBtn.getAttribute('aria-disabled'), null);
	assert.equal(
		submitBtn.classList.contains('ran-booster-button--caution'),
		false
	);
	assert.equal(consent.checked, false);
	assert.equal(consent.getAttribute('name'), null);
	assert.equal(noticeSlot.children.length, 0);
	assert.deepEqual(hiddenMap(hiddenHost), {
		confirmed_release_tag: 'v2.0.0',
		artifact_identity: 'sha256:latest',
		confirmed_release_nonce: 'nonce-latest',
	});
	assert.deepEqual(appliedTones, ['amber', 'mist']);

	consent.checked = true;
	consent.dispatch('change');
	assert.equal(submitBtn.disabled, false);
	assert.equal(submitBtn.getAttribute('aria-disabled'), null);

	const latestSubmit = form.dispatch('submit');
	assert.equal(latestSubmit.defaultPrevented, false);
	assert.equal(heldSubmissions.length, 2);
});
