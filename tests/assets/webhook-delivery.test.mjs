import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-webhook-delivery.js', import.meta.url),
	'utf8'
);
const SECTION = '.ran-booster-repository-webhook-section';
const RESULT = SECTION + ' .ran-booster-repository-webhook-management__result';
const HISTORY = '[data-ran-booster-repository-summary]';
const PARTS = [
	SECTION + ' #ran-booster-repository-webhook-automation-heading',
	SECTION + ' [data-ran-booster-repository-webhook-state]',
	RESULT,
	HISTORY,
];
const LISTEN = 'data-ran-booster-webhook-listen';
const STATUS = 'https://example.test/wp-admin/admin-ajax.php?action=status';
const SETTLE = 'https://example.test/wp-admin/admin.php?page=ran-booster';
const LABEL = 'Listening for webhook delivery…';
const PENDING =
	'Webhook set up. Reload to check that its first delivery arrived.';
const DELIVERED = {
	ok: true,
	json: { success: true, data: { delivered: true } },
};

// A notice node: its attributes, its listening text and its place in the page.
function element(document, values, text, paragraphs = null) {
	const target = { textContent: text };
	const contentParagraphs = paragraphs
		? paragraphs.map((line) => ({ textContent: line }))
		: [target];
	const node = {
		isConnected: false,
		target,
		ownerDocument: document,
		getAttribute: (name) => values.get(name) ?? null,
		hasAttribute: (name) => values.has(name),
		setAttribute: (name, value) => values.set(name, String(value)),
		removeAttribute: (name) => values.delete(name),
		matches: () => false,
		closest: () => null,
		focus(options) {
			node.ownerDocument.focusedNodes.push({
				node,
				preventScroll: options?.preventScroll === true,
			});
			node.ownerDocument.activeElement = node;
		},
		querySelector(selector) {
			if (selector === '[data-ran-booster-webhook-listen-text]') {
				return target;
			}
			return selector === '[data-ran-booster-ui-notice-content]'
				? {
						textContent: ` ${contentParagraphs.map((p) => p.textContent).join(' ')} `,
						querySelector: (child) =>
							child === 'p' ? contentParagraphs[0] : null,
						querySelectorAll: (child) =>
							child === 'p' ? contentParagraphs : [],
					}
				: null;
		},
		contains: (other) => other === node,
		cloneNode: () =>
			element(
				document,
				new Map(values),
				target.textContent,
				paragraphs ? [...paragraphs] : null
			),
		replaceWith(other) {
			node.isConnected = false;
			other.isConnected = true;
			document.replaced.push([node, other]);
		},
	};
	return node;
}

