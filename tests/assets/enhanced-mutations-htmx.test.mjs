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
		'.notice-error, .error, .notice-warning[data-feedback-key]': (n) =>
			n.classList.contains('notice-error'),
		'.notice-error, .error': (n) => n.classList.contains('notice-error'),
		'input[name="ran_booster[confirm_older]"]': (n) =>
			n.tagName === 'INPUT' &&
			n.getAttribute('name') === 'ran_booster[confirm_older]',
		'#ran-booster-connect-older-error': (n) =>
			n.id === 'ran-booster-connect-older-error',
	},
	{
		get: (t, s) =>
			t[s] ??
			(typeof s === 'string' && /^\[[a-z0-9-]+\]$/.test(s)
				? (n) => n.hasAttribute(s.slice(1, -1))
				: undefined),
	}
);

function boot(opts = {}) {
	const ids = new Map();
	const out = { intents: [], snackbars: [], spoken: [], processed: [] };
	const body = new FakeElement('body', { _matchers: MATCHERS });
	const doc = new FakeElement('#document', {
		body,
		activeElement: body,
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
	const btn = el('button', { type: 'submit' }, { type: 'submit' });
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
	if (opts.withErrorNotice !== false) {
		body.append(errBox);
	}
	body.append(dlgHost, form);
	doc.append(body);

	const setIntent = (n, i) => (
		out.intents.push(i),
		n.setAttribute('data-ran-booster-ui-notice-intent', i)
	);
	runAsset(source, {
		doc,
		win: {
			addEventListener() {},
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
			},
			ranBoosterAnnounce: (msg, pol) => out.spoken.push({ msg, pol }),
			ranBoosterFeedback: {
				show: (msg, o) => (
					out.snackbars.push({ msg, opts: o }),
					opts.showFeedback !== false
				),
			},
			ranBoosterOpenDialog: opts.openDialog ?? null,
		},
		globals: { CustomEvent: TestCustomEvent, queueMicrotask },
	});
	const fire = (type, detail, target = doc) =>
		doc.fire(type, makeEvent({ target, detail }));
	const afterSwap = (target, status, elt = form) =>
		fire('htmx:afterSwap', { elt, target, xhr: { status } });
	const stage = (withFooter) => {
		const frag = el('div', { 'data-ran-booster-dialog-title': 'Confirm' });
		const slots = [el('div', { 'data-ran-booster-dialog-body': '' })];
		if (withFooter) {
			slots.push(el('div', { 'data-ran-booster-dialog-footer': '' }));
		}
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
		afterSwap,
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

test('error handler maps 409 stale-revision, keeps active 409 info notice, and preserves #954 warning on timeout/dialog 500', () => {
	const c = boot();
	c.fire('htmx:responseError', { elt: c.form, xhr: { status: 409 } });
	assert.match(c.errP.textContent, /changed before this request/i);
	assert.equal(c.intents.at(-1), 'error');
	c.fire('htmx:timeout', { elt: c.form, xhr: { status: 0 } });
	assert.match(c.errP.textContent, /may have finished/i);
	assert.equal(c.intents.at(-1), 'warning');

	c.errBox.hidden = true;
	const wpBody = c.el('div', { id: 'wpbody-content' });
	const wrap = c.el('div', { class: 'wrap ran-booster-admin' });
	const editBox = c.el('div', { id: 'ran-booster-package-edit-region' });
	const notice = (cls, text, attrs = {}) =>
		c.el(
			'div',
			{ class: `notice ${cls}`, ...attrs },
			{ textContent: text }
		);
	const savedInfo = notice('notice-info', 'Saved before reinstall.', {
		'data-feedback-key': 'package_saved_before_reinstall',
	});
	const failErr = notice('notice-error', 'Reinstall failed.');
	editBox.append(savedInfo, failErr);
	wrap.append(editBox);
	wpBody.append(wrap);
	c.body.append(wpBody);
	c.afterSwap(wpBody, 400);
	assert.deepEqual([failErr.focusCount, savedInfo.focusCount], [1, 0]);

	const activeInfo = notice(
		'notice-info inline ran-wp-ui-notice is-info',
		'Active deployment running.',
		{
			'data-ran-booster-ui-notice': '',
			'data-ran-booster-ui-notice-intent': 'info',
		}
	);
	editBox.replaceChildren(activeInfo);
	c.afterSwap(wpBody, 409);
	assert.equal(activeInfo.focusCount, 1);
	assert.equal(c.errBox.hidden, true);
	assert.equal(c.spoken.at(-1)?.pol, 'polite');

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
	assert.equal(
		fb.getAttribute('data-ran-booster-ui-notice-intent'),
		'warning'
	);
	assert.equal(solo.spoken.at(-1)?.pol, 'polite');
});

test('dialog host reprocesses moved portal nodes, clears stale error on retry, and fails closed on null handle or 5xx', () => {
	const m = boot({
		openDialog: (_t, b, o) => (
			b.remove(),
			o.footer?.remove(),
			{ close() {} }
		),
	});
	m.errBox.hidden = false;
	const slots = m.stage(true);
	m.afterSwap(m.dlgHost, 200, m.el('button'));
	assert.deepEqual([m.processed, m.errBox.hidden], [slots, true]);

	const f = boot({ openDialog: () => null });
	f.stage(false);
	f.afterSwap(f.dlgHost, 500);
	assert.equal(f.dlgHost.children.length, 0);
	assert.equal(f.errBox.hidden, false);
	assert.equal(f.intents.at(-1), 'warning');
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

test('connect-older 409 focuses confirm_older without false fallback, dialog errors tear down only page-level dialogs, and lock panels clear on dialog swaps', () => {
	const events = [];
	const td = boot({
		openDialog: (_t, b, o) => {
			b.remove();
			o.footer?.remove();
			return {
				close() {},
				teardown: () => {
					events.push('teardown');
					b.replaceChildren();
				},
			};
		},
	});
	const mkNotice = (id, pAttr = {}) => {
		const p = td.el('p', {
			'data-ran-booster-ui-notice-primary': '',
			...pAttr,
		});
		const box = td.el(
			'div',
			{
				id,
				'data-ran-booster-admin-mutation-error': '',
				'data-ran-booster-ui-notice': '',
			},
			{ hidden: true }
		);
		box.append(p);
		return [box, p];
	};
	const mkCtrl = (tag, id, errSel, props = {}) =>
		td.el(
			tag,
			{
				id,
				'data-ran-booster-enhanced-mutation': '',
				'data-ran-booster-error-target': errSel,
			},
			{ dataset: { ranBoosterErrorTarget: errSel }, ...props }
		);

	// 1. S1: 409 with [data-ran-booster-connect-older] suppresses false fallback and focuses confirm_older.
	td.errBox.hidden = false;
	const wpBody = td.el('div', { id: 'wpbody-content' });
	const olderWrap = td.el('div', { 'data-ran-booster-connect-older': '' });
	const olderBox = td.el('input', {
		type: 'checkbox',
		name: 'ran_booster[confirm_older]',
	});
	olderWrap.append(
		td.el(
			'p',
			{ id: 'ran-booster-connect-older-error' },
			{ textContent: 'This branch version is older than installed.' }
		),
		olderBox
	);
	wpBody.append(olderWrap);
	td.body.append(wpBody);
	td.afterSwap(wpBody, 409);
	assert.deepEqual(
		[td.errBox.hidden, olderBox.focusCount, td.spoken.at(-1)?.pol],
		[true, 1, 'assertive']
	);
	assert.match(td.spoken.at(-1)?.msg, /older than installed/i);

	// 2. S2 + M1: failed branch-switch dialog fetch populates primary text and retry hides stale error.
	const [swErr, swErrP] = mkNotice('ran-booster-branch-switch-error', {
		'data-ran-booster-branch-switch-error-message': '',
	});
	const swTrigger = mkCtrl(
		'button',
		'sw-trig',
		'#ran-booster-branch-switch-error'
	);
	td.body.append(swErr, swTrigger);
	td.fire('htmx:responseError', {
		elt: swTrigger,
		target: td.dlgHost,
		xhr: { status: 503 },
	});
	assert.equal(swErr.hidden, false);
	assert.match(swErrP.textContent, /may have finished/i);
	td.stage(true);
	td.afterSwap(td.dlgHost, 200, swTrigger);
	assert.equal(swErr.hidden, true);
	td.dlgHost.replaceChildren();

	// 3. R1: 503 on a release dialog with an in-dialog error region keeps the dialog open, focuses, and announces.
	const [inErr, inErrP] = mkNotice('ran-booster-switch-dialog-error');
	const relForm = mkCtrl(
		'form',
		'ran-booster-switch-confirm-form',
		'#ran-booster-switch-dialog-error',
		{ elements: [] }
	);
	td.stage(false)[0].append(inErr, relForm);
	td.afterSwap(td.dlgHost, 200, td.btn);
	td.fire('htmx:responseError', {
		elt: relForm,
		target: inErr,
		xhr: { status: 503 },
	});
	assert.deepEqual(
		[events, inErr.hidden, inErr.focusCount, td.spoken.at(-1)?.pol],
		[[], false, 1, 'polite']
	);
	assert.match(inErrP.textContent, /may have finished/i);
	td.dlgHost.replaceChildren();

	// 4. M2 + M3: 503 on page-level dialog confirm tears down before focusError(), and dialog swaps clear stale lock panels.
	const origFocus = td.errBox.focus.bind(td.errBox);
	td.errBox.focus = (o) => (events.push('focus'), origFocus(o));
	const dlgForm = mkCtrl(
		'form',
		'ran-booster-branch-switch-confirm-form',
		`#${ERR_ID}`,
		{ elements: [] }
	);
	const lockPanel = td.el('div', { id: 'ran-booster-updater-lock-owner' });
	td.stage(false)[0].append(dlgForm);
	td.body.append(lockPanel);
	td.afterSwap(td.dlgHost, 200, td.btn);
	td.fire('htmx:beforeSwap', {
		elt: dlgForm,
		target: td.el('div', { id: 'ran-booster-branch-switch-dialog-error' }),
		xhr: {
			status: 400,
			responseText:
				'<div id="ran-booster-branch-switch-dialog-error"></div>',
			getResponseHeader: (h) =>
				h === 'HX-Retarget'
					? '#ran-booster-branch-switch-dialog-error'
					: '',
		},
		shouldSwap: true,
	});
	assert.equal(lockPanel.parentElement, null);
	td.fire('htmx:responseError', {
		elt: dlgForm,
		target: td.body,
		xhr: { status: 503 },
	});
	assert.deepEqual(
		[events, td.errBox.hidden],
		[['teardown', 'focus'], false]
	);
});
