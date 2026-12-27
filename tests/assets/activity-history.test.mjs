import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster.js', import.meta.url),
	'utf8'
);
const filterKey = 'a'.repeat(64);
const cursor = (id, key = filterKey) =>
	`v1|${key}|2026-10-12 17:00:00|activity|${id}`;
const range = (n, start = 1) =>
	Array.from({ length: n }, (_, i) => String(i + start));

function el(attrs = {}, extra = {}) {
	const on = new Map();
	const map = new Map(Object.entries(attrs));
	return {
		children: [],
		dataset: {},
		hidden: false,
		textContent: '',
		addEventListener: (t, fn) => on.set(t, fn),
		append(...nodes) {
			this.children.push(...nodes);
		},
		focus() {
			this.focused = true;
		},
		getAttribute: (k) => map.get(k) ?? null,
		remove() {
			this.removed = true;
		},
		setAttribute: (k, v) => map.set(k, String(v)),
		trigger(type, fields = {}) {
			let prevented = false;
			on.get(type)?.({
				currentTarget: this,
				...fields,
				preventDefault: () => (prevented = true),
			});
			return prevented;
		},
		...extra,
	};
}

function makeRoot(opts = {}) {
	const o = {
		cursor: cursor(25),
		filter: filterKey,
		hasCursor: true,
		exhausted: false,
		includeList: true,
		rows: range(25),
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
	const href = `https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=activity&activity_provider=${o.selectedProvider}&activity_package=${encodeURIComponent(o.selectedPackage)}&before=${o.cursor}`;
	const loadOlder = o.cursor ? el({ href }, { parentElement: el() }) : null;
	const progress = el({}, { hidden: true });
	const error = el({}, { hidden: true });
	const announcement = el({ class: 'screen-reader-text' });
	let runner = o.hasRunner ? el({ method: 'post' }) : null;
	const table = el({}, { before: (node) => (runner = node) });
	const provider = { value: o.selectedProvider };
	const map = {
		'[data-ran-booster-activity-list]': o.includeList ? list : null,
		'[data-ran-booster-activity-load-older]': loadOlder,
		'[data-ran-booster-activity-progress]': progress,
		'[data-ran-booster-activity-error]': error,
		'[data-ran-booster-activity-announcement]': announcement,
		'[data-ran-booster-activity-exhausted]': o.exhausted ? el() : null,
		'.ran-booster-attempt-table': table,
		'[name="activity_provider"]': provider,
		'[name="activity_package"]': { value: o.selectedPackage },
	};
	const root = el(
		{},
		{
			isConnected: true,
			dataset: {
				ranBoosterActivityFilter: o.filter,
				ranBoosterActivityHasCursor: o.hasCursor ? '1' : '0',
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
	const doc = {
		activeElement: null,
		readyState: 'loading',
		querySelector: (s) => (s.includes('activity') ? initial.root : null),
		addEventListener() {},
		getElementById: () => null,
		querySelectorAll: () => [],
	};
	initial.loadOlder.ownerDocument = doc;
	// Simulate browser dropping activeElement when the focused Load Older wrapper is removed.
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
	const wp = { domReady: (cb) => cb(), i18n: { __: (t) => t } };
	const win = {
		location: new URL(
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=activity'
		),
		wp,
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
	const ctx = {
		DOMParser,
		URL,
		document: doc,
		window: win,
		wp,
		...(htmx ? { htmx } : {}),
	};
	ctx.globalThis = ctx;
	vm.runInNewContext(source, ctx);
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
	assert.equal(last.list.children[0].summary.focused, true);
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
	const bad = [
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
		[200, pageRoot({ filter: 'b'.repeat(64) })],
		[200, pageRoot({ hasCursor: false })],
		[200, pageRoot({ rows: range(25) })],
		[200, pageRoot({ rows: ['26', '26'] })],
		[200, pageRoot({ rows: range(26, 26) })],
		[200, pageRoot({ unavailable: true })],
	];
	for (const [http, parsed, url = ''] of bad) {
		const fx = setup([ok(url, http)], parsed ? [parsed] : []);
		await clickLoadOlder(fx);
		assert.equal(fx.initial.list.children.length, 25);
		assert.equal(fx.initial.error.hidden, false);
		assert.equal(fx.initial.error.focused, true);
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
	assert.equal(done.initial.announcement.focused, true);
});