function install({
	readyState = 'complete',
	feedbackShows = true,
	history = true,
	confirmAlreadyTaken = false,
	emitSwapEvents = false,
} = {}) {
	let clock = 0;
	let timerId = 0;
	const timers = [];
	const listeners = {};
	const windowListeners = {};
	const fetches = [];
	const responses = [];
	const swaps = [];
	const intents = [];
	const spoken = [];
	const spokenHosts = [];
	const pointers = [];
	const notices = [];
	const settledNotices = [];
	const focused = [];
	const cleanedUrls = [];
	const busyStatus = { textContent: 'Stale Set up busy message.' };
	const missing = new Set();
	const parts = new Map(
		PARTS.filter((part) => history || part !== HISTORY).map((part) => [
			part,
			{ part, contains: (node) => node?.inPart === part },
		])
	);
	const body = { tagName: 'BODY' };
	const document = {
		readyState,
		body,
		activeElement: null,
		replaced: [],
		focusedNodes: [],
		addEventListener: (name, callback) => {
			(listeners[name] ||= []).push(callback);
		},
		querySelector(selector) {
			if (selector === RESULT + ' [data-ran-booster-ui-notice]') {
				return parts.get(RESULT).notice ?? null;
			}
			if (selector === '[data-ran-booster-submit-busy-status]') {
				return busyStatus;
			}
			return parts.get(selector) ?? null;
		},
		querySelectorAll: (selector) => {
			if (selector === '[' + LISTEN + ']') {
				return notices.filter(
					(node) => node.isConnected && node.hasAttribute(LISTEN)
				);
			}
			if (selector === '[data-ran-booster-webhook-result]') {
				return settledNotices.filter(
					(node) =>
						node.isConnected &&
						node.hasAttribute('data-ran-booster-webhook-result')
				);
			}
			return [];
		},
	};
	const window = {
		wp: {
			domReady(callback) {
				if (document.readyState === 'loading') {
					document.addEventListener('DOMContentLoaded', callback, {
						once: true,
					});
					return;
				}
				callback();
			},
		},
		setTimeout(callback, delay) {
			timers.push({ id: ++timerId, at: clock + delay, delay, callback });
			return timerId;
		},
		clearTimeout(id) {
			const index = timers.findIndex((timer) => timer.id === id);
			if (index >= 0) {
				timers.splice(index, 1);
			}
		},
		addEventListener: (name, callback) => {
			(windowListeners[name] ||= []).push(callback);
		},
		fetch(url) {
			fetches.push({ url, at: clock });
			const next =
				responses.shift() ||
				(url === STATUS
					? {
							ok: true,
							json: { success: true, data: { delivered: false } },
						}
					: { ok: true, text: '<html></html>' });
			return Promise.resolve({
				ok: next.ok,
				json: async () => next.json,
				text: async () => next.text,
			});
		},
		DOMParser: class {
			parseFromString() {
				return {
					querySelector: (selector) =>
						PARTS.includes(selector) && !missing.has(selector)
							? { outerHTML: 'new ' + selector }
							: null,
				};
			}
		},
		htmx: {
			swap(current, html, spec) {
				swaps.push({ part: current.part, html, spec });
				if (current.part === RESULT) {
					const attrs = new Map([
						['data-ran-booster-ui-notice-intent', 'success'],
						[
							'data-feedback-key',
							'webhook_management_configured_pending_delivery',
						],
					]);
					if (confirmAlreadyTaken) {
						attrs.set('data-ran-booster-feedback-taken', '');
					}
					if (emitSwapEvents) {
						attrs.set('data-ran-booster-webhook-result', 'upsert');
					}
					const swappedNotice = {
						ownerDocument: document,
						getAttribute: (name) => attrs.get(name) ?? null,
						hasAttribute: (name) => attrs.has(name),
						removeAttribute: (name) => attrs.delete(name),
						closest: () => null,
						querySelector: (selector) =>
							selector === '[data-ran-booster-ui-notice-content]'
								? {
										textContent:
											'  Signed delivery received ',
										querySelector: () => ({
											textContent:
												'  Signed delivery received ',
										}),
										querySelectorAll: () => [
											{
												textContent:
													'  Signed delivery received ',
											},
										],
									}
								: null,
						setAttribute: (name, value) => {
							attrs.set(name, String(value));
							if (name === 'tabindex') {
								focused.push(['attribute', name, value]);
							}
						},
						focus: (options) =>
							focused.push([
								'focus',
								options ? { ...options } : options,
							]),
					};
					parts.get(RESULT).notice = swappedNotice;
					if (emitSwapEvents) {
						settledNotices.push(swappedNotice);
						(listeners['htmx:afterSwap'] || []).forEach((cb) =>
							cb({ detail: {} })
						);
						(listeners['htmx:load'] || []).forEach((cb) =>
							cb({
								detail: {
									elt: {
										matches: () => false,
										querySelectorAll: (sel) =>
											sel ===
											'[data-ran-booster-webhook-result]'
												? [swappedNotice]
												: [],
									},
								},
							})
						);
					}
				}
			},
		},
		ranBoosterNotice: {
			setIntent: (host, intent) => intents.push({ host, intent }),
		},
		ranBoosterAnnounce: (message, politeness = 'polite', host = null) => {
			spoken.push({ message, politeness });
			spokenHosts.push(host);
		},
		ranBoosterFeedback: {
			show(message, options) {
				pointers.push({
					message,
					options: options ? { ...options } : options,
				});
				return feedbackShows;
			},
			cleanResultUrl() {
				cleanedUrls.push(true);
			},
		},
	};
	const run = () =>
		vm.runInNewContext(source, {
			window,
			document,
			Date: { now: () => clock },
		});

	async function flush() {
		for (let i = 0; i < 20; i++) {
			await new Promise((resolve) => setImmediate(resolve));
		}
	}

	// Runs the next timer at its time, or at a later time when the tab held it.
	async function tick(lateBy = 0) {
		timers.sort((a, b) => a.at - b.at);
		const timer = timers.shift();
		assert.ok(timer, 'A check is scheduled.');
		clock = timer.at + lateBy;
		timer.callback();
		await flush();
		return timer;
	}

	function fire(name, detail = {}) {
		(listeners[name] || []).forEach((callback) => callback({ detail }));
	}

	function dispatch(name, event) {
		(listeners[name] || []).forEach((callback) => callback(event));
	}

	return {
		// A result notice as the panel view prints it while a delivery is awaited.
		add(attributes = {}, { text = PENDING, paragraphs = null } = {}) {
			const node = element(
				document,
				new Map(
					Object.entries({
						[LISTEN]: STATUS,
						'data-ran-booster-webhook-settle': SETTLE,
						'data-ran-booster-webhook-listen-label': LABEL,
						'data-ran-booster-ui-notice-intent': 'warning',
						...attributes,
					})
				),
				text,
				paragraphs
			);
			node.isConnected = true;
			notices.push(node);
			return node;
		},
		addSettled(
			attributes = {},
			{ text = PENDING, paragraphs = null } = {}
		) {
			const node = element(
				document,
				new Map(
					Object.entries({
						'data-ran-booster-webhook-result': 'validate',
						'data-ran-booster-ui-notice-intent': 'error',
						'data-feedback-key':
							'webhook_management_configuration_drift',
						...attributes,
					})
				),
				text,
				paragraphs
			);
			node.isConnected = true;
			settledNotices.push(node);
			return node;
		},
		// The waiting copy standing in for a notice, if one does.
		waiting: (node) =>
			document.replaced.find(([from]) => from === node)?.[1] ?? null,
		run,
		tick,
		flush,
		fire,
		dispatch,
		timers,
		listeners,
		windowListeners,
		fetches,
		responses,
		swaps,
		intents,
		spoken,
		spokenHosts,
		pointers,
		focused,
		cleanedUrls,
		busyStatus,
		missing,
		document,
		window,
	};
}

