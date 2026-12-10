import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-repository-picker.js', import.meta.url),
	'utf8'
);

function loadFunction(name) {
	const start = source.indexOf(`\tfunction ${name}(`);
	assert.notEqual(start, -1, `${name} must exist.`);
	let depth = 0;
	for (
		let index = source.indexOf('{', start);
		index < source.length;
		index++
	) {
		if (source[index] === '{') {
			depth += 1;
		} else if (source[index] === '}' && --depth === 0) {
			return Function(
				`"use strict"; return (${source.slice(start, index + 1)});`
			)();
		}
	}
	throw new Error(`${name} must be complete.`);
}

const connectMode = loadFunction('connectMode');
const connectLookupMatch = loadFunction('connectLookupMatch');

function option(value, workingCopy = '') {
	return {
		value,
		getAttribute: (name) =>
			name === 'data-working-copy' ? workingCopy : '',
	};
}

const repository = {
	provider: 'github',
	provider_repository_id: '42',
	locator: 'Owner/Widget',
};
const managed = [
	{
		provider: 'github',
		repository_id: '42',
		subdirectory: 'packages/widget',
		name: 'Widget',
		url: 'admin.php?page=ran-booster-plugins&package=widget%2Fwidget.php',
	},
];
const choices = [
	{
		identifier: 'widget/widget.php',
		provider: 'github',
		repository: 'owner/widget',
	},
];

test('the Connect choice decides between install, link only and replace', () => {
	assert.equal(connectMode(null), '');
	assert.equal(connectMode(option('')), '');
	assert.equal(connectMode(option('widget/widget.php', '.git')), 'working');
	assert.equal(connectMode(option('widget/widget.php')), 'replace');
});

test('a managed repository matches on provider, repository ID and subfolder only', () => {
	assert.deepEqual(
		connectLookupMatch(choices, managed, repository, '/packages/widget/'),
		{ kind: 'managed', name: 'Widget', url: managed[0].url }
	);
	// Another subfolder of the same repository is a different package.
	assert.deepEqual(connectLookupMatch(choices, managed, repository, ''), {
		kind: 'installed',
		identifier: 'widget/widget.php',
	});
	assert.equal(
		connectLookupMatch(
			[],
			managed,
			{ ...repository, provider: 'gitlab' },
			'packages/widget'
		),
		null
	);
	assert.equal(
		connectLookupMatch(
			[],
			managed,
			{ ...repository, provider_repository_id: '' },
			'packages/widget'
		),
		null
	);
});

test('an installed package matches only through the repository its Update URI names', () => {
	assert.equal(
		connectLookupMatch(
			choices,
			[],
			{ ...repository, locator: 'owner/widget-pro' },
			''
		),
		null
	);
	assert.equal(
		connectLookupMatch(
			choices,
			[],
			{ ...repository, provider: 'bitbucket' },
			''
		),
		null
	);
	// No folder-name guessing: an installed folder named like the repository is not a match.
	assert.equal(
		connectLookupMatch(
			[{ identifier: 'widget/widget.php', provider: '', repository: '' }],
			[],
			repository,
			''
		),
		null
	);
	assert.equal(connectLookupMatch(choices, managed, null, ''), null);
});

