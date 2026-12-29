// Behavioral and security tests for assets/ran-booster.js provider task
// navigation, HTMX region/login swap guards, request ownership, and repository
// filter i18n (happy-path aria-current and post-swap focus retention are covered by J10).
import assert from 'node:assert/strict';
import test from 'node:test';
import {
	loadFunction,
	makeEl,
	makeEvent,
	readAsset,
	TestCustomEvent,
} from './helpers.mjs';

const source = readAsset('ran-booster.js');
const PROFILE_ID = 'ran-booster-provider-profile-region';
const REPO_TABS = '.ran-booster-repository-detail__tabs';
const BASE_URL =
	'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh';
const taskHref = `${BASE_URL}&panel=repositories`;
const repoHref = `${BASE_URL}&repository=acme%2Fsite&view=branch`;

const loadNavFn = (name, deps = {}) =>
	loadFunction(source, name, {
		window: { location: new URL(BASE_URL), addEventListener() {} },
		...deps,
	});

const makeDetail = (target, elt, serverResponse, responseURL) => ({
	target,
	elt,
	requestConfig: { elt },
	serverResponse,
	shouldSwap: true,
	xhr: { responseURL },
});

const assertIdle = (s, label) => {
	assert.equal(s.region.hasAttribute('aria-busy'), false, label);
	assert.equal(s.progress.hidden, true, label);
};

const assertSwap = (event, allowed, label) => {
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
	const panel = {
		dataset: { ranBoosterProviderTask: 'repositories' },
		id: 'ran-booster-provider-task-panel',
	};
	const repositoryTab = makeEl();
	let activeRepositoryTab = null;
	const region = makeEl({
		id: 'ran-booster-provider-tasks',
		querySelector(sel) {
			if (sel.includes('task-progress')) {
				return progress;
			}
			if (sel.includes('task-error')) {
				return error;
			}
			if (sel === '#ran-booster-provider-task-panel') {
				return panel;
			}
			return sel === `${REPO_TABS} [aria-current="page"]`
				? activeRepositoryTab
				: null;
		},
		querySelectorAll: (sel) =>
			sel === '.ran-booster-provider-task-tab' ? [current] : [],
	});
	const document = {
		addEventListener: (name, fn) => listeners.set(name, fn),
		getElementById: (id) => (id === region.id ? region : null),
	};
	return {
		current,
		document,
		error,
		listeners,
		panel,
		progress,
		repositoryTab,
		region,
		fire: (type, detail) => listeners.get(type)({ detail }),
		setActiveRepositoryTab: (tab) => (activeRepositoryTab = tab),
	};
}

