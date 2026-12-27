import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-release-management.js', import.meta.url),
	'utf8'
);

class MockElement {
	constructor(tagName) {
		this.tagName = tagName.toUpperCase();
		this.children = [];
		this.parentNode = null;
		this.attributes = new Map();
		this.listeners = new Map();
		this._open = false;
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
	append(...nodes) {
		for (const node of nodes) {
			node.parentNode = this;
			this.children.push(node);
		}
	}
	setAttribute(name, value) {
		this.attributes.set(name, String(value));
		if (name === 'open') {
			this._open = true;
		}
	}
	removeAttribute(name) {
		this.attributes.delete(name);
		if (name === 'open') {
			this._open = false;
		}
	}
	getAttribute = (name) =>
		this.attributes.has(name) ? this.attributes.get(name) : null;
	hasAttribute = (name) => this.attributes.has(name);
	addEventListener(type, fn) {
		this.listeners.set(type, [...(this.listeners.get(type) || []), fn]);
	}
	dispatch(type, event = {}) {
		for (const fn of this.listeners.get(type) || []) {
			fn({ target: this, ...event, type });
		}
	}
	matches(sel) {
		if (sel === '[data-ran-booster-readiness-session-key]') {
			return this.hasAttribute('data-ran-booster-readiness-session-key');
		}
		if (sel === 'details') {
			return this.tagName === 'DETAILS';
		}
		if (sel === '[role="button"][aria-expanded]') {
			return (
				this.getAttribute('role') === 'button' &&
				this.hasAttribute('aria-expanded')
			);
		}
		if (
			sel ===
			'[data-ran-booster-readiness-session-key] [role="button"][aria-expanded]'
		) {
			return (
				this.matches('[role="button"][aria-expanded]') &&
				Boolean(
					this.closest('[data-ran-booster-readiness-session-key]')
				)
			);
		}
		return false;
	}
	closest(sel) {
		for (let cur = this; cur; cur = cur.parentNode) {
			if (cur.matches(sel)) {
				return cur;
			}
		}
		return null;
	}
	querySelector = (sel) => this.querySelectorAll(sel)[0] || null;
	querySelectorAll(sel) {
		const directDetails =
			sel === ':scope > details' ||
			sel === ':scope > details[data-ran-booster-ui-disclosure-fallback]';
		const out = [];
		const walk = (node, depth) => {
			for (const child of node.children) {
				if (directDetails) {
					if (
						depth === 0 &&
						child.tagName === 'DETAILS' &&
						(sel === ':scope > details' ||
							child.hasAttribute(
								'data-ran-booster-ui-disclosure-fallback'
							))
					) {
						out.push(child);
					}
					continue;
				}
				if (child.matches(sel)) {
					out.push(child);
				}
				walk(child, depth + 1);
			}
		};
		walk(this, 0);
		return out;
	}
	click() {
		if (this.matches('[role="button"][aria-expanded]')) {
			this.setAttribute(
				'aria-expanded',
				this.getAttribute('aria-expanded') === 'true' ? 'false' : 'true'
			);
		}
		this.dispatch('click');
	}
}

function createHarness(
	sessionStorage,
	location = {
		href: 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins',
		origin: 'https://example.test',
	}
) {
	const root = new MockElement('body');
	const docListeners = new Map();
	const documentObj = {
		readyState: 'complete',
		body: root,
		addEventListener(type, fn) {
			docListeners.set(type, [...(docListeners.get(type) || []), fn]);
		},
		dispatch(type, event = {}) {
			for (const fn of docListeners.get(type) || []) {
				fn({ ...event, type });
			}
		},
		querySelector: (sel) => root.querySelector(sel),
		querySelectorAll: (sel) => root.querySelectorAll(sel),
	};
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
		wp: {
			i18n: {
				__: (t) => t,
				_n: (s, p, n) => (n === 1 ? s : p),
				sprintf: (t) => t,
			},
		},
	});
	return {
		root,
		documentObj,
		run: () => vm.runInContext(source, context),
		evaluate: (expression) => vm.runInContext(expression, context),
	};
}

function makeNativeHost(key, defaultOpen) {
	const host = new MockElement('div');
	host.setAttribute('data-ran-booster-readiness-session-key', key);
	const details = new MockElement('details');
	details.setAttribute('data-ran-booster-ui-disclosure-fallback', '');
	details.open = defaultOpen;
	host.append(details);
	return { host, details };
}

