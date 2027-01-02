// Unit & contract tests for the slimmed declarative HTMX 2.0 enhanced-mutations shell (#2888).
import assert from 'node:assert/strict';
import test from 'node:test';
import {
	FakeElement,
	TestCustomEvent,
	createWpStub,
	makeEvent,
	readAsset,
	runAsset,
} from './helpers.mjs';

const source = readAsset('ran-booster-enhanced-mutations.js');

function boot({ openDialog = null, showFeedback = true } = {}) {
	const ids = new Map();
	const intents = [];
	const snackbars = [];
	const matchers = {
		'[data-ran-booster-enhanced-mutation]': (n) =>
			n.hasAttribute('data-ran-booster-enhanced-mutation'),
		'[data-ran-booster-ui-notice-primary]': (n) =>
			n.hasAttribute('data-ran-booster-ui-notice-primary'),
		'[data-ran-booster-ui-notice-actions]': (n) =>
			n.hasAttribute('data-ran-booster-ui-notice-actions'),
		'[data-ran-booster-ui-notice-detail]': (n) =>
			n.hasAttribute('data-ran-booster-ui-notice-detail'),
		'[data-ran-booster-ui-notice-request-field]': (n) =>
			n.hasAttribute('data-ran-booster-ui-notice-request-field'),
		'[data-ran-booster-dialog-title]': (n) =>
			n.hasAttribute('data-ran-booster-dialog-title'),
		'[data-ran-booster-dialog-body]': (n) =>
			n.hasAttribute('data-ran-booster-dialog-body'),
		'[data-ran-booster-dialog-footer]': (n) =>
			n.hasAttribute('data-ran-booster-dialog-footer'),
		'[type="submit"]:not([disabled])': (n) =>
			n.getAttribute('type') === 'submit' && !n.disabled,
		'a, button': (n) => n.tagName === 'A' || n.tagName === 'BUTTON',
	};
	const el = (tag, props = {}, attrs = {}) => {
		const node = new FakeElement(
			tag,
			{ ...props, _matchers: matchers },
			attrs
		);
		if (attrs.id) {
			ids.set(attrs.id, node);
		}
		return node;
	};
	const body = el('body');
	const doc = el('#document', {
		body,
		activeElement: body,
		documentElement: { clientWidth: 1280, style: { overflowAnchor: '' } },
		getElementById: (id) => ids.get(id) || null,
		createElement: (tag) => el(tag),
	});
	const errorPrimary = el(
		'p',
		{ ownerDocument: doc },
		{ 'data-ran-booster-ui-notice-primary': '' }
	);
	const errorNotice = el(
		'div',
		{
			ownerDocument: doc,
			id: 'ran-booster-package-mutation-error',
			hidden: true,
		},
		{
			id: 'ran-booster-package-mutation-error',
			'data-ran-booster-ui-notice': '',
			'data-ran-booster-admin-mutation-error': '',
		}
	);
	errorNotice.append(errorPrimary);
	const dialogHost = el(
		'div',
		{ ownerDocument: doc, id: 'ran-booster-dialog-host', hidden: true },
		{ id: 'ran-booster-dialog-host', 'data-ran-booster-dialog-host': '' }
	);
	const submitBtn = el(
		'button',
		{
			ownerDocument: doc,
			type: 'submit',
			textContent: 'Save',
			childNodes: [el('span', { textContent: 'Save' })],
			style: { minInlineSize: '' },
			getBoundingClientRect: () => ({ width: 84 }),
		},
		{ type: 'submit', 'data-ran-booster-busy-label': 'Saving…' }
	);
	const form = el(
		'form',
		{
			ownerDocument: doc,
			id: 'ran-booster-test-form',
			dataset: {
				ranBoosterErrorTarget: '#ran-booster-package-mutation-error',
			},
		},
		{
			'data-ran-booster-enhanced-mutation': '',
			'data-ran-booster-package-mutation': '',
			'data-ran-booster-error-target':
				'#ran-booster-package-mutation-error',
		}
	);
	form.elements = [submitBtn];
	form.append(submitBtn);
	body.append(errorNotice, dialogHost, form);
	doc.append(body);

	const win = {
		innerHeight: 900,
		scrollY: 0,
		scrollTo() {},
		requestAnimationFrame: (fn) => fn(),
		addEventListener() {},
		CustomEvent: TestCustomEvent,
		wp: createWpStub({ doc }),
		ranBoosterNotice: {
			setIntent(node, intent) {
				intents.push({ id: node.id, intent });
				node.setAttribute('data-ran-booster-ui-notice-intent', intent);
			},
			clearFieldErrors() {},
			setFieldError() {},
		},
		ranBoosterAnnounce() {},
		ranBoosterFeedback: {
			show(message, opts) {
				snackbars.push({ message, opts });
				return showFeedback;
			},
			consume() {},
			cleanResultUrl() {},
		},
		ranBoosterOpenDialog: openDialog,
	};
	runAsset(source, {
		doc,
		win,
		globals: { CustomEvent: TestCustomEvent, queueMicrotask, URL },
	});
	return {
		doc,
		form,
		submitBtn,
		errorNotice,
		errorPrimary,
		dialogHost,
		intents,
		snackbars,
		el,
	};
}

test('retires legacy General Settings rollback machine and DOMParser edit-region splicing', () => {
	assert.doesNotMatch(
		source,
		/\bDOMParser\b|\bcaptureRequest\b|\barmedSuccess\b|data-ran-booster-general-unconfirmed/
	);
});

