import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster.js', import.meta.url),
	'utf8'
);

function loadFunction(name, dependencies = {}) {
	const deps = {
		window: {
			location: new URL(
				'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh'
			),
			addEventListener() {},
		},
		...dependencies,
	};
	const start = source.indexOf(`\tfunction ${name}(`);
	assert.notEqual(start, -1, `The ${name} function must exist.`);

	let depth = 0;
	for (let i = source.indexOf('{', start); i < source.length; i++) {
		if (source[i] === '{') {
			depth += 1;
		} else if (source[i] === '}' && --depth === 0) {
			return Function(
				...Object.keys(deps),
				`"use strict"; return (${source.slice(start, i + 1)});`
			)(...Object.values(deps));
		}
	}
	assert.fail(`The ${name} function must be complete.`);
}

class TestCustomEvent {
	constructor(type, { bubbles, detail }) {
		this.type = type;
		this.bubbles = bubbles;
		this.detail = detail;
	}
}

const makeTab = (task, initialAttrs = []) => {
	const attrs = new Map(initialAttrs);
	const node = {
		classList: { toggle() {} },
		dataset: { ranBoosterProviderTask: task },
		focusOptions: null,
		focus(options) {
			this.focusOptions = options;
		},
		removeAttribute: (name) => attrs.delete(name),
		setAttribute: (name, value) => attrs.set(name, value),
	};
	return { node, attrs };
};

function fixture() {
	const listeners = new Map();
	const attributes = new Map();
	const progress = { hidden: true };
	const error = {
		focusOptions: null,
		hidden: true,
		focus(options) {
			this.focusOptions = options;
		},
		scrollIntoView(options) {
			this.scrollOptions = options;
		},
	};
	const { node: current, attrs: currentAttributes } = makeTab('repositories');
	const { node: other, attrs: otherAttributes } = makeTab('push-to-deploy', [
		['aria-current', 'page'],
	]);
	const panel = {
		dataset: { ranBoosterProviderTask: 'repositories' },
		id: 'ran-booster-provider-task-panel',
	};
	const repositoryTab = {
		focusOptions: null,
		focus(options) {
			this.focusOptions = options;
		},
	};
	let activeRepositoryTab = null;
	const dispatched = [];
	const region = {
		id: 'ran-booster-provider-tasks',
		dispatchEvent: (event) => dispatched.push(event),
		querySelector(selector) {
			if (selector.includes('task-progress')) {
				return progress;
			}
			if (selector.includes('task-error')) {
				return error;
			}
			if (selector === '#ran-booster-provider-task-panel') {
				return panel;
			}
			return selector ===
				'.ran-booster-repository-detail__tabs [aria-current="page"]'
				? activeRepositoryTab
				: null;
		},
		querySelectorAll: (selector) =>
			selector === '.ran-booster-provider-task-tab'
				? [current, other]
				: [],
		setAttribute: (name, value) => attributes.set(name, value),
		removeAttribute: (name) => attributes.delete(name),
	};
	const document = {
		addEventListener: (name, handler) => listeners.set(name, handler),
		getElementById: (id) => (id === region.id ? region : null),
	};
	return {
		attributes,
		current,
		currentAttributes,
		dispatched,
		document,
		error,
		listeners,
		otherAttributes,
		panel,
		progress,
		repositoryTab,
		setActiveRepositoryTab(tab) {
			activeRepositoryTab = tab;
		},
		region,
	};
}

function bootTaskNavigation(extraDeps = {}, prepare = null) {
	const state = fixture();
	prepare?.(state);
	loadFunction('initProviderTaskNavigation', {
		CustomEvent: TestCustomEvent,
		document: state.document,
		initProviderRepositoryFilter() {},
		...extraDeps,
	})();
	return state;
}

const taskHref =
	'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories';
const repositoryHref =
	'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&repository=acme%2Fsite&view=branch';

function swapTarget(id) {
	const listeners = [];
	return {
		id,
		isConnected: true,
		addEventListener: (name, handler) => listeners.push({ name, handler }),
		fire(event) {
			listeners
				.filter((listener) => listener.name === 'htmx:beforeSwap')
				.forEach((listener) => listener.handler(event));
		},
	};
}

