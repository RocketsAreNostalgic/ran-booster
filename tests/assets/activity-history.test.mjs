// Non-E2E unit & pagination-guard tests for assets/ran-booster.js activity
// history "Load older" (not exercised in Chromium Playwright journeys).
import assert from 'node:assert/strict';
import test from 'node:test';
import { makeEl, makeEvent, readAsset, runAsset } from './helpers.mjs';

const source = readAsset('ran-booster.js');
const filterKey = 'a'.repeat(64);
const cursor = (id, key = filterKey) =>
	`v1|${key}|2026-10-12 17:00:00|activity|${id}`;
const range = (n, start = 1) =>
	Array.from({ length: n }, (_, i) => String(i + start));

const el = (attrs = {}, extra = {}) =>
	makeEl(
		{
			remove() {
				this.removed = true;
			},
			trigger(type, fields = {}) {
				return this.fire(
					type,
					makeEvent({ currentTarget: this, ...fields })
				).defaultPrevented;
			},
			...extra,
		},
		attrs
	);

function makeRoot(opts = {}) {
	const o = {
		cursor: cursor(25),
		filter: filterKey,
		hasCursor: true,
		exhausted: false,
		includeList: true,
		rows: range(25),
		selectedActivityId: '',
		selectedPackage: '["gh","plugin","example/example.php"]',
		selectedProvider: 'gh',
		unavailable: false,
		hasRunner: false,
		...opts,
	};
	const list = el();
	list.children = o.rows.map((id, i) => {
		const summary = el();
		return el(
			{ 'data-ran-booster-activity-row': String(id) },
			{
				details: { open: i === 0 },
				summary,
				querySelector: (s) => (s.includes('summary') ? summary : null),
			}
		);
	});
	list.querySelectorAll = (s) => (s.includes('row') ? list.children : []);
	const href = `https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=activity&activity_provider=${o.selectedProvider}&activity_package=${encodeURIComponent(o.selectedPackage)}${o.selectedActivityId ? `&activity_id=${encodeURIComponent(o.selectedActivityId)}` : ''}&before=${o.cursor}`;
	const loadOlder = o.cursor ? el({ href }, { parentElement: el() }) : null;
	const progress = el({}, { hidden: true });
	const error = el({}, { hidden: true });
	const announcement = el({ class: 'screen-reader-text' });
	let runner = o.hasRunner ? el({ method: 'post' }) : null;
	const provider = { value: o.selectedProvider };
	const activityId = { value: o.selectedActivityId };
	const map = {
		'[data-ran-booster-activity-list]': o.includeList ? list : null,
		'[data-ran-booster-activity-load-older]': loadOlder,
		'[data-ran-booster-activity-progress]': progress,
		'[data-ran-booster-activity-error]': error,
		'[data-ran-booster-activity-announcement]': announcement,
		'[data-ran-booster-activity-exhausted]': o.exhausted ? el() : null,
		'.ran-booster-attempt-table': el(
			{},
			{ before: (node) => (runner = node) }
		),
		'[name="activity_id"]': activityId,
		'[name="activity_provider"]': provider,
		'[name="activity_package"]': { value: o.selectedPackage },
	};
	const root = el(
		{},
		{
			dataset: {
				ranBoosterActivityFilter: o.filter,
				ranBoosterActivityHasCursor: o.hasCursor ? '1' : '0',
				ranBoosterActivityId: o.selectedActivityId,
				ranBoosterActivityPackage: o.selectedPackage,
				ranBoosterActivityProvider: o.selectedProvider,
				ranBoosterActivityUnavailable: o.unavailable ? '1' : '0',
			},
			querySelector: (s) =>
				s === '[data-ran-booster-activity-runner]'
					? runner
					: (map[s] ?? null),
		}
	);
	return {
		activityId,
		announcement,
		error,
		list,
		loadOlder,
		progress,
		provider,
		root,
		get runner() {
			return runner;
		},
	};
}

const pageRoot = (opts = {}) =>
	makeRoot({ cursor: cursor(50), rows: range(25, 26), ...opts });
const ok = (responseURL = '', status = 200) => ({
	xhr: {
		responseText: '<section data-ran-booster-activity></section>',
		responseURL,
		status,
	},
});

