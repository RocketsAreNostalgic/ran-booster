// Behavioral tests for the slimmed declarative HTMX 2.0 enhanced-mutations shell (#2888).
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
const ERR_ID = 'ran-booster-package-mutation-error';
const MATCHERS = new Proxy(
	{
		'[type="submit"]:not([disabled])': (n) =>
			n.getAttribute('type') === 'submit' && !n.disabled,
	},
	{
		get: (t, s) =>
			t[s] ??
			(typeof s === 'string' && /^\[[a-z0-9-]+\]$/.test(s)
				? (n) => n.hasAttribute(s.slice(1, -1))
				: undefined),
	}
);

function boot({
	openDialog = null,
	showFeedback = true,
	withErrorNotice = true,
} = {}) {
	const ids = new Map();
	const out = { intents: [], snackbars: [], spoken: [], processed: [] };
	const body = new FakeElement('body', { _matchers: MATCHERS });
	const doc = new FakeElement('#document', {
		body,
		activeElement: body,
		documentElement: { clientWidth: 1280 },
		getElementById: (id) =>
			ids.get(id)?.parentElement ? ids.get(id) : null,
		createElement: (tag) => el(tag),
		_matchers: MATCHERS,
	});
	body.ownerDocument = doc;
	const el = (tag, attrs = {}, props = {}) => {
		const n = new FakeElement(
			tag,
			{ ownerDocument: doc, ...props, _matchers: MATCHERS },
			attrs
		);
		if (attrs.id) {
			n.id = attrs.id;
			ids.set(attrs.id, n);
		}
		return n;
	};
	const errP = el('p', { 'data-ran-booster-ui-notice-primary': '' });
	const errBox = el(
		'div',
		{
			id: ERR_ID,
			'data-ran-booster-ui-notice': '',
			'data-ran-booster-admin-mutation-error': '',
		},
		{ hidden: true }
	);
	errBox.append(errP);
	const dlgHost = el(
		'div',
		{ id: 'ran-booster-dialog-host', 'data-ran-booster-dialog-host': '' },
		{ hidden: true }
	);
	const btn = el(
		'button',
		{ type: 'submit', 'data-ran-booster-busy-label': 'Saving…' },
		{
			type: 'submit',
			childNodes: [el('span', {}, { textContent: 'Save' })],
			style: { minInlineSize: '' },
			getBoundingClientRect: () => ({ width: 84 }),
		}
	);
	const form = el(
		'form',
		{
			id: 'ran-booster-test-form',
			'data-ran-booster-enhanced-mutation': '',
			'data-ran-booster-package-mutation': '',
			'data-ran-booster-error-target': `#${ERR_ID}`,
		},
		{ dataset: { ranBoosterErrorTarget: `#${ERR_ID}` }, elements: [btn] }
	);
	form.append(btn);
	body.append(...(withErrorNotice ? [errBox] : []), dlgHost, form);
	doc.append(body);

	const setIntent = (n, i) => (
		out.intents.push(i),
		n.setAttribute('data-ran-booster-ui-notice-intent', i)
	);
	const noop = () => {};
	runAsset(source, {
		doc,
		win: {
			innerHeight: 900,
			scrollY: 0,
			scrollTo: noop,
			addEventListener: noop,
			CustomEvent: TestCustomEvent,
			htmx: { process: (n) => out.processed.push(n) },
			wp: createWpStub({ doc }),
			ranBoosterNotice: {
				create(i) {
					const host = el('div', {
						'data-ran-booster-ui-notice': '',
					});
					const content = el('div');
					host.append(content);
					setIntent(host, i);
					return { host, content };
				},
				setIntent,
				clearFieldErrors: noop,
				setFieldError: noop,
			},
			ranBoosterAnnounce: (msg, pol) => out.spoken.push({ msg, pol }),
			ranBoosterFeedback: {
				show: (msg, o) => (
					out.snackbars.push({ msg, opts: o }),
					showFeedback
				),
				consume: noop,
				cleanResultUrl: noop,
			},
			ranBoosterOpenDialog: openDialog,
		},
		globals: { CustomEvent: TestCustomEvent, queueMicrotask, URL },
	});
	const fire = (type, detail, target = doc) =>
		doc.fire(type, makeEvent({ target, detail }));
	const stage = (withFooter) => {
		const frag = el('div', { 'data-ran-booster-dialog-title': 'Confirm' });
		const slots = [
			el('div', { 'data-ran-booster-dialog-body': '' }),
			...(withFooter
				? [el('div', { 'data-ran-booster-dialog-footer': '' })]
				: []),
		];
		frag.append(...slots);
		dlgHost.append(frag);
		return slots;
	};
	return {
		...out,
		doc,
		body,
		form,
		btn,
		errBox,
		errP,
		dlgHost,
		el,
		fire,
		stage,
	};
}

