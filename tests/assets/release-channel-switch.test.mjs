// Non-E2E unit tests for assets/ran-booster-release-management.js managed release
// channel switch (confirmation matrix, window.confirm fallback, Saving… pill, HX-Location).
import assert from 'node:assert/strict';
import test from 'node:test';
import {
	FakeElement,
	makeEvent,
	readAsset,
	runAsset,
	TestCustomEvent,
} from './helpers.mjs';

const source = `${readAsset('ran-booster-release-management-shared.js')}\n${readAsset('ran-booster-release-management.js')}`;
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

const makeNode = (tag, props = {}, attrs = {}) =>
	new FakeElement(
		tag,
		{
			matchers: MATCHERS,
			submissions: 0,
			submitters: [],
			requestSubmit(submitter = null) {
				this.submissions += 1;
				this.submitters.push(submitter);
			},
			...props,
		},
		attrs
	);

function bootChannel(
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
	const form = add(body, 'form', {
		id: 'ran-booster-release-track-form',
		className: 'ran-booster-release-channel-form',
		dataset: {
			ranBoosterReleaseChannelCurrent: current,
			ranBoosterReleaseChannelPolicy: policy,
			...(installedPreview
				? { ranBoosterReleaseChannelInstalledPreview: installedPreview }
				: {}),
			...(goBackVersion
				? { ranBoosterGoBackVersion: goBackVersion }
				: {}),
		},
	});
	const confirmInput = add(form, 'input', {
		type: 'hidden',
		name: 'confirm_channel_change',
		value: '0',
	});
	const row = add(form, 'div', {
		className: 'ran-booster-settings__switch-row',
	});
	const input = add(
		row,
		'input',
		{
			type: 'checkbox',
			name: 'release_channel',
			value: 'prerelease',
			checked: current === 'prerelease',
		},
		{ 'data-ran-booster-managed-release-channel': '' }
	);
	const initialIntent = current === 'prerelease' ? 'stable' : 'draft';
	const toggleStatus = add(
		row,
		'span',
		{
			className: `ran-wp-ui-text is-body-sm ran-wp-ui-badge is-${initialIntent}-intent`,
			textContent: current === 'prerelease' ? 'Active' : 'Inactive',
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
	const win = {
		ranBoosterBadge,
		ranBoosterOpenDialog: openDialog,
		confirm: nativeConfirm,
	};
	runAsset(source, {
		doc,
		win,
		globals: { CustomEvent: TestCustomEvent, WeakSet, JSON },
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

test('hides Save setting on mount, syncs controlled Switch, submits with Save setting as submitter, and reveals on error', () => {
	const dialog = createDialogSpy();
	const observed = [];
	const env = bootChannel(
		{ current: 'stable', policy: 'manual' },
		{ openDialog: dialog.openDialog }
	);
	let mountedChecked = env.input.checked;
	const origDispatch = env.input.dispatchEvent.bind(env.input);
	env.input.dispatchEvent = (event) => {
		if (event.type === 'ran-booster:ui-switch-update') {
			mountedChecked = env.input.checked;
			observed.push(`update:${mountedChecked}`);
		}
		return origDispatch(event);
	};
	const origSubmit = env.form.requestSubmit.bind(env.form);
	env.form.requestSubmit = (submitter = null) => {
		observed.push(`submit:${mountedChecked}`);
		return origSubmit(submitter);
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
	assert.equal(mountedChecked, true);

	toggle(env, false);
	assert.equal(mountedChecked, false);
	assert.equal(env.form.submissions, 1);
});

test('asks first across policy/preview combinations, reverts on Cancel, and submits on Confirm', () => {
	const preview =
		'v1.3.0-beta.1 is a preview. It stays installed until a Stable release newer than it is published.';
	const goBack =
		'To go back sooner, install v1.2.0 from Releases after saving.';
	const leaving = {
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
			(e) => e.type === 'ran-booster:ui-switch-update'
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
			dom: { ...leaving, policy: 'automatic' },
			description: 'Updates will change from Automatic to Manual.',
			details: [preview, goBack],
		},
		{
			...turnOff,
			dom: { ...leaving, policy: 'manual' },
			description: preview,
			details: [goBack],
		},
		{
			...turnOff,
			dom: { ...leaving, policy: 'disabled' },
			description: preview,
			details: [],
		},
	]) {
		const dialog = createDialogSpy();
		const env = bootChannel(spec.dom, { openDialog: dialog.openDialog });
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
			const before = switchUpdates(env);
			assert.ok(before >= 1);
			dialog.calls[0].onCancel();
			assert.equal(env.input.checked, false);
			assert.equal(env.confirmInput.value, '0');
			assert.equal(env.form.submissions, 0);
			assert.equal(switchUpdates(env), before + 1);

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
	let answer = false;
	const env = bootChannel(
		{
			current: 'prerelease',
			policy: 'manual',
			installedPreview: '1.3.0-beta.1',
		},
		{ nativeConfirm: (msg) => (messages.push(msg), answer) }
	);

	toggle(env, false);
	assert.equal(messages.length, 1);
	assert.match(messages[0], /Turn off preview releases\?/);
	assert.match(messages[0], /v1\.3\.0-beta\.1 is a preview\./);
	assert.equal(env.input.checked, true);
	assert.equal(env.form.submissions, 0);

	answer = true;
	toggle(env, false);
	assert.equal(env.confirmInput.value, '1');
	assert.equal(env.form.submissions, 1);

	env.doc.fire('htmx:responseError', { detail: { elt: env.form } });
	assert.equal(env.saveButton.hidden, false);
	assert.equal(env.form.dataset.ranBoosterChannelFailed, '1');
});

test('updates the Active/Inactive status pill through Saving, failure restore, retry, and dialog cancel', () => {
	const badgeCalls = [];
	const withHelper = bootChannel(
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
	assertPill(withHelper, 'Inactive', 'draft');
	withHelper.doc.fire('submit', makeEvent({ target: withHelper.form }));
	assertPill(withHelper, 'Saving…', 'informational');
	withHelper.doc.fire('htmx:afterRequest', {
		detail: { elt: withHelper.form },
	});
	assertPill(withHelper, 'Inactive', 'draft');

	const dialog = createDialogSpy();
	const leaving = bootChannel(
		{
			current: 'prerelease',
			policy: 'manual',
			installedPreview: '1.3.0-beta.1',
			goBackVersion: '1.2.0',
		},
		{ openDialog: dialog.openDialog }
	);
	toggle(leaving, false);
	assertPill(leaving, 'Active', 'stable');
	dialog.calls[0].onCancel();
	assert.equal(leaving.input.checked, true);
	assertPill(leaving, 'Active', 'stable', true);
	toggle(leaving, false);
	dialog.calls[1].onConfirm();
	assertPill(leaving, 'Saving…', 'informational', true);
});

test('holds Saving… across 2xx HX-Location redirect until follow-up GET finishes or fails', () => {
	const bootRedirect = (current = 'stable') => {
		const env = bootChannel({ current, policy: 'manual' });
		toggle(env, current !== 'prerelease');
		assertPill(env, 'Saving…', 'informational');
		env.doc.fire('htmx:afterRequest', {
			detail: { elt: env.form, xhr: hxLocationXhr },
		});
		assertPill(env, 'Saving…', 'informational');
		assert.equal(env.form.dataset.ranBoosterChannelSubmitting, '1');
		return env;
	};
	const fireBody = (env, type, extra = {}) =>
		env.doc.fire(type, { detail: { elt: env.doc.body, ...extra } });

	const happy = bootRedirect('stable');
	happy.form.isConnected = false;
	fireBody(happy, 'htmx:afterRequest');
	assert.equal(happy.toggleStatus.textContent, 'Saving…');

	const failed = bootRedirect('stable');
	fireBody(failed, 'htmx:responseError');
	assertPill(failed, 'Inactive', 'draft');
	assert.equal(failed.saveButton.hidden, false);
	assert.equal(failed.form.dataset.ranBoosterChannelSubmitting, undefined);

	const noSwap = bootRedirect('prerelease');
	fireBody(noSwap, 'htmx:afterRequest', {
		successful: true,
		xhr: { status: 204 },
	});
	assertPill(noSwap, 'Active', 'stable');
	assert.equal(noSwap.saveButton.hidden, true);
	assert.equal(noSwap.form.dataset.ranBoosterChannelSubmitting, undefined);

	const sendErr = bootRedirect('stable');
	fireBody(sendErr, 'htmx:afterRequest', {
		successful: false,
		failed: true,
		xhr: { status: 0 },
	});
	fireBody(sendErr, 'htmx:sendError', { xhr: { status: 0 } });
	assertPill(sendErr, 'Inactive', 'draft');
	assert.equal(sendErr.saveButton.hidden, false);
	assert.equal(sendErr.form.dataset.ranBoosterChannelFailed, '1');
	assert.equal(sendErr.form.dataset.ranBoosterChannelSubmitting, undefined);
});

test('syncPreviewToggleBadge dispatches ran-booster:ui-switch-update only when a mounted Switch drifts', () => {
	const matchers = {
		...MATCHERS,
		'[data-ran-booster-ui-switch]': (el) =>
			el.hasAttribute('data-ran-booster-ui-switch'),
		'button[role="switch"]': (el) =>
			el.tagName === 'BUTTON' && el.getAttribute('role') === 'switch',
	};
	const mk = (tag, props = {}, attrs = {}) =>
		new FakeElement(tag, { matchers, ...props }, attrs);
	const row = mk('div', { className: 'ran-booster-settings__switch-row' });
	const host = row.appendChild(
		mk(
			'span',
			{},
			{
				'data-ran-booster-ui-switch': 'release-channel',
				'data-ran-booster-ui-mounted': '',
			}
		)
	);
	const input = host.appendChild(
		mk('input', { type: 'checkbox', name: 'release_channel' })
	);
	const button = host.appendChild(
		mk(
			'button',
			{ type: 'button' },
			{ role: 'switch', 'aria-checked': 'false' }
		)
	);
	const badge = row.appendChild(
		mk(
			'span',
			{ textContent: 'Inactive' },
			{ 'data-ran-booster-toggle-status': '' }
		)
	);
	const win = {
		ranBoosterBadge: {
			update: (el, label, intent) => (
				(el.textContent = label),
				el.setAttribute('data-ran-booster-badge-intent', intent)
			),
		},
	};
	runAsset(readAsset('ran-booster-release-management-shared.js'), {
		doc: mk('document', { body: row }),
		win,
		globals: { CustomEvent: TestCustomEvent },
	});
	const { syncPreviewToggleBadge } = win.ranBoosterReleaseShared;
	const state = () => [
		input.events.filter((e) => e.type === 'ran-booster:ui-switch-update')
			.length,
		badge.textContent,
	];

	syncPreviewToggleBadge(input, false);
	assert.deepEqual(state(), [0, 'Inactive']);
	input.checked = true;
	syncPreviewToggleBadge(input, true);
	assert.deepEqual(state(), [1, 'Active']);
	button.setAttribute('aria-checked', 'true');
	syncPreviewToggleBadge(input, true, true);
	assert.deepEqual(state(), [1, 'Saving…']);
	input.disabled = true;
	syncPreviewToggleBadge(input, true);
	assert.deepEqual(state(), [2, 'Active']);
});