test('listening puts a waiting copy in the one waiting intent in place of the untouched notice', () => {
	const page = install();
	const node = page.add();
	page.run();
	const waiting = page.waiting(node);

	assert.ok(waiting);
	assert.equal(waiting.isConnected, true);
	assert.equal(waiting.target.textContent, LABEL);
	assert.deepEqual(page.intents, [{ host: waiting, intent: 'info' }]);
	// The server's notice is set aside as rendered, without its marker.
	assert.equal(node.isConnected, false);
	assert.equal(node.target.textContent, PENDING);
	assert.equal(
		node.getAttribute('data-ran-booster-ui-notice-intent'),
		'warning'
	);
	assert.equal(node.hasAttribute(LISTEN), false);
	assert.equal(page.timers.length, 1);
	assert.equal(page.timers[0].delay, 1000);
});

test('a result swapped in is claimed on the swap, before htmx settles and paints it', () => {
	const page = install();
	page.run();
	const node = page.add();
	page.fire('htmx:afterSwap');

	assert.equal(page.waiting(node)?.target.textContent, LABEL);
	assert.equal(page.timers.length, 1);
});

test('a page still parsing is claimed when the script runs, and only once', () => {
	const page = install({ readyState: 'loading' });
	const node = page.add();
	page.run();

	assert.ok(page.waiting(node));
	page.fire('DOMContentLoaded');
	assert.equal(page.document.replaced.length, 1);
	assert.equal(page.timers.length, 1);
});

test('no delivery: six record reads at 1, 2, 3, 5, 7 and 10 seconds, then the server notice returns with a warning pointer', async () => {
	const page = install();
	const node = page.add();
	page.run();
	const waiting = page.waiting(node);
	for (let i = 0; i < 6; i++) {
		await page.tick();
	}

	assert.deepEqual(
		page.fetches.map(({ url, at }) => [url, at]),
		[1000, 2000, 3000, 5000, 7000, 10000].map((at) => [STATUS, at])
	);
	assert.equal(page.timers.length, 0);
	// The notice comes back as the server rendered it, icon and all; it is never redrawn.
	assert.equal(node.isConnected, true);
	assert.equal(waiting.isConnected, false);
	assert.equal(node.target.textContent, PENDING);
	assert.deepEqual(page.intents, [{ host: waiting, intent: 'info' }]);
	assert.equal(page.pointers.length, 1);
	assert.equal(page.pointers[0].message, PENDING);
	assert.equal(page.pointers[0].options.intent, 'warning');
	assert.equal(page.pointers[0].options.target, node);
	// The host's pointer is silent, so the settled sentence is announced once here.
	assert.deepEqual(page.spoken, [{ message: PENDING, politeness: 'polite' }]);
	assert.deepEqual(page.swaps, []);
});

