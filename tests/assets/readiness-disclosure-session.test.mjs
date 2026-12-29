// Behavioral tests for assets/ran-booster-release-management.js readiness disclosure
// session persistence and same-origin POST URL enforcement.
import assert from 'node:assert/strict';
import test from 'node:test';
import vm from 'node:vm';
import { createWpStub, FakeElement, readAsset } from './helpers.mjs';

const source = readAsset('ran-booster-release-management.js');
const KEY_ATTR = 'data-ran-booster-readiness-session-key';
const KEY_SEL = `[${KEY_ATTR}]`;
const TRIGGER_SEL = '[role="button"][aria-expanded]';
const FALLBACK_SEL =
	':scope > details[data-ran-booster-ui-disclosure-fallback]';

const MATCHERS = {
	[KEY_SEL]: (el) => el.hasAttribute(KEY_ATTR),
	[TRIGGER_SEL]: (el) =>
		el.getAttribute('role') === 'button' &&
		el.hasAttribute('aria-expanded'),
	[`${KEY_SEL} ${TRIGGER_SEL}`]: (el) =>
		el.matches(TRIGGER_SEL) && Boolean(el.closest(KEY_SEL)),
};

class ReadinessElement extends FakeElement {
	constructor(tag, attrs = {}) {
		super(tag, { matchers: MATCHERS }, attrs);
		this._open = this.hasAttribute('open');
	}
	get open() {
		return this._open;
	}
	set open(value) {
		this._open = Boolean(value);
		if (this._open) {
			this.attributes.set('open', '');
		} else {
			this.attributes.delete('open');
		}
	}
	setAttribute(name, value) {
		super.setAttribute(name, value);
		if (name === 'open') {
			this._open = true;
		}
	}
	querySelectorAll(sel) {
		if (sel === FALLBACK_SEL) {
			return this.children.filter(
				(c) =>
					c.tagName === 'DETAILS' &&
					c.hasAttribute('data-ran-booster-ui-disclosure-fallback')
			);
		}
		return super.querySelectorAll(sel);
	}
	click() {
		if (this.matches(TRIGGER_SEL)) {
			this.setAttribute(
				'aria-expanded',
				this.getAttribute('aria-expanded') === 'true' ? 'false' : 'true'
			);
		}
		return this.fire('click', { target: this, type: 'click' });
	}
}

function createHarness(
	sessionStorage,
	location = {
		href: 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins',
		origin: 'https://example.test',
	}
) {
	const root = new ReadinessElement('body');
	const documentObj = new ReadinessElement('document');
	documentObj.readyState = 'complete';
	documentObj.body = root;
	documentObj.querySelector = (sel) => root.querySelector(sel);
	documentObj.querySelectorAll = (sel) => root.querySelectorAll(sel);
	const wp = createWpStub();
	const context = vm.createContext({
		window: {
			document: documentObj,
			location,
			sessionStorage,
			addEventListener() {},
		},
		document: documentObj,
		URL,
		queueMicrotask,
		Promise,
		WeakSet,
		Array,
		Boolean,
		Error,
		wp,
	});
	return {
		root,
		documentObj,
		run: () => vm.runInContext(source, context),
		evaluate: (expression) => vm.runInContext(expression, context),
	};
}

function makeMemoryStorage() {
	const store = new Map();
	return {
		held: (key) => store.get(`ran-booster:readiness-open:${key}`),
		storage: {
			getItem: (k) => store.get(k) ?? null,
			setItem: (k, v) => store.set(k, String(v)),
		},
	};
}

function makeNativeHost(key, defaultOpen) {
	const host = new ReadinessElement('div', { [KEY_ATTR]: key });
	const details = new ReadinessElement('details', {
		'data-ran-booster-ui-disclosure-fallback': '',
	});
	details.open = defaultOpen;
	host.append(details);
	return {
		host,
		details,
		toggle(open) {
			details.open = open;
			details.fire('toggle', { target: details, type: 'toggle' });
		},
	};
}

function mount(storage, ...hosts) {
	const harness = createHarness(storage);
	harness.root.append(...hosts);
	harness.run();
	return harness;
}