function deliver(state, detail) {
	const event = {
		defaultPrevented: false,
		detail,
		preventDefault() {
			this.defaultPrevented = true;
		},
	};
	if (detail.target.isConnected) {
		state.listeners.get('htmx:beforeSwap')(event);
	}
	detail.target.fire?.(event);
	return event;
}

function regionGuardFixture() {
	const assigned = [];
	const snapshots = [];
	const state = bootTaskNavigation({
		DOMParser: class {
			parseFromString(html) {
				return {
					getElementById: (id) =>
						html.includes(`id="${id}"`) ? {} : null,
				};
			}
		},
		window: {
			location: {
				href: 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=push-to-deploy#ran-booster-provider-tasks',
				assign: (url) => assigned.push(url),
			},
			addEventListener() {},
			ranBoosterUI: {
				repositoryNavigation: {
					snapshot: (region) => snapshots.push(region),
					transfer() {},
				},
			},
		},
	});
	const link = (href, strip) => ({
		closest: (selector) => (selector === strip ? {} : null),
		getAttribute: (name) => (name === 'href' ? href : null),
	});
	const swap = (target, elt, serverResponse, responseURL) => {
		const detail = {
			target,
			elt,
			requestConfig: { elt },
			serverResponse,
			shouldSwap: true,
			xhr: { responseURL },
		};
		const event = {
			defaultPrevented: false,
			detail,
			preventDefault() {
				this.defaultPrevented = true;
			},
		};
		state.listeners.get('htmx:beforeRequest')({ detail });
		state.listeners.get('htmx:beforeSwap')(event);
		state.listeners.get('htmx:afterRequest')({ detail });
		return event;
	};
	return { assigned, link, snapshots, state, swap };
}

test('history misses reload only when provider navigation is present and init tolerates absent htmx', () => {
	const state = fixture();
	const htmx = { config: { refreshOnHistoryMiss: false } };
	loadFunction('initProviderTaskNavigation', {
		document: state.document,
		htmx,
	})();
	assert.equal(htmx.config.refreshOnHistoryMiss, true);

	htmx.config.refreshOnHistoryMiss = false;
	loadFunction('initProviderTaskNavigation', {
		document: {
			...state.document,
			getElementById: (id) =>
				id === 'ran-booster-provider-profile-region'
					? { querySelector: () => ({}) }
					: null,
		},
		htmx,
	})();
	assert.equal(htmx.config.refreshOnHistoryMiss, true);

	htmx.config.refreshOnHistoryMiss = false;
	loadFunction('initProviderTaskNavigation', {
		document: { getElementById: () => null },
		htmx,
	})();
	assert.equal(htmx.config.refreshOnHistoryMiss, false);

	for (const absentHtmx of [undefined, {}]) {
		assert.doesNotThrow(
			loadFunction('initProviderTaskNavigation', {
				document: state.document,
				htmx: absentHtmx,
			})
		);
	}
});

test('provider task clicks honor modifiers without blocking ordinary, unrelated, or no-HTMX links', () => {
	for (const modifier of ['ctrlKey', 'metaKey', 'shiftKey']) {
		const state = bootTaskNavigation({
			window: {
				location: new URL('https://example.test/'),
				addEventListener() {},
				htmx: { process() {} },
			},
		});
		const calls = [];
		const event = {
			[modifier]: true,
			target: {
				closest(selector) {
					assert.equal(
						selector,
						'.ran-booster-provider-task-tabs[data-ran-booster-ui-navigation="thin"] a[href][hx-get][data-ran-booster-provider-task]'
					);
					return {};
				},
			},
			defaultPrevented: false,
			stopPropagation: () => calls.push('stop'),
			stopImmediatePropagation: () => calls.push('immediate'),
			preventDefault() {
				this.defaultPrevented = true;
			},
		};
		state.listeners.get('click')(event);
		assert.deepEqual(calls, ['stop']);
		assert.equal(event.defaultPrevented, false);
		event.preventDefault();
		assert.equal(event.defaultPrevented, true);
	}

	for (const scenario of [
		{ shifted: false, marked: true, htmx: true },
		{ shifted: true, marked: false, htmx: true },
		{ shifted: true, marked: true, htmx: false },
	]) {
		const state = bootTaskNavigation({
			window: {
				location: new URL('https://example.test/'),
				addEventListener() {},
				htmx: scenario.htmx ? { process() {} } : undefined,
			},
		});
		let stopped = false;
		state.listeners.get('click')({
			shiftKey: scenario.shifted,
			target: { closest: () => (scenario.marked ? {} : null) },
			stopPropagation() {
				stopped = true;
			},
		});
		assert.equal(stopped, false);
	}
});