test('without a feedback host the settled pending sentence is announced once', async () => {
	const page = install({ feedbackShows: false });
	page.add();
	page.run();
	for (let i = 0; i < 6; i++) {
		await page.tick();
	}

	assert.deepEqual(page.spoken, [{ message: PENDING, politeness: 'polite' }]);
});

test('a hidden tab delays checks but never restarts the window', async () => {
	const page = install();
	page.add();
	page.run();
	// The first check runs four seconds late, as a throttled hidden tab would, so the missed slots are skipped.
	await page.tick(4000);

	assert.deepEqual(
		page.timers.map(({ at }) => at),
		[7000]
	);
	await page.tick();
	await page.tick();
	assert.deepEqual(
		page.fetches.map(({ at }) => at),
		[5000, 7000, 10000]
	);
	assert.equal(page.timers.length, 0);
	assert.equal(page.pointers.length, 1);
});

test('a check held past the window is the one late read, then the result settles', async () => {
	const page = install();
	const node = page.add();
	page.run();
	// Timers held for twenty seconds.
	await page.tick(19000);

	assert.deepEqual(
		page.fetches.map(({ at }) => at),
		[20000]
	);
	assert.equal(page.timers.length, 0);
	assert.equal(node.isConnected, true);
	assert.equal(page.pointers.length, 1);
});

test('a confirmed record renders the panel once, swaps every part and shows a success toast without double-announcing', async () => {
	const page = install();
	const node = page.add();
	page.responses.push(
		{ ok: true, json: { success: true, data: { delivered: false } } },
		DELIVERED
	);
	page.run();
	await page.tick();
	await page.tick();

	assert.deepEqual(
		page.fetches.map(({ url }) => url),
		[STATUS, STATUS, SETTLE]
	);
	assert.deepEqual(
		page.swaps.map(({ part, html }) => [part, html]),
		PARTS.map((part) => [part, 'new ' + part])
	);
	assert.equal(page.swaps[0].spec.swapStyle, 'outerHTML');
	assert.deepEqual(page.pointers, [
		{
			message: 'Signed delivery received',
			options: {
				intent: 'success',
				id: 'webhook_management_configured_pending_delivery',
			},
		},
	]);
	// SnackbarList speaks the success toast politely; ranBoosterAnnounce is not called twice.
	assert.deepEqual(page.spoken, []);
	assert.equal(page.busyStatus.textContent, '');
	assert.equal(page.timers.length, 0);
	// The swap replaced the result, so the server's pending notice is not put back.
	assert.equal(node.isConnected, false);
	// Focus was outside the replaced parts, so it stays where it was.
	assert.deepEqual(page.focused, []);
});

test('confirmed delivery falls back to ranBoosterAnnounce once when the feedback host cannot show', async () => {
	const page = install({ feedbackShows: false });
	page.add();
	page.responses.push(DELIVERED);
	page.run();
	await page.tick();

	assert.deepEqual(page.spoken, [
		{ message: 'Signed delivery received', politeness: 'polite' },
	]);
});

test('confirmed delivery skips duplicate toast when feedback consume already took the swapped notice', async () => {
	const page = install({ confirmAlreadyTaken: true });
	page.add();
	page.responses.push(DELIVERED);
	page.run();
	await page.tick();

	assert.deepEqual(page.pointers, []);
	assert.deepEqual(page.spoken, []);
});

test('a screen without the sidebar history swaps the other parts', async () => {
	const page = install({ history: false });
	page.add();
	page.missing.add(HISTORY);
	page.responses.push(DELIVERED);
	page.run();
	await page.tick();

	assert.deepEqual(
		page.swaps.map(({ part }) => part),
		PARTS.slice(0, 3)
	);
	assert.equal(page.pointers.length, 1);
	assert.equal(page.pointers[0].options.intent, 'success');
	assert.deepEqual(page.spoken, []);
});

