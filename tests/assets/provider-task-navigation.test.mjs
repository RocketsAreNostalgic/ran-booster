// Behavioral and security tests for assets/ran-booster.js provider task navigation,
// HTMX region/login swap guards, request ownership, and repository filtering
// (happy-path aria-current and post-swap focus retention are covered by J10).
import assert from 'node:assert/strict';
import test from 'node:test';
import {
	loadFunction,
	makeEl,
	readAsset,
	TestCustomEvent,
} from './helpers.mjs';

const source = readAsset('ran-booster.js');
const PROFILE_ID = 'ran-booster-provider-profile-region';
const REPO_TABS = '.ran-booster-repository-detail__tabs';
const taskHref =
	'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories';
const repositoryHref =
	'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&repository=acme%2Fsite&view=branch';

const loadNavFn = (name, dependencies = {}) =>
	loadFunction(source, name, {
		window: {
			location: new URL(
				'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh'
			),
			addEventListener() {},
		},
		...dependencies,
	});

const makeRequestDetail = (target, elt, serverResponse, responseURL) => ({
	target,
	elt,
	requestConfig: { elt },
	serverResponse,
	shouldSwap: true,
	xhr: { responseURL },
});

const assertIdle = (state, label) => {
	assert.equal(state.region.hasAttribute('aria-busy'), false, label);
	assert.equal(state.progress.hidden, true, label);
};

const assertSwapAllowed = (event, allowed, label) => {
	assert.equal(event.detail.shouldSwap, allowed, label);
	assert.equal(event.defaultPrevented, !allowed, label);
};

function fixture() {
	const listeners = new Map();
	const progress = { hidden: true };
	const error = makeEl({
		hidden: true,
		scrollIntoView(options) {
			this.scrollOptions = options;
		},
	});
	const current = makeEl({
		dataset: { ranBoosterProviderTask: 'repositories' },
	});
	const other = makeEl(
		{ dataset: { ranBoosterProviderTask: 'push-to-deploy' } },
		{ 'aria-current': 'page' }
	);
	const panel = {
		dataset: { ranBoosterProviderTask: 'repositories' },
		id: 'ran-booster-provider-task-panel',
	};
	const repositoryTab = makeEl();
	let activeRepositoryTab = null;
	const dispatched = [];
	const region = makeEl({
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
			return selector === `${REPO_TABS} [aria-current="page"]`
				? activeRepositoryTab
				: null;
		},
		querySelectorAll: (selector) =>
			selector === '.ran-booster-provider-task-tab'
				? [current, other]
				: [],
	});
	const document = {
		addEventListener: (name, handler) => listeners.set(name, handler),
		getElementById: (id) => (id === region.id ? region : null),
	};
	return {
		current,
		dispatched,
		document,
		error,
		listeners,
		panel,
		progress,
		repositoryTab,
		region,
		fire: (type, detail) => listeners.get(type)({ detail }),
		setActiveRepositoryTab(tab) {
			activeRepositoryTab = tab;
		},
	};
}

function bootTaskNavigation(extraDeps = {}, prepare = null) {
	const state = fixture();
	prepare?.(state);
	loadNavFn('initProviderTaskNavigation', {
		CustomEvent: TestCustomEvent,
		document: state.document,
		initProviderRepositoryFilter() {},
		...extraDeps,
	})();
	return state;
}

const swapTarget = (id) => makeEl({ id });

// HTMX's beforeSwap reaches document only while the target is connected; detached targets fire locally.
function deliver(state, detail) {
	const event = {
		defaultPrevented: false,
		detail,
		preventDefault() {
			this.defaultPrevented = true;
		},
	};
	if (detail.target.isConnected !== false) {
		state.listeners.get('htmx:beforeSwap')(event);
	}
	detail.target.fire?.('htmx:beforeSwap', event);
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
		const detail = makeRequestDetail(
			target,
			elt,
			serverResponse,
			responseURL
		);
		state.fire('htmx:beforeRequest', detail);
		const event = deliver(state, detail);
		state.fire('htmx:afterRequest', detail);
		return event;
	};
	return { assigned, link, snapshots, state, swap };
}

test('history misses reload only when provider navigation is present and init tolerates absent htmx', () => {
	const state = fixture();
	const htmx = { config: { refreshOnHistoryMiss: false } };
	for (const [doc, expected] of [
		[state.document, true],
		[
			{
				...state.document,
				getElementById: (id) =>
					id === PROFILE_ID ? { querySelector: () => ({}) } : null,
			},
			true,
		],
		[{ getElementById: () => null }, false],
	]) {
		htmx.config.refreshOnHistoryMiss = false;
		loadNavFn('initProviderTaskNavigation', { document: doc, htmx })();
		assert.equal(htmx.config.refreshOnHistoryMiss, expected);
	}
	for (const absentHtmx of [undefined, {}]) {
		assert.doesNotThrow(
			loadNavFn('initProviderTaskNavigation', {
				document: state.document,
				htmx: absentHtmx,
			})
		);
	}
});

