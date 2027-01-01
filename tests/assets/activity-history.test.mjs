// Behavioral and security tests for assets/ran-booster.js declarative HTMX
// Activity "Load older" lifecycle (busy state, login/fragment veto, rate-limit
// upgrade, accessible announcements, focus retention, and error alerts).
import assert from 'node:assert/strict';
import test from 'node:test';
import { makeEl, makeEvent, readAsset, runAsset } from './helpers.mjs';

const source = readAsset('ran-booster.js');
const WRAP_ID = 'ran-booster-activity-load-older-wrap';
const ACTIVITY_URL =
	'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=activity';
const NEXT_HREF = `${ACTIVITY_URL}&before=v1|${'a'.repeat(64)}|2026-10-12+17:00:00|activity|25`;

function makeRow(id, focusTarget) {
	const row = makeEl(
		{
			querySelector: (sel) =>
				sel.includes('summary') ? focusTarget : null,
		},
		{ 'data-ran-booster-activity-row': String(id) }
	);
	return row;
}

function setup() {
	const announcements = [];
	const upgraded = [];
	const assigned = [];
	const body = makeEl();
	const firstSummary = makeEl();
	const row1 = makeRow(1, firstSummary);
	const rows = [row1];
	const list = makeEl({
		querySelectorAll: (sel) => (sel.includes('row') ? rows : []),
	});
	const loadOlder = makeEl({}, { href: NEXT_HREF });
	const wrap = makeEl({
		id: WRAP_ID,
		contains: (node) => node === loadOlder || node === wrap,
	});
	const progress = makeEl({
		hidden: true,
		textContent: 'Loading older activity…',
	});
	const error = makeEl({
		hidden: true,
		textContent: 'Older activity could not be loaded. Try again.',
		scrollIntoView(opts) {
			this.scrollOptions = opts;
		},
	});
	const announcement = makeEl({ textContent: '' });
	let exhausted = null;

	const root = makeEl({
		querySelector: (sel) =>
			({
				'[data-ran-booster-activity-list]': list,
				'[data-ran-booster-activity-progress]': progress,
				'[data-ran-booster-activity-error]': error,
				'[data-ran-booster-activity-announcement]': announcement,
				'[data-ran-booster-activity-exhausted]': exhausted,
				'[data-ran-booster-activity-load-older]': loadOlder,
			})[sel] ?? null,
	});

	const doc = makeEl({
		readyState: 'complete',
		body,
		activeElement: loadOlder,
		querySelector: (sel) =>
			sel === '[data-ran-booster-activity]' ? root : null,
		querySelectorAll: () => [],
		getElementById: () => null,
	});

	const win = {
		location: {
			href: ACTIVITY_URL,
			assign: (url) => assigned.push(url),
		},
		addEventListener() {},
		ranBoosterAnnounce(msg, politeness, host) {
			announcements.push({ msg, politeness, host });
		},
		ranBoosterRateLimit: {
			upgrade: (node) => upgraded.push(node),
		},
	};

	runAsset(source, { doc, win, globals: { URL } });

	const detail = (extra = {}) => ({
		target: wrap,
		elt: loadOlder,
		requestConfig: { elt: loadOlder },
		shouldSwap: true,
		xhr: { status: 200, responseURL: NEXT_HREF },
		...extra,
	});

	return {
		announcement,
		announcements,
		assigned,
		body,
		detail,
		doc,
		error,
		list,
		loadOlder,
		progress,
		root,
		row1,
		rows,
		upgraded,
		wrap,
		setExhausted: (node) => {
			exhausted = node;
		},
		appendRow(id, control) {
			const next = makeRow(id, control);
			const prev = rows[rows.length - 1];
			if (prev) {
				prev.nextElementSibling = next;
			}
			rows.push(next);
			return next;
		},
	};
}

test('declarative Activity Load older retires DOMParser and htmx.ajax loop', () => {
	assert.doesNotMatch(source, /\binitActivityHistoryAppend\b/);
	assert.doesNotMatch(source, /\bhtmx\.ajax\b/);
	assert.doesNotMatch(source, /\bDOMParser\b/);
});