test('focus inside a replaced part moves to the new result without scrolling', async () => {
	const page = install();
	page.add();
	page.document.activeElement = { inPart: PARTS[1] };
	page.responses.push(DELIVERED);
	page.run();
	await page.tick();

	assert.equal(page.swaps.length, 4);
	assert.deepEqual(page.focused, [
		['attribute', 'tabindex', '-1'],
		['focus', { preventScroll: true }],
	]);
	// Confirmed delivery still shows its success toast without double-announcing.
	assert.equal(page.pointers.length, 1);
	assert.equal(page.pointers[0].options.intent, 'success');
	assert.deepEqual(page.spoken, []);
});

test('leaving while a read is in flight ends quietly when it returns', async () => {
	const page = install();
	const node = page.add();
	let release;
	page.responses.push(DELIVERED);
	const fetch = page.window.fetch;
	page.window.fetch = (url) =>
		new Promise((resolve) => {
			release = () => resolve(fetch(url));
		});
	page.run();
	const tick = page.tick();
	await page.flush();
	page.windowListeners.pagehide.forEach((callback) => callback());
	release();
	await tick;

	assert.deepEqual(page.swaps, []);
	assert.deepEqual(page.pointers, []);
	assert.deepEqual(page.spoken, []);
	assert.equal(page.timers.length, 0);
	assert.equal(node.isConnected, true);
});

test('a failed status read stops at once with the server notice', async () => {
	for (const failure of [
		{ ok: false, json: { success: false } },
		{ ok: true, json: { success: false } },
	]) {
		const page = install();
		const node = page.add();
		page.responses.push(failure);
		page.run();
		await page.tick();

		assert.equal(page.fetches.length, 1);
		assert.equal(page.timers.length, 0);
		assert.equal(node.isConnected, true);
		assert.equal(page.pointers.length, 1);
	}
});

test('a settle render that fails or lacks a part keeps the server notice', async () => {
	for (const setup of [
		(page) => page.responses.push(DELIVERED, { ok: false, text: '' }),
		(page) => {
			page.responses.push(DELIVERED);
			page.missing.add(PARTS[1]);
		},
		(page) => {
			// The page shows the history card, but the render lacks it.
			page.responses.push(DELIVERED);
			page.missing.add(HISTORY);
		},
	]) {
		const page = install();
		const node = page.add();
		setup(page);
		page.run();
		await page.tick();

		assert.deepEqual(page.swaps, []);
		assert.equal(node.isConnected, true);
		assert.equal(page.pointers.length, 1);
	}
});

test('leaving the panel stops listening silently and puts the server notice back', async () => {
	for (const leave of [
		(page, node) =>
			page.fire('htmx:beforeCleanupElement', {
				elt: { contains: (other) => other === page.waiting(node) },
			}),
		(page) => page.fire('htmx:beforeHistorySave'),
		(page) =>
			page.windowListeners.pagehide.forEach((callback) => callback()),
	]) {
		const page = install();
		const node = page.add();
		page.run();
		leave(page, node);
		await page.flush();

		assert.equal(page.timers.length, 0);
		assert.equal(node.isConnected, true);
		assert.equal(node.target.textContent, PENDING);
		assert.deepEqual(page.pointers, []);
		assert.deepEqual(page.spoken, []);
	}
});

test('a result removed from the page stops at its next check without a read', async () => {
	const page = install();
	const node = page.add();
	page.run();
	page.waiting(node).isConnected = false;
	await page.tick();

	assert.deepEqual(page.fetches, []);
	assert.deepEqual(page.pointers, []);
});

test('only one result listens: a newer one replaces the earlier', async () => {
	const page = install();
	const first = page.add();
	page.run();
	const second = page.add();
	page.fire('htmx:load', {
		elt: { matches: () => false, querySelectorAll: () => [second] },
	});

	assert.equal(first.isConnected, true);
	assert.equal(page.waiting(second)?.target.textContent, LABEL);
	assert.equal(page.timers.length, 1);
	await page.tick();
	assert.equal(page.fetches.length, 1);
});