test('repeated provider traversal reloads an unmarked destination only when the rendered provider view differs', () => {
	let reloads = 0;
	const winListeners = new Map();
	const location = {
		href: 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=push-to-deploy',
		reload: () => reloads++,
	};
	const state = bootTaskNavigation({
		htmx: { config: {} },
		window: {
			location,
			addEventListener: (name, fn) => winListeners.set(name, fn),
		},
	});
	const pop = (entry) => winListeners.get('popstate')({ state: entry });

	location.href += '#same-panel';
	pop(null);
	assert.equal(reloads, 0);
	location.href = location.href.replace(
		'panel=push-to-deploy',
		'panel=repositories'
	);
	pop({ htmx: true });
	assert.equal(reloads, 0);
	const detail = { target: state.panel, xhr: {} };
	state.listeners.get('htmx:beforeRequest')({ detail });
	state.listeners.get('htmx:afterSwap')({ detail });
	pop({ idx: 0 });
	assert.equal(reloads, 0);
	location.href = location.href.replace(
		'panel=repositories',
		'panel=push-to-deploy'
	);
	pop({ idx: 0 });
	assert.equal(reloads, 1);
	location.href = location.href.replace('tab=gh', 'tab=overview');
	pop(null);
	assert.equal(reloads, 1);
});

test('provider task requests track progress, notify swapped controls, expose failure alerts, and isolate owners', () => {
	const calls = [];
	const state = bootTaskNavigation({
		initProviderRepositoryFilter: (root) =>
			calls.push(['repositories', root]),
	});
	const detail = { target: state.panel, xhr: {} };
	state.listeners.get('htmx:beforeRequest')({ detail });
	assert.equal(state.attributes.get('aria-busy'), 'true');
	assert.equal(state.progress.hidden, false);

	state.listeners.get('htmx:afterRequest')({ detail });
	state.listeners.get('htmx:afterSwap')({ detail });
	assert.equal(state.attributes.has('aria-busy'), false);
	assert.equal(state.progress.hidden, true);
	assert.deepEqual(calls, [['repositories', state.region]]);
	assert.deepEqual(state.current.focusOptions, { preventScroll: true });
	assert.equal(state.currentAttributes.get('aria-current'), 'page');
	assert.equal(state.otherAttributes.has('aria-current'), false);
	assert.equal(state.dispatched[0].type, 'ran-booster:provider-tasks-ready');
	assert.equal(state.dispatched[0].detail.panel, state.panel);
	assert.equal(state.dispatched[0].detail.root, state.region);

	// Failure retains the view and focuses + scrolls the alert.
	const failed = bootTaskNavigation();
	const failDetail = { target: failed.panel, xhr: {} };
	failed.listeners.get('htmx:beforeRequest')({ detail: failDetail });
	failed.listeners.get('htmx:sendError')({ detail: failDetail });
	assert.equal(failed.attributes.has('aria-busy'), false);
	assert.equal(failed.progress.hidden, true);
	assert.equal(failed.error.hidden, false);
	assert.deepEqual(failed.error.focusOptions, { preventScroll: true });
	assert.deepEqual(failed.error.scrollOptions, { block: 'nearest' });

	// Only the owning request can clear progress or report failure.
	const owned = bootTaskNavigation();
	const oldRequest = { target: owned.panel, xhr: {} };
	const newRequest = { target: owned.panel, xhr: {} };
	owned.listeners.get('htmx:beforeRequest')({ detail: oldRequest });
	owned.listeners.get('htmx:beforeRequest')({ detail: newRequest });
	owned.listeners.get('htmx:sendError')({ detail: oldRequest });
	owned.listeners.get('htmx:afterRequest')({ detail: oldRequest });
	owned.listeners.get('htmx:afterSwap')({ detail: oldRequest });
	assert.equal(owned.progress.hidden, false);
	assert.equal(owned.error.hidden, true);
	owned.listeners.get('htmx:afterRequest')({ detail: newRequest });
	assert.equal(owned.progress.hidden, true);
	assert.equal(owned.attributes.has('aria-busy'), false);
});

