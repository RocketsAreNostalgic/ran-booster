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
	'.ran-booster-ui-dialog-portal .ran-booster-confirm-dialog[role="dialog"]':
		(el) =>
			el.classList.contains('ran-booster-confirm-dialog') &&
			el.getAttribute('role') === 'dialog',
	'[data-ran-booster-dialog-cancel]': (el) =>
		el.hasAttribute('data-ran-booster-dialog-cancel'),
	'[data-ran-booster-managed-release-inspect-form]': (el) =>
		el.hasAttribute('data-ran-booster-managed-release-inspect-form'),
	'[data-ran-booster-ui-notice-primary]': (el) =>
		el.hasAttribute('data-ran-booster-ui-notice-primary'),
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
	const portal = add(body, 'div', {
		className: 'ran-booster-ui-dialog-portal',
	});
	const popup = add(
		portal,
		'div',
		{ className: 'ran-booster-confirm-dialog' },
		{ role: 'dialog' }
	);
	const desc = add(popup, 'div', {
		id: 'ran-booster-channel-confirm-description',
	});
	const cancelBtn = add(
		popup,
		'button',
		{ type: 'button', textContent: 'Cancel' },
		{ 'data-ran-booster-dialog-cancel': '' }
	);
	const doc = makeNode('document', {
		body,
		getElementById: (id) =>
			({
				'ran-booster-release-dialog-host': dialogHost,
				'ran-booster-channel-confirm-description': desc,
			})[id] || null,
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
		popup,
		cancelBtn,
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
	env.doc.fire('htmx:afterSettle', {
		detail: { target: env.dialogHost },
	});
	assert.equal(env.popup.getAttribute('role'), 'alertdialog');
	assert.equal(
		env.popup.getAttribute('aria-describedby'),
		'ran-booster-channel-confirm-description'
	);
	assert.equal(env.cancelBtn.focused, true);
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
		makeNode(
			'form',
			{ id: 'ran-booster-managed-release-inspect-form' },
			{ 'data-ran-booster-managed-release-inspect-form': '' }
		)
	);
	const errRegion = body.appendChild(
		makeNode(
			'div',
			{ id: 'ran-booster-package-mutation-error', hidden: true },
			{ 'data-ran-booster-admin-mutation-error': '' }
		)
	);
	const errPrimary = errRegion.appendChild(
		makeNode('p', {}, { 'data-ran-booster-ui-notice-primary': '' })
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
	const intents = [];
	const announced = [];
	const doc = makeNode('document', {
		body,
		getElementById: (id) =>
			({
				'ran-booster-managed-release-inspect-form': inspectForm,
				'ran-booster-package-mutation-error': errRegion,
			})[id] || null,
		querySelector: (sel) => body.querySelector(sel),
		querySelectorAll: (sel) => body.querySelectorAll(sel),
	});
	runAsset(source, {
		doc,
		win: {
			ranBoosterNotice: {
				setIntent: (el, intent) => intents.push([el, intent]),
			},
			ranBoosterAnnounce: (msg, politeness) =>
				announced.push([msg, politeness]),
		},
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

	doc.fire('htmx:sendError', {
		detail: { elt: inspectForm, xhr: { status: 0 } },
	});
	assert.equal(errRegion.hidden, false);
	assert.equal(errRegion.focused, true);
	assert.equal(
		errPrimary.textContent,
		'Booster could not check the selected release. Use Check now and try again.'
	);
	assert.deepEqual(intents, [[errRegion, 'error']]);
	assert.deepEqual(announced, [
		[
			'Booster could not check the selected release. Use Check now and try again.',
			'assertive',
		],
	]);
});

test('in-dialog confirmation mutations focus their in-dialog error region rather than inert page-level errors', () => {
	const enhancedSource = readAsset('ran-booster-enhanced-mutations.js');
	const matchers = {
		'[data-ran-booster-enhanced-mutation]': (el) =>
			el.hasAttribute('data-ran-booster-enhanced-mutation'),
		'[data-ran-booster-ui-notice-primary]': (el) =>
			el.hasAttribute('data-ran-booster-ui-notice-primary'),
	};
	const mk = (tag, props = {}, attrs = {}) =>
		new FakeElement(
			tag,
			{
				matchers,
				focused: false,
				focus() {
					this.focused = true;
				},
				...props,
			},
			attrs
		);

	for (const [formId, errorId] of [
		[
			'ran-booster-managed-release-form',
			'ran-booster-managed-release-dialog-error',
		],
		[
			'ran-booster-channel-confirm-form',
			'ran-booster-channel-confirm-dialog-error',
		],
	]) {
		const body = mk('body');
		const pageErr = body.appendChild(
			mk(
				'div',
				{ id: 'ran-booster-package-mutation-error', hidden: true },
				{ 'data-ran-booster-admin-mutation-error': '' }
			)
		);
		const dialogErr = body.appendChild(
			mk(
				'div',
				{ id: errorId, hidden: true },
				{
					tabindex: '-1',
					'data-ran-booster-admin-mutation-error': '',
					'data-ran-booster-ui-notice': '',
				}
			)
		);
		const primary = dialogErr.appendChild(
			mk('p', {}, { 'data-ran-booster-ui-notice-primary': '' })
		);
		const form = body.appendChild(
			mk(
				'form',
				{
					id: formId,
					dataset: { ranBoosterErrorTarget: `#${errorId}` },
				},
				{
					'data-ran-booster-enhanced-mutation': '',
					'data-ran-booster-package-mutation': '',
					'data-ran-booster-error-target': `#${errorId}`,
				}
			)
		);
		const doc = mk('document', {
			body,
			getElementById: (id) =>
				({
					'ran-booster-package-mutation-error': pageErr,
					[errorId]: dialogErr,
				})[id] || null,
			querySelector: (sel) => body.querySelector(sel),
			querySelectorAll: (sel) => body.querySelectorAll(sel),
		});
		const intents = [];
		const announced = [];
		runAsset(enhancedSource, {
			doc,
			win: {
				addEventListener() {},
				ranBoosterNotice: {
					setIntent: (el, intent) => intents.push([el.id, intent]),
				},
				ranBoosterAnnounce: (msg, politeness) =>
					announced.push([msg, politeness]),
			},
			globals: { CustomEvent: TestCustomEvent, WeakMap, WeakSet, Set },
		});

		doc.fire('htmx:sendError', {
			detail: { elt: form, xhr: { status: 0 } },
		});
		assert.equal(dialogErr.hidden, false, formId);
		assert.equal(dialogErr.focused, true, formId);
		assert.equal(pageErr.hidden, true, formId);
		assert.equal(pageErr.focused, false, formId);
		assert.match(primary.textContent, /didn't get a reply/i, formId);
		assert.deepEqual(intents, [[errorId, 'warning']], formId);
		assert.equal(announced.length, 1, formId);
	}
});

test('M5 & M6: real script order applies alertdialog after mount and keeps read-only Review error copy single-writer', () => {
	const enhancedSource = readAsset('ran-booster-enhanced-mutations.js');
	const matchers = {
		...MATCHERS,
		'[data-ran-booster-enhanced-mutation]': (el) =>
			el.hasAttribute('data-ran-booster-enhanced-mutation'),
		'[data-ran-booster-dialog-title]': (el) =>
			el.hasAttribute('data-ran-booster-dialog-title'),
		'[data-ran-booster-dialog-body]': (el) =>
			el.hasAttribute('data-ran-booster-dialog-body'),
		'[data-ran-booster-dialog-footer]': (el) =>
			el.hasAttribute('data-ran-booster-dialog-footer'),
		'[data-ran-booster-dialog-cancel], [data-ran-booster-switch-dialog-cancel], [data-ran-booster-branch-switch-dialog-cancel]':
			(el) => el.hasAttribute('data-ran-booster-dialog-cancel'),
		'[data-ran-booster-admin-mutation-error]': (el) =>
			el.hasAttribute('data-ran-booster-admin-mutation-error'),
	};
	const mk = (tag, props = {}, attrs = {}) =>
		new FakeElement(
			tag,
			{
				matchers,
				focused: false,
				focus() {
					this.focused = true;
				},
				...props,
			},
			attrs
		);

	const body = mk('body');
	const dialogHost = body.appendChild(
		mk(
			'div',
			{ id: 'ran-booster-release-dialog-host' },
			{ 'data-ran-booster-dialog-host': '' }
		)
	);
	const pageErr = body.appendChild(
		mk(
			'div',
			{ id: 'ran-booster-package-mutation-error', hidden: true },
			{
				'data-ran-booster-admin-mutation-error': '',
				'data-ran-booster-ui-notice': '',
			}
		)
	);
	const errPrimary = pageErr.appendChild(
		mk('p', {}, { 'data-ran-booster-ui-notice-primary': '' })
	);
	const inspectForm = body.appendChild(
		mk(
			'form',
			{
				id: 'ran-booster-managed-release-inspect-form',
				dataset: {
					ranBoosterErrorTarget:
						'#ran-booster-package-mutation-error',
				},
			},
			{
				'data-ran-booster-managed-release-inspect-form': '',
				'data-ran-booster-error-target':
					'#ran-booster-package-mutation-error',
			}
		)
	);

	// M5: simulate real-page DOMContentLoaded ordering where release-management.js
	// binds immediately while enhanced-mutations.js defers via wp.domReady.
	let domReadyCallback = null;
	let mountedPopup = null;
	let mountedCancel = null;
	let mountedDesc = null;
	const doc = mk('document', {
		body,
		getElementById: (id) =>
			({
				'ran-booster-release-dialog-host': dialogHost,
				'ran-booster-package-mutation-error': pageErr,
				'ran-booster-managed-release-inspect-form': inspectForm,
				'ran-booster-channel-confirm-description': mountedDesc,
			})[id] || null,
		querySelector: (sel) => body.querySelector(sel),
		querySelectorAll: (sel) => body.querySelectorAll(sel),
	});
	const intents = [];
	const announced = [];
	const win = {
		addEventListener() {},
		ranBoosterNotice: {
			setIntent: (el, intent) => intents.push([el.id, intent]),
		},
		ranBoosterAnnounce: (msg, politeness) =>
			announced.push([msg, politeness]),
		ranBoosterOpenDialog: (_trigger, dialogBody, opts) => {
			const portal = body.appendChild(
				mk('div', { className: 'ran-booster-ui-dialog-portal' })
			);
			mountedPopup = portal.appendChild(
				mk(
					'div',
					{
						className:
							opts.className || 'ran-booster-confirm-dialog',
					},
					{ role: 'dialog' }
				)
			);
			mountedPopup.appendChild(dialogBody);
			if (opts.footer) {
				mountedPopup.appendChild(opts.footer);
			}
			return { close() {}, teardown() {} };
		},
	};
	const wpStub = {
		domReady(cb) {
			domReadyCallback = cb;
		},
		i18n: {
			__: (text) => text,
			sprintf: (tpl, ...args) => {
				let i = 0;
				return String(tpl).replace(/%s/g, () =>
					String(args[i++] ?? '')
				);
			},
		},
	};
	win.wp = wpStub;

	// Load enhanced-mutations.js first (defers via wp.domReady), then shared + release-management.js (binds immediately).
	runAsset(`${enhancedSource}\n${source}`, {
		doc,
		win,
		globals: {
			wp: wpStub,
			CustomEvent: TestCustomEvent,
			WeakMap,
			WeakSet,
			Set,
			JSON,
		},
	});
	// Now fire wp.domReady so enhanced-mutations.js registers its htmx:afterSwap listener AFTER release-management.js.
	domReadyCallback?.();

	// Swap channel ask-first dialog fragment into #ran-booster-release-dialog-host.
	const frag = dialogHost.appendChild(
		mk(
			'div',
			{},
			{
				'data-ran-booster-channel-confirm-dialog': '',
				'data-ran-booster-dialog-title': 'Turn off preview releases?',
				'data-ran-booster-dialog-class': 'ran-booster-confirm-dialog',
			}
		)
	);
	const dlgBody = frag.appendChild(
		mk('div', {}, { 'data-ran-booster-dialog-body': '' })
	);
	mountedDesc = dlgBody.appendChild(
		mk('div', { id: 'ran-booster-channel-confirm-description' })
	);
	const dlgFooter = frag.appendChild(
		mk('div', {}, { 'data-ran-booster-dialog-footer': '' })
	);
	mountedCancel = dlgFooter.appendChild(
		mk(
			'button',
			{ type: 'button', textContent: 'Cancel' },
			{ 'data-ran-booster-dialog-cancel': '' }
		)
	);

	doc.fire('htmx:afterSwap', {
		detail: { target: dialogHost, xhr: { status: 200 } },
	});
	assert.ok(
		mountedPopup,
		'enhanced-mutations.js mounted the dialog on htmx:afterSwap'
	);
	doc.fire('htmx:afterSettle', {
		detail: { target: dialogHost, xhr: { status: 200 } },
	});
	assert.equal(mountedPopup.getAttribute('role'), 'alertdialog');
	assert.equal(
		mountedPopup.getAttribute('aria-describedby'),
		'ran-booster-channel-confirm-description'
	);
	assert.equal(mountedCancel.focused, true);

	// M6: transport error on read-only Review inspect form must NOT be overwritten by enhanced-mutations.js
	// and must announce strictly once with error intent.
	doc.fire('htmx:sendError', {
		detail: { elt: inspectForm, target: pageErr, xhr: { status: 0 } },
	});
	assert.equal(pageErr.hidden, false);
	assert.equal(
		errPrimary.textContent,
		'Booster could not check the selected release. Use Check now and try again.'
	);
	assert.deepEqual(intents, [
		['ran-booster-package-mutation-error', 'error'],
	]);
	assert.deepEqual(announced, [
		[
			'Booster could not check the selected release. Use Check now and try again.',
			'assertive',
		],
	]);
});