test('readiness session hold persists manual toggles per key, handles mounted triggers, and fails safely', async () => {
	const store = new Map();
	const storage = {
		getItem: (k) => (store.has(k) ? store.get(k) : null),
		setItem: (k, v) => store.set(k, String(v)),
	};

	const first = createHarness(storage);
	const rel = makeNativeHost('release:plugin:a/a.php', true);
	const br = makeNativeHost('branch:theme:alpha', false);
	first.root.append(rel.host, br.host);
	first.run();
	assert.equal(rel.details.open, true);
	assert.equal(br.details.open, false);

	rel.details.open = false;
	rel.details.dispatch('toggle');
	br.details.open = true;
	br.details.dispatch('toggle');
	assert.equal(
		store.get('ran-booster:readiness-open:release:plugin:a/a.php'),
		'0'
	);
	assert.equal(
		store.get('ran-booster:readiness-open:branch:theme:alpha'),
		'1'
	);

	const second = createHarness(storage);
	const rel2 = makeNativeHost('release:plugin:a/a.php', true);
	const br2 = makeNativeHost('branch:theme:alpha', false);
	const other = makeNativeHost('release:plugin:b/b.php', true);
	second.root.append(rel2.host, br2.host, other.host);
	second.run();
	assert.equal(rel2.details.open, false);
	assert.equal(br2.details.open, true);
	assert.equal(other.details.open, true);

	const mounted = createHarness(storage);
	const mHost = new MockElement('div');
	mHost.setAttribute(
		'data-ran-booster-readiness-session-key',
		'release:theme:t25'
	);
	const trigger = new MockElement('div');
	trigger.setAttribute('role', 'button');
	trigger.setAttribute('aria-expanded', 'true');
	mHost.append(trigger);
	mounted.root.append(mHost);
	mounted.run();
	trigger.click();
	mounted.documentObj.dispatch('click', { target: trigger });
	await Promise.resolve();
	assert.equal(
		store.get('ran-booster:readiness-open:release:theme:t25'),
		'0'
	);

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
	assert.doesNotThrow(() => {
		safe.details.open = false;
		safe.details.dispatch('toggle');
	});
});

test('server-rendered open and programmatic restore toggle events do not latch as manual holds', () => {
	const store = new Map();
	const storage = {
		getItem: (k) => (store.has(k) ? store.get(k) : null),
		setItem: (k, v) => store.set(k, String(v)),
	};

	const first = createHarness(storage);
	const initial = makeNativeHost('release:plugin:a/a.php', true);
	first.root.append(initial.host);
	first.run();
	initial.details.dispatch('toggle');
	assert.equal(
		store.has('ran-booster:readiness-open:release:plugin:a/a.php'),
		false
	);

	const second = createHarness(storage);
	const ready = makeNativeHost('release:plugin:a/a.php', false);
	second.root.append(ready.host);
	second.run();
	assert.equal(ready.details.open, false);

	ready.details.open = true;
	ready.details.dispatch('toggle');
	assert.equal(
		store.get('ran-booster:readiness-open:release:plugin:a/a.php'),
		'1'
	);

	const third = createHarness(storage);
	const restored = makeNativeHost('release:plugin:a/a.php', false);
	third.root.append(restored.host);
	third.run();
	assert.equal(restored.details.open, true);
	restored.details.dispatch('toggle');
	assert.equal(
		store.get('ran-booster:readiness-open:release:plugin:a/a.php'),
		'1'
	);
});

test('sameOriginPostUrl returns normalized same-origin http/https href and fails closed otherwise', () => {
	const emptyStorage = { getItem: () => null, setItem() {} };

	const httpsHarness = createHarness(emptyStorage, {
		href: 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins',
		origin: 'https://example.test',
	});
	httpsHarness.run();
	const sameOriginHttps = httpsHarness.evaluate('sameOriginPostUrl');

	assert.equal(
		sameOriginHttps('/wp-admin/admin-ajax.php?action=ran_booster#section'),
		'https://example.test/wp-admin/admin-ajax.php?action=ran_booster#section'
	);
	assert.equal(
		sameOriginHttps('admin-ajax.php?action=ran_booster'),
		'https://example.test/wp-admin/admin-ajax.php?action=ran_booster'
	);
	assert.equal(
		sameOriginHttps(
			'https://example.test/wp-admin/admin-ajax.php?action=ran_booster'
		),
		'https://example.test/wp-admin/admin-ajax.php?action=ran_booster'
	);

	// Rejects cross-origin, scheme-mismatched, non-HTTP(S), empty, and malformed URLs.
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

	// Accepts same-origin http: URLs when the page itself is served over http:.
	const httpHarness = createHarness(emptyStorage, {
		href: 'http://example.test/wp-admin/admin.php',
		origin: 'http://example.test',
	});
	httpHarness.run();
	const sameOriginHttp = httpHarness.evaluate('sameOriginPostUrl');
	assert.equal(
		sameOriginHttp('http://example.test/wp-admin/admin-ajax.php'),
		'http://example.test/wp-admin/admin-ajax.php'
	);
	assert.equal(
		sameOriginHttp('https://example.test/wp-admin/admin-ajax.php'),
		''
	);

	// Fails closed when URL parsing throws or the page has an opaque origin.
	const invalidBaseHarness = createHarness(emptyStorage, {
		href: 'not-a-valid-base-url',
		origin: 'https://example.test',
	});
	invalidBaseHarness.run();
	assert.equal(
		invalidBaseHarness.evaluate('sameOriginPostUrl')(
			'/wp-admin/admin-ajax.php'
		),
		''
	);

	const opaqueOriginHarness = createHarness(emptyStorage, {
		href: 'https://example.test/wp-admin/admin.php',
		origin: 'null',
	});
	opaqueOriginHarness.run();
	assert.equal(
		opaqueOriginHarness.evaluate('sameOriginPostUrl')(
			'/wp-admin/admin-ajax.php'
		),
		''
	);
});