function setup(responses, parsedRoots = [], htmxOn = true) {
	const initial = makeRoot();
	const requests = [];
	const doc = makeEl({
		activeElement: null,
		readyState: 'complete',
		querySelector: (s) => (s.includes('activity') ? initial.root : null),
		getElementById: () => null,
	});
	initial.loadOlder.ownerDocument = doc;
	const origRemove = initial.loadOlder.parentElement.remove;
	initial.loadOlder.parentElement.remove = function () {
		if (doc.activeElement === initial.loadOlder) {
			doc.activeElement = doc;
		}
		origRemove.call(this);
	};
	const htmx = htmxOn
		? {
				ajax(method, url, ctx) {
					requests.push({ ctx, method, url });
					const next = responses.shift();
					return Promise.resolve(
						typeof next === 'function' ? next() : next
					).then((res) => {
						res.xhr.responseURL ||= url;
						ctx.handler(ctx.source, res);
						return res;
					});
				},
			}
		: undefined;
	const win = {
		location: new URL(
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=activity'
		),
	};
	const DOMParser = class {
		parseFromString() {
			const r = parsedRoots.shift()?.root ?? null;
			return {
				querySelectorAll: (s) =>
					s.includes('activity') && r ? [r] : [],
			};
		}
	};
	const globals = { DOMParser, URL, ...(htmx ? { htmx } : {}) };
	globals.globalThis = globals;
	runAsset(source, { doc, win, globals });
	return { initial, requests, win };
}

const settle = async () => {
	for (let i = 0; i < 3; i++) {
		await Promise.resolve();
	}
};

async function clickLoadOlder(fx) {
	const prevented = fx.initial.loadOlder.trigger('click');
	await settle();
	return prevented;
}

test('Load older appends rows, preserves nodes, upgrades rate limits, and manages focus', async () => {
	const last = pageRoot({ cursor: null, rows: range(5, 51) });
	const fx = setup([ok(), ok()], [pageRoot(), last]);
	const upgraded = [];
	fx.win.ranBoosterRateLimit = {
		upgrade: (r) =>
			upgraded.push(r.getAttribute('data-ran-booster-activity-row')),
	};
	const firstRow = fx.initial.list.children[0];
	fx.initial.loadOlder.ownerDocument.activeElement = fx.initial.loadOlder;

	assert.equal(await clickLoadOlder(fx), true);
	assert.equal(fx.initial.announcement.textContent, 'Older activity loaded.');
	assert.equal(
		fx.initial.loadOlder.ownerDocument.activeElement,
		fx.initial.loadOlder
	);

	assert.equal(await clickLoadOlder(fx), true);
	assert.equal(fx.initial.list.children.length, 55);
	assert.equal(fx.initial.list.children[0], firstRow);
	assert.equal(firstRow.details.open, true);
	assert.deepEqual(
		fx.requests.map((r) => new URL(r.url).searchParams.get('before')),
		[cursor(25), cursor(50)]
	);
	assert.equal(fx.initial.loadOlder.parentElement.removed, true);
	assert.equal(last.list.children[0].summary.focusCount, 1);
	assert.equal(upgraded.length, 30);
});

test('Load older suppresses duplicate clicks, stale filters, and modified/no-HTMX clicks', async () => {
	let resolvePending;
	const fx = setup([new Promise((r) => (resolvePending = r))], [pageRoot()]);
	assert.equal(fx.initial.loadOlder.trigger('click'), true);
	assert.equal(fx.initial.root.getAttribute('aria-busy'), 'true');
	assert.equal(fx.initial.progress.hidden, false);
	assert.equal(fx.initial.loadOlder.trigger('click'), true);
	fx.initial.provider.value = 'bb';
	resolvePending(ok());
	await settle();
	assert.equal(fx.requests.length, 1);
	assert.equal(fx.initial.list.children.length, 25);
	assert.equal(fx.initial.root.getAttribute('aria-busy'), 'false');

	const mod = setup([ok()], [pageRoot()]);
	for (const ev of [{ ctrlKey: true }, { metaKey: true }, { button: 1 }]) {
		assert.equal(mod.initial.loadOlder.trigger('click', ev), false);
	}
	assert.equal(
		setup([], [], false).initial.loadOlder.trigger('click'),
		false
	);
});