test('a page that loads or swaps again starts one listener', () => {
	const page = install();
	page.add();
	page.run();
	page.fire('htmx:afterSwap');
	page.fire('htmx:load', {
		elt: { matches: () => false, querySelectorAll: () => [] },
	});

	assert.equal(page.document.replaced.length, 1);
	assert.equal(page.timers.length, 1);
});

test('a multi-line Validate timeout uses its concise summary for the pointer instead of collapsing all lines', async () => {
	const page = install();
	const node = page.add(
		{
			'data-ran-booster-webhook-operation': 'validate',
			'data-feedback-summary':
				'Ping sent. Reload to check that it arrived.',
		},
		{
			text: 'Ping sent. Reload to check that it arrived.',
			paragraphs: [
				'Settings: Match',
				'Ping: Ping sent. Reload to check that it arrived.',
			],
		}
	);
	page.run();
	for (let i = 0; i < 6; i++) {
		await page.tick();
	}

	assert.equal(page.pointers.length, 1);
	assert.equal(
		page.pointers[0].message,
		'Ping sent. Reload to check that it arrived.'
	);
	assert.equal(page.pointers[0].options.target, node);
	assert.deepEqual(page.spoken, [
		{
			message:
				'Settings: Match Ping: Ping sent. Reload to check that it arrived.',
			politeness: 'polite',
		},
	]);
});

test('a swapped Validate failure clears stale busy text, announces once politely and focuses without scrolling', () => {
	const page = install();
	page.document.activeElement = page.document.body;
	page.run();
	const node = page.addSettled(
		{
			'data-ran-booster-webhook-result': 'validate',
			'data-ran-booster-ui-notice-intent': 'error',
			'data-feedback-key': 'webhook_management_configuration_drift',
			'data-feedback-summary':
				'The webhook settings on GitHub do not match this site. Repair it to update them.',
		},
		{
			paragraphs: [
				'Settings: The webhook settings on GitHub do not match this site. Repair it to update them.',
				'Ping: Skipped because the settings did not match.',
			],
		}
	);
	page.fire('htmx:afterSwap');

	assert.equal(page.busyStatus.textContent, '');
	assert.equal(page.document.activeElement, node);
	assert.equal(page.document.focusedNodes.length, 1);
	assert.equal(page.document.focusedNodes[0].node, node);
	assert.equal(page.document.focusedNodes[0].preventScroll, true);
	assert.equal(page.pointers.length, 1);
	assert.equal(
		page.pointers[0].message,
		'The webhook settings on GitHub do not match this site. Repair it to update them.'
	);
	assert.deepEqual(page.spoken, [
		{
			message:
				'Settings: The webhook settings on GitHub do not match this site. Repair it to update them. Ping: Skipped because the settings did not match.',
			politeness: 'polite',
		},
	]);
	// Re-scanning does not duplicate the announcement or toast.
	page.fire('htmx:afterSwap');
	assert.equal(page.pointers.length, 1);
	assert.equal(page.spoken.length, 1);
});

test('a redirect-delivered non-Validate failure announces once assertively and focuses without scrolling', () => {
	const page = install();
	page.document.activeElement = page.document.body;
	const node = page.addSettled(
		{
			'data-ran-booster-webhook-result': 'remove',
			'data-ran-booster-ui-notice-intent': 'error',
			'data-feedback-key': 'webhook_management_remove_outcome_unknown',
		},
		{
			paragraphs: [
				'Webhook management could not confirm whether the remote hook was removed.',
			],
		}
	);
	page.run();

	assert.equal(page.document.activeElement, node);
	assert.equal(page.document.focusedNodes.length, 1);
	assert.equal(page.document.focusedNodes[0].node, node);
	assert.equal(page.document.focusedNodes[0].preventScroll, true);
	assert.deepEqual(page.spoken, [
		{
			message:
				'Webhook management could not confirm whether the remote hook was removed.',
			politeness: 'assertive',
		},
	]);
	assert.deepEqual(page.spokenHosts, [node]);
});

test('background delivery confirmation preserves focus on an unrelated control even when htmx.swap emits swap events', async () => {
	const page = install({ emitSwapEvents: true });
	page.add();
	page.run();
	const unrelatedControl = {
		tagName: 'BUTTON',
		isConnected: true,
		inPart: null,
	};
	page.document.activeElement = unrelatedControl;
	page.responses.push(DELIVERED, { ok: true, text: '<html></html>' });
	await page.tick();

	assert.equal(page.document.activeElement, unrelatedControl);
	assert.deepEqual(page.focused, []);
	assert.equal(page.pointers.length, 1);
	assert.deepEqual(page.spoken, []);
});