test('htmx:beforeSwap opts confirmed 4xx HTML fragments in, bypasses edit-region check on HX-Retarget, and blocks bare 5xx', () => {
	const ctx = boot();
	const editRegion = ctx.el(
		'div',
		{ id: 'ran-booster-package-edit-region' },
		{ id: 'ran-booster-package-edit-region' }
	);

	for (const status of [400, 403, 409, 422, 429]) {
		const detail = {
			elt: ctx.form,
			target: ctx.errorNotice,
			shouldSwap: false,
			isError: true,
			xhr: {
				status,
				responseText:
					'<div id="ran-booster-package-mutation-error" data-ran-booster-admin-mutation-error><p>Rejected.</p></div>',
				getResponseHeader: (h) =>
					h === 'HX-Retarget'
						? '#ran-booster-package-mutation-error'
						: null,
			},
		};
		ctx.doc.fire('htmx:beforeSwap', makeEvent({ detail }));
		assert.equal(detail.shouldSwap, true, `status ${status}`);
		assert.equal(detail.isError, false, `status ${status}`);
	}

	const dlgSwap = {
		elt: ctx.form,
		target: ctx.dialogHost,
		shouldSwap: true,
		isError: false,
		xhr: {
			status: 200,
			responseText:
				'<div data-ran-booster-dialog-title="Confirm"><div data-ran-booster-dialog-body>Body</div></div>',
			getResponseHeader: (h) =>
				h === 'HX-Retarget' ? '#ran-booster-dialog-host' : null,
		},
	};
	ctx.doc.fire('htmx:beforeSwap', makeEvent({ detail: dlgSwap }));
	assert.equal(dlgSwap.shouldSwap, true);
	assert.equal(dlgSwap.isError, false);

	const badEdit = {
		elt: ctx.form,
		target: editRegion,
		shouldSwap: true,
		isError: false,
		xhr: {
			status: 200,
			responseText: '<html><body>Missing region</body></html>',
			getResponseHeader: () => null,
		},
	};
	ctx.doc.fire('htmx:beforeSwap', makeEvent({ detail: badEdit }));
	assert.equal(badEdit.shouldSwap, false);
	assert.equal(badEdit.isError, true);

	const bare500 = {
		elt: ctx.form,
		target: editRegion,
		shouldSwap: false,
		isError: true,
		xhr: {
			status: 500,
			responseText: '<html><body>Critical error</body></html>',
			getResponseHeader: () => null,
		},
	};
	ctx.doc.fire('htmx:beforeSwap', makeEvent({ detail: bare500 }));
	assert.equal(bare500.shouldSwap, false);
	assert.equal(bare500.isError, true);
});

test('error handler preserves #954 unconfirmed warning on 5xx/timeout and maps 409 to stale-revision recovery', () => {
	const ctx = boot();
	ctx.doc.fire(
		'htmx:responseError',
		makeEvent({ detail: { elt: ctx.form, xhr: { status: 409 } } })
	);
	assert.equal(ctx.errorNotice.hidden, false);
	assert.match(ctx.errorPrimary.textContent, /changed before this request/i);
	assert.equal(ctx.intents.at(-1).intent, 'error');

	ctx.doc.fire(
		'htmx:timeout',
		makeEvent({ detail: { elt: ctx.form, xhr: { status: 0 } } })
	);
	assert.match(ctx.errorPrimary.textContent, /may have finished/i);
	assert.equal(ctx.intents.at(-1).intent, 'warning');
});

test('dialog host mounter fails closed when ranBoosterOpenDialog returns null, clearing signed staging DOM immediately', () => {
	const ctx = boot({ openDialog: () => null });
	const frag = ctx.el(
		'div',
		{ ownerDocument: ctx.doc },
		{ 'data-ran-booster-dialog-title': 'Switch branch?' }
	);
	const bodySlot = ctx.el(
		'div',
		{ ownerDocument: ctx.doc },
		{ 'data-ran-booster-dialog-body': '' }
	);
	bodySlot.append(
		ctx.el(
			'input',
			{ ownerDocument: ctx.doc },
			{ type: 'hidden', name: '_wpnonce', value: 'signed-nonce' }
		)
	);
	frag.append(bodySlot);
	ctx.dialogHost.append(frag);

	ctx.doc.fire(
		'htmx:afterSwap',
		makeEvent({
			detail: {
				elt: ctx.form,
				target: ctx.dialogHost,
				xhr: { status: 200 },
			},
		})
	);
	assert.equal(ctx.dialogHost.children.length, 0);
	assert.equal(ctx.errorNotice.hidden, false);
	assert.match(ctx.errorPrimary.textContent, /could not complete/i);
});

test('hx-disabled-elt delegates control disabling to HTMX while admin-mutation-success triggers Snackbar', () => {
	const ctx = boot();
	ctx.form.setAttribute('hx-disabled-elt', 'find button');
	const xhr = { status: 200 };
	ctx.doc.fire(
		'htmx:beforeRequest',
		makeEvent({ detail: { elt: ctx.form, xhr } })
	);
	assert.equal(ctx.form.getAttribute('aria-busy'), 'true');
	assert.equal(ctx.submitBtn.disabled, false);

	ctx.doc.fire(
		'htmx:afterRequest',
		makeEvent({ detail: { elt: ctx.form, xhr } })
	);
	assert.equal(ctx.form.hasAttribute('aria-busy'), false);

	ctx.doc.fire(
		'ran-booster:admin-mutation-success',
		makeEvent({ target: ctx.form, detail: { message: 'Row applied.' } })
	);
	assert.equal(ctx.snackbars.length, 1);
	assert.equal(ctx.snackbars[0].message, 'Row applied.');
});