test('Load older rejects malformed, mismatched, duplicate, login, unavailable, and offline responses', async () => {
	for (const [http, parsed, url = ''] of [
		[200, null],
		[500, pageRoot()],
		[200, pageRoot({ cursor: cursor(25) })],
		[200, pageRoot({ cursor: 'garbage' })],
		[200, pageRoot({ exhausted: true })],
		[200, pageRoot({ includeList: false, cursor: null, rows: [] })],
		[
			200,
			pageRoot(),
			'https://example.test/wp-admin/admin.php?before=other',
		],
		[200, pageRoot({ selectedProvider: 'bb' })],
		[200, pageRoot({ selectedPackage: '["bb","theme","example"]' })],
		[200, pageRoot({ selectedActivityId: 'a'.repeat(32) })],
		[200, pageRoot({ filter: 'b'.repeat(64) })],
		[200, pageRoot({ hasCursor: false })],
		[200, pageRoot({ rows: range(25) })],
		[200, pageRoot({ rows: ['26', '26'] })],
		[200, pageRoot({ rows: range(26, 26) })],
		[200, pageRoot({ unavailable: true })],
	]) {
		const fx = setup([ok(url, http)], parsed ? [parsed] : []);
		await clickLoadOlder(fx);
		assert.equal(fx.initial.list.children.length, 25);
		assert.equal(fx.initial.error.hidden, false);
		assert.equal(fx.initial.error.focusCount, 1);
	}
	const offline = setup(
		[() => Promise.reject(new Error('offline')), ok()],
		[pageRoot()]
	);
	await clickLoadOlder(offline);
	assert.equal(
		offline.initial.loadOlder.getAttribute('aria-disabled'),
		'false'
	);
	assert.equal(offline.initial.error.hidden, false);
	offline.initial.loadOlder.trigger('click');
	assert.equal(offline.initial.error.hidden, true);
});

test('Load older imports queued runner once and announces exhausted pages', async () => {
	const first = pageRoot({ hasRunner: true });
	const fx = setup(
		[ok(), ok()],
		[first, pageRoot({ cursor: null, hasRunner: true, rows: ['51'] })]
	);
	await clickLoadOlder(fx);
	await clickLoadOlder(fx);
	assert.equal(fx.initial.runner, first.runner);
	assert.equal(fx.initial.list.children.length, 51);

	const doneRoot = pageRoot({
		cursor: null,
		exhausted: true,
		includeList: false,
		rows: [],
	});
	const done = setup([ok()], [doneRoot]);
	done.initial.loadOlder.ownerDocument.activeElement = done.initial.loadOlder;
	await clickLoadOlder(done);
	assert.equal(done.initial.loadOlder.parentElement.removed, true);
	assert.equal(
		done.initial.announcement.textContent,
		'No older activity is available.'
	);
	assert.equal(done.initial.announcement.getAttribute('tabindex'), '-1');
	assert.equal(done.initial.announcement.focusCount, 1);
});

test('Load older preserves activity_id across pages and rejects stale or mismatched activity_id', async () => {
	const activityId = 'e'.repeat(32);
	const first = makeRoot({ selectedActivityId: activityId });
	const requests = [];
	const doc = makeEl({
		activeElement: null,
		readyState: 'complete',
		querySelector: (s) => (s.includes('activity') ? first.root : null),
		getElementById: () => null,
	});
	first.loadOlder.ownerDocument = doc;
	const parsed = [
		pageRoot({ selectedActivityId: activityId }),
		pageRoot({ selectedActivityId: activityId, cursor: cursor(75) }),
	];
	// Alter the second response's next href to drop activity_id.
	parsed[1].loadOlder.setAttribute(
		'href',
		`https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=activity&activity_provider=gh&activity_package=${encodeURIComponent('["gh","plugin","example/example.php"]')}&before=${cursor(75)}`
	);
	const responses = [ok(), ok()];
	const htmx = {
		ajax(method, url, ctx) {
			requests.push({ ctx, method, url });
			const res = responses.shift();
			res.xhr.responseURL ||= url;
			return Promise.resolve(res).then((r) => {
				ctx.handler(ctx.source, r);
				return r;
			});
		},
	};
	const win = {
		location: new URL(
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=activity'
		),
	};
	const DOMParser = class {
		parseFromString() {
			const r = parsed.shift()?.root ?? null;
			return {
				querySelectorAll: (s) =>
					s.includes('activity') && r ? [r] : [],
			};
		}
	};
	const globals = { DOMParser, URL, htmx };
	globals.globalThis = globals;
	runAsset(source, { doc, win, globals });

	assert.equal(first.loadOlder.trigger('click'), true);
	await settle();
	assert.equal(
		new URL(requests[0].url).searchParams.get('activity_id'),
		activityId
	);
	assert.equal(first.list.children.length, 50);

	// Second response whose next link drops activity_id is rejected.
	assert.equal(first.loadOlder.trigger('click'), true);
	await settle();
	assert.equal(first.list.children.length, 50);
	assert.equal(first.error.hidden, false);
});