test('htmx:beforeSwap opts confirmed 4xx fragments in, clears stale lock notice, vetoes bare 5xx, and tolerates no-xhr swaps', () => {
	const c = boot();
	assert.doesNotThrow(() => {
		c.fire('htmx:afterSwap', { target: c.body }, c.body);
		c.fire('htmx:afterSettle', { target: c.body }, c.body);
	});
	const editRegion = c.el('div', { id: 'ran-booster-package-edit-region' });
	c.body.append(c.el('div', { id: 'ran-booster-updater-lock-owner' }));
	const swap = (target, status, responseText, retarget = null) => {
		const d = {
			elt: c.form,
			target,
			shouldSwap: status < 400,
			isError: status >= 400,
			xhr: {
				status,
				responseText,
				getResponseHeader: (h) =>
					h === 'HX-Retarget' ? retarget : null,
			},
		};
		c.fire('htmx:beforeSwap', d);
		return [d.shouldSwap, d.isError];
	};
	const ok = `<div id="${ERR_ID}" data-ran-booster-admin-mutation-error><p>Rejected.</p></div>`;
	for (const s of [400, 403, 409, 422, 429]) {
		assert.deepEqual(swap(c.errBox, s, ok, `#${ERR_ID}`), [true, false]);
	}
	assert.equal(c.doc.getElementById('ran-booster-updater-lock-owner'), null);
	assert.deepEqual(
		swap(c.dlgHost, 500, '<html><body>Critical</body></html>'),
		[false, true]
	);
	assert.deepEqual(
		swap(editRegion, 200, '<html><body>Missing</body></html>'),
		[false, true]
	);
});

test('error handler maps 409 stale-revision and preserves #954 warning on timeout and standalone dialog 500', () => {
	const c = boot();
	c.fire('htmx:responseError', { elt: c.form, xhr: { status: 409 } });
	assert.match(c.errP.textContent, /changed before this request/i);
	assert.equal(c.intents.at(-1), 'error');

	c.fire('htmx:timeout', { elt: c.form, xhr: { status: 0 } });
	assert.match(c.errP.textContent, /may have finished/i);
	assert.equal(c.intents.at(-1), 'warning');

	const solo = boot({ withErrorNotice: false });
	const trigger = solo.el('button');
	solo.body.append(trigger);
	solo.fire('htmx:responseError', {
		elt: trigger,
		target: solo.dlgHost,
		xhr: { status: 500 },
	});
	const fb = solo.body.querySelector('[data-ran-booster-dialog-error]');
	assert.equal(fb?.hidden, false);
	assert.match(
		fb.querySelector('[data-ran-booster-ui-notice-primary]').textContent,
		/may have finished/i
	);
	assert.deepEqual(
		[
			fb.getAttribute('data-ran-booster-ui-notice-intent'),
			solo.spoken.at(-1)?.pol,
		],
		['warning', 'polite']
	);
});

test('dialog host reprocesses moved portal nodes on mount and fails closed on null handle or 5xx', () => {
	const m = boot({
		openDialog: (_t, b, o) => (
			b.remove(),
			o.footer?.remove(),
			{ close() {} }
		),
	});
	const slots = m.stage(true);
	m.fire('htmx:afterSwap', {
		elt: m.form,
		target: m.dlgHost,
		xhr: { status: 200 },
	});
	assert.deepEqual(m.processed, slots);

	const f = boot({ openDialog: () => null });
	f.stage(false);
	f.fire('htmx:afterSwap', {
		elt: f.form,
		target: f.dlgHost,
		xhr: { status: 500 },
	});
	assert.deepEqual(
		[f.dlgHost.children.length, f.errBox.hidden, f.intents.at(-1)],
		[0, false, 'warning']
	);
	assert.match(f.errP.textContent, /may have finished/i);
});

test('hx-disabled-elt delegates disabling; body success skips unrelated submitter; static fallback renders without Snackbar', () => {
	const c = boot();
	c.form.setAttribute('hx-disabled-elt', 'find button');
	const xhr = { status: 200 };
	c.fire('htmx:beforeRequest', { elt: c.form, xhr });
	assert.deepEqual(
		[c.form.getAttribute('aria-busy'), c.btn.disabled],
		['true', false]
	);
	c.fire('htmx:afterRequest', { elt: c.form, xhr });
	assert.equal(c.form.hasAttribute('aria-busy'), false);

	c.fire('ran-booster:admin-mutation-success', { message: 'Saved.' }, c.body);
	assert.equal(c.snackbars.at(-1).opts.returnControl, null);

	const noSnack = boot({ showFeedback: false });
	const anchor = noSnack.el('div', {
		'data-ran-booster-success-feedback': '',
	});
	noSnack.form.append(anchor);
	noSnack.fire(
		'ran-booster:admin-mutation-success',
		{ message: 'Capture started.' },
		noSnack.form
	);
	assert.deepEqual(
		[anchor.children[0]?.textContent, noSnack.spoken.at(-1)?.msg],
		['Capture started.', 'Capture started.']
	);
});
