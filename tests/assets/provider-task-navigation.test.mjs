// Behavioral and security tests for assets/ran-booster-section-tabs.js declarative HTMX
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

const source = readAsset('ran-booster-section-tabs.js');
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
	extraGlobals = {},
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
		querySelector: (sel) =>
			({
				'.ran-booster-provider-task-tabs': nav,
				'[data-ran-booster-provider-task-progress]': progress,
				'[data-ran-booster-provider-task-error]': error,
				[`#${PROVIDER_PANEL_ID}`]: panel,
				'.ran-booster-troubleshooting__tabs [aria-current="page"]':
					activeTroubleshootingTab,
			})[sel] ?? null,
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
	runAsset(source, { doc, win, globals: { htmx, URL, ...extraGlobals } });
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
		fire: (type, ev) => doc.fire(type, makeEvent(ev)),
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
	for (const [expectStopped, mod] of [
		[true, { metaKey: true, button: 0 }],
		[true, { ctrlKey: true, button: 0 }],
		[true, { shiftKey: true, button: 0 }],
		[true, { altKey: true, button: 0 }],
		[true, { button: 1 }],
		[false, { button: 0 }],
	]) {
		let stopped = false;
		const ev = makeEvent({
			target: linkTarget,
			stopPropagation: () => (stopped = true),
			...mod,
		});
		fx.doc.fire('click', ev);
		assert.equal(stopped, expectStopped, JSON.stringify(mod));
		assert.equal(ev.defaultPrevented, false, JSON.stringify(mod));
	}
});

test('provider sub-tab swap manages busy state, login/missing-target/superseded guards, aria-current, and ready event', () => {
	const fx = bootTabs();
	const repoUrl = `${BASE_URL}&panel=repositories`;
	const link = makeEl({}, { href: repoUrl });
	const detail = (xhr, extra = {}) => ({
		target: fx.panel,
		elt: link,
		requestConfig: { elt: link },
		xhr,
		shouldSwap: true,
		...extra,
	});
	const xhr1 = { status: 200, responseURL: repoUrl };
	const xhr2 = { status: 200, responseURL: repoUrl };

	// Start xhr1 then supersede with xhr2.
	fx.fire('htmx:beforeRequest', { detail: detail(xhr1) });
	assert.equal(fx.region.getAttribute('aria-busy'), 'true');
	assert.equal(fx.progress.hidden, false);

	fx.fire('htmx:beforeRequest', { detail: detail(xhr2) });
	const staleDetail = detail(xhr1, {
		serverResponse: `<section id="${PROVIDER_PANEL_ID}"></section>`,
	});
	const staleEv = makeEvent({ detail: staleDetail });
	fx.doc.fire('htmx:beforeSwap', staleEv);
	assert.equal(staleDetail.shouldSwap, false);
	assert.equal(staleEv.defaultPrevented, true);

	// Full admin page carrying the hx-select target ID is allowed.
	const validDetail = detail(xhr2, {
		serverResponse: `<!DOCTYPE html><html><body><section id="${PROVIDER_PANEL_ID}"></section></body></html>`,
	});
	fx.fire('htmx:beforeSwap', { detail: validDetail });
	assert.equal(validDetail.shouldSwap, true);

	fx.fire('htmx:afterSwap', { detail: validDetail });
	assert.equal(fx.region.hasAttribute('aria-busy'), false);
	assert.equal(fx.progress.hidden, true);
	assert.equal(fx.repoTab.getAttribute('aria-current'), 'page');
	assert.equal(fx.pushTab.getAttribute('aria-current'), null);
	assert.equal(fx.repoTab.focusCount, 1);
	assert.equal(fx.region.events[0].type, 'ran-booster:provider-tasks-ready');

	// Login redirect vetoes swap and assigns link href (never attacker URL).
	const loginDetail = detail(
		{ status: 200, responseURL: 'https://attacker.example/wp-login.php' },
		{ serverResponse: '<form id="loginform"></form>' }
	);
	fx.fire('htmx:beforeRequest', { detail: loginDetail });
	fx.fire('htmx:beforeSwap', { detail: loginDetail });
	assert.equal(loginDetail.shouldSwap, false);
	assert.deepEqual(fx.assigned, [repoUrl]);
	assert.equal(fx.error.hidden, true);

	// Missing target ID vetoes swap and reveals error alert; sendAbort clears busy without error.
	const missingDetail = detail(
		{ status: 200, responseURL: BASE_URL },
		{ serverResponse: '<html><body><p>Proxy blocked</p></body></html>' }
	);
	fx.fire('htmx:beforeRequest', { detail: missingDetail });
	fx.fire('htmx:beforeSwap', { detail: missingDetail });
	assert.equal(missingDetail.shouldSwap, false);
	assert.equal(fx.error.hidden, false);
	assert.equal(fx.error.focusCount, 1);

	const abortDetail = detail({});
	fx.fire('htmx:beforeRequest', { detail: abortDetail });
	assert.equal(fx.error.hidden, true);
	assert.equal(fx.progress.hidden, false);
	fx.fire('htmx:sendAbort', { detail: abortDetail });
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
	const link = makeEl({}, { href: DIAG_URL });
	fx.doc.activeElement = fx.activeTroubleshootingTab;
	const detail = {
		target: { id: TROUBLESHOOTING_PANEL_ID },
		elt: link,
		requestConfig: { elt: link },
		xhr: { status: 200, responseURL: DIAG_URL },
		shouldSwap: true,
		serverResponse: `<div id="${TROUBLESHOOTING_PANEL_ID}"></div>`,
	};
	for (const ev of [
		'htmx:beforeRequest',
		'htmx:beforeSwap',
		'htmx:afterSwap',
	]) {
		fx.fire(ev, { detail });
	}
	assert.equal(snapshots.length, 1);
	assert.equal(transfers.length, 1);
	assert.equal(fx.activeTroubleshootingTab.focusCount, 1);

	// Moving focus outside the tab strip before swap prevents focus theft.
	const detail2 = {
		...detail,
		xhr: { status: 200, responseURL: DIAG_URL },
		shouldSwap: true,
	};
	fx.doc.activeElement = fx.activeTroubleshootingTab;
	fx.fire('htmx:beforeRequest', { detail: detail2 });
	fx.doc.activeElement = makeEl();
	fx.fire('htmx:beforeSwap', { detail: detail2 });
	fx.fire('htmx:afterSwap', { detail: detail2 });
	assert.equal(fx.activeTroubleshootingTab.focusCount, 1);
});