test('beforeRequest, afterSwap, and afterSettle manage busy state, rate-limit upgrade, announcements, and focus recovery', () => {
	const fx = setup();
	fx.error.hidden = false;
	fx.announcement.textContent = 'Stale';

	fx.doc.fire('htmx:beforeRequest', makeEvent({ detail: fx.detail() }));
	assert.equal(fx.root.getAttribute('aria-busy'), 'true');
	assert.equal(fx.progress.hidden, false);
	assert.equal(fx.error.hidden, true);
	assert.equal(fx.announcement.textContent, '');
	assert.deepEqual(fx.announcements, [
		{
			msg: 'Loading older activity…',
			politeness: 'polite',
			host: fx.progress,
		},
	]);

	const summary26 = makeEl({
		focus(opts) {
			this.focusCount += 1;
			this.focusOptions = opts;
			fx.doc.activeElement = summary26;
		},
	});
	const row26 = fx.appendRow(26, summary26);

	fx.doc.fire(
		'htmx:afterSwap',
		makeEvent({ target: fx.wrap, detail: fx.detail() })
	);
	assert.equal(fx.root.getAttribute('aria-busy'), 'false');
	assert.equal(fx.progress.hidden, true);
	assert.deepEqual(fx.upgraded, [fx.list]);
	assert.equal(fx.announcement.textContent, 'Older activity loaded.');
	assert.equal(summary26.focusCount, 1);
	assert.equal(summary26.focusOptions.preventScroll, true);

	// Simulate disclosure microtask replacing <summary> so activeElement drops to body before settle.
	const disclosureBtn = makeEl({
		focus(opts) {
			this.focusCount += 1;
			this.focusOptions = opts;
			fx.doc.activeElement = disclosureBtn;
		},
	});
	row26.querySelector = (sel) =>
		sel.includes('[role="button"]') ? disclosureBtn : null;
	fx.doc.activeElement = fx.body;

	fx.doc.fire(
		'htmx:afterSettle',
		makeEvent({ target: fx.wrap, detail: fx.detail() })
	);
	assert.equal(disclosureBtn.focusCount, 1);
	assert.equal(fx.doc.activeElement, disclosureBtn);
});

test('modified clicks on View older activity bypass HTMX without preventing native link navigation', () => {
	const fx = setup();
	const linkTarget = {
		closest: (sel) =>
			sel === 'a[href][hx-get]' ||
			sel.includes('[data-ran-booster-activity-load-older]')
				? fx.loadOlder
				: null,
	};
	for (const mod of [
		{ metaKey: true, button: 0 },
		{ ctrlKey: true, button: 0 },
		{ shiftKey: true, button: 0 },
		{ altKey: true, button: 0 },
		{ button: 1 },
	]) {
		let stopped = false;
		const ev = makeEvent({
			target: linkTarget,
			stopPropagation: () => (stopped = true),
			...mod,
		});
		fx.doc.fire('click', ev);
		assert.equal(stopped, true, JSON.stringify(mod));
		assert.equal(ev.defaultPrevented, false, JSON.stringify(mod));
	}

	// Ordinary left-click and unrelated anchors pass through to HTMX.
	for (const [target, extra] of [
		[linkTarget, { button: 0 }],
		[{ closest: () => null }, { metaKey: true, button: 0 }],
	]) {
		let stopped = false;
		fx.doc.fire(
			'click',
			makeEvent({
				target,
				stopPropagation: () => (stopped = true),
				...extra,
			})
		);
		assert.equal(stopped, false);
	}
});

test('OOB runner afterSwap and afterSettle with primary detail.target do not preempt pagination lifecycle', () => {
	const fx = setup();
	fx.doc.fire('htmx:beforeRequest', makeEvent({ detail: fx.detail() }));
	const summary26 = makeEl({
		focus(opts) {
			this.focusCount += 1;
			this.focusOptions = opts;
			fx.doc.activeElement = summary26;
		},
	});
	fx.appendRow(26, summary26);

	const oobRunnerSlot = makeEl({ id: 'ran-booster-activity-runner-slot' });
	fx.doc.fire(
		'htmx:afterSwap',
		makeEvent({ target: oobRunnerSlot, detail: fx.detail() })
	);
	fx.doc.fire(
		'htmx:afterSettle',
		makeEvent({ target: oobRunnerSlot, detail: fx.detail() })
	);
	assert.equal(fx.root.getAttribute('aria-busy'), 'true');
	assert.equal(fx.announcement.textContent, '');
	assert.equal(summary26.focusCount, 0);

	fx.doc.fire(
		'htmx:afterSwap',
		makeEvent({ target: fx.wrap, detail: fx.detail() })
	);
	fx.doc.fire(
		'htmx:afterSettle',
		makeEvent({ target: fx.wrap, detail: fx.detail() })
	);
	assert.equal(fx.root.getAttribute('aria-busy'), 'false');
	assert.equal(fx.announcement.textContent, 'Older activity loaded.');
	assert.equal(summary26.focusCount, 1);
});

test('beforeSwap does not steal focus when the user moved focus outside the pagination wrapper while loading', () => {
	const fx = setup();
	fx.doc.fire('htmx:beforeRequest', makeEvent({ detail: fx.detail() }));

	const unrelatedSelect = makeEl();
	fx.doc.activeElement = unrelatedSelect;
	const summary26 = makeEl({
		focus() {
			this.focusCount += 1;
			fx.doc.activeElement = summary26;
		},
	});
	fx.appendRow(26, summary26);

	const swapDetail = fx.detail({
		serverResponse: `<div id="${WRAP_ID}"></div>`,
	});
	fx.doc.fire('htmx:beforeSwap', makeEvent({ detail: swapDetail }));
	assert.equal(swapDetail.shouldSwap, true);
	fx.doc.fire(
		'htmx:afterSwap',
		makeEvent({ target: fx.wrap, detail: swapDetail })
	);
	fx.doc.fire(
		'htmx:afterSettle',
		makeEvent({ target: fx.wrap, detail: swapDetail })
	);
	assert.equal(summary26.focusCount, 0);
	assert.equal(fx.doc.activeElement, unrelatedSelect);
	assert.equal(fx.announcement.textContent, 'Older activity loaded.');
});

