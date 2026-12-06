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
		const str = String(value);
		this.attributes.set(name, str);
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

	getAttribute(name) {
		return this.attributes.has(name) ? this.attributes.get(name) : null;
	}

	hasAttribute(name) {
		return this.attributes.has(name);
	}

	addEventListener(type, listener) {
		const list = this.listeners.get(type) || [];
		list.push(listener);
		this.listeners.set(type, list);
	}

	dispatch(type, event = {}) {
		const payload = { target: this, ...event, type };
		for (const listener of this.listeners.get(type) || []) {
			listener(payload);
		}
	}

	matches(selector) {
		if (selector === '[data-ran-booster-readiness-session-key]') {
			return this.hasAttribute('data-ran-booster-readiness-session-key');
		}
		if (selector === 'details') {
			return this.tagName === 'DETAILS';
		}
		if (selector === '[role="button"][aria-expanded]') {
			return (
				this.getAttribute('role') === 'button' &&
				this.hasAttribute('aria-expanded')
			);
		}
		if (
			selector ===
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

	closest(selector) {
		let current = this;
		while (current) {
			if (current.matches(selector)) {
				return current;
			}
			current = current.parentNode;
		}
		return null;
	}

	querySelector(selector) {
		return this.querySelectorAll(selector)[0] || null;
	}

	querySelectorAll(selector) {
		const directDetails =
			selector === ':scope > details' ||
			selector ===
				':scope > details[data-ran-booster-ui-disclosure-fallback]';
		const results = [];
		const walk = (node, depth) => {
			for (const child of node.children) {
				if (directDetails) {
					if (
						depth === 0 &&
						child.tagName === 'DETAILS' &&
						(selector === ':scope > details' ||
							child.hasAttribute(
								'data-ran-booster-ui-disclosure-fallback'
							))
					) {
						results.push(child);
					}
					continue;
				}
				if (child.matches(selector)) {
					results.push(child);
				}
				walk(child, depth + 1);
			}
		};
		walk(this, 0);
		return results;
	}

	click() {
		if (
			this.getAttribute('role') === 'button' &&
			this.hasAttribute('aria-expanded')
		) {
			const next =
				this.getAttribute('aria-expanded') === 'true'
					? 'false'
					: 'true';
			this.setAttribute('aria-expanded', next);
		}
		this.dispatch('click');
	}
}

function createHarness(sessionStorage) {
	const root = new MockElement('body');
	const docListeners = new Map();
	const documentObj = {
		readyState: 'complete',
		body: root,
		addEventListener(type, listener) {
			const list = docListeners.get(type) || [];
			list.push(listener);
			docListeners.set(type, list);
		},
		dispatch(type, event = {}) {
			for (const listener of docListeners.get(type) || []) {
				listener({ ...event, type });
			}
		},
		querySelector(selector) {
			return root.querySelector(selector);
		},
		querySelectorAll(selector) {
			return root.querySelectorAll(selector);
		},
	};
	const windowObj = {
		document: documentObj,
		sessionStorage,
		addEventListener() {},
	};
	const context = vm.createContext({
		window: windowObj,
		document: documentObj,
		queueMicrotask,
		Promise,
		WeakSet,
		Array,
		Boolean,
		Error,
		wp: {
			i18n: {
				__: (text) => text,
				_n: (s, p, n) => (n === 1 ? s : p),
				sprintf: (t) => t,
			},
		},
	});
	return {
		root,
		documentObj,
		run() {
			vm.runInContext(source, context);
		},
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

test('readiness session hold keeps server default when unset and restores manual toggles per package and surface', () => {
	const store = new Map();
	const sessionStorage = {
		getItem: (key) => (store.has(key) ? store.get(key) : null),
		setItem: (key, value) => store.set(key, String(value)),
	};

	// First load: Release (plugin) starts open, Branch (theme) starts closed.
	const first = createHarness(sessionStorage);
	const releasePlugin = makeNativeHost('release:plugin:a/a.php', true);
	const branchTheme = makeNativeHost('branch:theme:alpha', false);
	first.root.append(releasePlugin.host, branchTheme.host);
	first.run();

	assert.equal(releasePlugin.details.open, true);
	assert.equal(branchTheme.details.open, false);

	// User manually closes Release (plugin) and opens Branch (theme).
	releasePlugin.details.open = false;
	releasePlugin.details.dispatch('toggle');
	branchTheme.details.open = true;
	branchTheme.details.dispatch('toggle');

	assert.equal(
		store.get('ran-booster:readiness-open:release:plugin:a/a.php'),
		'0'
	);
	assert.equal(
		store.get('ran-booster:readiness-open:branch:theme:alpha'),
		'1'
	);

	// Next page load in the same session: held preferences override server defaults for matching keys only.
	const second = createHarness(sessionStorage);
	const releasePluginReload = makeNativeHost('release:plugin:a/a.php', true);
	const branchThemeReload = makeNativeHost('branch:theme:alpha', false);
	const otherPlugin = makeNativeHost('release:plugin:b/b.php', true);
	second.root.append(
		releasePluginReload.host,
		branchThemeReload.host,
		otherPlugin.host
	);
	second.run();

	assert.equal(releasePluginReload.details.open, false);
	assert.equal(branchThemeReload.details.open, true);
	assert.equal(otherPlugin.details.open, true);
});

test('readiness session hold tracks mounted CollapsibleCard triggers and fails safely when sessionStorage throws', async () => {
	const store = new Map();
	const sessionStorage = {
		getItem: (key) => (store.has(key) ? store.get(key) : null),
		setItem: (key, value) => store.set(key, String(value)),
	};

	const mounted = createHarness(sessionStorage);
	const host = new MockElement('div');
	host.setAttribute(
		'data-ran-booster-readiness-session-key',
		'release:theme:twentytwentyfive'
	);
	const trigger = new MockElement('div');
	trigger.setAttribute('role', 'button');
	trigger.setAttribute('aria-expanded', 'true');
	host.append(trigger);
	mounted.root.append(host);
	mounted.run();

	// Clicking mounted trigger toggles aria-expanded to false and persists '0'.
	trigger.click();
	mounted.documentObj.dispatch('click', { target: trigger });
	await Promise.resolve();

	assert.equal(
		store.get('ran-booster:readiness-open:release:theme:twentytwentyfive'),
		'0'
	);

	// Broken sessionStorage never throws and preserves server default.
	const throwingStorage = {
		getItem() {
			throw new Error('SecurityError');
		},
		setItem() {
			throw new Error('QuotaExceededError');
		},
	};
	const broken = createHarness(throwingStorage);
	const nativeHost = makeNativeHost('branch:plugin:c/c.php', true);
	broken.root.append(nativeHost.host);
	assert.doesNotThrow(() => broken.run());
	assert.equal(nativeHost.details.open, true);
	assert.doesNotThrow(() => {
		nativeHost.details.open = false;
		nativeHost.details.dispatch('toggle');
	});
});

test('server-rendered open attribute toggle event does not latch as a manual session hold', () => {
	const store = new Map();
	const sessionStorage = {
		getItem: (key) => (store.has(key) ? store.get(key) : null),
		setItem: (key, value) => store.set(key, String(value)),
	};

	// First render: server renders <details open> (not ready). Browser fires an async post-parse toggle event.
	const first = createHarness(sessionStorage);
	const releasePlugin = makeNativeHost('release:plugin:a/a.php', true);
	first.root.append(releasePlugin.host);
	first.run();

	// Simulated browser post-parse / post-swap toggle event with details.open still true.
	releasePlugin.details.dispatch('toggle');
	assert.equal(
		store.has('ran-booster:readiness-open:release:plugin:a/a.php'),
		false
	);

	// Next render: package becomes Ready, so server renders <details> closed. It must stay closed.
	const second = createHarness(sessionStorage);
	const readyPlugin = makeNativeHost('release:plugin:a/a.php', false);
	second.root.append(readyPlugin.host);
	second.run();

	assert.equal(readyPlugin.details.open, false);

	// If the user explicitly opens it, that manual toggle IS held, and programmatic restore does not corrupt it.
	readyPlugin.details.open = true;
	readyPlugin.details.dispatch('toggle');
	assert.equal(
		store.get('ran-booster:readiness-open:release:plugin:a/a.php'),
		'1'
	);

	const third = createHarness(sessionStorage);
	const restoredPlugin = makeNativeHost('release:plugin:a/a.php', false);
	third.root.append(restoredPlugin.host);
	third.run();

	assert.equal(restoredPlugin.details.open, true);
	// Async toggle fired by the browser after programmatic details.open = true must remain a no-op.
	restoredPlugin.details.dispatch('toggle');
	assert.equal(
		store.get('ran-booster:readiness-open:release:plugin:a/a.php'),
		'1'
	);
});
