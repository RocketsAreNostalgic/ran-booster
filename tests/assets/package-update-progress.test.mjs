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
const initPackageUpdateProgress = loadFunction(
	source,
	'initPackageUpdateProgress',
	{
		__: (msg) => msg,
		sprintf,
		initPackageRowReinstallTooltips() {},
	}
);

test('initPackageUpdateProgress gates HTMX polling on tab visibility, enforces maxPolls/error stops, and updates row controls without dead CustomEvents', () => {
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
	const tooltip = makeEl({ id: 'ran-booster-reinstall-reason-1' });
	const tooltipWrapper = makeEl({
		selectors: { '[role="tooltip"]': tooltip },
	});
	const button = makeEl(
		{
			disabled: true,
			closest: (sel) =>
				sel === '.ran-booster-reason-tooltip' ? tooltipWrapper : null,
		},
		{ 'data-update-can-run': '0', 'aria-busy': 'true' }
	);
	const row = makeEl(
		{
			selectors: {
				'[data-ran-booster-update-button]': button,
				'[data-ran-booster-update-message]': updateMessage,
			},
		},
		{
			'data-attempt-id': '42',
			'data-attempt-state': 'queued',
			'data-package-source': 'branch',
		}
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
	let dispatchedEvents = 0;

	globalThis.document = {
		visibilityState: 'hidden',
		addEventListener(type, fn) {
			listeners.set(type, [...(listeners.get(type) || []), fn]);
		},
		dispatchEvent() {
			++dispatchedEvents;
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
	globalThis.window = {
		htmx: {
			trigger(elt, name) {
				htmxTriggers.push({ elt, name });
			},
		},
		ranBoosterAnnounce(msg, politeness, host) {
			announced.push({ msg, politeness, host });
		},
		ranBoosterNotice: {
			setIntent(_el, intent) {
				intents.push(intent);
			},
		},
	};

	const fire = (type, event) =>
		(listeners.get(type) || []).forEach((fn) => fn(event));

	try {
		initPackageUpdateProgress();

		// Hidden tab cancels the HTMX poll without eval expressions or decrementing remaining.
		const hiddenReq = makeEvent({ detail: { elt: poller } });
		fire('htmx:beforeRequest', hiddenReq);
		assert.equal(hiddenReq.defaultPrevented, true);
		assert.equal(
			poller.getAttribute('data-ran-booster-poll-remaining'),
			'2'
		);

		// Returning to visible triggers an immediate refresh and allows polling.
		globalThis.document.visibilityState = 'visible';
		fire('visibilitychange', makeEvent());
		assert.deepEqual(htmxTriggers, [
			{ elt: poller, name: 'ran-booster:poll-refresh' },
		]);

		const visibleReq = makeEvent({ detail: { elt: poller } });
		fire('htmx:beforeRequest', visibleReq);
		assert.equal(visibleReq.defaultPrevented, false);
		assert.equal(
			poller.getAttribute('data-ran-booster-poll-remaining'),
			'1'
		);

		// Settling to succeeded enables button, announces once, flips summary intent, and removes poller.
		fire(
			'ran-booster:package-progress',
			makeEvent({
				target: poller,
				detail: {
					state: 'succeeded',
					settled: true,
					hasEligibility: true,
					canRun: true,
					settledReason: '',
				},
			})
		);
		assert.equal(row.getAttribute('data-attempt-state'), 'succeeded');
		assert.equal(button.disabled, false);
		assert.equal(button.getAttribute('aria-busy'), null);
		assert.equal(pollerRemoved, true);
		assert.deepEqual(announced, [
			{
				msg: 'Package reinstalled.',
				politeness: 'polite',
				host: updateMessage,
			},
		]);
		assert.equal(intents[intents.length - 1], 'success');
		assert.equal(dispatchedEvents, 0);
		assert.doesNotMatch(source, /ran-booster:admin-mutation-success/);
		// Poller sits outside the Reinstall form and never includes ran_booster[action].
		assert.equal(poller.closest('form'), null);

		// A 403 error stops polling immediately and displays the unavailable message.
		let errRemoved = false;
		const errPoller = makeEl(
			{
				closest: (sel) =>
					sel === '[data-ran-booster-package-progress]' ? row : null,
				remove() {
					errRemoved = true;
				},
			},
			{ 'data-ran-booster-poll': 'package-progress' }
		);
		fire(
			'htmx:responseError',
			makeEvent({ detail: { elt: errPoller, xhr: { status: 403 } } })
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