test('diagnostics form beforeSwap vetoes login, full-HTML, and non-fragment 200 responses while allowing valid regions', () => {
	const triggered = [];
	const fx = bootTabs({
		regionId: null,
		url: `${DIAG_URL}#ran-booster-troubleshooting-results`,
		htmx: {
			config: {},
			trigger: (elt, name, detail) =>
				triggered.push({ elt, name, detail }),
		},
	});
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
		fx.doc.fire('htmx:beforeSwap', event);
		return { detail, event };
	};

	const login = fireSwap(
		'<form id="loginform"></form>',
		'https://attacker.example/landing'
	);
	assert.equal(login.detail.shouldSwap, false);
	assert.equal(login.event.defaultPrevented, true);
	assert.deepEqual(fx.assigned, [DIAG_URL]);
	assert.deepEqual(triggered, []);

	for (const html of [
		'<p>Blocked by proxy</p>',
		`<!DOCTYPE html><html><body><section id="${DIAG_REGION_ID}"></section></body></html>`,
	]) {
		const res = fireSwap(html, DIAG_URL);
		assert.equal(res.detail.shouldSwap, false);
		assert.equal(res.event.defaultPrevented, true);
	}
	assert.equal(triggered.length, 2);
	assert.equal(triggered[0].elt, diagForm);
	assert.equal(triggered[0].name, 'htmx:swapError');

	const valid = fireSwap(
		`<section id="${DIAG_REGION_ID}"></section>`,
		DIAG_URL
	);
	assert.equal(valid.detail.shouldSwap, true);
	assert.equal(valid.event.defaultPrevented, false);
});