function bootNav(extraDeps = {}, prepare = null) {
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

// HTMX's beforeSwap reaches document only while the target is connected; detached targets fire locally.
function deliver(state, detail) {
	const event = makeEvent({ detail });
	if (detail.target.isConnected !== false) {
		state.listeners.get('htmx:beforeSwap')(event);
	}
	detail.target.fire?.('htmx:beforeSwap', event);
	return event;
}

function guardFixture() {
	const assigned = [];
	const snapshots = [];
	const state = bootNav({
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
				href: `${BASE_URL}&panel=push-to-deploy#ran-booster-provider-tasks`,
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
		closest: (sel) => (sel === strip ? {} : null),
		getAttribute: (name) => (name === 'href' ? href : null),
	});
	const swap = (target, elt, html, responseURL) => {
		const detail = makeDetail(target, elt, html, responseURL);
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
		bootNav({
			window: {
				location: new URL('https://example.test/'),
				addEventListener() {},
				htmx: hasHtmx ? { process() {} } : undefined,
			},
		});

	for (const modifier of ['ctrlKey', 'metaKey', 'shiftKey']) {
		const state = bootClicks(true);
		const calls = [];
		const event = makeEvent({
			[modifier]: true,
			target: {
				closest(sel) {
					assert.equal(
						sel,
						'.ran-booster-provider-task-tabs[data-ran-booster-ui-navigation="thin"] a[href][hx-get][data-ran-booster-provider-task]'
					);
					return {};
				},
			},
			stopPropagation: () => calls.push('stop'),
			stopImmediatePropagation: () => calls.push('immediate'),
		});
		state.listeners.get('click')(event);
		assert.deepEqual(calls, ['stop']);
		assert.equal(event.defaultPrevented, false);
	}

	for (const [shifted, marked, htmx] of [
		[false, true, true],
		[true, false, true],
		[true, true, false],
	]) {
		const state = bootClicks(htmx);
		let stopped = false;
		state.listeners.get('click')({
			shiftKey: shifted,
			target: { closest: () => (marked ? {} : null) },
			stopPropagation: () => (stopped = true),
		});
		assert.equal(stopped, false);
	}
});

test('repeated provider traversal reloads an unmarked destination only when the rendered provider view differs', () => {
	let reloads = 0;
	const winListeners = new Map();
	const location = {
		href: `${BASE_URL}&panel=push-to-deploy`,
		reload: () => reloads++,
	};
	const state = bootNav({
		htmx: { config: {} },
		window: {
			location,
			addEventListener: (name, fn) => winListeners.set(name, fn),
		},
	});
	const checkPop = (entry, expected) => {
		winListeners.get('popstate')({ state: entry });
		assert.equal(reloads, expected);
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
	const state = bootNav({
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
	assert.equal(
		state.region.events[0].type,
		'ran-booster:provider-tasks-ready'
	);
	assert.equal(state.region.events[0].detail.panel, state.panel);
	assert.equal(state.region.events[0].detail.root, state.region);

	const failed = bootNav();
	const failDetail = { target: failed.panel, xhr: {} };
	failed.fire('htmx:beforeRequest', failDetail);
	failed.fire('htmx:sendError', failDetail);
	assertIdle(failed);
	assert.equal(failed.error.hidden, false);
	assert.deepEqual(failed.error.focusOptions, { preventScroll: true });
	assert.deepEqual(failed.error.scrollOptions, { block: 'nearest' });

	const owned = bootNav();
	const oldReq = { target: owned.panel, xhr: {} };
	const newReq = { target: owned.panel, xhr: {} };
	owned.fire('htmx:beforeRequest', oldReq);
	owned.fire('htmx:beforeRequest', newReq);
	for (const type of [
		'htmx:sendError',
		'htmx:afterRequest',
		'htmx:afterSwap',
	]) {
		owned.fire(type, oldReq);
	}
	assert.equal(owned.progress.hidden, false);
	assert.equal(owned.error.hidden, true);
	owned.fire('htmx:afterRequest', newReq);
	assertIdle(owned);
});

test('committed navigation delegates to the shared navigation owner and repository swaps restore focus', () => {
	for (const handled of [true, false]) {
		const focused = [];
		const live = { focus: () => focused.push('focus') };
		const calls = [];
		let nativeWrites = 0;
		const state = bootNav(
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
		const oldReq = { target: state.panel, xhr: {} };
		const detail = { target: state.panel, xhr: {} };
		state.fire('htmx:beforeRequest', oldReq);
		state.fire('htmx:beforeRequest', detail);
		state.fire('htmx:afterSwap', oldReq);
		assert.equal(calls.length, 0);
		state.fire('htmx:afterSwap', detail);
		assert.deepEqual(calls, [[state.region, 'repositories']]);
		assert.equal(nativeWrites, 0);
		assert.deepEqual(focused, handled ? ['commit', 'focus'] : ['commit']);
	}

	const repoState = bootNav();
	repoState.setActiveRepositoryTab(repoState.repositoryTab);
	const target = { id: PROFILE_ID };
	const link = { closest: (sel) => sel === REPO_TABS };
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
		querySelector: (sel) => (sel.includes('filter') ? input : count),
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
				sprintf: (tpl, visible) => tpl.replace('%d', String(visible)),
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
	const { assigned, link, snapshots, state, swap } = guardFixture();
	const events = [
		swap(
			state.panel,
			link(taskHref, null),
			'<form id="loginform"></form>',
			'https://attacker.example/landing'
		),
		swap(
			{ id: PROFILE_ID },
			link(repoHref, REPO_TABS),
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
	events.forEach((event) => assertSwap(event, false));
	assert.deepEqual(assigned, [
		taskHref,
		repoHref,
		`${BASE_URL}&panel=push-to-deploy`,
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
		const { assigned, link, snapshots, state, swap } = guardFixture();
		const event = swap(
			target || state.panel,
			link(taskHref, strip),
			'<html><body><p>Request blocked</p></body></html>',
			'https://example.test/wp-admin/admin.php?page=ran-booster'
		);
		assertSwap(event, false);
		assert.deepEqual(assigned, []);
		assert.deepEqual(snapshots, []);
		assertIdle(state);
		assert.equal(state.error.hidden, false);
		assert.deepEqual(state.error.focusOptions, { preventScroll: true });
	}

	const valid = guardFixture();
	const profileRegion = { id: PROFILE_ID };
	assertSwap(
		valid.swap(
			valid.state.panel,
			valid.link(taskHref, null),
			'<section id="ran-booster-provider-task-panel"></section>',
			taskHref
		),
		true
	);
	assertSwap(
		valid.swap(
			profileRegion,
			valid.link(repoHref, REPO_TABS),
			`<div id="${PROFILE_ID}"></div>`,
			repoHref
		),
		true
	);
	assert.deepEqual(valid.snapshots, [valid.state.panel, profileRegion]);
	assert.deepEqual(valid.assigned, []);
	assert.equal(valid.state.error.hidden, true);

	const scoped = guardFixture();
	const repoError = makeEl({ hidden: true, scrollIntoView() {} });
	const repoDetail = {
		querySelector: (sel) =>
			sel === '[data-ran-booster-provider-task-error]' ? repoError : null,
	};
	const repoTab = {
		closest: (sel) =>
			({ [REPO_TABS]: {}, '.ran-booster-repository-detail': repoDetail })[
				sel
			] ?? null,
		getAttribute: (name) => (name === 'href' ? repoHref : null),
	};
	assert.equal(
		scoped.swap(
			{ id: PROFILE_ID },
			repoTab,
			'<p>Request blocked</p>',
			repoHref
		).detail.shouldSwap,
		false
	);
	assert.equal(repoError.hidden, false);
	assert.deepEqual(repoError.focusOptions, { preventScroll: true });
	assert.equal(scoped.state.error.hidden, true);

	scoped.state.fire('htmx:beforeRequest', {
		target: { id: PROFILE_ID },
		elt: repoTab,
		requestConfig: { elt: repoTab },
		xhr: {},
	});
	assert.equal(repoError.hidden, true);
});

test('a superseded provider or repository response never swaps and unrelated swaps stay untouched', () => {
	const invalid = [
		['<form id="loginform"></form>', 'https://example.test/wp-login.php'],
		['<p>Request blocked</p>', 'https://example.test/wp-admin/'],
	];
	for (const [response, responseURL] of invalid) {
		for (const olderLast of [false, true]) {
			for (const detached of olderLast ? [false, true] : [false]) {
				const { assigned, link, snapshots, state } = guardFixture();
				const profileRegion = makeEl({ id: PROFILE_ID });
				const panel = makeEl({ id: 'ran-booster-provider-task-panel' });
				const older = makeDetail(
					profileRegion,
					link(repoHref, REPO_TABS),
					response,
					responseURL
				);
				const newer = makeDetail(
					panel,
					link(taskHref, null),
					'<section id="ran-booster-provider-task-panel"></section>',
					taskHref
				);
				state.fire('htmx:beforeRequest', older);
				state.fire('htmx:beforeRequest', newer);

				let late = olderLast ? null : deliver(state, older);
				const fresh = deliver(state, newer);
				state.fire('htmx:afterSwap', newer);
				if (olderLast) {
					profileRegion.isConnected = !detached;
					late = deliver(state, older);
				}
				state.fire('htmx:afterRequest', older);

				const label = `${responseURL} olderLast=${olderLast} detached=${detached}`;
				assertSwap(late, false, label);
				assertSwap(fresh, true, label);
				assert.deepEqual(snapshots, [panel], label);
				assert.deepEqual(assigned, [], label);
				assert.equal(state.error.hidden, true, label);
				assertIdle(state, label);
			}
		}
	}

	const { link, state } = guardFixture();
	const taskElt = link(taskHref, null);
	state.fire('htmx:beforeRequest', {
		target: state.panel,
		elt: taskElt,
		requestConfig: { elt: taskElt },
		xhr: {},
	});
	const mutation = makeDetail(
		makeEl({ id: 'ran-booster-package-mutation-error' }),
		{
			closest: (sel) =>
				sel === '#ran-booster-provider-tasks' ? state.region : null,
		},
		'<p>Saved</p>',
		''
	);
	state.fire('htmx:beforeRequest', mutation);
	const event = deliver(state, mutation);
	state.fire('htmx:afterRequest', mutation);
	assertSwap(event, true);
	assert.equal(state.region.getAttribute('aria-busy'), 'true');
});
