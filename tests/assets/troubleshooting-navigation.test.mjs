import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import { createRepositoryNavigationBridge } from '../../scripts/ui-navigation.js';

const regionId = 'ran-booster-troubleshooting-diagnostics-region';
const source = fs.readFileSync(
	new URL('../../assets/ran-booster.js', import.meta.url),
	'utf8'
);

function loadFunction(name, dependencies) {
	const start = source.indexOf(`\tfunction ${name}(`);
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
	return Function(
		...Object.keys(dependencies),
		`"use strict"; return (${source.slice(start, end)});`
	)(...Object.values(dependencies));
}

const tabHref =
	'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=logging';
const regionPage = `<section id="${regionId}"></section>`;

// One Troubleshooting region: a tab strip with a current tab, the progress
// status and error alert slots. Listeners added on the region itself are kept,
// because HTMX fires a late response's events only on its detached target.
function makeRegion() {
	const attributes = new Map();
	const targetListeners = [];
	const progress = { hidden: true };
	const error = {
		hidden: true,
		focus(options) {
			this.focusOptions = options;
		},
		scrollIntoView() {},
	};
	const currentTab = {
		focus(options) {
			this.focusOptions = options;
		},
	};
	const strip = {};
	const region = {
		id: regionId,
		isConnected: true,
		addEventListener(name, handler) {
			targetListeners.push({ name, handler });
		},
		dispatchEvent() {},
		querySelector(selector) {
			if (selector === '.ran-booster-troubleshooting__tabs') {
				return strip;
			}
			if (selector.includes('task-progress')) {
				return progress;
			}
			if (selector.includes('task-error')) {
				return error;
			}
			if (
				selector ===
				'.ran-booster-troubleshooting__tabs [aria-current="page"]'
			) {
				return currentTab;
			}
			return null;
		},
		querySelectorAll() {
			return [];
		},
		setAttribute(name, value) {
			attributes.set(name, value);
		},
		removeAttribute(name) {
			attributes.delete(name);
		},
	};
	// Dispatch on the region alone, as HTMX does for a detached target.
	const fire = (event) => {
		for (const listener of targetListeners) {
			if (listener.name === 'htmx:beforeSwap') {
				listener.handler(event);
			}
		}
	};
	const tabLink = {
		closest: (selector) =>
			selector === '.ran-booster-troubleshooting__tabs' ? strip : null,
		getAttribute: (name) => (name === 'href' ? tabHref : null),
	};
	return {
		attributes,
		currentTab,
		error,
		fire,
		progress,
		region,
		tabLink,
	};
}

function fixture() {
	const listeners = new Map();
	let live = makeRegion();
	const document = {
		addEventListener(name, handler) {
			listeners.set(name, [...(listeners.get(name) ?? []), handler]);
		},
		getElementById(id) {
			return id === regionId ? live.region : null;
		},
	};
	const emit = (name, event) =>
		(listeners.get(name) ?? []).forEach((handler) => handler(event));
	const state = {
		document,
		emit,
		form: { closest: () => null },
		listeners,
		// A swap replaces the region: the old node is detached.
		replace() {
			live.region.isConnected = false;
			const previous = live;
			live = makeRegion();
			Object.assign(state, live);
			return previous;
		},
	};
	Object.assign(state, live);
	return state;
}

function init(state, extra = {}, parsedShape = {}) {
	const navigation = [];
	const assigned = [];
	const windowListeners = new Map();
	const location = {
		href: `https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=installation`,
		assign(url) {
			assigned.push(url);
		},
		reload() {
			this.reloads = (this.reloads ?? 0) + 1;
		},
	};
	const htmx = { config: {} };
	loadFunction('initProviderTaskNavigation', {
		CustomEvent: class {
			constructor(type, options) {
				this.type = type;
				this.detail = options.detail;
			}
		},
		DOMParser: class {
			parseFromString(html) {
				const region =
					!parsedShape.missingRegion &&
					html.includes(`id="${regionId}"`)
						? { tagName: parsedShape.tagName ?? 'SECTION' }
						: null;
				const standalone =
					parsedShape.singleBodyRegion ?? html.trim() === regionPage;
				return {
					getElementById(id) {
						if (id === regionId) {
							return region;
						}
						return html.includes(`id="${id}"`) ? {} : null;
					},
					head: { childElementCount: parsedShape.headElements ?? 0 },
					body: {
						childNodes: standalone
							? [
									region,
									...(parsedShape.trailingComments ?? []).map(
										(data) => ({
											nodeName: '#comment',
											data,
										})
									),
								]
							: [{}],
						firstElementChild: standalone ? region : {},
					},
				};
			}
		},
		document: state.document,
		htmx,
		initProviderRepositoryFilter() {},
		window: {
			location,
			addEventListener: (name, fn) => windowListeners.set(name, fn),
			htmx: { process() {} },
			ranBoosterUI: {
				repositoryNavigation: {
					snapshot(region) {
						navigation.push(['snapshot', region]);
						return 'old-indicator';
					},
					transfer(region, previous) {
						navigation.push(['transfer', region, previous]);
					},
				},
			},
		},
		...extra,
	})();
	return { assigned, htmx, location, navigation, windowListeners };
}