test('provider task progress spinner delays reveal by 200ms with reduced-motion parity', () => {
	const css = readAsset('ran-booster/30-provider-cards.css');
	assert.match(
		css,
		/@keyframes\s+ran-booster-task-progress-reveal\s*\{\s*from\s*\{\s*opacity:\s*0;\s*\}\s*\}/
	);
	assert.match(
		css,
		/\.ran-booster-admin\s+\.ran-booster-provider-task-progress:not\(\[hidden\]\)\s*\{\s*animation:\s*ran-booster-task-progress-reveal\s+120ms\s+ease-out\s+200ms\s+both;\s*\}/
	);
	assert.match(
		css,
		/@media\s*\(prefers-reduced-motion:\s*reduce\)\s*\{[\s\S]*?\.ran-booster-provider-task-progress:not\(\[hidden\]\)\s*\{\s*animation-duration:\s*0\.01ms;\s*\}/
	);
});

function bootPrefetch({
	regionId = PROVIDER_REGION_ID,
	panelId = PROVIDER_PANEL_ID,
	url = `${BASE_URL}&panel=push-to-deploy`,
	onTrigger,
} = {}) {
	const fetches = [];
	const swaps = [];
	const pushed = [];
	const timers = new Map();
	let nextTimer = 1;
	let aborts = 0;
	let now = 1_000_000;
	const htmx = {
		config: {},
		trigger: (elt, name) => onTrigger?.(elt, name, fx),
		swap(target, html, spec, opts) {
			swaps.push({ target, html, spec, opts });
			fx.fire('htmx:afterSwap', { detail: opts.eventInfo });
		},
	};
	const fx = bootTabs({
		regionId,
		url,
		htmx,
		extraGlobals: { Date: { now: () => now } },
		extraWin: {
			AbortController: class {
				signal = {};
				abort = () => (aborts += 1);
			},
			history: { pushState: (s, t, u) => pushed.push({ s, u }) },
			setTimeout: (fn, ms) => {
				const id = nextTimer++;
				timers.set(id, { fn, ms });
				return id;
			},
			clearTimeout: (id) => timers.delete(id),
			fetch: (u, opts) => {
				const entry = { url: u, opts };
				fetches.push(entry);
				return new Promise((r) => (entry.resolve = r));
			},
		},
	});
	const mkTab = (href) => {
		const el = makeEl(
			{},
			{ href, 'hx-get': href, 'aria-controls': panelId }
		);
		el.closest = (sel) => (sel.includes('a[href][hx-get]') ? el : null);
		return el;
	};
	const resolveHtml = (entry, html = `<div id="${panelId}"></div>`) =>
		entry.resolve({ ok: true, url: entry.url, text: async () => html });
	return {
		...fx,
		fetches,
		swaps,
		pushed,
		timers,
		mkTab,
		resolveHtml,
		getAborts: () => aborts,
		advance: (ms) => (now += ms),
	};
}

test('sub-tab prefetch debounces hover/focus, caches with TTL/LRU/invalidation, handles in-flight hits and invalid fallback', async () => {
	const fx = bootPrefetch();
	const mkProv = (slug, origin = 'https://example.test') =>
		fx.mkTab(
			`${origin}/wp-admin/admin.php?page=ran-booster&tab=gh&panel=${slug}`
		);
	const tab = mkProv('repositories');
	const cross = mkProv('evil', 'https://evil.example');
	fx.doc.getElementById = (id) =>
		({ [PROVIDER_REGION_ID]: fx.region, [PROVIDER_PANEL_ID]: fx.panel })[
			id
		] ?? null;

	// Touch pointerenter and cross-origin links are ignored; hover-out < 65ms cancels.
	fx.fire('pointerenter', { target: tab, pointerType: 'touch' });
	fx.fire('pointerenter', { target: cross, pointerType: 'mouse' });
	assert.equal(fx.timers.size, 0);
	fx.fire('pointerenter', { target: tab, pointerType: 'mouse' });
	assert.equal(fx.timers.size, 1);
	assert.equal([...fx.timers.values()][0].ms, 65);
	fx.fire('pointerleave', { target: tab });
	assert.equal(fx.timers.size, 0);

	// Focusin schedules 65ms fetch; resolved cache swaps synchronously without spinner.
	fx.fire('focusin', { target: tab });
	[...fx.timers.values()][0].fn();
	fx.timers.clear();
	assert.equal(fx.fetches.length, 1);
	assert.equal(fx.fetches[0].opts.credentials, 'same-origin');
	assert.equal(fx.fetches[0].opts.headers['HX-Request'], 'true');
	fx.resolveHtml(fx.fetches[0]);
	await new Promise((r) => setImmediate(r));

	// Modified click bypasses prefetch; unmodified click hits cache with zero duplicate fetch.
	let stopped = false;
	const modEv = makeEvent({
		target: tab,
		metaKey: true,
		button: 0,
		stopPropagation: () => (stopped = true),
	});
	fx.doc.fire('click', modEv);
	assert.equal(stopped, true);
	assert.equal(modEv.defaultPrevented, false);
	assert.equal(fx.swaps.length, 0);

	const hitEv = makeEvent({ target: tab, button: 0 });
	fx.doc.fire('click', hitEv);
	assert.equal(hitEv.defaultPrevented, true);
	assert.equal(fx.progress.hidden, true);
	assert.equal(fx.swaps.length, 1);
	assert.equal(fx.pushed[0].s.ranBoosterPrefetch, true);
	assert.equal(fx.pushed[0].u, tab.getAttribute('href'));
	assert.equal(fx.fetches.length, 1);

	// In-flight pointerdown + click awaits promise and swaps once resolved; login response falls back to assign().
	fx.advance(16_000);
	fx.fire('pointerdown', { target: tab, button: 0 });
	assert.equal(fx.fetches.length, 2);
	const inflightEv = makeEvent({ target: tab, button: 0 });
	fx.doc.fire('click', inflightEv);
	assert.equal(inflightEv.defaultPrevented, true);
	assert.equal(fx.progress.hidden, false);
	fx.resolveHtml(fx.fetches[1], '<form id="loginform"></form>');
	await new Promise((r) => setImmediate(r));
	assert.deepEqual(fx.assigned, [tab.getAttribute('href')]);

	// >8 distinct prefetches evict oldest entry; non-GET htmx:afterRequest aborts & prevents stale caching.
	for (let i = 1; i <= 9; i++) {
		fx.fire('pointerdown', { target: mkProv(`p${i}`), button: 0 });
	}
	assert.equal(fx.fetches.length, 11);
	fx.fire('pointerdown', { target: mkProv('p1'), button: 0 });
	assert.equal(fx.fetches.length, 12);
	const beforeAbort = fx.getAborts();
	fx.fire('htmx:afterRequest', {
		detail: { requestConfig: { verb: 'post' } },
	});
	assert.ok(fx.getAborts() > beforeAbort);
	fx.resolveHtml(fx.fetches[11]);
	await new Promise((r) => setImmediate(r));
	const missEv = makeEvent({ target: mkProv('p1'), button: 0 });
	fx.doc.fire('click', missEv);
	assert.equal(missEv.defaultPrevented, false);
});

test('troubleshooting prefetch click aborts in-flight diagnostics POST and completes resolved and in-flight swaps', async () => {
	const triggered = [];
	const diagRegion = makeEl({ id: DIAG_REGION_ID });
	const fx = bootPrefetch({
		regionId: TROUBLESHOOTING_PANEL_ID,
		panelId: TROUBLESHOOTING_PANEL_ID,
		url: DIAG_URL,
		onTrigger(elt, name, ctx) {
			triggered.push({ elt, name });
			if (elt === diagRegion && name === 'htmx:abort') {
				ctx.fire('htmx:afterRequest', {
					detail: { requestConfig: { verb: 'post' } },
				});
			}
		},
	});
	fx.doc.getElementById = (id) =>
		({
			[TROUBLESHOOTING_PANEL_ID]: fx.region,
			[DIAG_REGION_ID]: diagRegion,
		})[id] ?? null;
	const tab = fx.mkTab(DIAG_URL.replace('diagnostics', 'activity'));

	// 1. Resolved cache hit aborts diagnostics POST and swaps synchronously despite cache invalidation.
	fx.fire('pointerdown', { target: tab, button: 0 });
	fx.resolveHtml(fx.fetches[0]);
	await new Promise((r) => setImmediate(r));
	fx.fire('click', { target: tab, button: 0 });
	assert.deepEqual(triggered, [{ elt: diagRegion, name: 'htmx:abort' }]);
	assert.equal(fx.swaps.length, 1);

	// 2. In-flight pointerdown prefetch invalidated by POST abort re-fetches and swaps cleanly on resolve.
	fx.fire('pointerdown', { target: tab, button: 0 });
	fx.fire('click', { target: tab, button: 0 });
	assert.equal(triggered.length, 2);
	assert.equal(fx.fetches.length, 3);
	fx.resolveHtml(fx.fetches[1]); // Aborted fetch must not swap.
	fx.resolveHtml(fx.fetches[2]); // Re-fetched response completes swap.
	await new Promise((r) => setImmediate(r));
	assert.equal(fx.swaps.length, 2);
});
