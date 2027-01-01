// Behavioral and security tests for assets/ran-booster.js declarative HTMX
// sub-tab glue (initSectionTabSwaps), provider repository filter i18n, and
// Troubleshooting Diagnostics HTMX swap guards.
import assert from 'node:assert/strict';
import test from 'node:test';
import {
	loadFunction,
	makeEl,
	makeEvent,
	readAsset,
	runAsset,
	TestCustomEvent,
} from './helpers.mjs';

const source = readAsset('ran-booster.js');
const BASE_URL =
	'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh';
const DIAG_URL =
	'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=diagnostics';
const PROVIDER_REGION_ID = 'ran-booster-provider-tasks';
const PROVIDER_PANEL_ID = 'ran-booster-provider-task-panel';
const TROUBLESHOOTING_PANEL_ID = 'ran-booster-troubleshooting-panel-region';
const DIAG_REGION_ID = 'ran-booster-troubleshooting-diagnostics-region';

function bootTabs({
	regionId = PROVIDER_REGION_ID,
	url = `${BASE_URL}&panel=push-to-deploy`,
	extraWin = {},
	htmx = { config: {} },
} = {}) {
	const assigned = [];
	const announcements = [];
	const winListeners = new Map();
	let reloads = 0;
	const body = makeEl();
	const progress = makeEl({ hidden: true, textContent: 'Loading…' });
	const error = makeEl({
		hidden: true,
		textContent: 'Could not load view.',
		scrollIntoView(opts) {
			this.scrollOptions = opts;
		},
	});
	const repoTab = makeEl({
		dataset: { ranBoosterProviderTask: 'repositories' },
	});
	const pushTab = makeEl({
		dataset: { ranBoosterProviderTask: 'push-to-deploy' },
	});
	const activeTroubleshootingTab = makeEl();
	const nav = makeEl({
		contains: (node) =>
			node === repoTab ||
			node === pushTab ||
			node === activeTroubleshootingTab,
	});
	const panel = makeEl({
		id: PROVIDER_PANEL_ID,
		dataset: { ranBoosterProviderTask: 'repositories' },
	});
	const region = makeEl({
		id: regionId,
		querySelector(sel) {
			if (sel === '.ran-booster-provider-task-tabs') {
				return nav;
			}
			if (sel.includes('task-progress')) {
				return progress;
			}
			if (sel.includes('task-error')) {
				return error;
			}
			if (sel === `#${PROVIDER_PANEL_ID}`) {
				return panel;
			}
			if (
				sel ===
				'.ran-booster-troubleshooting__tabs [aria-current="page"]'
			) {
				return activeTroubleshootingTab;
			}
			return null;
		},
		querySelectorAll: (sel) =>
			sel === '.ran-booster-provider-task-tab' ? [repoTab, pushTab] : [],
	});
	const doc = makeEl({
		readyState: 'complete',
		body,
		activeElement: repoTab,
		getElementById: (id) => (id === regionId ? region : null),
		querySelector: () => null,
		querySelectorAll: () => [],
	});
	region.ownerDocument = doc;
	nav.ownerDocument = doc;
	const location = {
		href: url,
		assign: (next) => assigned.push(next),
		reload: () => (reloads += 1),
	};
	const win = {
		CustomEvent: TestCustomEvent,
		location,
		addEventListener: (name, fn) => winListeners.set(name, fn),
		ranBoosterAnnounce(msg, politeness, host) {
			announcements.push({ msg, politeness, host });
		},
		...extraWin,
	};
	runAsset(source, { doc, win, globals: { htmx, URL } });
	return {
		activeTroubleshootingTab,
		announcements,
		assigned,
		body,
		doc,
		error,
		htmx,
		location,
		nav,
		panel,
		progress,
		pushTab,
		region,
		repoTab,
		getReloads: () => reloads,
		firePopstate: (state) => winListeners.get('popstate')?.({ state }),
	};
}