function request(state, elt, response = regionPage, responseURL = tabHref) {
	return {
		target: state.region,
		elt,
		requestConfig: { elt },
		serverResponse: response,
		shouldSwap: true,
		xhr: { responseURL },
	};
}

// HTMX's beforeSwap: document listeners see it only while the target is
// connected; listeners on the target always do.
function beforeSwap(state, owner, detail) {
	const event = {
		defaultPrevented: false,
		detail,
		preventDefault() {
			this.defaultPrevented = true;
		},
	};
	if (owner.region.isConnected) {
		state.emit('htmx:beforeSwap', event);
	}
	owner.fire(event);
	return event;
}

function swap(state, elt) {
	const detail = request(state, elt);
	state.emit('htmx:beforeRequest', { detail });
	const busy = state.attributes.get('aria-busy');
	const progressShown = !state.progress.hidden;
	state.emit('htmx:beforeSwap', { detail });
	state.emit('htmx:afterSwap', { detail: { ...detail, elt: state.region } });
	return { busy, progressShown };
}

test('a Troubleshooting tab swap hands the sliding indicator over and focuses the new tab', () => {
	const state = fixture();
	const { navigation } = init(state);
	const { busy, progressShown } = swap(state, state.tabLink);

	assert.equal(busy, 'true');
	assert.equal(progressShown, true);
	assert.deepEqual(navigation, [
		['snapshot', state.region],
		['transfer', state.region, 'old-indicator'],
	]);
	assert.equal(state.attributes.has('aria-busy'), false);
	assert.equal(state.progress.hidden, true);
	assert.deepEqual(state.currentTab.focusOptions, { preventScroll: true });
});

test('the Diagnostics form swap of the same region is not tab navigation', () => {
	const state = fixture();
	const { navigation } = init(state);
	const { busy, progressShown } = swap(state, state.form);

	assert.equal(busy, undefined);
	assert.equal(progressShown, false);
	assert.deepEqual(navigation, []);
	assert.equal(state.currentTab.focusOptions, undefined);
	state.emit('htmx:responseError', {
		detail: { target: state.region, elt: state.form, xhr: {} },
	});
	assert.equal(state.error.hidden, true);
});

test('a tab response that lands after Run diagnostics replaced the region is not swapped or pushed', () => {
	const state = fixture();
	const { navigation } = init(state);
	const original = { ...state };
	const tab = request(state, state.tabLink);
	const post = request(state, state.form);
	state.emit('htmx:beforeRequest', { detail: post });
	state.emit('htmx:beforeRequest', { detail: tab });

	// Run diagnostics answers first and replaces the region.
	assert.equal(beforeSwap(state, original, post).defaultPrevented, false);
	state.replace();
	state.emit('htmx:afterSwap', { detail: { ...post, elt: state.region } });

	// The tab response now reaches only the detached region; cancelling it
	// also skips its hx-push-url, so the URL keeps naming Diagnostics.
	assert.equal(beforeSwap(state, original, tab).defaultPrevented, true);
	assert.deepEqual(navigation, []);
	assert.equal(state.attributes.has('aria-busy'), false);
	assert.equal(state.progress.hidden, true);
	assert.equal(state.error.hidden, true);

	// The next tab choice works normally.
	swap(state, state.tabLink);
	assert.equal(navigation.length, 2);
	assert.equal(state.progress.hidden, true);
});

test('a Run diagnostics response that lands after a tab swap is not swapped over the new view', () => {
	const state = fixture();
	const { navigation } = init(state);
	const original = { ...state };
	const post = request(state, state.form);
	const tab = request(state, state.tabLink);
	state.emit('htmx:beforeRequest', { detail: post });
	state.emit('htmx:beforeRequest', { detail: tab });

	// The tab answers first, swaps and pushes its URL.
	assert.equal(beforeSwap(state, original, tab).defaultPrevented, false);
	state.replace();
	state.emit('htmx:afterSwap', { detail: { ...tab, elt: state.region } });
	assert.deepEqual(navigation[0], ['snapshot', original.region]);
	assert.equal(state.attributes.has('aria-busy'), false);
	assert.equal(state.progress.hidden, true);

	// The late Diagnostics response must not replace the chosen view.
	assert.equal(beforeSwap(state, original, post).defaultPrevented, true);
	assert.deepEqual(state.currentTab.focusOptions, { preventScroll: true });
});

