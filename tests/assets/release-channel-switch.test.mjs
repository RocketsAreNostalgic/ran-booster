// Non-E2E unit tests for assets/ran-booster-release-management.js managed release
// channel switch (#2871 Switch sync, Saving… pill, HX-Location/HX-Retarget) and
// 0ms managed release Review button label + consent sync.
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
	'[data-ran-booster-ui-switch]': (el) =>
		el.hasAttribute('data-ran-booster-ui-switch'),
	'[data-ran-booster-ui-switch="release-channel"] button[role="switch"]': (
		el
	) =>
		el.tagName === 'BUTTON' &&
		el.getAttribute('role') === 'switch' &&
		Boolean(el.closest('[data-ran-booster-ui-switch]')),
	'button[role="switch"]': (el) =>
		el.tagName === 'BUTTON' && el.getAttribute('role') === 'switch',
	'[data-ran-booster-channel-confirm-dialog]': (el) =>
		el.hasAttribute('data-ran-booster-channel-confirm-dialog'),
	'[data-ran-booster-managed-release-browser]': (el) =>
		el.hasAttribute('data-ran-booster-managed-release-browser'),
	'[data-ran-booster-managed-release-list-form]': (el) =>
		el.hasAttribute('data-ran-booster-managed-release-list-form'),
	'[data-ran-booster-managed-release-review]': (el) =>
		el.hasAttribute('data-ran-booster-managed-release-review'),
	'input[name="ran_booster_managed_release_candidate"]': (el) =>
		el.tagName === 'INPUT' &&
		el.name === 'ran_booster_managed_release_candidate',
	'input[name="release_id"]': (el) =>
		el.tagName === 'INPUT' && el.name === 'release_id',
	'input[name="release_tag"]': (el) =>
		el.tagName === 'INPUT' && el.name === 'release_tag',
	'input[name="release_version"]': (el) =>
		el.tagName === 'INPUT' && el.name === 'release_version',
	'#ran-booster-managed-release-form [data-ran-booster-switch-consent]': (
		el
	) =>
		el.hasAttribute('data-ran-booster-switch-consent') &&
		el.parentNode?.id === 'ran-booster-managed-release-form',
	'button[type="submit"][form="ran-booster-managed-release-form"]': (el) =>
		el.tagName === 'BUTTON' &&
		el.type === 'submit' &&
		el.getAttribute('form') === 'ran-booster-managed-release-form',
};

const makeNode = (tag, props = {}, attrs = {}) =>
	new FakeElement(
		tag,
		{
			matchers: MATCHERS,
			submissions: 0,
			submitters: [],
			focused: false,
			focus() {
				this.focused = true;
			},
			requestSubmit(submitter = null) {
				this.submissions += 1;
				this.submitters.push(submitter);
			},
			...props,
		},
		attrs
	);

