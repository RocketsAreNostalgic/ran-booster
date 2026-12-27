// Behavioral tests for assets/ran-booster-release-management.js readiness disclosure
// session persistence and same-origin POST URL enforcement.
import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-release-management.js', import.meta.url),
	'utf8'
);

const KEY_ATTR = 'data-ran-booster-readiness-session-key';
const KEY_SEL = `[${KEY_ATTR}]`;
const TRIGGER_SEL = '[role="button"][aria-expanded]';
const FALLBACK_SEL =
	':scope > details[data-ran-booster-ui-disclosure-fallback]';

class MockElement {
	constructor(tagName, attrs = {}) {
		this.tagName = tagName.toUpperCase();
		this.children = [];
		this.parentNode = null;
		this.attributes = new Map(Object.entries(attrs));
		this.listeners = new Map();
		this._open = this.attributes.has('open');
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
	getAttribute = (name) => this.attributes.get(name) ?? null;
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
		if (sel === KEY_SEL) {
			return this.hasAttribute(KEY_ATTR);
		}
		if (sel === TRIGGER_SEL) {
			return (
				this.getAttribute('role') === 'button' &&
				this.hasAttribute('aria-expanded')
			);
		}
		if (sel === `${KEY_SEL} ${TRIGGER_SEL}`) {
			return this.matches(TRIGGER_SEL) && Boolean(this.closest(KEY_SEL));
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
		if (sel === FALLBACK_SEL) {
			return this.children.filter(
				(c) =>
					c.tagName === 'DETAILS' &&
					c.hasAttribute('data-ran-booster-ui-disclosure-fallback')
			);
		}
		const out = [];
		const walk = (node) => {
			for (const child of node.children) {
				if (child.matches(sel)) {
					out.push(child);
				}
				walk(child);
			}
		};
		walk(this);
		return out;
	}
	click() {
		if (this.matches(TRIGGER_SEL)) {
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
	const host = new MockElement('div', { [KEY_ATTR]: key });
	const details = new MockElement('details', {
		'data-ran-booster-ui-disclosure-fallback': '',
	});
	details.open = defaultOpen;
	host.append(details);
	return {
		host,
		details,
		toggle(open) {
			details.open = open;
			details.dispatch('toggle');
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

	// Reload in the same session: held keys override server defaults; unheld keys keep theirs.
	const rel2 = makeNativeHost('release:plugin:a/a.php', true);
	const br2 = makeNativeHost('branch:theme:alpha', false);
	const other = makeNativeHost('release:plugin:b/b.php', true);
	mount(storage, rel2.host, br2.host, other.host);
	assert.equal(rel2.details.open, false);
	assert.equal(br2.details.open, true);
	assert.equal(other.details.open, true);

	// Mounted CollapsibleCard trigger persists its toggled aria-expanded state asynchronously.
	const mHost = new MockElement('div', { [KEY_ATTR]: 'release:theme:t25' });
	const trigger = new MockElement('div', {
		role: 'button',
		'aria-expanded': 'true',
	});
	mHost.append(trigger);
	const mounted = mount(storage, mHost);
	trigger.click();
	mounted.documentObj.dispatch('click', { target: trigger });
	await Promise.resolve();
	assert.equal(held('release:theme:t25'), '0');

	// Throwing sessionStorage never breaks init or toggle handlers and preserves server defaults.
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

	// Browser post-parse toggle on a server-rendered <details open> must not write a session hold.
	const initial = makeNativeHost(key, true);
	mount(storage, initial.host);
	initial.details.dispatch('toggle');
	assert.equal(held(key), undefined);

	const ready = makeNativeHost(key, false);
	mount(storage, ready.host);
	assert.equal(ready.details.open, false);

	// Explicit user open latches, and browser toggle after programmatic restore remains a no-op.
	ready.toggle(true);
	assert.equal(held(key), '1');

	const restored = makeNativeHost(key, false);
	mount(storage, restored.host);
	assert.equal(restored.details.open, true);
	restored.details.dispatch('toggle');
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

	// Accepts same-origin http: when the page is served over http:, rejects https:, and fails closed on invalid base or opaque origin.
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
