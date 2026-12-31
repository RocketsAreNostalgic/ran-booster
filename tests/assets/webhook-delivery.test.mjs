import assert from 'node:assert/strict';
import test from 'node:test';
import vm from 'node:vm';
import { makeEl, makeEvent, readAsset } from './helpers.mjs';

const source = readAsset('ran-booster-webhook-delivery.js');

function boot(options = {}) {
	const listeners = new Map();
	const body = makeEl();
	const doc = {
		readyState: 'complete',
		visibilityState: options.visibilityState || 'visible',
		body,
		activeElement: options.activeElement || body,
		addEventListener(type, fn) {
			listeners.set(type, [...(listeners.get(type) || []), fn]);
		},
		getElementById: () => null,
		querySelector: () => null,
		querySelectorAll: (sel) =>
			sel === '[data-ran-booster-poll="webhook-delivery"]' &&
			options.poller
				? [options.poller]
				: [],
	};
	const htmxTriggers = [];
	const feedbackCalls = [];
	const announced = [];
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
					show: (message, opts) => {
						feedbackCalls.push({ message, opts });
						return options.feedbackShown !== false;
					},
					cleanResultUrl: () => ++cleanedUrl,
				},
				ranBoosterAnnounce: (text, politeness) =>
					announced.push({ text, politeness }),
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
		announced,
		noticeIntents,
		getCleanedUrl: () => cleanedUrl,
		fire: (type, event) =>
			(listeners.get(type) || []).forEach((fn) => fn(event)),
	};
}

test('webhook delivery script gates HTMX visibility without eval, avoids focus theft on settle, and restores fallback on error', () => {
	assert.doesNotMatch(source, /SnackbarList|window\.fetch|setTimeout/);

	const listenText = makeEl({
		textContent: 'Ping sent. Reload to check that it arrived.',
	});
	const content = makeEl({ textContent: listenText.textContent });
	let noticeFocused = 0;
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
	const poller = makeEl(
		{
			selectors: { '[data-ran-booster-ui-notice]': waitingNotice },
			matches: (sel) =>
				sel === '[data-ran-booster-poll="webhook-delivery"]',
		},
		{
			'data-ran-booster-poll': 'webhook-delivery',
			'data-ran-booster-webhook-listen-label':
				'Listening for webhook delivery…',
			'data-ran-booster-webhook-operation': 'validate',
			'hx-trigger': 'every 2s, ran-booster:poll-refresh',
		}
	);

	const env = boot({
		poller,
		visibilityState: 'hidden',
		activeElement: makeEl({ isConnected: true }),
	});
	waitingNotice.ownerDocument = env.doc;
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
			matches: (sel) => sel === '[data-ran-booster-webhook-result]',
		},
		{
			'data-ran-booster-webhook-result': 'validate',
			'data-ran-booster-ui-notice-intent': 'success',
			'data-feedback-key': 'webhook_management_configuration_confirmed',
			'data-feedback-summary': 'Signed delivery received',
		}
	);
	env.fire(
		'htmx:afterSwap',
		makeEvent({
			detail: { elt: settledNotice, requestConfig: { elt: poller } },
		})
	);
	assert.equal(settledFocused, 0);
	assert.equal(env.getCleanedUrl(), 1);
	assert.equal(env.feedbackCalls.length, 1);

	env.doc.activeElement = env.doc.body;
	settledNotice.setAttribute('data-ran-booster-webhook-result', 'validate');
	env.fire(
		'htmx:afterSwap',
		makeEvent({
			detail: { elt: settledNotice, requestConfig: { elt: poller } },
		})
	);
	assert.equal(settledFocused, 1);

	env.fire('htmx:sendError', makeEvent({ detail: { elt: poller } }));
	assert.equal(
		listenText.textContent,
		'Ping sent. Reload to check that it arrived.'
	);
	assert.equal(poller.getAttribute('data-ran-booster-poll'), null);
	assert.equal(poller.getAttribute('hx-trigger'), null);
	assert.equal(noticeFocused, 1);
});
