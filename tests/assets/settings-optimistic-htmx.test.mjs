// Contract and behavior tests for General Settings C3 optimistic-flip-with-revert via HTMX (#2848, #2842).
import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import {
	FakeElement,
	TestCustomEvent,
	makeEvent,
	readAsset,
	runAsset,
} from './helpers.mjs';

const settingsJs = readAsset('ran-booster-settings.js');
const settingsViewPhp = fs.readFileSync(
	new URL('../../views/settings-general.php', import.meta.url),
	'utf8'
);

function createSettingsDom({
	htmxPresent = true,
	confirmed = true,
	scope = 'deployment_failure_emails',
} = {}) {
	const spoken = [];
	const badgeUpdates = [];
	const noticeCalls = [];
	const disclosureOpens = [];
	const feedbackConsumes = [];
	const switchUpdates = [];
	let submitCount = 0;

	const ids = new Map();
	const body = new FakeElement('body');
	const doc = new FakeElement('#document', {
		body,
		activeElement: body,
		getElementById: (id) => ids.get(id) || null,
	});

	const card = new FakeElement(
		'div',
		{ ownerDocument: doc },
		{ 'data-ran-booster-ui-disclosure': 'settings-card' }
	);
	const region = new FakeElement(
		'div',
		{ ownerDocument: doc, id: `ran-booster-general-${scope}` },
		{
			id: `ran-booster-general-${scope}`,
			'data-ran-booster-general-scope': scope,
		}
	);
	ids.set(region.id, region);

	const form = new FakeElement(
		'form',
		{
			ownerDocument: doc,
			dataset: {
				ranBoosterSettingsScope: scope,
				ranBoosterConfirmed: confirmed ? '1' : '0',
				ranBoosterBaseline: '[]',
			},
			requestSubmit() {
				submitCount++;
			},
		},
		{
			'data-ran-booster-settings-scope': scope,
			'data-ran-booster-confirmed': confirmed ? '1' : '0',
		}
	);

	const errorPrimary = new FakeElement(
		'p',
		{ ownerDocument: doc },
		{ 'data-ran-booster-ui-notice-primary': '' }
	);
	const errorDetail = new FakeElement(
		'p',
		{ ownerDocument: doc, hidden: false },
		{ 'data-ran-booster-ui-notice-detail': '' }
	);
	const errorNotice = new FakeElement(
		'div',
		{
			ownerDocument: doc,
			id: `ran-booster-general-${scope}-error`,
			hidden: true,
		},
		{
			id: `ran-booster-general-${scope}-error`,
			'data-ran-booster-ui-notice': '',
			'data-ran-booster-admin-mutation-error': '',
		}
	);
	errorNotice.append(errorPrimary, errorDetail);
	ids.set(errorNotice.id, errorNotice);

	const switchHost = new FakeElement(
		'span',
		{ ownerDocument: doc },
		{
			'data-ran-booster-ui-switch': 'general-preference',
			'data-ran-booster-ui-mounted': '',
		}
	);
	const switchMount = new FakeElement(
		'span',
		{ ownerDocument: doc },
		{ 'data-ran-booster-ui-switch-mount': '' }
	);
	const switchButton = new FakeElement(
		'button',
		{ ownerDocument: doc, id: 'ran-booster-deployment-failure-emails-ui' },
		{ role: 'switch' }
	);
	switchMount.append(switchButton);
	const toggle = new FakeElement(
		'input',
		{
			ownerDocument: doc,
			id: 'ran-booster-deployment-failure-emails',
			checked: confirmed,
			disabled: false,
		},
		{
			id: 'ran-booster-deployment-failure-emails',
			role: 'switch',
			type: 'checkbox',
		}
	);
	toggle.dispatchEvent = (ev) => {
		switchUpdates.push({ type: ev.type, checked: toggle.checked });
		return true;
	};
	ids.set(toggle.id, toggle);
	switchHost.append(toggle, switchMount);

	const badge = new FakeElement(
		'span',
		{ ownerDocument: doc },
		{ 'data-ran-booster-toggle-status': '', 'data-ran-booster-badge': '' }
	);
	const saveBtn = new FakeElement(
		'button',
		{ ownerDocument: doc, hidden: false },
		{ 'data-ran-booster-toggle-save': '' }
	);

	form.append(errorNotice, switchHost, badge, saveBtn);
	region.append(form);
	card.append(region);
	body.append(card);
	doc.append(body);

	const matchers = {
		'[data-ran-booster-settings-scope]': (n) =>
			n.hasAttribute('data-ran-booster-settings-scope'),
		'input[role="switch"]': (n) =>
			n.tagName === 'INPUT' && n.getAttribute('role') === 'switch',
		'[data-ran-booster-toggle-status]': (n) =>
			n.hasAttribute('data-ran-booster-toggle-status'),
		'[data-ran-booster-toggle-save]': (n) =>
			n.hasAttribute('data-ran-booster-toggle-save'),
		'[data-ran-booster-admin-mutation-error]': (n) =>
			n.hasAttribute('data-ran-booster-admin-mutation-error'),
		'[data-ran-booster-ui-notice-primary]': (n) =>
			n.hasAttribute('data-ran-booster-ui-notice-primary'),
		'[data-ran-booster-ui-notice-detail]': (n) =>
			n.hasAttribute('data-ran-booster-ui-notice-detail'),
		'[data-ran-booster-ui-notice-request-field]': (n) =>
			n.hasAttribute('data-ran-booster-ui-notice-request-field'),
		'[data-ran-booster-ui-disclosure="settings-card"]': (n) =>
			n.getAttribute('data-ran-booster-ui-disclosure') ===
			'settings-card',
		'[data-ran-booster-ui-disclosure="settings-configuration"]': (n) =>
			n.getAttribute('data-ran-booster-ui-disclosure') ===
			'settings-configuration',
		'[data-ran-booster-ui-switch="general-preference"]': (n) =>
			n.getAttribute('data-ran-booster-ui-switch') ===
			'general-preference',
		':scope > [data-ran-booster-ui-switch-mount] button[role="switch"]': (
			n
		) => n === switchButton,
		'template[data-ran-booster-general-navigation]': () => false,
		'[data-ran-booster-storage-reset-form] [data-ran-booster-reset-confirmation][aria-invalid="true"]':
			() => false,
		'[data-ran-booster-settings-scope="numeric"] input[type="number"][aria-invalid="true"][autofocus]:not(:disabled)':
			() => false,
		'[data-ran-booster-field-error-summary] a[href^="#"]': () => false,
	};
	for (const node of [
		doc,
		body,
		card,
		region,
		form,
		errorNotice,
		switchHost,
		switchMount,
		toggle,
		switchButton,
		badge,
		saveBtn,
	]) {
		node._matchers = matchers;
	}

	const winListeners = new Map();
	const win = {
		addEventListener(type, fn) {
			const list = winListeners.get(type) || [];
			list.push(fn);
			winListeners.set(type, list);
		},
		fire(type, event = makeEvent()) {
			for (const fn of winListeners.get(type) || []) {
				fn(event);
			}
			return event;
		},
		htmx: htmxPresent ? { process() {} } : undefined,
		ranBoosterBadge: {
			update(el, label, intent) {
				badgeUpdates.push({ label, intent });
				el.textContent = label;
			},
		},
		ranBoosterNotice: {
			setIntent(el, intent) {
				noticeCalls.push({ fn: 'setIntent', intent });
				el.setAttribute('data-ran-booster-ui-notice-intent', intent);
			},
			setFieldError(el, message) {
				noticeCalls.push({ fn: 'setFieldError', id: el.id, message });
				el.setAttribute('aria-invalid', 'true');
			},
			clearFieldError(el) {
				noticeCalls.push({ fn: 'clearFieldError', id: el.id });
				el.removeAttribute('aria-invalid');
			},
			clearFieldErrorSummary() {
				noticeCalls.push({ fn: 'clearFieldErrorSummary' });
			},
			renderFieldErrorSummary(container, errors) {
				noticeCalls.push({
					fn: 'renderFieldErrorSummary',
					count: errors.length,
				});
			},
			pruneFieldErrorSummary() {
				noticeCalls.push({ fn: 'pruneFieldErrorSummary' });
				return 0;
			},
		},
		ranBoosterDisclosure: {
			isOpen: () => false,
			setOpen(host, open) {
				disclosureOpens.push({ host, open });
				return true;
			},
		},
		ranBoosterAnnounce(message, politeness = 'polite') {
			spoken.push({ message, politeness });
		},
		ranBoosterFeedback: {
			consume() {
				feedbackConsumes.push(true);
			},
		},
		location: { hash: '' },
	};

	runAsset(settingsJs, {
		doc,
		win,
		globals: {
			FormData: class {
				*[Symbol.iterator]() {}
			},
			CustomEvent: TestCustomEvent,
			queueMicrotask,
		},
	});

	return {
		doc,
		win,
		body,
		region,
		form,
		toggle,
		switchButton,
		badge,
		saveBtn,
		errorNotice,
		errorPrimary,
		spoken,
		badgeUpdates,
		noticeCalls,
		disclosureOpens,
		feedbackConsumes,
		switchUpdates,
		get submitCount() {
			return submitCount;
		},
	};
}