test('the install form wires Connect, its confirmation and the lookup match', () => {
	assert.match(source, /initConnectSelect\(form, listeners\.signal, \{/);
	assert.match(source, /window\.ranBoosterOpenDialog\?\.confirm\?\.\(/);
	assert.match(source, /window\.ranBoosterNotice\.create\('info'/);
	assert.doesNotMatch(
		source,
		/setAttribute\(\s*'data-ran-booster-ui-notice-intent'/
	);
});

function loadInitConnectSelect(env) {
	const extract = (name) => {
		const start = source.indexOf(`\tfunction ${name}(`);
		assert.notEqual(start, -1, `${name} must exist.`);
		let depth = 0;
		for (
			let index = source.indexOf('{', start);
			index < source.length;
			index++
		) {
			if (source[index] === '{') {
				depth += 1;
			} else if (source[index] === '}' && --depth === 0) {
				return source.slice(start, index + 1);
			}
		}
		throw new Error(`${name} must be complete.`);
	};
	return Function(
		'__',
		'_x',
		'sprintf',
		'window',
		'Event',
		`"use strict";
		${extract('connectMode')}
		${extract('connectLookupMatch')}
		${extract('initConnectSelect')}
		return initConnectSelect;`
	)(env.__, env._x, env.sprintf, env.window, env.Event);
}

class FakeNode {
	constructor(tagName, attrs = {}) {
		this.tagName = tagName.toUpperCase();
		this.attributes = new Map(Object.entries(attrs));
		this.children = [];
		this.parentNode = null;
		this.listeners = new Map();
		this.hidden = false;
		this.disabled = false;
		this.required = false;
		this.checked = false;
		this.value = attrs.value ?? '';
		this.textContent = '';
		this.className = attrs.class || '';
		this.isConnected = true;
	}

	getAttribute(name) {
		if (name === 'class') {
			return this.className;
		}
		return this.attributes.has(name) ? this.attributes.get(name) : null;
	}

	setAttribute(name, value) {
		if (name === 'class') {
			this.className = String(value);
		}
		this.attributes.set(name, String(value));
	}

	removeAttribute(name) {
		this.attributes.delete(name);
	}

	appendChild(child) {
		if (child.parentNode) {
			child.remove();
		}
		child.parentNode = this;
		this.children.push(child);
		return child;
	}

	replaceChildren(...nodes) {
		this.children.forEach((child) => {
			child.parentNode = null;
		});
		this.children = [];
		nodes.forEach((node) => this.appendChild(node));
	}

	remove() {
		if (!this.parentNode) {
			return;
		}
		const index = this.parentNode.children.indexOf(this);
		if (index !== -1) {
			this.parentNode.children.splice(index, 1);
		}
		this.parentNode = null;
	}

	matches(selector) {
		return selector.split(',').some((part) => {
			const trimmed = part.trim();
			if (trimmed.startsWith('.')) {
				return this.className.split(/\s+/).includes(trimmed.slice(1));
			}
			const attrMatch = trimmed.match(/^\[([^=\]]+)(?:="([^"]*)")?\]$/);
			if (attrMatch) {
				const [, name, expected] = attrMatch;
				const actual = this.getAttribute(name);
				return expected === undefined
					? actual !== null
					: actual === expected;
			}
			return this.tagName === trimmed.toUpperCase();
		});
	}

	querySelectorAll(selector) {
		const results = [];
		const visit = (node) => {
			for (const child of node.children) {
				if (child.matches(selector)) {
					results.push(child);
				}
				visit(child);
			}
		};
		visit(this);
		return results;
	}

	querySelector(selector) {
		return this.querySelectorAll(selector)[0] || null;
	}

	addEventListener(type, listener) {
		if (!this.listeners.has(type)) {
			this.listeners.set(type, []);
		}
		this.listeners.get(type).push(listener);
	}

	dispatchEvent(event) {
		let current = this;
		while (current) {
			for (const listener of current.listeners.get(event.type) || []) {
				listener(event);
			}
			current = event.bubbles ? current.parentNode : null;
		}
		return true;
	}
}

function buildConnectDom({ preListeners = () => {} } = {}) {
	const doc = {
		createElement: (tag) => new FakeNode(tag),
	};
	const form = new FakeNode('form');
	form.ownerDocument = doc;

	const wrapper = new FakeNode('div', {
		'data-ran-booster-connect': '',
		'data-ran-booster-connect-type': 'plugin',
		'data-ran-booster-connect-managed': JSON.stringify(managed),
	});
	const select = new FakeNode('select', {
		'data-ran-booster-connect-select': '',
	});
	const noneOption = new FakeNode('option', { value: '' });
	noneOption.textContent = 'None';
	const widgetOption = new FakeNode('option', {
		value: 'widget/widget.php',
		'data-provider': 'github',
		'data-repository': 'owner/widget',
		'data-working-copy': '',
	});
	widgetOption.textContent = 'Widget';
	select.appendChild(noneOption);
	select.appendChild(widgetOption);
	Object.defineProperty(select, 'selectedOptions', {
		get() {
			const current = select.children.find(
				(opt) => opt.value === select.value
			);
			return current ? [current] : [];
		},
	});
	select.value = '';
	wrapper.appendChild(select);
	form.appendChild(wrapper);

	const repoInput = new FakeNode('input', {
		class: 'ran-booster-repository-input',
	});
	const providerInput = new FakeNode('select', {
		class: 'ran-booster-provider-input',
	});
	providerInput.value = 'github';
	const status = new FakeNode('div', {
		'data-ran-booster-repository-lookup-status': '',
	});
	form.appendChild(repoInput);
	form.appendChild(providerInput);
	form.appendChild(status);

	const branchTab = new FakeNode('button', {
		'data-ran-booster-source-choice': 'branch',
		'aria-pressed': 'true',
	});
	form.appendChild(branchTab);

	const releaseTab = new FakeNode('button', {
		'data-ran-booster-source-choice': 'release_asset',
	});
	const releaseDesc = new FakeNode('span', {
		'data-ran-booster-source-description': '',
	});
	releaseDesc.textContent = 'Install published releases.';
	const releaseBadge = new FakeNode('span', {
		'data-ran-booster-source-badge': '',
	});
	releaseBadge.hidden = true;
	releaseTab.appendChild(releaseDesc);
	releaseTab.appendChild(releaseBadge);
	form.appendChild(releaseTab);

	const confirm = new FakeNode('fieldset', {
		'data-ran-booster-connect-confirm': '',
	});
	const confirmReplace = new FakeNode('input', {
		'data-ran-booster-connect-confirm-replace': '',
	});
	confirm.appendChild(confirmReplace);
	form.appendChild(confirm);

	const primary = new FakeNode('button', {
		'data-ran-booster-install-submit': 'primary',
		'data-ran-booster-install-label': 'Install plugin',
		'data-ran-booster-connect-label': 'Connect plugin',
		'data-ran-booster-replace-label': 'Replace files and connect',
	});
	form.appendChild(primary);

	preListeners({ form, releaseBadge });

	const announcements = [];
	const lookups = [];
	const fakeWindow = {
		ranBoosterNotice: {
			create(_intent, opts = {}) {
				const host = new FakeNode('div', {
					class: opts.className || '',
				});
				const content = new FakeNode('div');
				host.appendChild(content);
				return { host, content };
			},
		},
		ranBoosterAnnounce(text) {
			announcements.push(text);
		},
	};
	class FakeEvent {
		constructor(type, init = {}) {
			this.type = type;
			this.bubbles = Boolean(init.bubbles);
			this.detail = init.detail;
		}
	}

	const initConnectSelect = loadInitConnectSelect({
		__: (text) => text,
		_x: (text) => text,
		sprintf: (template, ...args) => {
			let i = 0;
			return template.replace(/%(?:\d+\$)?s/g, () => args[i++] ?? '');
		},
		window: fakeWindow,
		Event: FakeEvent,
	});
	initConnectSelect(form, undefined, {
		lookup: (targetForm) => lookups.push(targetForm),
	});

	return {
		form,
		select,
		status,
		branchTab,
		releaseTab,
		releaseDesc,
		releaseBadge,
		lookups,
		announcements,
		FakeEvent,
	};
}

test('initConnectSelect preserves the After connecting badge across repository-context-changed and change', () => {
	let clearedCount = 0;
	const dom = buildConnectDom({
		preListeners({ form, releaseBadge }) {
			const wipeBadge = () => {
				clearedCount += 1;
				releaseBadge.replaceChildren();
				releaseBadge.hidden = true;
			};
			// Mirror assets/ran-booster-packages.js registering before repository-picker.js.
			form.addEventListener(
				'ran-booster:repository-context-changed',
				wipeBadge
			);
			form.addEventListener('change', wipeBadge);
		},
	});

	dom.select.value = 'widget/widget.php';
	dom.select.dispatchEvent(new dom.FakeEvent('change', { bubbles: true }));
	assert.equal(dom.releaseBadge.hidden, false);
	assert.equal(dom.releaseBadge.children[0]?.textContent, 'After connecting');

	dom.form.dispatchEvent(
		new dom.FakeEvent('ran-booster:repository-context-changed', {
			bubbles: true,
			detail: { reason: 'repository', found: false, repository: null },
		})
	);
	assert.ok(clearedCount >= 2);
	assert.equal(dom.releaseBadge.hidden, false);
	assert.equal(dom.releaseBadge.children[0]?.textContent, 'After connecting');
});

test('initConnectSelect removes stale lookup match notices when the user manually selects a Connect target', () => {
	const dom = buildConnectDom();

	dom.form.dispatchEvent(
		new dom.FakeEvent('ran-booster:repository-context-changed', {
			bubbles: true,
			detail: { reason: 'lookup', found: true, repository },
		})
	);
	assert.equal(
		dom.status.querySelectorAll('.ran-booster-repository-lookup__match')
			.length,
		1
	);

	dom.select.value = 'widget/widget.php';
	dom.select.dispatchEvent(new dom.FakeEvent('change', { bubbles: true }));
	assert.equal(
		dom.status.querySelectorAll('.ran-booster-repository-lookup__match')
			.length,
		0
	);
});

test('initConnectSelect replaces any existing lookup match notice instead of appending duplicates', () => {
	const dom = buildConnectDom();

	for (let i = 0; i < 3; i++) {
		dom.form.dispatchEvent(
			new dom.FakeEvent('ran-booster:repository-context-changed', {
				bubbles: true,
				detail: { reason: 'lookup', found: true, repository },
			})
		);
	}
	assert.equal(
		dom.status.querySelectorAll('.ran-booster-repository-lookup__match')
			.length,
		1
	);

	// Looking up a non-matching repository clears the previous match notice.
	dom.form.dispatchEvent(
		new dom.FakeEvent('ran-booster:repository-context-changed', {
			bubbles: true,
			detail: {
				reason: 'lookup',
				found: true,
				repository: {
					provider: 'github',
					provider_repository_id: '999',
					locator: 'owner/other',
				},
			},
		})
	);
	assert.equal(
		dom.status.querySelectorAll('.ran-booster-repository-lookup__match')
			.length,
		0
	);
});

test('initConnectSelect keeps Releases blocked and restores Branch when async release discovery finishes', () => {
	const dom = buildConnectDom();
	let branchClicks = 0;
	dom.branchTab.click = () => {
		branchClicks += 1;
		dom.branchTab.setAttribute('aria-pressed', 'true');
		dom.releaseTab.setAttribute('aria-pressed', 'false');
		// Mirror release-management re-emitting install-summary-sync when Branch is selected.
		dom.form.dispatchEvent(
			new dom.FakeEvent('ran-booster:install-summary-sync', {
				bubbles: true,
			})
		);
	};

	dom.select.value = 'widget/widget.php';
	dom.select.dispatchEvent(new dom.FakeEvent('change', { bubbles: true }));
	assert.equal(dom.releaseTab.getAttribute('aria-disabled'), 'true');
	assert.equal(
		dom.releaseDesc.textContent,
		"Connect first, then switch to Releases on the plugin's page."
	);
	assert.equal(dom.releaseBadge.children[0]?.textContent, 'After connecting');

	// Simulate async release discovery unblocking and auto-selecting Releases.
	dom.releaseTab.removeAttribute('aria-disabled');
	dom.releaseTab.setAttribute('aria-pressed', 'true');
	dom.branchTab.setAttribute('aria-pressed', 'false');
	dom.releaseDesc.textContent = 'Latest eligible release: v1.2.0';
	dom.releaseBadge.children[0].textContent = 'Selected';
	dom.form.dispatchEvent(
		new dom.FakeEvent('ran-booster:install-summary-sync', {
			bubbles: true,
		})
	);

	assert.equal(branchClicks, 1);
	assert.equal(dom.branchTab.getAttribute('aria-pressed'), 'true');
	assert.equal(dom.releaseTab.getAttribute('aria-pressed'), 'false');
	assert.equal(dom.releaseTab.getAttribute('aria-disabled'), 'true');
	assert.equal(
		dom.releaseTab.getAttribute('data-ran-booster-connect-blocked'),
		'1'
	);
	assert.equal(
		dom.releaseDesc.textContent,
		"Connect first, then switch to Releases on the plugin's page."
	);
	assert.equal(dom.releaseBadge.hidden, false);
	assert.equal(dom.releaseBadge.children[0]?.textContent, 'After connecting');
});
