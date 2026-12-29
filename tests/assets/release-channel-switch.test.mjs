import assert from 'node:assert/strict';
import test from 'node:test';
import vm from 'node:vm';
import {
	createWpStub,
	FakeElement,
	readAsset,
	TestCustomEvent,
} from './helpers.mjs';

const source = readAsset('ran-booster-release-management.js');

const MATCHERS = {
	'form.ran-booster-release-channel-form': (el) =>
		el.tagName === 'FORM' &&
		el.classList.contains('ran-booster-release-channel-form'),
	'[data-ran-booster-managed-release-channel]': (el) =>
		el.hasAttribute('data-ran-booster-managed-release-channel'),
	'.ran-booster-settings__switch-row': (el) =>
		el.classList.contains('ran-booster-settings__switch-row'),
	'[data-ran-booster-toggle-status]': (el) =>
		el.hasAttribute('data-ran-booster-toggle-status'),
	'[data-ran-booster-toggle-save]': (el) =>
		el.hasAttribute('data-ran-booster-toggle-save'),
	'input[name="confirm_channel_change"]': (el) =>
		el.tagName === 'INPUT' && el.name === 'confirm_channel_change',
};

function makeNode(tag, props = {}, attrs = {}) {
	return new FakeElement(
		tag,
		{
			matchers: MATCHERS,
			events: [],
			submissions: 0,
			submitters: [],
			dispatchEvent(event) {
				this.events.push(event);
				return true;
			},
			requestSubmit(submitter = null) {
				this.submissions += 1;
				this.submitters.push(submitter);
			},
			...props,
		},
		attrs
	);
}

function bootChannelRuntime(
	{
		current = 'stable',
		policy = 'manual',
		installedPreview = '',
		goBackVersion = '',
	} = {},
	{ ranBoosterBadge, openDialog, nativeConfirm } = {}
) {
	const add = (parent, tag, props, attrs) =>
		parent.appendChild(makeNode(tag, props, attrs));
	const body = makeNode('body');
	const dataset = {
		ranBoosterReleaseChannelCurrent: current,
		ranBoosterReleaseChannelPolicy: policy,
		...(installedPreview
			? { ranBoosterReleaseChannelInstalledPreview: installedPreview }
			: {}),
		...(goBackVersion ? { ranBoosterGoBackVersion: goBackVersion } : {}),
	};
	const form = add(body, 'form', {
		id: 'ran-booster-release-track-form',
		className: 'ran-booster-release-channel-form',
		dataset,
	});
	const confirmInput = add(form, 'input', {
		type: 'hidden',
		name: 'confirm_channel_change',
		value: '0',
	});
	const switchRow = add(form, 'div', {
		className: 'ran-booster-settings__switch-row',
	});
	const input = add(
		switchRow,
		'input',
		{
			type: 'checkbox',
			name: 'release_channel',
			value: 'prerelease',
			checked: current === 'prerelease',
		},
		{ 'data-ran-booster-managed-release-channel': '' }
	);
	const initialIntent = current === 'prerelease' ? 'stable' : 'none';
	const toggleStatus = add(
		switchRow,
		'span',
		{
			className: `ran-wp-ui-text is-body-sm ran-wp-ui-badge is-${initialIntent}-intent`,
			textContent: current === 'prerelease' ? 'On' : 'Off',
		},
		{
			'data-ran-booster-badge': '',
			'data-ran-booster-badge-intent': initialIntent,
			'data-ran-booster-toggle-status': '',
			role: 'status',
		}
	);
	const saveButton = add(
		form,
		'button',
		{ type: 'submit', form },
		{ 'data-ran-booster-toggle-save': '' }
	);
	const doc = makeNode('document', {
		body,
		querySelector: (sel) => body.querySelector(sel),
		querySelectorAll: (sel) => body.querySelectorAll(sel),
	});
	const wp = createWpStub();
	const win = {
		wp,
		ranBoosterBadge,
		ranBoosterOpenDialog: openDialog,
		confirm: nativeConfirm,
	};
	vm.runInNewContext(source, {
		window: win,
		document: doc,
		wp,
		CustomEvent: TestCustomEvent,
		WeakSet,
		JSON,
	});
	return { doc, form, input, toggleStatus, confirmInput, saveButton, win };
}

