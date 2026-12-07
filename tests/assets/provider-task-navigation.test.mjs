import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster.js', import.meta.url),
	'utf8'
);

function loadFunction(name, dependencies = {}) {
	dependencies = {
		window: {
			location: new URL(
				'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh'
			),
			addEventListener() {},
		},
		...dependencies,
	};
	const signature = `\tfunction ${name}(`;
	const start = source.indexOf(signature);

	assert.notEqual(start, -1, `The ${name} function must exist.`);

	let depth = 0;
	let end = -1;
	for (
		let index = source.indexOf('{', start);
		index < source.length;
		index++
	) {
		if (source[index] === '{') {
			depth += 1;
		} else if (source[index] === '}') {
			depth -= 1;
			if (depth === 0) {
				end = index + 1;
				break;
			}
		}
	}

	assert.notEqual(end, -1, `The ${name} function must be complete.`);

	return Function(
		...Object.keys(dependencies),
		`"use strict"; return (${source.slice(start, end)});`
	)(...Object.values(dependencies));
}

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
	const currentAttributes = new Map();
	const current = {
		classList: { toggle() {} },
		dataset: { ranBoosterProviderTask: 'repositories' },
		focusOptions: null,
		focus(options) {
			this.focusOptions = options;
		},
		removeAttribute(name) {
			currentAttributes.delete(name);
		},
		setAttribute(name, value) {
			currentAttributes.set(name, value);
		},
	};
	const otherAttributes = new Map([['aria-current', 'page']]);
	const other = {
		classList: { toggle() {} },
		dataset: { ranBoosterProviderTask: 'push-to-deploy' },
		removeAttribute(name) {
			otherAttributes.delete(name);
		},
		setAttribute(name, value) {
			otherAttributes.set(name, value);
		},
	};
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
		dispatchEvent(event) {
			dispatched.push(event);
		},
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
			if (
				selector ===
				'.ran-booster-repository-detail__tabs [aria-current="page"]'
			) {
				return activeRepositoryTab;
			}
			return null;
		},
		querySelectorAll(selector) {
			return selector === '.ran-booster-provider-task-tab'
				? [current, other]
				: [];
		},
		setAttribute(name, value) {
			attributes.set(name, value);
		},
		removeAttribute(name) {
			attributes.delete(name);
		},
	};
	const document = {
		addEventListener(name, handler) {
			listeners.set(name, handler);
		},
		getElementById(id) {
			return id === region.id ? region : null;
		},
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

class TestCustomEvent {
	constructor(type, options) {
		this.type = type;
		this.bubbles = options.bubbles;
		this.detail = options.detail;
	}
}

test('history misses reload only when provider navigation is present', () => {
	const state = fixture();
	const htmx = { config: { refreshOnHistoryMiss: false } };
	const init = loadFunction('initProviderTaskNavigation', {
		document: state.document,
		htmx,
	});
	init();
	assert.equal(htmx.config.refreshOnHistoryMiss, true);

	htmx.config.refreshOnHistoryMiss = false;
	const detail = loadFunction('initProviderTaskNavigation', {
		document: {
			...state.document,
			getElementById: (id) =>
				id === 'ran-booster-provider-profile-region'
					? { querySelector: () => ({}) }
					: null,
		},
		htmx,
	});
	detail();
	assert.equal(htmx.config.refreshOnHistoryMiss, true);

	htmx.config.refreshOnHistoryMiss = false;
	const absent = loadFunction('initProviderTaskNavigation', {
		document: { getElementById: () => null },
		htmx,
	});
	absent();
	assert.equal(htmx.config.refreshOnHistoryMiss, false);
});

test('provider task modifiers preserve native defaults without bypassing same-node cancellation', () => {
	for (const modifier of ['ctrlKey', 'metaKey', 'shiftKey']) {
		const state = fixture();
		const init = loadFunction('initProviderTaskNavigation', {
			document: state.document,
			window: {
				location: new URL('https://example.test/'),
				addEventListener() {},
				htmx: { process() {} },
			},
		});
		init();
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
			stopPropagation() {
				calls.push('stop');
			},
			stopImmediatePropagation() {
				calls.push('immediate');
			},
			preventDefault() {
				this.defaultPrevented = true;
			},
		};
		state.listeners.get('click')(event);
		assert.deepEqual(calls, ['stop']);
		assert.equal(event.defaultPrevented, false);
		// A later listener on the same node may still cancel its native action.
		event.preventDefault();
		assert.equal(event.defaultPrevented, true);
	}
});

