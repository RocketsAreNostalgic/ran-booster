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

test('prospective release list, inspect, and install omit stale >191-byte branch values and restore branch input on switch back', async () => {
	const longBranch = 'b'.repeat(220);
	const requests = [];
	const scheduled = [];
	const submitSnapshots = [];
	const flush = async () => {
		await new Promise((r) => setImmediate(r));
		await new Promise((r) => setImmediate(r));
	};
	class FakeFormData {
		constructor(formEl) {
			this.entries = formEl
				.findAll(
					(n) =>
						(n.tagName === 'INPUT' || n.tagName === 'SELECT') &&
						n.name &&
						!n.disabled
				)
				.map((f) => [f.name, String(f.value ?? '')]);
		}
		append(k, v) {
			this.entries.push([k, String(v)]);
		}
		delete(k) {
			this.entries = this.entries.filter(([n]) => n !== k);
		}
		has(k) {
			return this.entries.some(([n]) => n === k);
		}
		get(k) {
			return this.entries.find(([n]) => n === k)?.[1] ?? null;
		}
	}
	const makeEl = (tag, attrs = {}, props = {}) => {
		const map = new Map(
			Object.entries(attrs).map(([k, v]) => [k, String(v)])
		);
		const listeners = new Map();
		const node = {
			tagName: tag.toUpperCase(),
			children: [],
			parentNode: null,
			dataset: {},
			classList: { add() {}, remove() {}, toggle() {} },
			hidden: false,
			disabled: false,
			name: '',
			value: '',
			type: '',
			textContent: '',
			isConnected: true,
			setAttribute: (k, v) => map.set(k, String(v)),
			getAttribute: (k) => (map.has(k) ? map.get(k) : null),
			removeAttribute: (k) => map.delete(k),
			hasAttribute: (k) => map.has(k),
			appendChild(child) {
				child.parentNode = node;
				node.children.push(child);
				return child;
			},
			append: (...kids) =>
				kids.forEach(
					(k) => k && typeof k === 'object' && node.appendChild(k)
				),
			replaceChildren: (...kids) => {
				node.children = [];
				node.append(...kids);
			},
			remove() {
				if (node.parentNode) {
					node.parentNode.children = node.parentNode.children.filter(
						(c) => c !== node
					);
					node.parentNode = null;
				}
			},
			addEventListener: (t, fn) =>
				listeners.set(t, [...(listeners.get(t) || []), fn]),
			removeEventListener: (t, fn) =>
				listeners.set(
					t,
					(listeners.get(t) || []).filter((f) => f !== fn)
				),
			dispatchEvent(e) {
				[...(listeners.get(e.type) || [])].forEach((fn) => fn(e));
				return !e.defaultPrevented;
			},
			findAll: (pred) =>
				node.children.flatMap((c) => [
					...(pred(c) ? [c] : []),
					...c.findAll(pred),
				]),
			querySelector: (sel) => node.querySelectorAll(sel)[0] || null,
			querySelectorAll(sel) {
				const m = sel.match(/^\[([^=\]]+)(?:="([^"]*)")?\]$/);
				if (m) {
					return node.findAll((c) =>
						m[2] === undefined
							? c.hasAttribute(m[1])
							: c.getAttribute(m[1]) === m[2] ||
								(m[1] === 'name' && c.name === m[2])
					);
				}
				if (sel === '.ran-booster-provider-input') {
					return node.findAll(
						(c) => c.name === 'ran_booster[provider]'
					);
				}
				if (sel === 'button[type="submit"]') {
					return node.findAll(
						(c) => c.tagName === 'BUTTON' && c.type === 'submit'
					);
				}
				return [];
			},
			...props,
		};
		return node;
	};

	const body = makeEl('body');
	const form = makeEl('form', {
		'data-ran-booster-package-create': '1',
		'data-ran-booster-repository-found': '1',
	});
	form.elements = {
		namedItem: (name) => form.findAll((c) => c.name === name)[0] || null,
	};
	const addInput = (name, value = '', tag = 'input', extra = {}) =>
		form.appendChild(makeEl(tag, {}, { name, value, ...extra }));
	addInput('ran_booster[action]', 'install');
	addInput('ran_booster[provider]', 'gh', 'select', {
		options: [{ value: 'gh', textContent: 'GitHub' }],
		selectedIndex: 0,
	});
	addInput('ran_booster[repository]', 'acme/plugin');
	const branchInput = addInput('ran_booster[branch]', longBranch);
	[
		'release_id',
		'release_tag',
		'release_fingerprint',
		'ran_booster_release_install_nonce',
		'ran_booster_release_install_another',
	].forEach((n) => addInput(n));
	addInput('release_channel', 'stable');

	const branchChoice = makeEl('button', {
		'data-ran-booster-source-choice': 'branch',
		'aria-pressed': 'true',
	});
	const releaseChoice = makeEl('button', {
		'data-ran-booster-source-choice': 'release_asset',
		'aria-pressed': 'false',
	});
	const setup = makeEl('div', { 'data-ran-booster-release-setup': '' });
	const candidates = makeEl(
		'div',
		{ 'data-ran-booster-release-candidates': '' },
		{ hidden: true }
	);
	const releaseSelect = makeEl('select', {
		'data-ran-booster-release-select': '',
	});
	const installBtn = makeEl(
		'button',
		{ 'data-ran-booster-release-install': '' },
		{ type: 'submit' }
	);
	setup.append(candidates, releaseSelect, installBtn);
	const installActions = makeEl('div', {
		'data-ran-booster-branch-install-actions': '',
	});
	const primarySubmit = makeEl('button', {}, { type: 'submit' });
	installActions.appendChild(primarySubmit);
	form.append(branchChoice, releaseChoice, setup, installActions);
	body.appendChild(form);

	form.requestSubmit = (submitter) => {
		submitSnapshots.push({
			submitter,
			branchDisabled: branchInput.disabled,
			payload: new FakeFormData(form),
		});
		form.dispatchEvent({ type: 'htmx:beforeSend', detail: { elt: form } });
	};

	const releaseOpt = makeEl(
		'option',
		{ 'data-release-tag': 'v1.0.0', 'data-release-version': '1.0.0' },
		{ value: 'rel_1' }
	);
	const listFragment = makeEl(
		'div',
		{
			'data-ran-booster-prospective-list-fragment': '',
			'data-state': 'available',
		},
		{
			querySelectorAll: (sel) =>
				sel === '[data-ran-booster-prospective-options] option'
					? [releaseOpt]
					: [],
		}
	);
	const inspectFragment = makeEl('div', {
		'data-ran-booster-prospective-inspect-fragment': '',
		'data-state': 'ready',
		'data-release-id': 'rel_1',
		'data-release-tag': 'v1.0.0',
		'data-fingerprint': `v2:${'a'.repeat(64)}`,
		'data-install-nonce': 'install_nonce_1',
	});
	const fragments = {
		'[data-ran-booster-prospective-list-fragment]': listFragment,
		'[data-ran-booster-prospective-inspect-fragment]': inspectFragment,
	};
	const doc = {
		body,
		documentElement: body,
		querySelector: (sel) => body.querySelector(sel),
		querySelectorAll: (sel) => body.querySelectorAll(sel),
		addEventListener() {},
		removeEventListener() {},
		createElement: (tag) =>
			tag === 'template'
				? {
						innerHTML: '',
						content: {
							querySelector: (sel) => fragments[sel] ?? null,
						},
					}
				: makeEl(tag),
	};
	form.ownerDocument = doc;

	const win = {
		location: {
			href: 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create',
			origin: 'https://example.test',
		},
		wp: {
			i18n: {
				__: (t) => t,
				sprintf: (fmt, ...args) => {
					let i = 0;
					return fmt.replace(/%(?:\d+\$)?s/g, () =>
						String(args[i++] ?? '')
					);
				},
			},
		},
		ranBoosterReleaseManagement: {
			ajaxUrl: '/wp-admin/admin-post.php',
			adminPostUrl: '/wp-admin/admin-post.php',
			type: 'plugin',
			supportedProviders: ['gh'],
			oneShotProviders: [],
			actions: {
				listCandidates: 'ran_booster_release_list_candidates',
				inspect: 'ran_booster_release_inspect',
				install: 'ran_booster_release_install',
			},
			nonces: {
				listCandidates: 'list_nonce_1',
				inspect: 'inspect_nonce_1',
				install: '',
				installOneShot: {},
			},
		},
		setTimeout: (fn) => scheduled.push(fn),
		clearTimeout() {},
		async fetch(url, init) {
			requests.push({ url, body: init.body });
			const marker =
				init.body.get('action') ===
				'ran_booster_release_list_candidates'
					? 'data-ran-booster-prospective-list-fragment'
					: 'data-ran-booster-prospective-inspect-fragment';
			return {
				ok: true,
				status: 200,
				text: async () => `<div ${marker}></div>`,
			};
		},
	};
	doc.defaultView = win;
	class FakeCustomEvent {
		constructor(type, init = {}) {
			this.type = type;
			this.bubbles = Boolean(init.bubbles);
			this.detail = init.detail;
		}
	}

	vm.runInNewContext(source, {
		window: win,
		document: doc,
		wp: win.wp,
		FormData: FakeFormData,
		CustomEvent: FakeCustomEvent,
		URL,
		URLSearchParams,
		WeakSet,
		WeakMap,
		Set,
		JSON,
		setTimeout: win.setTimeout,
		clearTimeout: win.clearTimeout,
	});

	// Branch starts enabled; background list_candidates still omits ran_booster[branch].
	assert.equal(branchInput.disabled, false);
	scheduled[0]();
	await flush();
	assert.equal(requests.length, 1);
	assert.equal(
		requests[0].body.get('action'),
		'ran_booster_release_list_candidates'
	);
	assert.equal(requests[0].body.has('ran_booster[branch]'), false);
	assert.equal(
		requests[0].body.get('ran_booster[repository]'),
		'acme/plugin'
	);

	// Switching to Releases disables ran_booster[branch] while keeping its value intact.
	releaseChoice.setAttribute('aria-pressed', 'true');
	branchChoice.setAttribute('aria-pressed', 'false');
	form.dispatchEvent({
		type: 'ran-booster:package-source-changed',
		detail: { source: 'release_asset' },
	});
	assert.equal(branchInput.disabled, true);
	assert.equal(branchInput.value, longBranch);

	// Submitting on Releases omits ran_booster[branch] from BOTH inspect FormData and install form POST.
	form.dispatchEvent({
		type: 'submit',
		submitter: primarySubmit,
		defaultPrevented: false,
		preventDefault() {
			this.defaultPrevented = true;
		},
		stopImmediatePropagation() {},
	});
	await flush();
	assert.equal(requests.length, 2);
	assert.equal(requests[1].body.get('action'), 'ran_booster_release_inspect');
	assert.equal(requests[1].body.has('ran_booster[branch]'), false);
	assert.equal(submitSnapshots.length, 1);
	assert.equal(submitSnapshots[0].submitter, installBtn);
	assert.equal(submitSnapshots[0].branchDisabled, true);
	assert.equal(submitSnapshots[0].payload.has('ran_booster[branch]'), false);
	assert.equal(
		submitSnapshots[0].payload.get('action'),
		'ran_booster_release_install'
	);

	// A transport error restores the form while keeping ran_booster[branch] disabled on Releases.
	form.dispatchEvent({ type: 'htmx:sendError', detail: { elt: form } });
	assert.equal(branchInput.disabled, true);

	// Switching back to Branch re-enables ran_booster[branch] and preserves the user's typed branch name.
	branchChoice.setAttribute('aria-pressed', 'true');
	releaseChoice.setAttribute('aria-pressed', 'false');
	form.dispatchEvent({
		type: 'ran-booster:package-source-changed',
		detail: { source: 'branch' },
	});
	assert.equal(branchInput.disabled, false);
	assert.equal(branchInput.value, longBranch);
	assert.equal(new FakeFormData(form).get('ran_booster[branch]'), longBranch);
});