function createDialogSpy() {
	const calls = [];
	return {
		calls,
		openDialog: {
			confirm(trigger, title, description, onConfirm, onCancel, options) {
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
	};
}

const toggle = (env, checked) => {
	env.input.checked = checked;
	env.doc.fire('change', { target: env.input });
};

function assertPill(env, text, intent, checkClass = false) {
	assert.equal(env.toggleStatus.textContent, text);
	assert.equal(
		env.toggleStatus.getAttribute('data-ran-booster-badge-intent'),
		intent
	);
	if (checkClass) {
		assert.equal(
			env.toggleStatus.className,
			`ran-wp-ui-text is-body-sm ran-wp-ui-badge is-${intent}-intent`
		);
	}
}

const hxLocationXhr = {
	status: 200,
	getResponseHeader: (name) =>
		name === 'HX-Location'
			? JSON.stringify({
					path: '/wp-admin/admin.php?page=ran-booster-plugins&package=acme/plugin.php',
					target: '#wpbody-content',
				})
			: null,
};

test('managed release channel switch hides Save setting on mount, syncs controlled Switch, and submits with Save setting as submitter', () => {
	const dialog = createDialogSpy();
	const observed = [];
	const env = bootChannelRuntime(
		{ current: 'stable', policy: 'manual' },
		{ openDialog: dialog.openDialog }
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
	toggle(env, true);
	assert.equal(dialog.calls.length, 0);
	assert.equal(env.confirmInput.value, '0');
	assert.equal(env.form.submissions, 1);
	assert.equal(env.form.submitters[0], env.saveButton);
	assert.deepEqual(observed, ['update:true', 'submit:true']);

	env.doc.fire('htmx:responseError', { detail: { elt: env.form } });
	assert.equal(env.saveButton.hidden, false);
	assert.equal(env.input.checked, true);
	assert.equal(mountedChecked, true);

	toggle(env, false);
	assert.equal(mountedChecked, false);
	assert.equal(env.form.submissions, 1);
});

test('managed release channel switch asks first across policy/preview combinations, reverts on Cancel, and submits on Confirm', () => {
	const previewSentence =
		'v1.3.0-beta.1 is a preview. It stays installed until a Stable release newer than it is published.';
	const goBackSentence =
		'To go back sooner, install v1.2.0 from Releases after saving.';
	const leavingPreview = {
		current: 'prerelease',
		installedPreview: '1.3.0-beta.1',
		goBackVersion: '1.2.0',
	};
	const turnOff = {
		checked: false,
		title: 'Turn off preview releases?',
		confirmButtonText: 'Turn off preview releases',
	};
	const switchUpdates = (env) =>
		env.input.events.filter(
			(evt) => evt.type === 'ran-booster:ui-switch-update'
		).length;

	for (const spec of [
		{
			dom: { current: 'stable', policy: 'automatic' },
			checked: true,
			title: 'Include preview releases?',
			description: 'Updates will change from Automatic to Manual.',
			details: [],
			confirmButtonText: 'Include preview releases',
			verifyCancelAndConfirm: true,
		},
		{
			...turnOff,
			dom: { ...leavingPreview, policy: 'automatic' },
			description: 'Updates will change from Automatic to Manual.',
			details: [previewSentence, goBackSentence],
		},
		{
			...turnOff,
			dom: { ...leavingPreview, policy: 'manual' },
			description: previewSentence,
			details: [goBackSentence],
		},
		{
			...turnOff,
			dom: { ...leavingPreview, policy: 'disabled' },
			description: previewSentence,
			details: [],
		},
	]) {
		const dialog = createDialogSpy();
		const env = bootChannelRuntime(spec.dom, {
			openDialog: dialog.openDialog,
		});
		toggle(env, spec.checked);
		assert.equal(dialog.calls.length, 1);
		assert.equal(env.form.submissions, 0);
		assert.equal(dialog.calls[0].title, spec.title);
		assert.equal(dialog.calls[0].description, spec.description);
		assert.deepEqual([...dialog.calls[0].options.details], spec.details);
		assert.equal(
			dialog.calls[0].options.confirmButtonText,
			spec.confirmButtonText
		);
		assert.equal(dialog.calls[0].options.cancelButtonText, 'Cancel');

		if (spec.verifyCancelAndConfirm) {
			const updatesBefore = switchUpdates(env);
			assert.ok(updatesBefore >= 1);
			dialog.calls[0].onCancel();
			assert.equal(env.input.checked, false);
			assert.equal(env.confirmInput.value, '0');
			assert.equal(env.form.submissions, 0);
			assert.equal(switchUpdates(env), updatesBefore + 1);

			toggle(env, true);
			dialog.calls[1].onConfirm();
			assert.equal(env.confirmInput.value, '1');
			assert.equal(env.form.submissions, 1);
			assert.equal(env.form.submitters[0], env.saveButton);
		}
	}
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

	toggle(env, false);
	assert.equal(messages.length, 1);
	assert.match(messages[0], /Turn off preview releases\?/);
	assert.match(messages[0], /v1\.3\.0-beta\.1 is a preview\./);
	assert.equal(env.input.checked, true);
	assert.equal(env.form.submissions, 0);

	confirmResult = true;
	toggle(env, false);
	assert.equal(env.confirmInput.value, '1');
	assert.equal(env.form.submissions, 1);

	env.doc.fire('htmx:responseError', { detail: { elt: env.form } });
	assert.equal(env.saveButton.hidden, false);
	assert.equal(env.form.dataset.ranBoosterChannelFailed, '1');
});

test('managed release channel switch updates the On/Off status pill through Saving, failure restore, retry, and dialog cancel', () => {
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

	toggle(withHelper, true);
	assertPill(withHelper, 'Saving…', 'informational');
	assert.equal(badgeCalls.length, 1);

	withHelper.doc.fire('htmx:responseError', {
		detail: { elt: withHelper.form },
	});
	assertPill(withHelper, 'Off', 'none');

	withHelper.doc.fire('submit', {
		target: withHelper.form,
		defaultPrevented: false,
		preventDefault() {
			this.defaultPrevented = true;
		},
	});
	assertPill(withHelper, 'Saving…', 'informational');

	withHelper.doc.fire('htmx:afterRequest', {
		detail: { elt: withHelper.form },
	});
	assertPill(withHelper, 'Off', 'none');

	const dialog = createDialogSpy();
	const leavingPreview = bootChannelRuntime(
		{
			current: 'prerelease',
			policy: 'manual',
			installedPreview: '1.3.0-beta.1',
			goBackVersion: '1.2.0',
		},
		{ openDialog: dialog.openDialog }
	);

	toggle(leavingPreview, false);
	assertPill(leavingPreview, 'On', 'stable');
	dialog.calls[0].onCancel();
	assert.equal(leavingPreview.input.checked, true);
	assertPill(leavingPreview, 'On', 'stable', true);

	toggle(leavingPreview, false);
	dialog.calls[1].onConfirm();
	assertPill(leavingPreview, 'Saving…', 'informational', true);
});

test('managed release channel switch holds Saving… across 2xx HX-Location redirect until follow-up GET finishes or fails', () => {
	const bootRedirecting = (current = 'stable') => {
		const env = bootChannelRuntime({ current, policy: 'manual' });
		toggle(env, current !== 'prerelease');
		assertPill(env, 'Saving…', 'informational');
		assert.equal(env.form.dataset.ranBoosterChannelSubmitting, '1');
		env.doc.fire('htmx:afterRequest', {
			detail: { elt: env.form, xhr: hxLocationXhr },
		});
		assertPill(env, 'Saving…', 'informational');
		assert.equal(env.form.dataset.ranBoosterChannelSubmitting, '1');
		return env;
	};
	const dispatchBody = (env, type, extra = {}) =>
		env.doc.fire(type, { detail: { elt: env.doc.body, ...extra } });

	const happy = bootRedirecting('stable');
	happy.form.isConnected = false;
	dispatchBody(happy, 'htmx:afterRequest');
	assert.equal(happy.toggleStatus.textContent, 'Saving…');

	const failed = bootRedirecting('stable');
	dispatchBody(failed, 'htmx:responseError');
	assertPill(failed, 'Off', 'none');
	assert.equal(failed.saveButton.hidden, false);
	assert.equal(failed.form.dataset.ranBoosterChannelSubmitting, undefined);

	const noSwap = bootRedirecting('prerelease');
	dispatchBody(noSwap, 'htmx:afterRequest', {
		successful: true,
		xhr: { status: 204 },
	});
	assertPill(noSwap, 'On', 'stable');
	assert.equal(noSwap.saveButton.hidden, true);
	assert.equal(noSwap.form.dataset.ranBoosterChannelSubmitting, undefined);

	const sendError = bootRedirecting('stable');
	dispatchBody(sendError, 'htmx:afterRequest', {
		successful: false,
		failed: true,
		xhr: { status: 0 },
	});
	dispatchBody(sendError, 'htmx:sendError', { xhr: { status: 0 } });
	assertPill(sendError, 'Off', 'none');
	assert.equal(sendError.saveButton.hidden, false);
	assert.equal(sendError.form.dataset.ranBoosterChannelFailed, '1');
	assert.equal(sendError.form.dataset.ranBoosterChannelSubmitting, undefined);
});