test('provider task clicks honor modifiers without blocking ordinary, unrelated, or no-HTMX links', () => {
	const bootClicks = (hasHtmx) =>
		bootTaskNavigation({
			window: {
				location: new URL('https://example.test/'),
				addEventListener() {},
				htmx: hasHtmx ? { process() {} } : undefined,
			},
		});

	for (const modifier of ['ctrlKey', 'metaKey', 'shiftKey']) {
		const state = bootClicks(true);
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
		const state = bootClicks(scenario.htmx);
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
	const checkPop = (entry, expectedReloads) => {
		winListeners.get('popstate')({ state: entry });
		assert.equal(reloads, expectedReloads);
	};

	location.href += '#same-panel';
	checkPop(null, 0);
	location.href = location.href.replace(
		'panel=push-to-deploy',
		'panel=repositories'
	);
	checkPop({ htmx: true }, 0);
	const detail = { target: state.panel, xhr: {} };
	state.fire('htmx:beforeRequest', detail);
	state.fire('htmx:afterSwap', detail);
	checkPop({ idx: 0 }, 0);
	location.href = location.href.replace(
		'panel=repositories',
		'panel=push-to-deploy'
	);
	checkPop({ idx: 0 }, 1);
	location.href = location.href.replace('tab=gh', 'tab=overview');
	checkPop(null, 1);
});

test('provider task requests track progress, notify swapped controls, expose failure alerts, and isolate owners', () => {
	const calls = [];
	const state = bootTaskNavigation({
		initProviderRepositoryFilter: (root) =>
			calls.push(['repositories', root]),
	});
	const detail = { target: state.panel, xhr: {} };
	state.fire('htmx:beforeRequest', detail);
	assert.equal(state.region.getAttribute('aria-busy'), 'true');
	assert.equal(state.progress.hidden, false);

	state.fire('htmx:afterRequest', detail);
	state.fire('htmx:afterSwap', detail);
	assertIdle(state);
	assert.deepEqual(calls, [['repositories', state.region]]);
	assert.equal(state.dispatched[0].type, 'ran-booster:provider-tasks-ready');
	assert.equal(state.dispatched[0].detail.panel, state.panel);
	assert.equal(state.dispatched[0].detail.root, state.region);

	const failed = bootTaskNavigation();
	const failDetail = { target: failed.panel, xhr: {} };
	failed.fire('htmx:beforeRequest', failDetail);
	failed.fire('htmx:sendError', failDetail);
	assertIdle(failed);
	assert.equal(failed.error.hidden, false);
	assert.deepEqual(failed.error.focusOptions, { preventScroll: true });
	assert.deepEqual(failed.error.scrollOptions, { block: 'nearest' });

	const owned = bootTaskNavigation();
	const oldRequest = { target: owned.panel, xhr: {} };
	const newRequest = { target: owned.panel, xhr: {} };
	owned.fire('htmx:beforeRequest', oldRequest);
	owned.fire('htmx:beforeRequest', newRequest);
	for (const eventType of [
		'htmx:sendError',
		'htmx:afterRequest',
		'htmx:afterSwap',
	]) {
		owned.fire(eventType, oldRequest);
	}
	assert.equal(owned.progress.hidden, false);
	assert.equal(owned.error.hidden, true);
	owned.fire('htmx:afterRequest', newRequest);
	assertIdle(owned);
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
		state.fire('htmx:beforeRequest', oldRequest);
		state.fire('htmx:beforeRequest', detail);
		state.fire('htmx:afterSwap', oldRequest);
		assert.equal(calls.length, 0);
		state.fire('htmx:afterSwap', detail);
		assert.deepEqual(calls, [[state.region, 'repositories']]);
		assert.equal(nativeWrites, 0);
		assert.deepEqual(focused, handled ? ['commit', 'focus'] : ['commit']);
	}

	const repoState = bootTaskNavigation();
	repoState.setActiveRepositoryTab(repoState.repositoryTab);
	const target = { id: PROFILE_ID };
	const link = { closest: (selector) => selector === REPO_TABS };
	const detail = { target, elt: link, requestConfig: { elt: link }, xhr: {} };
	repoState.fire('htmx:beforeRequest', detail);
	repoState.fire('htmx:afterSwap', { ...detail, elt: target });
	assert.deepEqual(repoState.repositoryTab.focusOptions, {
		preventScroll: true,
	});
	assert.equal(repoState.current.focusOptions, null);
});