function makeSelectField(page, id, message, value = '') {
	const span = { textContent: '' };
	const indicator = {
		id: id + '-error',
		hidden: true,
		querySelector: (selector) => (selector === 'span' ? span : null),
	};
	const attrs = new Map([
		['aria-describedby', id + '-hint'],
		['data-error-target', indicator.id],
		['data-error-message', message],
	]);
	let focusCount = 0;
	const select = {
		id,
		disabled: false,
		value,
		ownerDocument: page.document,
		getAttribute: (name) => attrs.get(name) ?? null,
		setAttribute: (name, next) => attrs.set(name, String(next)),
		removeAttribute: (name) => attrs.delete(name),
		focus() {
			focusCount += 1;
			page.document.activeElement = select;
		},
	};
	return { select, indicator, span, focusCount: () => focusCount };
}

test('submitting the webhook form without a management credential blocks submit, shows ValidityIndicator, focuses select, and clears on change', () => {
	const page = install();
	const cred = makeSelectField(
		page,
		'repository-webhook-management-saved-credential',
		'Select one saved credential, then try again.'
	);
	const profile = makeSelectField(
		page,
		'repository-webhook-management-webhook-profile',
		'Select a webhook secret, then try again.'
	);
	const { select, indicator, span: indicatorSpan, focusCount } = cred;
	const form = {
		id: 'repository-webhook-management-form',
		querySelector: (selector) =>
			({
				['#' + cred.select.id]: cred.select,
				['#' + profile.select.id]: profile.select,
			})[selector] ?? null,
	};
	page.document.getElementById = (id) =>
		({
			[cred.indicator.id]: cred.indicator,
			[profile.indicator.id]: profile.indicator,
		})[id] ?? null;
	page.run();

	let prevented = false;
	let stopped = false;
	page.dispatch('submit', {
		target: form,
		preventDefault() {
			prevented = true;
		},
		stopImmediatePropagation() {
			stopped = true;
		},
	});

	assert.equal(prevented, true);
	assert.equal(stopped, true);
	assert.equal(indicator.hidden, false);
	assert.equal(
		indicatorSpan.textContent,
		'Select one saved credential, then try again.'
	);
	assert.equal(select.getAttribute('aria-invalid'), 'true');
	assert.equal(
		select.getAttribute('aria-describedby'),
		'repository-webhook-management-saved-credential-error repository-webhook-management-saved-credential-hint'
	);
	assert.equal(focusCount(), 1);
	assert.equal(page.document.activeElement, select);

	select.value = 'cred_1';
	page.dispatch('change', { target: select });

	assert.equal(indicator.hidden, true);
	assert.equal(indicatorSpan.textContent, '');
	assert.equal(select.getAttribute('aria-invalid'), null);
	assert.equal(
		select.getAttribute('aria-describedby'),
		'repository-webhook-management-saved-credential-hint'
	);

	let secondPrevented = false;
	page.dispatch('submit', {
		target: form,
		preventDefault() {
			secondPrevented = true;
		},
		stopImmediatePropagation() {},
	});
	assert.equal(secondPrevented, false);

	select.value = '';
	let noValidatePrevented = false;
	page.dispatch('submit', {
		target: form,
		submitter: {
			formNoValidate: true,
			hasAttribute: (name) => name === 'formnovalidate',
		},
		preventDefault() {
			noValidatePrevented = true;
		},
		stopImmediatePropagation() {},
	});
	assert.equal(noValidatePrevented, false);
	assert.equal(indicator.hidden, true);

	// Set up (upsert) also requires a webhook secret; Validate and Remove clear stale secret errors.
	const submit = (op) => {
		let blocked = false;
		page.dispatch('submit', {
			target: form,
			submitter: { value: op },
			preventDefault() {
				blocked = true;
			},
			stopImmediatePropagation() {},
		});
		return blocked;
	};
	select.value = 'cred_1';
	assert.equal(submit('upsert'), true);
	assert.equal(profile.indicator.hidden, false);
	assert.equal(profile.select.getAttribute('aria-invalid'), 'true');
	assert.equal(page.document.activeElement, profile.select);
	for (const op of ['validate', 'remove']) {
		assert.equal(submit(op), false);
		assert.equal(profile.indicator.hidden, true);
		assert.equal(profile.select.getAttribute('aria-invalid'), null);
	}
	select.value = '';
	assert.equal(submit('upsert'), true);
	assert.equal(page.document.activeElement, select);
	assert.equal(profile.select.getAttribute('aria-invalid'), 'true');
	profile.select.value = 'create_repository_secret';
	page.dispatch('change', { target: profile.select });
	select.value = 'cred_1';
	page.dispatch('change', { target: select });
	assert.equal(profile.indicator.hidden, true);
	assert.equal(submit('upsert'), false);
});