test('retired initProviderTaskNavigation and DOMParser are absent from ran-booster.js', () => {
	assert.doesNotMatch(source, /\binitProviderTaskNavigation\b/);
	assert.doesNotMatch(source, /\bDOMParser\b/);
});

test('provider repository filter formats contextual plural translations in JavaScript', () => {
	const input = makeEl();
	const count = { textContent: '' };
	const rows = ['first', 'second'].map((name) => ({
		hidden: false,
		getAttribute: () => name,
	}));
	const root = {
		querySelector: (sel) => (sel.includes('filter') ? input : count),
		querySelectorAll: () => rows,
	};
	const calls = [];
	loadFunction(source, 'initProviderRepositoryFilter', {
		document: root,
		wp: {
			i18n: {
				_nx(single, plural, visible, context, domain) {
					calls.push([single, plural, visible, context, domain]);
					return visible === 1
						? '%d dépôt affiché'
						: '%d dépôts affichés';
				},
				sprintf: (tpl, visible) => tpl.replace('%d', String(visible)),
			},
		},
	})(root);

	input.fire('input');
	assert.equal(count.textContent, '2 dépôts affichés');
	assert.deepEqual(calls, [
		[
			'%d repository shown',
			'%d repositories shown',
			2,
			'Provider table repository count',
			'ran-booster',
		],
	]);
	assert.equal(input.dataset.ranBoosterRepositoryFilterBound, 'true');
});

