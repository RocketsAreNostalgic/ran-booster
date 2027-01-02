import assert from 'node:assert/strict';
import test from 'node:test';
import vm from 'node:vm';
import { makeEl, makeEvent, readAsset } from './helpers.mjs';

const source = readAsset('ran-booster-webhook-delivery.js');

function boot(poller, activeElement) {
	const listeners = new Map();
	const body = makeEl();
	const doc = {
		readyState: 'complete',
		visibilityState: 'hidden',
		body,
		activeElement: activeElement || body,
		addEventListener: (t, fn) =>
			listeners.set(t, [...(listeners.get(t) || []), fn]),
		getElementById: () => null,
		querySelector: () => null,
		querySelectorAll: (sel) =>
			sel === '[data-ran-booster-poll="webhook-delivery"]'
				? [poller]
				: [],
	};
	const htmxTriggers = [];
	const feedbackCalls = [];
	const noticeIntents = [];
	let cleanedUrl = 0;

	vm.runInNewContext(
		source,
		{
			document: doc,
			window: {
				wp: { domReady() {} },
				htmx: {
					trigger: (elt, name) => htmxTriggers.push({ elt, name }),
				},
				ranBoosterFeedback: {
					show: (message, opts) =>
						Boolean(feedbackCalls.push({ message, opts })),
					cleanResultUrl: () => ++cleanedUrl,
				},
				ranBoosterAnnounce: () => {},
				ranBoosterNotice: {
					setIntent(node, intent) {
						node.setAttribute?.(
							'data-ran-booster-ui-notice-intent',
							intent
						);
						noticeIntents.push(intent);
					},
				},
			},
		},
		{ filename: 'assets/ran-booster-webhook-delivery.js' }
	);

	return {
		doc,
		htmxTriggers,
		feedbackCalls,
		noticeIntents,
		getCleanedUrl: () => cleanedUrl,
		fire: (t, e) => (listeners.get(t) || []).forEach((fn) => fn(e)),
	};
}

test('webhook delivery script gates HTMX visibility without eval, avoids focus theft on settle, and strips inherited attrs on error', () => {
	assert.doesNotMatch(source, /SnackbarList|window\.fetch|setTimeout/);

	const listenText = makeEl({
		textContent: 'Ping sent. Reload to check that it arrived.',
	});
	const content = makeEl({ textContent: listenText.textContent });
	const pollAttrs = {
		'data-ran-booster-poll': 'webhook-delivery',
		'data-ran-booster-webhook-listen-label':
			'Listening for webhook delivery…',
		'data-ran-booster-webhook-operation': 'validate',
		'hx-get': '/wp-admin/admin-ajax.php',
		'hx-trigger': 'every 2s, ran-booster:poll-refresh',
		'hx-target': 'this',
		'hx-select': 'unset',
		'hx-vals': 'unset',
		'hx-swap': 'outerHTML show:none',
		'hx-sync': 'this:drop',
	};
	let noticeFocused = 0;
	let replacedWith = null;
	const waitingNotice = makeEl(
		{
			focus: () => ++noticeFocused,
			selectors: {
				'[data-ran-booster-webhook-listen-text]': listenText,
				'[data-ran-booster-ui-notice-content]': content,
			},
		},
		{ 'data-ran-booster-ui-notice-intent': 'warning' }
	);
	const clonedNotice = makeEl(
		{
			focus: () => ++noticeFocused,
			selectors: { '[data-ran-booster-ui-notice-content]': content },
		},
		{ 'data-ran-booster-ui-notice-intent': 'warning' }
	);
	const clonedPoller = makeEl(
		{ selectors: { '[data-ran-booster-ui-notice]': clonedNotice } },
		{ ...pollAttrs }
	);
	const poller = makeEl(
		{
			selectors: { '[data-ran-booster-ui-notice]': waitingNotice },
			matches: (s) => s === '[data-ran-booster-poll="webhook-delivery"]',
			cloneNode: () => clonedPoller,
			replaceWith: (node) => (replacedWith = node),
		},
		pollAttrs
	);

	const env = boot(poller, makeEl({ isConnected: true }));
	waitingNotice.ownerDocument = env.doc;
	clonedNotice.ownerDocument = env.doc;
	assert.equal(listenText.textContent, 'Listening for webhook delivery…');
	assert.deepEqual(env.noticeIntents, ['info']);

	const hiddenReq = makeEvent({ detail: { elt: poller } });
	env.fire('htmx:beforeRequest', hiddenReq);
	assert.equal(hiddenReq.defaultPrevented, true);

	env.doc.visibilityState = 'visible';
	env.fire('visibilitychange', makeEvent());
	assert.deepEqual(env.htmxTriggers, [
		{ elt: poller, name: 'ran-booster:poll-refresh' },
	]);
	const visibleReq = makeEvent({ detail: { elt: poller } });
	env.fire('htmx:beforeRequest', visibleReq);
	assert.equal(visibleReq.defaultPrevented, false);

	let settledFocused = 0;
	const settledNotice = makeEl(
		{
			ownerDocument: env.doc,
			focus: () => ++settledFocused,
			selectors: {
				'[data-ran-booster-ui-notice-content]': makeEl({
					textContent: 'Signed delivery received',
				}),
			},
			matches: (s) => s === '[data-ran-booster-webhook-result]',
		},
		{
			'data-ran-booster-webhook-result': 'validate',
			'data-ran-booster-ui-notice-intent': 'success',
			'data-feedback-key': 'webhook_management_configuration_confirmed',
			'data-feedback-summary': 'Signed delivery received',
		}
	);
	const swapEvent = () =>
		makeEvent({
			detail: { elt: settledNotice, requestConfig: { elt: poller } },
		});
	env.fire('htmx:afterSwap', swapEvent());
	assert.equal(settledFocused, 0);
	assert.equal(env.getCleanedUrl(), 1);
	assert.equal(env.feedbackCalls.length, 1);

	env.doc.activeElement = env.doc.body;
	settledNotice.setAttribute('data-ran-booster-webhook-result', 'validate');
	env.fire('htmx:afterSwap', swapEvent());
	assert.equal(settledFocused, 1);

	env.fire('htmx:sendError', makeEvent({ detail: { elt: poller } }));
	assert.equal(
		listenText.textContent,
		'Ping sent. Reload to check that it arrived.'
	);
	assert.equal(replacedWith, clonedPoller);
	for (const attr of [
		'data-ran-booster-poll',
		'hx-get',
		'hx-trigger',
		'hx-target',
		'hx-select',
		'hx-vals',
		'hx-swap',
		'hx-sync',
	]) {
		assert.equal(clonedPoller.getAttribute(attr), null, attr);
	}
	assert.equal(noticeFocused, 1);
});