test('ordinary, unrelated and no-HTMX provider clicks keep their existing path', () => {
	for (const scenario of [
		{ shifted: false, marked: true, htmx: true },
		{ shifted: true, marked: false, htmx: true },
		{ shifted: true, marked: true, htmx: false },
	]) {
		const state = fixture();
		const init = loadFunction('initProviderTaskNavigation', {
			document: state.document,
			window: {
				location: new URL('https://example.test/'),
				addEventListener() {},
				htmx: scenario.htmx ? { process() {} } : undefined,
			},
		});
		init();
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
	const state = fixture();
	let reloads = 0;
	const listeners = new Map();
	const location = {
		href: 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=push-to-deploy',
		reload() {
			reloads++;
		},
	};
	const init = loadFunction('initProviderTaskNavigation', {
		document: state.document,
		htmx: { config: {} },
		window: {
			location,
			addEventListener: (name, fn) => listeners.set(name, fn),
		},
		CustomEvent: TestCustomEvent,
		initProviderRepositoryFilter() {},
	});
	init();
	const pop = (entry) => listeners.get('popstate')({ state: entry });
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

test('provider navigation initializes without htmx or its config', () => {
	const state = fixture();
	for (const htmx of [undefined, {}]) {
		const init = loadFunction('initProviderTaskNavigation', {
			document: state.document,
			htmx,
		});
		assert.doesNotThrow(init);
	}
});

test('provider task requests expose progress and notify swapped controls', () => {
	const state = fixture();
	const calls = [];
	const init = loadFunction('initProviderTaskNavigation', {
		CustomEvent: TestCustomEvent,
		document: state.document,
		initProviderRepositoryFilter(root) {
			calls.push(['repositories', root]);
		},
	});

	init();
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
});

test('committed navigation delegates to the shared navigation owner before focus without a second writer', () => {
	for (const handled of [true, false]) {
		const state = fixture();
		const focused = [];
		const live = { focus: () => focused.push('focus') };
		let nativeWrites = 0;
		state.region.querySelectorAll = () => {
			nativeWrites++;
			return [];
		};
		const calls = [];
		const init = loadFunction('initProviderTaskNavigation', {
			CustomEvent: TestCustomEvent,
			document: state.document,
			initProviderRepositoryFilter() {},
			window: {
				location: new URL('https://example.test/?panel=repositories'),
				addEventListener() {},
				ranBoosterUI: {
					setNavigationCurrent(region, task) {
						calls.push([region, task]);
						focused.push('commit');
						return handled ? live : null;
					},
				},
			},
		});
		init();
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
});

test('repository task swaps restore focus when HTMX reports the swapped region as elt', () => {
	const state = fixture();
	const init = loadFunction('initProviderTaskNavigation', {
		CustomEvent: TestCustomEvent,
		document: state.document,
		initProviderRepositoryFilter() {},
	});

	state.setActiveRepositoryTab(state.repositoryTab);
	init();
	const target = { id: 'ran-booster-provider-profile-region' };
	const link = {
		closest: (selector) =>
			selector === '.ran-booster-repository-detail__tabs',
	};
	const detail = { target, elt: link, requestConfig: { elt: link }, xhr: {} };
	state.listeners.get('htmx:beforeRequest')({ detail });
	state.listeners.get('htmx:afterSwap')({
		detail: { ...detail, elt: target },
	});

	assert.deepEqual(state.repositoryTab.focusOptions, { preventScroll: true });
	assert.equal(state.current.focusOptions, null);
});

test('provider task request failures retain the view and expose its alert', () => {
	const state = fixture();
	const init = loadFunction('initProviderTaskNavigation', {
		CustomEvent: TestCustomEvent,
		document: state.document,
		initProviderRepositoryFilter() {},
	});

	init();
	const detail = { target: state.panel, xhr: {} };
	state.listeners.get('htmx:beforeRequest')({ detail });
	state.listeners.get('htmx:sendError')({ detail });

	assert.equal(state.attributes.has('aria-busy'), false);
	assert.equal(state.progress.hidden, true);
	assert.equal(state.error.hidden, false);
	assert.deepEqual(state.error.focusOptions, { preventScroll: true });
	assert.deepEqual(state.error.scrollOptions, { block: 'nearest' });
});

test('only the owning provider request can clear progress or report failure', () => {
	const state = fixture();
	const init = loadFunction('initProviderTaskNavigation', {
		CustomEvent: TestCustomEvent,
		document: state.document,
		initProviderRepositoryFilter() {},
	});
	init();
	const oldRequest = { target: state.panel, xhr: {} };
	const newRequest = { target: state.panel, xhr: {} };
	state.listeners.get('htmx:beforeRequest')({ detail: oldRequest });
	state.listeners.get('htmx:beforeRequest')({ detail: newRequest });
	state.listeners.get('htmx:sendError')({ detail: oldRequest });
	state.listeners.get('htmx:afterRequest')({ detail: oldRequest });
	state.listeners.get('htmx:afterSwap')({ detail: oldRequest });
	assert.equal(state.progress.hidden, false);
	assert.equal(state.error.hidden, true);
	state.listeners.get('htmx:afterRequest')({ detail: newRequest });
	assert.equal(state.progress.hidden, true);
	assert.equal(state.attributes.has('aria-busy'), false);
});

test('provider repository filter formats contextual plural translations in JavaScript', () => {
	const listeners = new Map();
	const input = {
		dataset: {},
		value: '',
		addEventListener(name, listener) {
			listeners.set(name, listener);
		},
	};
	const count = { textContent: '' };
	const rows = [
		{
			hidden: false,
			getAttribute() {
				return 'first';
			},
		},
		{
			hidden: false,
			getAttribute() {
				return 'second';
			},
		},
	];
	const root = {
		querySelector(selector) {
			return selector.includes('filter') ? input : count;
		},
		querySelectorAll() {
			return rows;
		},
	};
	const calls = [];
	const filter = loadFunction('initProviderRepositoryFilter', {
		document: root,
		wp: {
			i18n: {
				_nx(single, plural, visible, context, domain) {
					calls.push([single, plural, visible, context, domain]);
					return visible === 1
						? '%d dépôt affiché'
						: '%d dépôts affichés';
				},
				sprintf(template, visible) {
					return template.replace('%d', String(visible));
				},
			},
		},
	});

	filter(root);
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

// A provider or repository tab swap whose 200 response may lack its region.
function regionGuardFixture() {
	const state = fixture();
	const assigned = [];
	const snapshots = [];
	const init = loadFunction('initProviderTaskNavigation', {
		CustomEvent: TestCustomEvent,
		DOMParser: class {
			parseFromString(html) {
				return {
					getElementById: (id) =>
						html.includes(`id="${id}"`) ? {} : null,
				};
			}
		},
		document: state.document,
		initProviderRepositoryFilter() {},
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
	init();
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

const taskHref =
	'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories';
const repositoryHref =
	'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&repository=acme%2Fsite&view=branch';

test('a lapsed session sends a provider or repository tab to its own link, never the response URL', () => {
	const { assigned, link, snapshots, state, swap } = regionGuardFixture();
	const taskTab = link(taskHref, null);
	const repositoryTab = link(
		repositoryHref,
		'.ran-booster-repository-detail__tabs'
	);
	const profileRegion = { id: 'ran-booster-provider-profile-region' };

	// The login form alone, served from another origin, proves a login page.
	const byForm = swap(
		state.panel,
		taskTab,
		'<form id="loginform"></form>',
		'https://attacker.example/landing'
	);
	// A login page reached by redirect is known by its path alone.
	const byPath = swap(
		profileRegion,
		repositoryTab,
		'<p>Sign in</p>',
		'https://attacker.example/wp-login.php?reauth=1'
	);
	// A control in the panel without a link of its own reloads this page.
	const byControl = swap(
		state.panel,
		{ closest: () => ({}), getAttribute: () => null },
		'<form id="loginform"></form>',
		'https://example.test/wp-login.php'
	);

	for (const event of [byForm, byPath, byControl]) {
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

test('a provider or repository tab 200 without its region keeps the view and shows its alert', () => {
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
});

test('a provider or repository tab 200 holding its region still swaps', () => {
	const { assigned, link, snapshots, state, swap } = regionGuardFixture();
	const profileRegion = { id: 'ran-booster-provider-profile-region' };
	const task = swap(
		state.panel,
		link(taskHref, null),
		'<section id="ran-booster-provider-task-panel"></section>',
		taskHref
	);
	const repository = swap(
		profileRegion,
		link(repositoryHref, '.ran-booster-repository-detail__tabs'),
		'<div id="ran-booster-provider-profile-region"></div>',
		repositoryHref
	);

	for (const event of [task, repository]) {
		assert.equal(event.detail.shouldSwap, true);
		assert.equal(event.defaultPrevented, false);
	}
	assert.deepEqual(snapshots, [state.panel, profileRegion]);
	assert.deepEqual(assigned, []);
	assert.equal(state.error.hidden, true);
});

// A swap target that keeps its own listeners, as HTMX fires a late response's
// events only on its detached target.
function swapTarget(id) {
	const listeners = [];
	return {
		id,
		isConnected: true,
		addEventListener(name, handler) {
			listeners.push({ name, handler });
		},
		fire(event) {
			listeners
				.filter((listener) => listener.name === 'htmx:beforeSwap')
				.forEach((listener) => listener.handler(event));
		},
	};
}

// HTMX's beforeSwap reaches document only while the target is connected.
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

test('a superseded provider or repository response never swaps, in either completion order', () => {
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
				const request = (target, elt, serverResponse, url) => ({
					target,
					elt,
					requestConfig: { elt },
					serverResponse,
					shouldSwap: true,
					xhr: { responseURL: url },
				});
				// The repository tab is chosen, then a provider task tab: the
				// two strips sync separately, so both stay in flight.
				const older = request(
					profileRegion,
					link(
						repositoryHref,
						'.ran-booster-repository-detail__tabs'
					),
					response,
					responseURL
				);
				const newer = request(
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
});

test('a repository tab 200 without its region shows the repository alert, not the provider one', () => {
	const { assigned, state, swap } = regionGuardFixture();
	const repositoryError = {
		hidden: true,
		focusOptions: null,
		focus(options) {
			this.focusOptions = options;
		},
		scrollIntoView() {},
	};
	const detail = {
		querySelector: (selector) =>
			selector === '[data-ran-booster-provider-task-error]'
				? repositoryError
				: null,
	};
	const repositoryTab = {
		closest: (selector) =>
			({
				'.ran-booster-repository-detail__tabs': {},
				'.ran-booster-repository-detail': detail,
			})[selector] ?? null,
		getAttribute: (name) => (name === 'href' ? repositoryHref : null),
	};
	const event = swap(
		{ id: 'ran-booster-provider-profile-region' },
		repositoryTab,
		'<p>Request blocked</p>',
		repositoryHref
	);

	assert.equal(event.detail.shouldSwap, false);
	assert.deepEqual(assigned, []);
	assert.equal(repositoryError.hidden, false);
	assert.deepEqual(repositoryError.focusOptions, { preventScroll: true });
	assert.equal(state.error.hidden, true);
	assert.equal(state.error.focusOptions, null);

	// The next repository tab choice hides the repository alert again.
	state.listeners.get('htmx:beforeRequest')({
		detail: {
			target: { id: 'ran-booster-provider-profile-region' },
			elt: repositoryTab,
			requestConfig: { elt: repositoryTab },
			xhr: {},
		},
	});
	assert.equal(repositoryError.hidden, true);
});

test('an unrelated swap is untouched while a provider task request is in flight', () => {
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