test('section tab swaps enable refreshOnHistoryMiss, reload unmarked popstate, and bypass modified clicks', () => {
	const fx = bootTabs();
	assert.equal(fx.htmx.config.refreshOnHistoryMiss, true);

	fx.location.href = `${BASE_URL}&panel=repositories`;
	fx.firePopstate({ htmx: true });
	assert.equal(fx.getReloads(), 0);
	fx.firePopstate(null);
	assert.equal(fx.getReloads(), 1);

	const linkTarget = {
		closest: (sel) => (sel === 'a[href][hx-get]' ? fx.repoTab : null),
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
	let ordinaryStopped = false;
	fx.doc.fire(
		'click',
		makeEvent({
			target: linkTarget,
			button: 0,
			stopPropagation: () => (ordinaryStopped = true),
		})
	);
	assert.equal(ordinaryStopped, false);
});

test('provider sub-tab swap manages busy state, login/missing-target/superseded guards, aria-current, and ready event', () => {
	const fx = bootTabs();
	const xhr1 = { status: 200, responseURL: `${BASE_URL}&panel=repositories` };
	const xhr2 = { status: 200, responseURL: `${BASE_URL}&panel=repositories` };
	const link = makeEl({}, { href: `${BASE_URL}&panel=repositories` });

	// Start xhr1 then supersede with xhr2.
	fx.doc.fire(
		'htmx:beforeRequest',
		makeEvent({
			detail: {
				target: fx.panel,
				elt: link,
				requestConfig: { elt: link },
				xhr: xhr1,
			},
		})
	);
	assert.equal(fx.region.getAttribute('aria-busy'), 'true');
	assert.equal(fx.progress.hidden, false);

	fx.doc.fire(
		'htmx:beforeRequest',
		makeEvent({
			detail: {
				target: fx.panel,
				elt: link,
				requestConfig: { elt: link },
				xhr: xhr2,
			},
		})
	);
	const staleDetail = {
		target: fx.panel,
		elt: link,
		requestConfig: { elt: link },
		xhr: xhr1,
		shouldSwap: true,
		serverResponse: `<section id="${PROVIDER_PANEL_ID}"></section>`,
	};
	const staleEv = makeEvent({ detail: staleDetail });
	fx.doc.fire('htmx:beforeSwap', staleEv);
	assert.equal(staleDetail.shouldSwap, false);
	assert.equal(staleEv.defaultPrevented, true);

	// Full admin page carrying the hx-select target ID is allowed.
	const validDetail = {
		target: fx.panel,
		elt: link,
		requestConfig: { elt: link },
		xhr: xhr2,
		shouldSwap: true,
		serverResponse: `<!DOCTYPE html><html><body><section id="${PROVIDER_PANEL_ID}"></section></body></html>`,
	};
	const validEv = makeEvent({ detail: validDetail });
	fx.doc.fire('htmx:beforeSwap', validEv);
	assert.equal(validDetail.shouldSwap, true);

	fx.doc.fire('htmx:afterSwap', makeEvent({ detail: validDetail }));
	assert.equal(fx.region.hasAttribute('aria-busy'), false);
	assert.equal(fx.progress.hidden, true);
	assert.equal(fx.repoTab.getAttribute('aria-current'), 'page');
	assert.equal(fx.pushTab.getAttribute('aria-current'), null);
	assert.equal(fx.repoTab.focusCount, 1);
	assert.equal(fx.region.events[0].type, 'ran-booster:provider-tasks-ready');

	// Login redirect vetoes swap and assigns link href (never attacker URL).
	const loginXhr = {
		status: 200,
		responseURL: 'https://attacker.example/wp-login.php',
	};
	const loginDetail = {
		target: fx.panel,
		elt: link,
		requestConfig: { elt: link },
		xhr: loginXhr,
		shouldSwap: true,
		serverResponse: '<form id="loginform"></form>',
	};
	fx.doc.fire('htmx:beforeRequest', makeEvent({ detail: loginDetail }));
	fx.doc.fire('htmx:beforeSwap', makeEvent({ detail: loginDetail }));
	assert.equal(loginDetail.shouldSwap, false);
	assert.deepEqual(fx.assigned, [`${BASE_URL}&panel=repositories`]);
	assert.equal(fx.error.hidden, true);

	// Missing target ID vetoes swap and reveals error alert; sendAbort clears busy without error.
	const missingXhr = { status: 200, responseURL: BASE_URL };
	const missingDetail = {
		target: fx.panel,
		elt: link,
		requestConfig: { elt: link },
		xhr: missingXhr,
		shouldSwap: true,
		serverResponse: '<html><body><p>Proxy blocked</p></body></html>',
	};
	fx.doc.fire('htmx:beforeRequest', makeEvent({ detail: missingDetail }));
	fx.doc.fire('htmx:beforeSwap', makeEvent({ detail: missingDetail }));
	assert.equal(missingDetail.shouldSwap, false);
	assert.equal(fx.error.hidden, false);
	assert.equal(fx.error.focusCount, 1);

	const abortXhr = {};
	const abortDetail = { target: fx.panel, elt: link, xhr: abortXhr };
	fx.doc.fire('htmx:beforeRequest', makeEvent({ detail: abortDetail }));
	assert.equal(fx.error.hidden, true);
	assert.equal(fx.progress.hidden, false);
	fx.doc.fire('htmx:sendAbort', makeEvent({ detail: abortDetail }));
	assert.equal(fx.progress.hidden, true);
	assert.equal(fx.error.hidden, true);
});

test('troubleshooting panel-region swap transfers indicator, restores focus, and respects user focus movement', () => {
	const snapshots = [];
	const transfers = [];
	const fx = bootTabs({
		regionId: TROUBLESHOOTING_PANEL_ID,
		url: DIAG_URL,
		extraWin: {
			ranBoosterUI: {
				repositoryNavigation: {
					snapshot: (target) => {
						snapshots.push(target);
						return { left: 10, top: 20, width: 80 };
					},
					transfer: (region, snap) =>
						transfers.push({ region, snap }),
				},
			},
		},
	});
	const target = { id: TROUBLESHOOTING_PANEL_ID };
	const link = makeEl({}, { href: DIAG_URL });
	fx.doc.activeElement = fx.activeTroubleshootingTab;
	const xhr = { status: 200, responseURL: DIAG_URL };
	const detail = {
		target,
		elt: link,
		requestConfig: { elt: link },
		xhr,
		shouldSwap: true,
		serverResponse: `<div id="${TROUBLESHOOTING_PANEL_ID}"></div>`,
	};

	fx.doc.fire('htmx:beforeRequest', makeEvent({ detail }));
	fx.doc.fire('htmx:beforeSwap', makeEvent({ detail }));
	fx.doc.fire('htmx:afterSwap', makeEvent({ detail }));
	assert.equal(snapshots.length, 1);
	assert.equal(transfers.length, 1);
	assert.equal(fx.activeTroubleshootingTab.focusCount, 1);

	// Moving focus outside the tab strip before swap prevents focus theft.
	const xhr2 = { status: 200, responseURL: DIAG_URL };
	const detail2 = { ...detail, xhr: xhr2, shouldSwap: true };
	fx.doc.activeElement = fx.activeTroubleshootingTab;
	fx.doc.fire('htmx:beforeRequest', makeEvent({ detail: detail2 }));
	fx.doc.activeElement = makeEl();
	fx.doc.fire('htmx:beforeSwap', makeEvent({ detail: detail2 }));
	fx.doc.fire('htmx:afterSwap', makeEvent({ detail: detail2 }));
	assert.equal(fx.activeTroubleshootingTab.focusCount, 1);
});

test('diagnostics form beforeSwap vetoes login, full-HTML, and non-fragment 200 responses while allowing valid regions', () => {
	const assigned = [];
	const triggered = [];
	const doc = makeEl({
		readyState: 'complete',
		getElementById: () => null,
		querySelector: () => null,
		querySelectorAll: () => [],
	});
	const win = {
		location: {
			href: `${DIAG_URL}#ran-booster-troubleshooting-results`,
			assign: (url) => assigned.push(url),
		},
		addEventListener() {},
	};
	const htmx = {
		config: {},
		trigger: (elt, name, detail) => triggered.push({ elt, name, detail }),
	};
	runAsset(source, { doc, win, globals: { htmx, URL } });

	const diagForm = makeEl();
	const elt = {
		closest: (sel) =>
			sel === 'form[data-ran-booster-enhanced-mutation]'
				? diagForm
				: null,
	};
	const fireSwap = (serverResponse, responseURL = DIAG_URL, status = 200) => {
		const detail = {
			target: { id: DIAG_REGION_ID },
			elt,
			requestConfig: { elt },
			serverResponse,
			shouldSwap: true,
			xhr: { status, responseURL },
		};
		const event = makeEvent({ detail });
		doc.fire('htmx:beforeSwap', event);
		return { detail, event };
	};

	const login = fireSwap(
		'<form id="loginform"></form>',
		'https://attacker.example/landing'
	);
	assert.equal(login.detail.shouldSwap, false);
	assert.equal(login.event.defaultPrevented, true);
	assert.deepEqual(assigned, [DIAG_URL]);
	assert.deepEqual(triggered, []);

	const proxyErr = fireSwap('<p>Blocked by proxy</p>', DIAG_URL);
	assert.equal(proxyErr.detail.shouldSwap, false);
	assert.equal(proxyErr.event.defaultPrevented, true);
	assert.equal(triggered.length, 1);
	assert.equal(triggered[0].elt, diagForm);
	assert.equal(triggered[0].name, 'htmx:swapError');

	const fullDoc = fireSwap(
		`<!DOCTYPE html><html><body><section id="${DIAG_REGION_ID}"></section></body></html>`,
		DIAG_URL
	);
	assert.equal(fullDoc.detail.shouldSwap, false);
	assert.equal(fullDoc.event.defaultPrevented, true);
	assert.equal(triggered.length, 2);

	const valid = fireSwap(
		`<section id="${DIAG_REGION_ID}"></section>`,
		DIAG_URL
	);
	assert.equal(valid.detail.shouldSwap, true);
	assert.equal(valid.event.defaultPrevented, false);
});
