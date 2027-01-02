import assert from 'node:assert/strict';
import test from 'node:test';
import {
	loadFunction,
	makeEl,
	makeEvent,
	readAsset,
	sprintf,
} from './helpers.mjs';

const source = readAsset('ran-booster-packages.js');

test('initPackageUpdateProgress enforces visibility/cap/3-strike guards, sends previous_state, restores focus on settle, and reduces summary', () => {
	const tooltipSyncs = [];
	const initPackageUpdateProgress = loadFunction(
		source,
		'initPackageUpdateProgress',
		{
			__: (msg) => msg,
			sprintf,
			syncReinstallTooltips: (scope) => tooltipSyncs.push(scope),
		}
	);
	const summaryMessage = makeEl();
	const summary = makeEl(
		{
			selectors: {
				'[data-ran-booster-update-summary-message]': summaryMessage,
			},
		},
		{ 'data-skipped': '0', 'data-queued': '1' }
	);
	const updateMessage = makeEl();
	const prevBtn = makeEl({
		id: 'ran-booster-update-button-1',
		matches: (s) => s === '[data-ran-booster-update-button]',
	});
	const nextBtn = makeEl({ id: 'ran-booster-update-button-1' });
	const row = makeEl(
		{
			contains: (node) => node === prevBtn,
			selectors: { '[data-ran-booster-update-message]': updateMessage },
		},
		{ 'data-attempt-state': 'queued', 'data-package-source': 'branch' }
	);
	let pollerRemoved = false;
	const poller = makeEl(
		{
			closest: (sel) =>
				sel === '[data-ran-booster-package-progress]' ? row : null,
			remove() {
				pollerRemoved = true;
			},
		},
		{
			'data-ran-booster-poll': 'package-progress',
			'data-ran-booster-poll-remaining': '2',
		}
	);

	const listeners = new Map();
	const announced = [];
	const intents = [];
	const htmxTriggers = [];
	const doc = {
		visibilityState: 'hidden',
		activeElement: prevBtn,
		getElementById: (id) => (id === nextBtn.id ? nextBtn : null),
		addEventListener(type, fn) {
			listeners.set(type, [...(listeners.get(type) || []), fn]);
		},
		querySelector: (sel) =>
			sel === '[data-ran-booster-update-summary]' ? summary : null,
		querySelectorAll: (sel) => {
			if (sel.includes('data-ran-booster-package-progress')) {
				return [row];
			}
			if (sel.includes('data-ran-booster-poll="package-progress"')) {
				return pollerRemoved ? [] : [poller];
			}
			return [];
		},
	};
	row.ownerDocument = doc;
	globalThis.document = doc;
	globalThis.window = {
		htmx: {
			trigger: (elt, name) => htmxTriggers.push({ elt, name }),
		},
		ranBoosterAnnounce: (msg, politeness, host) =>
			announced.push({ msg, politeness, host }),
		ranBoosterNotice: {
			setIntent: (_el, intent) => intents.push(intent),
		},
	};
	const fire = (type, event) =>
		(listeners.get(type) || []).forEach((fn) => fn(event));

	try {
		initPackageUpdateProgress();

		// Visibility gate cancels hidden polls without eval expressions or decrementing cap.
		const hiddenReq = makeEvent({ detail: { elt: poller } });
		fire('htmx:beforeRequest', hiddenReq);
		assert.equal(hiddenReq.defaultPrevented, true);
		assert.equal(
			poller.getAttribute('data-ran-booster-poll-remaining'),
			'2'
		);

		// Returning to visible triggers refresh, attaches previous_state, and decrements cap.
		doc.visibilityState = 'visible';
		fire('visibilitychange', makeEvent());
		assert.deepEqual(htmxTriggers, [
			{ elt: poller, name: 'ran-booster:poll-refresh' },
		]);
		const params = {};
		fire(
			'htmx:configRequest',
			makeEvent({ detail: { elt: poller, parameters: params } })
		);
		assert.equal(params.previous_state, 'queued');
		const visibleReq = makeEvent({ detail: { elt: poller } });
		fire('htmx:beforeRequest', visibleReq);
		assert.equal(visibleReq.defaultPrevented, false);
		assert.equal(
			poller.getAttribute('data-ran-booster-poll-remaining'),
			'1'
		);

		// Unchanged ticks clear failure counts without modifying DOM or holding stale focus IDs.
		poller.dataset.ranBoosterPollFailures = '2';
		fire('htmx:beforeSwap', makeEvent({ detail: { elt: poller } }));
		fire(
			'ran-booster:package-progress',
			makeEvent({
				target: poller,
				detail: { state: 'queued', settled: false, unchanged: true },
			})
		);
		assert.equal(poller.dataset.ranBoosterPollFailures, undefined);
		assert.equal(poller.dataset.ranBoosterRestoreFocusId, undefined);
		assert.equal(pollerRemoved, false);

		// Terminal settlement re-syncs tooltips, restores focus onto the swapped button, announces once, and flips summary intent.
		fire('htmx:beforeSwap', makeEvent({ detail: { elt: poller } }));
		doc.activeElement = null;
		fire(
			'ran-booster:package-progress',
			makeEvent({
				target: poller,
				detail: { state: 'succeeded', settled: true },
			})
		);
		assert.equal(row.getAttribute('data-attempt-state'), 'succeeded');
		assert.deepEqual(tooltipSyncs, [row]);
		assert.equal(nextBtn.focusCount, 1);
		assert.deepEqual(nextBtn.focusOptions, { preventScroll: true });
		assert.equal(pollerRemoved, true);
		assert.deepEqual(announced, [
			{
				msg: 'Package reinstalled.',
				politeness: 'polite',
				host: updateMessage,
			},
		]);
		assert.equal(intents[intents.length - 1], 'success');
		assert.doesNotMatch(source, /ran-booster:admin-mutation-success/);

		// 3 consecutive transient 500s (or immediate 403) stop polling and render unavailable copy.
		let errRemoved = false;
		const errPoller = makeEl(
			{
				closest: (sel) =>
					sel === '[data-ran-booster-package-progress]' ? row : null,
				remove: () => (errRemoved = true),
			},
			{ 'data-ran-booster-poll': 'package-progress' }
		);
		for (let i = 1; i <= 2; i += 1) {
			fire(
				'htmx:responseError',
				makeEvent({ detail: { elt: errPoller, xhr: { status: 503 } } })
			);
			assert.equal(errRemoved, false);
		}
		fire(
			'htmx:responseError',
			makeEvent({ detail: { elt: errPoller, xhr: { status: 503 } } })
		);
		assert.equal(errRemoved, true);
		assert.match(
			updateMessage.textContent,
			/Live reinstall progress is unavailable/
		);
	} finally {
		delete globalThis.document;
		delete globalThis.window;
	}
});