test('a lapsed session sends a tab choice to the login page without swapping', () => {
	const state = fixture();
	const { assigned, navigation } = init(state);
	const detail = request(
		state,
		state.tabLink,
		'<form id="loginform"></form>',
		'https://example.test/wp-login.php?redirect_to=x&reauth=1'
	);
	state.emit('htmx:beforeRequest', { detail });
	state.emit('htmx:beforeSwap', { detail });

	assert.equal(detail.shouldSwap, false);
	assert.deepEqual(assigned, [tabHref]);
	assert.deepEqual(navigation, []);
	assert.equal(state.error.hidden, true);
	assert.equal(state.attributes.has('aria-busy'), false);
	assert.equal(state.progress.hidden, true);
});

test('a 200 response without the region keeps the view and shows its alert', () => {
	const state = fixture();
	const { assigned, navigation } = init(state);
	const detail = request(state, state.tabLink, '<p>Unexpected</p>');
	state.emit('htmx:beforeRequest', { detail });
	state.emit('htmx:beforeSwap', { detail });
	state.emit('htmx:afterRequest', { detail });

	assert.equal(detail.shouldSwap, false);
	assert.deepEqual(assigned, []);
	assert.deepEqual(navigation, []);
	assert.equal(state.attributes.has('aria-busy'), false);
	assert.equal(state.progress.hidden, true);
	assert.equal(state.error.hidden, false);
	assert.deepEqual(state.error.focusOptions, { preventScroll: true });
});

// Run diagnostics posts from its enhanced-mutation form into the region.
function diagnosticsPost(response, responseURL, parsedShape) {
	const state = fixture();
	const triggered = [];
	const htmx = {
		config: {},
		trigger: (elt, name, detail) => triggered.push({ elt, name, detail }),
	};
	const context = init(state, { htmx }, parsedShape);
	context.location.href =
		'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=diagnostics#ran-booster-run-diagnostics-heading';
	const form = {
		closest: (selector) =>
			selector === 'form[data-ran-booster-enhanced-mutation]'
				? form
				: null,
		getAttribute: () => null,
	};
	const detail = request(state, form, response, responseURL);
	state.emit('htmx:beforeRequest', { detail });
	const event = beforeSwap(state, state, detail);
	if (detail.shouldSwap && !event.defaultPrevented) {
		state.replace();
	}
	return { ...context, event, form, state, triggered };
}

test('a lapsed session sends Run diagnostics to this page, never the response URL', () => {
	for (const [response, responseURL] of [
		['<form id="loginform"></form>', 'https://attacker.example/landing'],
		['<p>Sign in</p>', 'https://attacker.example/wp-login.php'],
	]) {
		const { assigned, event, navigation, triggered } = diagnosticsPost(
			response,
			responseURL
		);

		assert.equal(event.detail.shouldSwap, false);
		assert.equal(event.defaultPrevented, true);
		assert.deepEqual(assigned, [
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=diagnostics',
		]);
		assert.deepEqual(triggered, []);
		assert.deepEqual(navigation, []);
	}
});

test('a Run diagnostics 200 without the region keeps the view and fails through its form', () => {
	const { assigned, event, form, state, triggered } = diagnosticsPost(
		'<html><body><p>Request blocked</p></body></html>',
		'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting'
	);

	assert.equal(event.detail.shouldSwap, false);
	assert.equal(event.defaultPrevented, true);
	assert.deepEqual(assigned, []);
	// The form's own failure path clears its busy controls and shows its alert.
	assert.deepEqual(triggered, [
		{ elt: form, name: 'htmx:swapError', detail: event.detail },
	]);
	assert.equal(state.region.isConnected, true);
	// The tab strip's alert belongs to tab navigation and stays hidden.
	assert.equal(state.error.hidden, true);
});

test('a Run diagnostics 200 with the region inside a full page fails through its form', () => {
	const { assigned, event, form, triggered } = diagnosticsPost(
		`<!doctype html><html><body><main>${regionPage}</main></body></html>`
	);

	assert.equal(event.detail.shouldSwap, false);
	assert.equal(event.defaultPrevented, true);
	assert.deepEqual(assigned, []);
	assert.deepEqual(triggered, [
		{ elt: form, name: 'htmx:swapError', detail: event.detail },
	]);
});