function bootChannel(
	{ current = 'stable' } = {},
	{ ranBoosterBadge, MutationObserver } = {}
) {
	const add = (parent, tag, props, attrs) =>
		parent.appendChild(makeNode(tag, props, attrs));
	const body = makeNode('body');
	const form = add(body, 'form', {
		id: 'ran-booster-release-track-form',
		className: 'ran-booster-release-channel-form',
		dataset: { ranBoosterReleaseChannelCurrent: current },
	});
	const row = add(form, 'div', {
		className: 'ran-booster-settings__switch-row',
	});
	const switchHost = add(
		row,
		'span',
		{},
		{ 'data-ran-booster-ui-switch': 'release-channel' }
	);
	const input = add(
		switchHost,
		'input',
		{
			type: 'checkbox',
			name: 'release_channel',
			value: 'prerelease',
			checked: current === 'prerelease',
		},
		{ 'data-ran-booster-managed-release-channel': '' }
	);
	const switchBtn = add(
		switchHost,
		'button',
		{ type: 'button' },
		{ role: 'switch', 'aria-checked': String(current === 'prerelease') }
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
	const dialogHost = add(
		body,
		'div',
		{ id: 'ran-booster-release-dialog-host' },
		{ 'data-ran-booster-dialog-host': '' }
	);
	const doc = makeNode('document', {
		body,
		getElementById: (id) =>
			id === 'ran-booster-release-dialog-host' ? dialogHost : null,
		querySelector: (sel) => body.querySelector(sel),
		querySelectorAll: (sel) => body.querySelectorAll(sel),
	});
	const win = { ranBoosterBadge, MutationObserver };
	runAsset(source, {
		doc,
		win,
		globals: { CustomEvent: TestCustomEvent, WeakSet, JSON },
	});
	return {
		doc,
		form,
		input,
		switchBtn,
		toggleStatus,
		saveButton,
		dialogHost,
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

const hxHeaderXhr = (header, value) => ({
	status: 200,
	getResponseHeader: (name) => (name === header ? value : null),
});

test('hides Save setting on mount, syncs controlled Switch before submit, and reveals Save setting on error', () => {
	const observed = [];
	const env = bootChannel({ current: 'stable' });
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
	assert.equal(env.form.submissions, 1);
	assert.equal(env.form.submitters[0], env.saveButton);
	assert.deepEqual(observed, ['update:true', 'submit:true']);

	env.doc.fire('htmx:responseError', { detail: { elt: env.form } });
	assert.equal(env.saveButton.hidden, false);
	assert.equal(env.form.dataset.ranBoosterChannelFailed, '1');
	assert.equal(mountedChecked, true);

	toggle(env, false);
	assert.equal(mountedChecked, false);
	assert.equal(env.form.submissions, 1);
});

test('reverts Switch and restores focus when server-rendered HTMX ask-first dialog opens and cancels', () => {
	let onHostMutate = null;
	class FakeObserver {
		constructor(cb) {
			onHostMutate = cb;
		}
		observe() {}
		disconnect() {}
	}
	const env = bootChannel(
		{ current: 'prerelease' },
		{ MutationObserver: FakeObserver }
	);
	const switchUpdates = () =>
		env.input.events.filter(
			(e) => e.type === 'ran-booster:ui-switch-update'
		).length;

	toggle(env, false);
	assertPill(env, 'Saving…', 'informational', true);
	const updatesBefore = switchUpdates();

	env.dialogHost.appendChild(
		makeNode('div', {}, { 'data-ran-booster-channel-confirm-dialog': '' })
	);
	env.doc.fire('htmx:afterSwap', {
		detail: { target: env.dialogHost },
	});
	env.doc.fire('htmx:afterRequest', {
		detail: {
			elt: env.form,
			xhr: hxHeaderXhr('HX-Retarget', '#ran-booster-release-dialog-host'),
		},
	});
	assert.equal(env.input.checked, true);
	assert.equal(switchUpdates(), updatesBefore + 1);
	assertPill(env, 'Active', 'stable', true);
	assert.equal(env.saveButton.hidden, true);

	env.dialogHost.children.length = 0;
	onHostMutate?.();
	assert.equal(env.switchBtn.focused, true);
});

test('holds Saving… across 2xx HX-Location redirect until follow-up GET finishes or fails', () => {
	const hxLocationXhr = hxHeaderXhr(
		'HX-Location',
		JSON.stringify({
			path: '/wp-admin/admin.php?page=ran-booster-plugins&package=acme/plugin.php',
			target: '#wpbody-content',
		})
	);
	const bootRedirect = (current = 'stable') => {
		const env = bootChannel({ current });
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
	const mk = (tag, props = {}, attrs = {}) => makeNode(tag, props, attrs);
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

test('managed release radio syncs Review button label and inspect fields at 0ms and gates older consent', () => {
	const body = makeNode('body');
	const browser = body.appendChild(
		makeNode(
			'div',
			{ dataset: { ranBoosterManagedReleaseBrowserDisabled: 'false' } },
			{ 'data-ran-booster-managed-release-browser': '' }
		)
	);
	browser.appendChild(
		makeNode(
			'form',
			{},
			{
				'data-ran-booster-managed-release-list-form': '',
				'hx-trigger': 'load once',
			}
		)
	);
	const inspectForm = browser.appendChild(
		makeNode('form', { id: 'ran-booster-managed-release-inspect-form' })
	);
	const idInput = inspectForm.appendChild(
		makeNode('input', { type: 'hidden', name: 'release_id', value: '' })
	);
	const tagInput = inspectForm.appendChild(
		makeNode('input', { type: 'hidden', name: 'release_tag', value: '' })
	);
	const verInput = inspectForm.appendChild(
		makeNode('input', {
			type: 'hidden',
			name: 'release_version',
			value: '',
		})
	);
	const radio = browser.appendChild(
		makeNode(
			'input',
			{ type: 'radio', name: 'ran_booster_managed_release_candidate' },
			{
				'data-release-id': 'rel-2',
				'data-release-tag': 'v2.1.0',
				'data-release-version': '2.1.0',
				'data-release-relationship': 'newer',
			}
		)
	);
	const reviewBtn = body.appendChild(
		makeNode(
			'button',
			{ type: 'submit', className: 'is-outline', textContent: 'Review' },
			{ 'data-ran-booster-managed-release-review': '' }
		)
	);
	const confirmForm = body.appendChild(
		makeNode('form', { id: 'ran-booster-managed-release-form' })
	);
	const consent = confirmForm.appendChild(
		makeNode(
			'input',
			{ type: 'checkbox', checked: false },
			{ 'data-ran-booster-switch-consent': '' }
		)
	);
	const confirmSubmit = body.appendChild(
		makeNode(
			'button',
			{ type: 'submit', disabled: true },
			{ form: 'ran-booster-managed-release-form' }
		)
	);
	const doc = makeNode('document', {
		body,
		getElementById: (id) =>
			id === 'ran-booster-managed-release-inspect-form'
				? inspectForm
				: null,
		querySelector: (sel) => body.querySelector(sel),
		querySelectorAll: (sel) => body.querySelectorAll(sel),
	});
	runAsset(source, {
		doc,
		win: {},
		globals: { CustomEvent: TestCustomEvent, WeakSet, JSON },
	});

	doc.fire('change', makeEvent({ target: radio }));
	assert.equal(idInput.value, 'rel-2');
	assert.equal(tagInput.value, 'v2.1.0');
	assert.equal(verInput.value, '2.1.0');
	assert.equal(reviewBtn.textContent, 'Review 2.1.0');
	assert.equal(reviewBtn.classList.contains('is-solid'), true);
	assert.equal(reviewBtn.classList.contains('is-outline'), false);

	consent.checked = true;
	doc.fire('change', makeEvent({ target: consent }));
	assert.equal(confirmSubmit.disabled, false);
	consent.checked = false;
	doc.fire('change', makeEvent({ target: consent }));
	assert.equal(confirmSubmit.disabled, true);
});