test('readiness session hold persists manual toggles per key, handles mounted triggers, and fails safely', async () => {
	const { held, storage } = makeMemoryStorage();
	const rel = makeNativeHost('release:plugin:a/a.php', true);
	const br = makeNativeHost('branch:theme:alpha', false);
	mount(storage, rel.host, br.host);
	assert.equal(rel.details.open, true);
	assert.equal(br.details.open, false);

	rel.toggle(false);
	br.toggle(true);
	assert.equal(held('release:plugin:a/a.php'), '0');
	assert.equal(held('branch:theme:alpha'), '1');

	const rel2 = makeNativeHost('release:plugin:a/a.php', true);
	const br2 = makeNativeHost('branch:theme:alpha', false);
	const other = makeNativeHost('release:plugin:b/b.php', true);
	mount(storage, rel2.host, br2.host, other.host);
	assert.equal(rel2.details.open, false);
	assert.equal(br2.details.open, true);
	assert.equal(other.details.open, true);

	const mHost = new ReadinessElement('div', {
		[KEY_ATTR]: 'release:theme:t25',
	});
	const trigger = new ReadinessElement('div', {
		role: 'button',
		'aria-expanded': 'true',
	});
	mHost.append(trigger);
	const mounted = mount(storage, mHost);
	trigger.click();
	mounted.documentObj.fire('click', { target: trigger, type: 'click' });
	await Promise.resolve();
	assert.equal(held('release:theme:t25'), '0');

	const broken = createHarness({
		getItem() {
			throw new Error('SecurityError');
		},
		setItem() {
			throw new Error('QuotaExceededError');
		},
	});
	const safe = makeNativeHost('branch:plugin:c/c.php', true);
	broken.root.append(safe.host);
	assert.doesNotThrow(() => broken.run());
	assert.equal(safe.details.open, true);
	assert.doesNotThrow(() => safe.toggle(false));
});

test('server-rendered open and programmatic restore toggle events do not latch as manual holds', () => {
	const { held, storage } = makeMemoryStorage();
	const key = 'release:plugin:a/a.php';

	const initial = makeNativeHost(key, true);
	mount(storage, initial.host);
	initial.details.fire('toggle', { target: initial.details, type: 'toggle' });
	assert.equal(held(key), undefined);

	const ready = makeNativeHost(key, false);
	mount(storage, ready.host);
	assert.equal(ready.details.open, false);

	ready.toggle(true);
	assert.equal(held(key), '1');

	const restored = makeNativeHost(key, false);
	mount(storage, restored.host);
	assert.equal(restored.details.open, true);
	restored.details.fire('toggle', {
		target: restored.details,
		type: 'toggle',
	});
	assert.equal(held(key), '1');
});

test('sameOriginPostUrl returns normalized same-origin http/https href and fails closed otherwise', () => {
	const loadSameOrigin = (location) => {
		const harness = createHarness(
			{ getItem: () => null, setItem() {} },
			location
		);
		harness.run();
		return harness.evaluate('sameOriginPostUrl');
	};

	const sameOriginHttps = loadSameOrigin({
		href: 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins',
		origin: 'https://example.test',
	});
	for (const [input, expected] of [
		[
			'/wp-admin/admin-ajax.php?action=ran_booster#section',
			'https://example.test/wp-admin/admin-ajax.php?action=ran_booster#section',
		],
		[
			'admin-ajax.php?action=ran_booster',
			'https://example.test/wp-admin/admin-ajax.php?action=ran_booster',
		],
		[
			'https://example.test/wp-admin/admin-ajax.php?action=ran_booster',
			'https://example.test/wp-admin/admin-ajax.php?action=ran_booster',
		],
	]) {
		assert.equal(sameOriginHttps(input), expected);
	}

	for (const rejected of [
		'https://other.example/wp-admin/admin-ajax.php',
		'//other.example/wp-admin/admin-ajax.php',
		'http://example.test/wp-admin/admin-ajax.php',
		'blob:https://example.test/00000000-0000-0000-0000-000000000000',
		'data:text/plain,ok',
		'javascript:void(0)',
		'http://[::1',
		'',
		'   ',
		null,
		undefined,
	]) {
		assert.equal(sameOriginHttps(rejected), '');
	}

	const sameOriginHttp = loadSameOrigin({
		href: 'http://example.test/wp-admin/admin.php',
		origin: 'http://example.test',
	});
	assert.equal(
		sameOriginHttp('http://example.test/wp-admin/admin-ajax.php'),
		'http://example.test/wp-admin/admin-ajax.php'
	);
	assert.equal(
		sameOriginHttp('https://example.test/wp-admin/admin-ajax.php'),
		''
	);

	for (const badLocation of [
		{ href: 'not-a-valid-base-url', origin: 'https://example.test' },
		{ href: 'https://example.test/wp-admin/admin.php', origin: 'null' },
	]) {
		assert.equal(
			loadSameOrigin(badLocation)('/wp-admin/admin-ajax.php'),
			''
		);
	}
});