test('provider repository filter formats contextual plural translations in JavaScript', () => {
	const input = makeEl();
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
	loadNavFn('initProviderRepositoryFilter', {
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
			{ id: PROFILE_ID },
			link(repositoryHref, REPO_TABS),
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
	events.forEach((event) => assertSwapAllowed(event, false));
	assert.deepEqual(assigned, [
		taskHref,
		repositoryHref,
		'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=push-to-deploy',
	]);
	assert.deepEqual(snapshots, []);
	assert.equal(state.error.hidden, true);
	assertIdle(state);
});

test('provider and repository 200 swaps require their region, route alerts to the owning surface, and allow valid regions', () => {
	for (const [target, strip] of [
		[null, null],
		[{ id: PROFILE_ID }, REPO_TABS],
	]) {
		const { assigned, link, snapshots, state, swap } = regionGuardFixture();
		const event = swap(
			target || state.panel,
			link(taskHref, strip),
			'<html><body><p>Request blocked</p></body></html>',
			'https://example.test/wp-admin/admin.php?page=ran-booster'
		);
		assertSwapAllowed(event, false);
		assert.deepEqual(assigned, []);
		assert.deepEqual(snapshots, []);
		assertIdle(state);
		assert.equal(state.error.hidden, false);
		assert.deepEqual(state.error.focusOptions, { preventScroll: true });
	}

	const valid = regionGuardFixture();
	const profileRegion = { id: PROFILE_ID };
	for (const event of [
		valid.swap(
			valid.state.panel,
			valid.link(taskHref, null),
			'<section id="ran-booster-provider-task-panel"></section>',
			taskHref
		),
		valid.swap(
			profileRegion,
			valid.link(repositoryHref, REPO_TABS),
			`<div id="${PROFILE_ID}"></div>`,
			repositoryHref
		),
	]) {
		assertSwapAllowed(event, true);
	}
	assert.deepEqual(valid.snapshots, [valid.state.panel, profileRegion]);
	assert.deepEqual(valid.assigned, []);
	assert.equal(valid.state.error.hidden, true);

	const scoped = regionGuardFixture();
	const repositoryError = makeEl({ hidden: true, scrollIntoView() {} });
	const repoDetail = {
		querySelector: (selector) =>
			selector === '[data-ran-booster-provider-task-error]'
				? repositoryError
				: null,
	};
	const repositoryTab = {
		closest: (selector) =>
			({
				[REPO_TABS]: {},
				'.ran-booster-repository-detail': repoDetail,
			})[selector] ?? null,
		getAttribute: (name) => (name === 'href' ? repositoryHref : null),
	};
	assert.equal(
		scoped.swap(
			{ id: PROFILE_ID },
			repositoryTab,
			'<p>Request blocked</p>',
			repositoryHref
		).detail.shouldSwap,
		false
	);
	assert.equal(repositoryError.hidden, false);
	assert.deepEqual(repositoryError.focusOptions, { preventScroll: true });
	assert.equal(scoped.state.error.hidden, true);

	scoped.state.fire('htmx:beforeRequest', {
		target: { id: PROFILE_ID },
		elt: repositoryTab,
		requestConfig: { elt: repositoryTab },
		xhr: {},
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
				const profileRegion = swapTarget(PROFILE_ID);
				const panel = swapTarget('ran-booster-provider-task-panel');
				const older = makeRequestDetail(
					profileRegion,
					link(repositoryHref, REPO_TABS),
					response,
					responseURL
				);
				const newer = makeRequestDetail(
					panel,
					link(taskHref, null),
					'<section id="ran-booster-provider-task-panel"></section>',
					taskHref
				);
				state.fire('htmx:beforeRequest', older);
				state.fire('htmx:beforeRequest', newer);

				let late;
				if (!olderLast) {
					late = deliver(state, older);
				}
				const fresh = deliver(state, newer);
				state.fire('htmx:afterSwap', newer);
				if (olderLast) {
					profileRegion.isConnected = !detached;
					late = deliver(state, older);
				}
				state.fire('htmx:afterRequest', older);

				const label = `${responseURL} olderLast=${olderLast} detached=${detached}`;
				assertSwapAllowed(late, false, label);
				assertSwapAllowed(fresh, true, label);
				assert.deepEqual(snapshots, [panel], label);
				assert.deepEqual(assigned, [], label);
				assert.equal(state.error.hidden, true, label);
				assertIdle(state, label);
			}
		}
	}

	const { link, state } = regionGuardFixture();
	const taskElt = link(taskHref, null);
	state.fire('htmx:beforeRequest', {
		target: state.panel,
		elt: taskElt,
		requestConfig: { elt: taskElt },
		xhr: {},
	});
	const elt = {
		closest: (selector) =>
			selector === '#ran-booster-provider-tasks' ? state.region : null,
	};
	const mutation = makeRequestDetail(
		swapTarget('ran-booster-package-mutation-error'),
		elt,
		'<p>Saved</p>',
		''
	);
	state.fire('htmx:beforeRequest', mutation);
	const event = deliver(state, mutation);
	state.fire('htmx:afterRequest', mutation);
	assertSwapAllowed(event, true);
	assert.equal(state.region.getAttribute('aria-busy'), 'true');
});