test('views/settings-general.php wires hx-sync="closest form:queue last" for toggles and this:drop for numeric', () => {
	assert.match(
		settingsViewPhp,
		/hx-sync="<\?php echo esc_attr\(\s*\$is_numeric \? 'this:drop' : 'closest form:queue last'\s*\); \?>"/
	);
	assert.doesNotMatch(
		settingsJs,
		/DOMParser|data-ran-booster-general-unconfirmed|Waiting to save/,
		'Retired C3 concurrent-queue / DOMParser-veto machinery must not return.'
	);
});

test('instant toggle flips optimistically on change and reverts cleanly with error notice on responseError/sendError/timeout', () => {
	const ctx = createSettingsDom({ htmxPresent: true, confirmed: true });
	assert.equal(
		ctx.body.classList.contains('ran-booster-settings-ready'),
		true
	);
	assert.equal(ctx.saveBtn.hidden, true);
	assert.deepEqual(ctx.badgeUpdates.at(-1), {
		label: 'Active',
		intent: 'stable',
	});

	// 0ms optimistic flip on change: badge updates immediately and HTMX submits.
	ctx.doc.activeElement = ctx.switchButton;
	ctx.toggle.checked = false;
	ctx.doc.fire('change', makeEvent({ target: ctx.toggle }));
	assert.equal(ctx.submitCount, 1);
	assert.deepEqual(ctx.badgeUpdates.at(-1), {
		label: 'Inactive',
		intent: 'draft',
	});

	// htmx:beforeRequest announces "Saving…" once.
	const xhr = { status: 422 };
	ctx.doc.fire(
		'htmx:beforeRequest',
		makeEvent({ detail: { elt: ctx.form, xhr } })
	);
	assert.deepEqual(ctx.spoken.at(-1), {
		message: 'Saving…',
		politeness: 'polite',
	});

	// HTTP 422 responseError flips switch + badge back to confirmed state, shows error, preserves switch focus.
	ctx.doc.fire(
		'htmx:responseError',
		makeEvent({ detail: { elt: ctx.form, xhr } })
	);
	assert.equal(ctx.toggle.checked, true);
	assert.deepEqual(ctx.badgeUpdates.at(-1), {
		label: 'Active',
		intent: 'stable',
	});
	assert.equal(ctx.switchUpdates.at(-1).checked, true);
	assert.equal(ctx.errorNotice.hidden, false);
	assert.match(ctx.errorPrimary.textContent, /request was rejected/i);
	assert.equal(ctx.errorNotice.focusCount, 0);
	assert.deepEqual(ctx.spoken.at(-1), {
		message: 'The request was rejected. Review the page and try again.',
		politeness: 'assertive',
	});
	assert.equal(ctx.feedbackConsumes.length, 1);

	// Network sendError / timeout reverts switch and moves focus to error when focus was on body.
	ctx.doc.activeElement = ctx.body;
	ctx.toggle.checked = false;
	ctx.doc.fire('change', makeEvent({ target: ctx.toggle }));
	ctx.doc.fire(
		'htmx:sendError',
		makeEvent({ detail: { elt: ctx.form, xhr: { status: 0 } } })
	);
	assert.equal(ctx.toggle.checked, true);
	assert.match(ctx.errorPrimary.textContent, /didn't get a reply/i);
	assert.equal(ctx.errorNotice.focusCount, 1);
	assert.equal(ctx.disclosureOpens.length >= 1, true);
});

test('no-HTMX fallback keeps Save setting button visible and does not auto-submit on change', () => {
	const ctx = createSettingsDom({ htmxPresent: false, confirmed: false });
	assert.equal(ctx.saveBtn.hidden, false);
	assert.deepEqual(ctx.badgeUpdates.at(-1), {
		label: 'Inactive',
		intent: 'draft',
	});

	ctx.toggle.checked = true;
	ctx.doc.fire('change', makeEvent({ target: ctx.toggle }));
	assert.equal(ctx.submitCount, 0);
	assert.equal(ctx.saveBtn.hidden, false);
});

test('storage reset confirmation form delegates field-error wiring to window.ranBoosterNotice', () => {
	const ctx = createSettingsDom({ htmxPresent: true, confirmed: true });
	const resetInput = new FakeElement(
		'input',
		{ ownerDocument: ctx.doc, id: 'reset-confirm', value: 'wrong' },
		{
			id: 'reset-confirm',
			'data-ran-booster-reset-confirmation': 'RESET STORAGE',
			'data-error-target': 'reset-confirm-error',
			'data-error-message': 'Type RESET STORAGE exactly.',
		}
	);
	const resetForm = new FakeElement(
		'form',
		{ ownerDocument: ctx.doc },
		{ 'data-ran-booster-storage-reset-form': '' }
	);
	resetForm.append(resetInput);
	resetForm._matchers = {
		'[data-ran-booster-reset-confirmation]': (n) => n === resetInput,
	};

	const badEvent = makeEvent({ target: resetForm });
	ctx.doc.fire('submit', badEvent);
	assert.equal(badEvent.defaultPrevented, true);
	assert.equal(resetInput.getAttribute('aria-invalid'), 'true');
	assert.equal(resetInput.focusCount, 1);
	assert.ok(
		ctx.noticeCalls.some(
			(call) => call.fn === 'setFieldError' && call.id === 'reset-confirm'
		)
	);

	// Editing clears field error via window.ranBoosterNotice.clearFieldError.
	ctx.doc.fire('input', makeEvent({ target: resetInput }));
	assert.equal(resetInput.hasAttribute('aria-invalid'), false);
	assert.ok(
		ctx.noticeCalls.some(
			(call) =>
				call.fn === 'clearFieldError' && call.id === 'reset-confirm'
		)
	);
});

test('rapid double-toggle reconciles after swap and failed server swap reverts to confirmed state', () => {
	const ctx = createSettingsDom({ htmxPresent: true, confirmed: true });

	// Flip 1 (OFF) -> submit 1, then Flip 2 (ON) while request 1 is in flight.
	ctx.toggle.checked = false;
	ctx.doc.fire('change', makeEvent({ target: ctx.toggle }));
	const xhr1 = { status: 200 };
	ctx.doc.fire(
		'htmx:beforeRequest',
		makeEvent({ detail: { elt: ctx.form, xhr: xhr1 } })
	);
	ctx.toggle.checked = true;
	ctx.doc.fire('change', makeEvent({ target: ctx.toggle }));
	assert.equal(ctx.submitCount, 2);

	// Server confirms Flip 1 (confirmed="0", saved marker) -> afterSwap reconciles desired=true and submits again.
	ctx.region.setAttribute('data-ran-booster-general-saved', '');
	ctx.form.dataset.ranBoosterConfirmed = '0';
	ctx.toggle.checked = false;
	ctx.doc.fire(
		'htmx:afterSwap',
		makeEvent({ target: ctx.region, detail: { xhr: xhr1 } })
	);
	assert.equal(ctx.toggle.checked, true);
	assert.equal(ctx.submitCount, 3);
	assert.deepEqual(ctx.badgeUpdates.at(-1), {
		label: 'Active',
		intent: 'stable',
	});

	// Server-side 200 failure swap (no saved marker) reverts checkbox/badge to confirmed="0".
	const xhr2 = { status: 200 };
	ctx.doc.fire(
		'htmx:beforeRequest',
		makeEvent({ detail: { elt: ctx.form, xhr: xhr2 } })
	);
	ctx.region.removeAttribute('data-ran-booster-general-saved');
	ctx.form.dataset.ranBoosterConfirmed = '0';
	ctx.toggle.checked = true;
	ctx.doc.fire(
		'htmx:afterSwap',
		makeEvent({ target: ctx.region, detail: { xhr: xhr2 } })
	);
	assert.equal(ctx.toggle.checked, false);
	assert.deepEqual(ctx.badgeUpdates.at(-1), {
		label: 'Inactive',
		intent: 'draft',
	});
});

test('window htmx:beforeSwap vetoes un-retargeted 4xx/5xx error fragments lacking the scope wrapper id', () => {
	const ctx = createSettingsDom({ htmxPresent: true, confirmed: true });
	ctx.toggle.checked = false;
	ctx.doc.fire('change', makeEvent({ target: ctx.toggle }));

	// Un-retargeted 422 fragment (missing id="ran-booster-general-deployment_failure_emails") must NOT outerHTML-swap.
	const unRetargetedDetail = {
		target: ctx.region,
		requestConfig: { elt: ctx.form },
		xhr: {
			status: 422,
			responseText:
				'<div id="ran-booster-general-deployment_failure_emails-error" data-ran-booster-admin-mutation-error>Rejected</div>',
			getResponseHeader: () => null,
		},
		shouldSwap: true,
		isError: false,
	};
	ctx.win.fire(
		'htmx:beforeSwap',
		makeEvent({ target: ctx.region, detail: unRetargetedDetail })
	);
	assert.equal(unRetargetedDetail.shouldSwap, false);
	assert.equal(unRetargetedDetail.isError, true);

	// Subsequent responseError reverts toggle and badge cleanly while keeping the scope form intact.
	ctx.doc.fire(
		'htmx:responseError',
		makeEvent({ detail: { elt: ctx.form, xhr: unRetargetedDetail.xhr } })
	);
	assert.equal(ctx.toggle.checked, true);
	assert.deepEqual(ctx.badgeUpdates.at(-1), {
		label: 'Active',
		intent: 'stable',
	});

	// A full scope-wrapper 422 response (containing id="ran-booster-general-...") or HX-Retarget stays swappable.
	const fullRegionDetail = {
		target: ctx.region,
		requestConfig: { elt: ctx.form },
		xhr: {
			status: 422,
			responseText:
				'<div id="ran-booster-general-deployment_failure_emails"><form></form></div>',
			getResponseHeader: () => null,
		},
		shouldSwap: true,
		isError: true,
	};
	ctx.win.fire(
		'htmx:beforeSwap',
		makeEvent({ target: ctx.region, detail: fullRegionDetail })
	);
	assert.equal(fullRegionDetail.shouldSwap, true);
});

test('non-swapping error suppresses synchronous queuedRequests drain before allowing subsequent submissions', async () => {
	const ctx = createSettingsDom({ htmxPresent: true, confirmed: true });
	ctx.toggle.checked = false;
	ctx.doc.fire('change', makeEvent({ target: ctx.toggle }));

	// Non-swapping sendError reverts toggle and arms microtask drain guard.
	ctx.doc.fire(
		'htmx:sendError',
		makeEvent({ detail: { elt: ctx.form, xhr: { status: 0 } } })
	);
	const spokenAfterError = ctx.spoken.length;

	// Synchronous queuedRequests drain triggers htmx:beforeRequest -> must be vetoed without announcing "Saving…".
	const drainedEvent = makeEvent({
		detail: { elt: ctx.form, xhr: { status: 0 } },
	});
	ctx.doc.fire('htmx:beforeRequest', drainedEvent);
	assert.equal(drainedEvent.defaultPrevented, true);
	assert.equal(ctx.spoken.length, spokenAfterError);

	// After microtask clears, a fresh user-initiated request proceeds normally.
	await new Promise((resolve) => queueMicrotask(resolve));
	const freshEvent = makeEvent({
		detail: { elt: ctx.form, xhr: { status: 0 } },
	});
	ctx.doc.fire('htmx:beforeRequest', freshEvent);
	assert.equal(freshEvent.defaultPrevented, false);
	assert.deepEqual(ctx.spoken.at(-1), {
		message: 'Saving…',
		politeness: 'polite',
	});
});