test('committed navigation delegates to the shared navigation owner and repository swaps restore focus', () => {
	for (const handled of [true, false]) {
		const focused = [];
		const live = { focus: () => focused.push('focus') };
		const calls = [];
		let nativeWrites = 0;
		const state = bootTaskNavigation(
			{
				window: {
					location: new URL(
						'https://example.test/?panel=repositories'
					),
					addEventListener() {},
					ranBoosterUI: {
						setNavigationCurrent(region, task) {
							calls.push([region, task]);
							focused.push('commit');
							return handled ? live : null;
						},
					},
				},
			},
			(nextState) => {
				nextState.region.querySelectorAll = () => {
					nativeWrites++;
					return [];
				};
			}
		);
		const oldRequest = { target: state.panel, xhr: {} };
		const detail = { target: state.panel, xhr: {} };
		state.listeners.get('htmx:beforeRequest')({ detail: oldRequest });
		state.listeners.get('htmx:beforeRequest')({ detail });
		state.listeners.get('htmx:afterSwap')({ detail: oldRequest });
		assert.equal(calls.length, 0);
		state.listeners.get('htmx:afterSwap')({ detail });
		assert.deepEqual(calls, [[state.region, 'repositories']]);
		assert.equal(nativeWrites, 0);
		assert.deepEqual(focused, handled ? ['commit', 'focus'] : ['commit']);
		assert.equal(
			state.dispatched[0].type,
			'ran-booster:provider-tasks-ready'
		);
	}

	const repoState = bootTaskNavigation();
	repoState.setActiveRepositoryTab(repoState.repositoryTab);
	const target = { id: 'ran-booster-provider-profile-region' };
	const link = {
		closest: (selector) =>
			selector === '.ran-booster-repository-detail__tabs',
	};
	const detail = { target, elt: link, requestConfig: { elt: link }, xhr: {} };
	repoState.listeners.get('htmx:beforeRequest')({ detail });
	repoState.listeners.get('htmx:afterSwap')({
		detail: { ...detail, elt: target },
	});
	assert.deepEqual(repoState.repositoryTab.focusOptions, {
		preventScroll: true,
	});
	assert.equal(repoState.current.focusOptions, null);
});