// DOMParser supplies html, head and body for a fragment and normalizes these
// document wrappers away. Keep the parsed body identical for these cases.
for (const [description, response, headElements] of [
	[
		'a complete document with a doctype',
		`<!doctype html><html><head></head><body>${regionPage}</body></html>`,
		0,
	],
	[
		'a complete document without a doctype',
		` \n<!-- proxy response --><HTML><HEAD></HEAD><BODY>${regionPage}</BODY></HTML>`,
		0,
	],
	[
		'wrappers between comments',
		`<!--><html><head></head><body>${regionPage}</body></html><!-- proxy -->`,
		0,
	],
	['an empty head before the region', `<head></head>${regionPage}`, 0],
	['a body wrapper', `<body>${regionPage}</body>`, 0],
	[
		'a nonempty head before the region',
		`<head><title>Admin</title></head>${regionPage}`,
		1,
	],
	['a title before the region', `<title>Admin</title>${regionPage}`, 1],
	[
		'a meta element before the region',
		`<meta charset="UTF-8">${regionPage}`,
		1,
	],
	['trailing wrapper tags', `${regionPage}</BODY><!-- proxy --></HTML>`, 0],
	['a trailing opening html tag', `${regionPage}<html>`, 0],
	['a trailing closing html tag', `${regionPage}</html>`, 0],
	['a trailing doctype', `${regionPage}<!doctype html>`, 0],
]) {
	test(`a Run diagnostics 200 with ${description} fails through its form`, () => {
		const { assigned, event, form, state, triggered } = diagnosticsPost(
			response,
			undefined,
			{ singleBodyRegion: true, headElements }
		);

		assert.equal(event.detail.shouldSwap, false);
		assert.equal(event.defaultPrevented, true);
		assert.equal(state.region, event.detail.target);
		assert.deepEqual(assigned, []);
		assert.deepEqual(triggered, [
			{ elt: form, name: 'htmx:swapError', detail: event.detail },
		]);
	});
}

for (const [description, markup, parsedShape] of [
	[
		'escaped markup and surrounding comments',
		` \n<!-- <html> --><section id="${regionId}">Plain text &lt;html&gt;</section><!-- </body> --!>`,
		{ trailingComments: [' </body> '] },
	],
	[
		'a quoted attribute containing wrapper-shaped text',
		`<DIV id="${regionId}" data-description="<html>">Results</DIV >`,
		{ tagName: 'DIV' },
	],
	[
		'wrapper-shaped text in a textarea',
		`<section id="${regionId}"><textarea readonly><html> text</textarea></section>`,
		{},
	],
	[
		'a trailing comment containing a closing tag',
		`${regionPage}<!-- closing tag </section> --> <!-- second comment -->`,
		{ trailingComments: [' closing tag </section> ', ' second comment '] },
	],
]) {
	test(`a diagnostics region accepts ${description}`, () => {
		const { event, state, triggered } = diagnosticsPost(markup, undefined, {
			singleBodyRegion: true,
			...parsedShape,
		});

		assert.equal(event.detail.shouldSwap, true);
		assert.equal(event.defaultPrevented, false);
		assert.notEqual(state.region, event.detail.target);
		assert.deepEqual(triggered, []);
	});
}

test('unclosed comments do not extend a Diagnostics fragment', () => {
	const comment = ` ${'large comment '.repeat(65_536)} </section>`;
	for (const [response, parsedShape] of [
		[`<!--${comment}${regionPage}`, { missingRegion: true }],
		[
			`${regionPage}<!--${comment}`,
			{ singleBodyRegion: true, trailingComments: [comment] },
		],
	]) {
		const { event, form, state, triggered } = diagnosticsPost(
			response,
			undefined,
			parsedShape
		);

		assert.equal(event.detail.shouldSwap, false);
		assert.equal(event.defaultPrevented, true);
		assert.equal(state.region, event.detail.target);
		assert.deepEqual(triggered, [
			{ elt: form, name: 'htmx:swapError', detail: event.detail },
		]);
	}
});

test('a Run diagnostics 200 holding the region still swaps', () => {
	const { assigned, event, triggered } = diagnosticsPost(
		regionPage,
		'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting'
	);

	assert.equal(event.detail.shouldSwap, true);
	assert.equal(event.defaultPrevented, false);
	assert.deepEqual(assigned, []);
	assert.deepEqual(triggered, []);
});

test('a failed Troubleshooting tab request keeps the view and shows its alert', () => {
	const state = fixture();
	init(state);
	const detail = {
		target: state.region,
		requestConfig: { elt: state.tabLink },
		xhr: {},
	};
	state.emit('htmx:beforeRequest', { detail });
	state.emit('htmx:responseError', { detail });

	assert.equal(state.progress.hidden, true);
	assert.equal(state.error.hidden, false);
	assert.deepEqual(state.error.focusOptions, { preventScroll: true });
});