test('webhook delivery form validation and change clearing delegate to window.ranBoosterNotice', () => {
	const setCalls = [];
	const clearCalls = [];
	const listeners = new Map();
	const body = makeEl();
	const doc = {
		readyState: 'complete',
		visibilityState: 'visible',
		body,
		activeElement: body,
		addEventListener: (t, fn) =>
			listeners.set(t, [...(listeners.get(t) || []), fn]),
		getElementById: () => null,
		querySelector: () => null,
		querySelectorAll: () => [],
	};
	vm.runInNewContext(
		source,
		{
			document: doc,
			window: {
				wp: { domReady() {} },
				ranBoosterNotice: {
					setFieldError: (el, msg) => setCalls.push({ el, msg }),
					clearFieldError: (el, opts) =>
						clearCalls.push({ el, opts }),
				},
			},
		},
		{ filename: 'assets/ran-booster-webhook-delivery.js' }
	);
	let focused = 0;
	const cred = makeEl(
		{
			id: 'repository-webhook-management-saved-credential',
			value: '',
			focus: () => ++focused,
		},
		{ 'data-error-message': 'Choose a saved credential.' }
	);
	const prof = makeEl(
		{ id: 'repository-webhook-management-webhook-profile', value: '' },
		{ 'data-error-message': 'Choose a webhook secret.' }
	);
	const form = makeEl({
		id: 'repository-webhook-management-form',
		selectors: {
			'#repository-webhook-management-saved-credential': cred,
			'#repository-webhook-management-webhook-profile': prof,
		},
	});
	const submit = makeEvent({ target: form, submitter: { value: 'upsert' } });
	(listeners.get('submit') || []).forEach((fn) => fn(submit));
	assert.equal(submit.defaultPrevented, true);
	assert.equal(focused, 1);
	assert.deepEqual(
		setCalls.map((c) => [c.el.id, c.msg]),
		[
			[
				'repository-webhook-management-saved-credential',
				'Choose a saved credential.',
			],
			[
				'repository-webhook-management-webhook-profile',
				'Choose a webhook secret.',
			],
		]
	);
	(listeners.get('change') || []).forEach((fn) =>
		fn(makeEvent({ target: cred }))
	);
	assert.deepEqual(
		clearCalls.map((c) => [c.el.id, Boolean(c.opts?.onlyIfInvalid)]),
		[['repository-webhook-management-saved-credential', true]]
	);
});