test('htmx swap with a server-rendered invalid management credential focuses the select only inside the swapped region', () => {
	const page = install();
	let focusCount = 0;
	const invalidSelect = {
		id: 'repository-webhook-management-saved-credential',
		ownerDocument: page.document,
		focus() {
			focusCount += 1;
			page.document.activeElement = invalidSelect;
		},
	};
	const originalQuerySelector = page.document.querySelector;
	page.document.querySelector = (selector) =>
		selector ===
		'#repository-webhook-management-saved-credential[aria-invalid="true"]'
			? invalidSelect
			: originalQuerySelector(selector);
	page.run();
	assert.equal(focusCount, 1);

	const otherButton = { tagName: 'BUTTON' };
	page.document.activeElement = otherButton;
	// An unrelated HTMX swap outside the webhook panel does not steal focus.
	page.dispatch('htmx:afterSwap', {
		detail: {
			target: {
				matches: () => false,
				querySelector: () => null,
				querySelectorAll: () => [],
			},
		},
	});
	assert.equal(focusCount, 1);
	assert.equal(page.document.activeElement, otherButton);

	// A swap that replaces the webhook panel itself focuses the invalid select.
	page.dispatch('htmx:afterSwap', {
		detail: {
			target: {
				matches: () => false,
				querySelector: (selector) =>
					selector ===
					'#repository-webhook-management-saved-credential[aria-invalid="true"]'
						? invalidSelect
						: null,
				querySelectorAll: () => [],
			},
		},
	});
	assert.equal(focusCount, 2);
	assert.equal(page.document.activeElement, invalidSelect);
});

test('htmx outerHTML afterSwap inspects detail.elt before htmx:load even when detail.target is detached', () => {
	const page = install();
	let focusCount = 0;
	const invalidSelect = {
		id: 'repository-webhook-management-saved-credential',
		ownerDocument: page.document,
		focus() {
			focusCount += 1;
			page.document.activeElement = invalidSelect;
		},
	};
	page.run();

	// With outerHTML swaps, detail.target is the detached old panel and detail.elt is the replacement node.
	const detachedOldPanel = {
		isConnected: false,
		matches: () => false,
		querySelector: () => null,
		querySelectorAll: () => [],
	};
	const replacementPanel = {
		isConnected: true,
		matches: () => false,
		querySelector: (selector) =>
			selector ===
			'#repository-webhook-management-saved-credential[aria-invalid="true"]'
				? invalidSelect
				: null,
		querySelectorAll: () => [],
	};
	const otherButton = { tagName: 'BUTTON' };
	page.document.activeElement = otherButton;

	page.dispatch('htmx:afterSwap', {
		detail: {
			target: detachedOldPanel,
			elt: replacementPanel,
		},
	});
	assert.equal(focusCount, 1);
	assert.equal(page.document.activeElement, invalidSelect);

	// A listening notice inside detail.elt is also claimed immediately on outerHTML afterSwap before htmx:load.
	const swappedNotice = page.add();
	const listeningReplacementPanel = {
		isConnected: true,
		matches: () => false,
		querySelector: () => null,
		querySelectorAll: (selector) =>
			selector === '[' + LISTEN + ']' ? [swappedNotice] : [],
	};
	page.dispatch('htmx:afterSwap', {
		detail: {
			target: detachedOldPanel,
			elt: listeningReplacementPanel,
		},
	});
	assert.equal(page.waiting(swappedNotice)?.target.textContent, LABEL);
	assert.equal(page.timers.length, 1);
});