test('Troubleshooting enables history-miss refresh and reloads Back to another view', () => {
	const state = fixture();
	const { htmx, location, windowListeners } = init(state);
	assert.equal(htmx.config.refreshOnHistoryMiss, true);

	swap(state, state.tabLink);
	location.href = location.href.replace(
		'panel=installation',
		'panel=activity'
	);
	windowListeners.get('popstate')({ state: null });
	assert.equal(location.reloads, 1);
});

test('modified clicks on a Troubleshooting tab keep the browser default', () => {
	const state = fixture();
	init(state);
	for (const modifier of ['ctrlKey', 'metaKey', 'shiftKey']) {
		let stopped = false;
		state.emit('click', {
			[modifier]: true,
			target: {
				closest: (selector) =>
					selector ===
					'.ran-booster-troubleshooting__tabs a[href][hx-get]'
						? {}
						: null,
			},
			stopPropagation() {
				stopped = true;
			},
		});
		assert.equal(stopped, true, modifier);
	}
});

test('the shared bridge snapshots and transfers the Troubleshooting strip', () => {
	const roots = new Map();
	const bridge = createRepositoryNavigationBridge(roots);
	const calls = [];
	const track = (name) => ({
		isConnected: true,
		name,
	});
	const oldTrack = track('old');
	const newTrack = track('new');
	roots.set(oldTrack, {
		sectionNavigation: { snapshot: () => 'old-indicator' },
	});
	roots.set(newTrack, {
		sectionNavigation: {
			transfer: (previous) => calls.push(previous),
		},
	});
	const region = (host) => ({
		querySelector: (selector) =>
			selector
				.split(', ')
				.includes(
					'.ran-booster-troubleshooting__tabs > .ran-section-navigation'
				)
				? host
				: null,
	});

	assert.ok(
		bridge.selector
			.split(', ')
			.includes(
				'.ran-booster-repository-detail__tabs > .ran-section-navigation'
			)
	);
	// The provider task strip uses the same strip class but slides on its own.
	assert.ok(
		!bridge.selector
			.split(', ')
			.some((part) => part.startsWith('.ran-booster-provider-task-tabs'))
	);
	const previous = bridge.snapshot(region(oldTrack));
	bridge.transfer(region(newTrack), previous);
	assert.deepEqual(calls, ['old-indicator']);
});

test('Load older starts after a Troubleshooting swap and binds only once', () => {
	const documentListeners = new Map();
	let clickBindings = 0;
	let present = false;
	const loadOlder = {
		dataset: {},
		addEventListener(type) {
			if (type === 'click') {
				clickBindings += 1;
			}
		},
		getAttribute: () => null,
	};
	const root = {
		dataset: { ranBoosterActivityFilter: 'a'.repeat(64) },
		querySelector(selector) {
			return (
				{
					'[data-ran-booster-activity-list]': {},
					'[data-ran-booster-activity-load-older]': loadOlder,
				}[selector] ?? null
			);
		},
	};
	const region = { querySelector: () => null };
	const document = {
		readyState: 'complete',
		addEventListener(type, listener) {
			documentListeners.set(type, [
				...(documentListeners.get(type) ?? []),
				listener,
			]);
		},
		getElementById: () => null,
		querySelector(selector) {
			if (selector === '[data-ran-booster-activity]') {
				return present ? root : null;
			}
			return selector === `#${regionId}` ? region : null;
		},
		querySelectorAll: () => [],
	};
	const wp = {
		domReady(callback) {
			if (document.readyState === 'loading') {
				document.addEventListener('DOMContentLoaded', callback, {
					once: true,
				});
				return;
			}
			callback();
		},
		i18n: { __: (text) => text },
	};
	const context = {
		URL,
		document,
		htmx: { ajax() {} },
		window: { location: new URL('https://example.test/'), wp },
		wp,
	};
	context.globalThis = context;
	vm.runInNewContext(source, context);
	assert.equal(clickBindings, 0);

	// Installation -> Activity: the swapped region now holds Activity.
	present = true;
	const afterSwap = () =>
		documentListeners
			.get('htmx:afterSwap')
			.forEach((listener) =>
				listener({ detail: { target: { id: regionId } } })
			);
	afterSwap();
	assert.equal(clickBindings, 1);
	assert.equal(loadOlder.dataset.ranBoosterActivityAppendBound, 'true');
	afterSwap();
	assert.equal(clickBindings, 1);
});