test('htmx:sendAbort clears busy state and resets pending pagination state without showing error', () => {
	const fx = setup();
	fx.doc.fire('htmx:beforeRequest', makeEvent({ detail: fx.detail() }));
	assert.equal(fx.root.getAttribute('aria-busy'), 'true');
	assert.equal(fx.progress.hidden, false);

	fx.doc.fire('htmx:sendAbort', makeEvent({ detail: fx.detail() }));
	assert.equal(fx.root.getAttribute('aria-busy'), 'false');
	assert.equal(fx.progress.hidden, true);
	assert.equal(fx.error.hidden, true);
});

test('exhausted fragment announces end of history and focuses exhausted message', () => {
	const fx = setup();
	const exhaustedEl = makeEl({
		focus(opts) {
			this.focusCount += 1;
			this.focusOptions = opts;
			fx.doc.activeElement = exhaustedEl;
		},
	});

	fx.doc.fire('htmx:beforeRequest', makeEvent({ detail: fx.detail() }));
	fx.setExhausted(exhaustedEl);
	fx.doc.fire(
		'htmx:afterSwap',
		makeEvent({ target: fx.wrap, detail: fx.detail() })
	);

	assert.equal(
		fx.announcement.textContent,
		'No older activity is available.'
	);
	assert.equal(exhaustedEl.focusCount, 1);
	assert.equal(exhaustedEl.focusOptions.preventScroll, true);
});

test('beforeSwap vetoes lapsed-session login pages and unexpected non-fragment 200 HTML', () => {
	const loginFx = setup();
	loginFx.doc.fire(
		'htmx:beforeRequest',
		makeEvent({ detail: loginFx.detail() })
	);
	const loginDetail = loginFx.detail({
		serverResponse: '<form id="loginform"></form>',
		xhr: { status: 200, responseURL: 'https://attacker.example/login' },
	});
	const loginEv = makeEvent({ detail: loginDetail });
	loginFx.doc.fire('htmx:beforeSwap', loginEv);
	assert.equal(loginDetail.shouldSwap, false);
	assert.equal(loginEv.defaultPrevented, true);
	assert.deepEqual(loginFx.assigned, [NEXT_HREF]);
	assert.equal(loginFx.error.hidden, true);
	assert.equal(loginFx.root.getAttribute('aria-busy'), 'false');

	const proxyFx = setup();
	const proxyDetail = proxyFx.detail({
		serverResponse: '<html><body>Proxy error</body></html>',
	});
	const proxyEv = makeEvent({ detail: proxyDetail });
	proxyFx.doc.fire('htmx:beforeSwap', proxyEv);
	assert.equal(proxyDetail.shouldSwap, false);
	assert.equal(proxyEv.defaultPrevented, true);
	assert.equal(proxyFx.error.hidden, false);
	assert.equal(proxyFx.error.focusCount, 1);

	// Full HTML document carrying TARGET_ID (e.g., stripped HX-Request) must be vetoed.
	const fullDocFx = setup();
	const fullDocDetail = fullDocFx.detail({
		serverResponse: `<!DOCTYPE html><html><body><div id="${WRAP_ID}"></div></body></html>`,
	});
	const fullDocEv = makeEvent({ detail: fullDocDetail });
	fullDocFx.doc.fire('htmx:beforeSwap', fullDocEv);
	assert.equal(fullDocDetail.shouldSwap, false);
	assert.equal(fullDocEv.defaultPrevented, true);
	assert.equal(fullDocFx.error.hidden, false);
	assert.equal(fullDocFx.error.focusCount, 1);

	const validFx = setup();
	const validDetail = validFx.detail({
		serverResponse: `<div id="${WRAP_ID}"></div>`,
	});
	const validEv = makeEvent({ detail: validDetail });
	validFx.doc.fire('htmx:beforeSwap', validEv);
	assert.equal(validDetail.shouldSwap, true);
	assert.equal(validEv.defaultPrevented, false);
});

test('HTMX error events clear busy state, reveal error alert, announce assertively, and move focus', () => {
	for (const eventName of [
		'htmx:responseError',
		'htmx:sendError',
		'htmx:timeout',
	]) {
		const fx = setup();
		fx.doc.fire('htmx:beforeRequest', makeEvent({ detail: fx.detail() }));
		fx.doc.fire(eventName, makeEvent({ detail: fx.detail() }));
		assert.equal(fx.root.getAttribute('aria-busy'), 'false', eventName);
		assert.equal(fx.progress.hidden, true, eventName);
		assert.equal(fx.error.hidden, false, eventName);
		assert.equal(fx.error.focusCount, 1, eventName);
		assert.equal(fx.error.scrollOptions.block, 'nearest', eventName);
		assert.deepEqual(
			fx.announcements.at(-1),
			{
				msg: 'Older activity could not be loaded. Try again.',
				politeness: 'assertive',
				host: fx.error,
			},
			eventName
		);
	}
});
