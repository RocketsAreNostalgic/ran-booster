import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-release-management.js', import.meta.url),
	'utf8'
);

const MATCHERS = {
	'form.ran-booster-release-channel-form': (el) =>
		el.tagName === 'FORM' &&
		el.hasClass('ran-booster-release-channel-form'),
	'[data-ran-booster-managed-release-channel]': (el) =>
		el.hasAttribute('data-ran-booster-managed-release-channel'),
	'.ran-booster-settings__switch-row': (el) =>
		el.hasClass('ran-booster-settings__switch-row'),
	'[data-ran-booster-toggle-status]': (el) =>
		el.hasAttribute('data-ran-booster-toggle-status'),
	'[data-ran-booster-toggle-save]': (el) =>
		el.hasAttribute('data-ran-booster-toggle-save'),
	'input[name="confirm_channel_change"]': (el) =>
		el.tagName === 'INPUT' && el.name === 'confirm_channel_change',
};

class FakeElement {
	constructor(tagName, props = {}, attrs = {}) {
		this.tagName = tagName.toUpperCase();
		this.children = [];
		this.parentNode = null;
		this.attributes = new Map(Object.entries(attrs));
		Object.assign(
			this,
			{
				className: '',
				dataset: {},
				hidden: false,
				disabled: false,
				checked: false,
				isConnected: true,
				events: [],
				submissions: 0,
				submitters: [],
			},
			props
		);
	}
	hasClass(name) {
		return this.className.split(/\s+/).includes(name);
	}
	setAttribute(name, value) {
		this.attributes.set(name, String(value));
	}
	getAttribute(name) {
		return this.attributes.get(name) ?? null;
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
		return Boolean(MATCHERS[selector]?.(this));
	}
	closest(selector) {
		for (let node = this; node; node = node.parentNode) {
			if (node.matches(selector)) {
				return node;
			}
		}
		return null;
	}
	querySelector(selector) {
		return this.querySelectorAll(selector)[0] || null;
	}
	querySelectorAll(selector) {
		const match = MATCHERS[selector];
		if (!match) {
			return [];
		}
		const out = [];
		const walk = (node) => {
			for (const child of node.children) {
				if (match(child)) {
					out.push(child);
				}
				walk(child);
			}
		};
		walk(this);
		return out;
	}
	requestSubmit(submitter = null) {
		this.submissions += 1;
		this.submitters.push(submitter);
	}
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
	const listeners = [];
	const add = (parent, tag, props, attrs) =>
		parent.appendChild(new FakeElement(tag, props, attrs));
	const body = new FakeElement('body');
	const dataset = {
		ranBoosterReleaseChannelCurrent: current,
		ranBoosterReleaseChannelPolicy: policy,
	};
	if (installedPreview) {
		dataset.ranBoosterReleaseChannelInstalledPreview = installedPreview;
	}
	if (goBackVersion) {
		dataset.ranBoosterGoBackVersion = goBackVersion;
	}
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
	const doc = {
		body,
		querySelector: (sel) => body.querySelector(sel),
		querySelectorAll: (sel) => body.querySelectorAll(sel),
		addEventListener: (type, listener) => listeners.push([type, listener]),
		dispatch: (type, event) =>
			listeners
				.filter(([entryType]) => entryType === type)
				.forEach(([, listener]) => listener(event)),
	};
	const win = {
		wp: {
			i18n: {
				__: (text) => text,
				sprintf(format, ...args) {
					let i = 0;
					return format.replace(/%s/g, () => String(args[i++] ?? ''));
				},
			},
		},
		ranBoosterBadge,
		ranBoosterOpenDialog: openDialog,
		confirm: nativeConfirm,
	};
	class FakeCustomEvent {
		constructor(type, init = {}) {
			this.type = type;
			this.bubbles = Boolean(init.bubbles);
		}
	}
	vm.runInNewContext(source, {
		window: win,
		document: doc,
		wp: win.wp,
		CustomEvent: FakeCustomEvent,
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

function toggle(env, checked) {
	env.input.checked = checked;
	env.doc.dispatch('change', { target: env.input });
}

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

	// Failed enhanced save reveals Save setting while keeping mounted Switch aligned at checked: true.
	env.doc.dispatch('htmx:responseError', { detail: { elt: env.form } });
	assert.equal(env.saveButton.hidden, false);
	assert.equal(env.input.checked, true);
	assert.equal(mountedChecked, true);

	// Toggling back to saved Stable before retrying keeps the controlled Switch visually in sync without re-submitting.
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

	const cases = [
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
	];

	for (const spec of cases) {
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
			assert.equal(dialog.calls.length, 2);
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

	env.doc.dispatch('htmx:responseError', { detail: { elt: env.form } });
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

	withHelper.doc.dispatch('htmx:responseError', {
		detail: { elt: withHelper.form },
	});
	assertPill(withHelper, 'Off', 'none');

	withHelper.doc.dispatch('submit', {
		target: withHelper.form,
		defaultPrevented: false,
		preventDefault() {
			this.defaultPrevented = true;
		},
	});
	assertPill(withHelper, 'Saving…', 'informational');

	withHelper.doc.dispatch('htmx:afterRequest', {
		detail: { elt: withHelper.form },
	});
	assertPill(withHelper, 'Off', 'none');

	// Fallback path (no window.ranBoosterBadge) across dialog cancel and confirm.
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
	assert.equal(dialog.calls.length, 1);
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
		env.doc.dispatch('htmx:afterRequest', {
			detail: { elt: env.form, xhr: hxLocationXhr },
		});
		assertPill(env, 'Saving…', 'informational');
		assert.equal(env.form.dataset.ranBoosterChannelSubmitting, '1');
		return env;
	};

	const dispatchBody = (env, type, extra = {}) =>
		env.doc.dispatch(type, { detail: { elt: env.doc.body, ...extra } });

	// 1. Happy path: swap disconnects the old form, then body htmx:afterRequest clears pending tracking cleanly.
	const happy = bootRedirecting('stable');
	happy.form.isConnected = false;
	dispatchBody(happy, 'htmx:afterRequest');
	assert.equal(happy.toggleStatus.textContent, 'Saving…');

	// 2. Follow-up GET on document.body fails while form is still connected.
	const failed = bootRedirecting('stable');
	dispatchBody(failed, 'htmx:responseError');
	assertPill(failed, 'Off', 'none');
	assert.equal(failed.saveButton.hidden, false);
	assert.equal(failed.form.dataset.ranBoosterChannelSubmitting, undefined);

	// 3. Non-swapping 204 follow-up GET restores confirmed On state without revealing Save setting.
	const noSwap = bootRedirecting('prerelease');
	dispatchBody(noSwap, 'htmx:afterRequest', {
		successful: true,
		xhr: { status: 204 },
	});
	assertPill(noSwap, 'On', 'stable');
	assert.equal(noSwap.saveButton.hidden, true);
	assert.equal(noSwap.form.dataset.ranBoosterChannelSubmitting, undefined);

	// 4. Network/timeout/abort failure on follow-up GET fires htmx:afterRequest (status 0) before htmx:sendError.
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