test('provider repository filter formats contextual plural translations in JavaScript', () => {
	const listeners = new Map();
	const input = {
		dataset: {},
		value: '',
		addEventListener: (name, listener) => listeners.set(name, listener),
	};
	const count = { textContent: '' };
	const rows = ['first', 'second'].map((name) => ({
		hidden: false,
		getAttribute: () => name,
	}));
	const root = {
		querySelector: (selector) =>
			selector.includes('filter') ? input : count,
		querySelectorAll: () => rows,
	};
	const calls = [];
	loadFunction('initProviderRepositoryFilter', {
		document: root,
		wp: {
			i18n: {
				_nx(single, plural, visible, context, domain) {
					calls.push([single, plural, visible, context, domain]);
					return visible === 1
						? '%d dépôt affiché'
						: '%d dépôts affichés';
				},
				sprintf: (template, visible) =>
					template.replace('%d', String(visible)),
			},
		},
	})(root);

	listeners.get('input')();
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

test('a lapsed session sends a provider or repository tab to its own link, never the response URL', () => {
	const { assigned, link, snapshots, state, swap } = regionGuardFixture();
	const events = [
		swap(
			state.panel,
			link(taskHref, null),
			'<form id="loginform"></form>',
			'https://attacker.example/landing'
		),
		swap(
			{ id: 'ran-booster-provider-profile-region' },
			link(repositoryHref, '.ran-booster-repository-detail__tabs'),
			'<p>Sign in</p>',
			'https://attacker.example/wp-login.php?reauth=1'
		),
		swap(
			state.panel,
			{ closest: () => ({}), getAttribute: () => null },
			'<form id="loginform"></form>',
			'https://example.test/wp-login.php'
		),
	];

	for (const event of events) {
		assert.equal(event.detail.shouldSwap, false);
		assert.equal(event.defaultPrevented, true);
	}
	assert.deepEqual(assigned, [
		taskHref,
		repositoryHref,
		'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=push-to-deploy',
	]);
	assert.deepEqual(snapshots, []);
	assert.equal(state.error.hidden, true);
	assert.equal(state.attributes.has('aria-busy'), false);
	assert.equal(state.progress.hidden, true);
});

test('provider and repository 200 swaps require their region, route alerts to the owning surface, and allow valid regions', () => {
	for (const [target, strip] of [
		[null, null],
		[
			{ id: 'ran-booster-provider-profile-region' },
			'.ran-booster-repository-detail__tabs',
		],
	]) {
		const { assigned, link, snapshots, state, swap } = regionGuardFixture();
		const event = swap(
			target || state.panel,
			link(taskHref, strip),
			'<html><body><p>Request blocked</p></body></html>',
			'https://example.test/wp-admin/admin.php?page=ran-booster'
		);
		assert.equal(event.detail.shouldSwap, false);
		assert.equal(event.defaultPrevented, true);
		assert.deepEqual(assigned, []);
		assert.deepEqual(snapshots, []);
		assert.equal(state.attributes.has('aria-busy'), false);
		assert.equal(state.progress.hidden, true);
		assert.equal(state.error.hidden, false);
		assert.deepEqual(state.error.focusOptions, { preventScroll: true });
	}

	// Valid 200 responses holding their target region swap and snapshot cleanly.
	const valid = regionGuardFixture();
	const profileRegion = { id: 'ran-booster-provider-profile-region' };
	for (const event of [
		valid.swap(
			valid.state.panel,
			valid.link(taskHref, null),
			'<section id="ran-booster-provider-task-panel"></section>',
			taskHref
		),
		valid.swap(
			profileRegion,
			valid.link(repositoryHref, '.ran-booster-repository-detail__tabs'),
			'<div id="ran-booster-provider-profile-region"></div>',
			repositoryHref
		),
	]) {
		assert.equal(event.detail.shouldSwap, true);
		assert.equal(event.defaultPrevented, false);
	}
	assert.deepEqual(valid.snapshots, [valid.state.panel, profileRegion]);
	assert.deepEqual(valid.assigned, []);
	assert.equal(valid.state.error.hidden, true);

	// Repository-scoped 200 without its region shows and clears the repository alert, not the provider alert.
	const scoped = regionGuardFixture();
	const repositoryError = {
		hidden: true,
		focusOptions: null,
		focus(options) {
			this.focusOptions = options;
		},
		scrollIntoView() {},
	};
	const repoDetail = {
		querySelector: (selector) =>
			selector === '[data-ran-booster-provider-task-error]'
				? repositoryError
				: null,
	};
	const repositoryTab = {
		closest: (selector) =>
			({
				'.ran-booster-repository-detail__tabs': {},
				'.ran-booster-repository-detail': repoDetail,
			})[selector] ?? null,
		getAttribute: (name) => (name === 'href' ? repositoryHref : null),
	};
	const repoBlocked = scoped.swap(
		{ id: 'ran-booster-provider-profile-region' },
		repositoryTab,
		'<p>Request blocked</p>',
		repositoryHref
	);
	assert.equal(repoBlocked.detail.shouldSwap, false);
	assert.deepEqual(scoped.assigned, []);
	assert.equal(repositoryError.hidden, false);
	assert.deepEqual(repositoryError.focusOptions, { preventScroll: true });
	assert.equal(scoped.state.error.hidden, true);
	assert.equal(scoped.state.error.focusOptions, null);

	scoped.state.listeners.get('htmx:beforeRequest')({
		detail: {
			target: { id: 'ran-booster-provider-profile-region' },
			elt: repositoryTab,
			requestConfig: { elt: repositoryTab },
			xhr: {},
		},
	});
	assert.equal(repositoryError.hidden, true);
});

test('a superseded provider or repository response never swaps and unrelated swaps stay untouched', () => {
	const invalid = [
		['<form id="loginform"></form>', 'https://example.test/wp-login.php'],
		['<p>Request blocked</p>', 'https://example.test/wp-admin/'],
	];
	for (const [response, responseURL] of invalid) {
		for (const olderLast of [false, true]) {
			for (const detached of olderLast ? [false, true] : [false]) {
				const { assigned, link, snapshots, state } =
					regionGuardFixture();
				const profileRegion = swapTarget(
					'ran-booster-provider-profile-region'
				);
				const panel = swapTarget('ran-booster-provider-task-panel');
				const req = (target, elt, serverResponse, url) => ({
					target,
					elt,
					requestConfig: { elt },
					serverResponse,
					shouldSwap: true,
					xhr: { responseURL: url },
				});
				const older = req(
					profileRegion,
					link(
						repositoryHref,
						'.ran-booster-repository-detail__tabs'
					),
					response,
					responseURL
				);
				const newer = req(
					panel,
					link(taskHref, null),
					'<section id="ran-booster-provider-task-panel"></section>',
					taskHref
				);
				state.listeners.get('htmx:beforeRequest')({ detail: older });
				state.listeners.get('htmx:beforeRequest')({ detail: newer });

				let late;
				if (!olderLast) {
					late = deliver(state, older);
				}
				const fresh = deliver(state, newer);
				state.listeners.get('htmx:afterSwap')({ detail: newer });
				if (olderLast) {
					profileRegion.isConnected = !detached;
					late = deliver(state, older);
				}
				state.listeners.get('htmx:afterRequest')({ detail: older });

				const label = `${responseURL} olderLast=${olderLast} detached=${detached}`;
				assert.equal(late.detail.shouldSwap, false, label);
				assert.equal(late.defaultPrevented, true, label);
				assert.equal(fresh.detail.shouldSwap, true, label);
				assert.equal(fresh.defaultPrevented, false, label);
				assert.deepEqual(snapshots, [panel], label);
				assert.deepEqual(assigned, [], label);
				assert.equal(state.error.hidden, true, label);
				assert.equal(state.attributes.has('aria-busy'), false, label);
				assert.equal(state.progress.hidden, true, label);
			}
		}
	}

	// Unrelated swap inside the region stays untouched while a task request is in flight.
	const { link, state } = regionGuardFixture();
	const task = {
		target: state.panel,
		elt: link(taskHref, null),
		requestConfig: { elt: link(taskHref, null) },
		xhr: {},
	};
	state.listeners.get('htmx:beforeRequest')({ detail: task });
	const unrelated = swapTarget('ran-booster-package-mutation-error');
	const elt = {
		closest: (selector) =>
			selector === '#ran-booster-provider-tasks' ? state.region : null,
	};
	const mutation = {
		target: unrelated,
		elt,
		requestConfig: { elt },
		serverResponse: '<p>Saved</p>',
		shouldSwap: true,
		xhr: {},
	};
	state.listeners.get('htmx:beforeRequest')({ detail: mutation });
	const event = deliver(state, mutation);
	state.listeners.get('htmx:afterRequest')({ detail: mutation });
	assert.equal(event.detail.shouldSwap, true);
	assert.equal(event.defaultPrevented, false);
	assert.equal(state.attributes.get('aria-busy'), 'true');
});
