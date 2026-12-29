import assert from 'node:assert/strict';
import test from 'node:test';
import {
	loadFunction,
	makeEl,
	readAsset,
	sprintf,
	TestCustomEvent,
} from './helpers.mjs';

const initPackageUpdateProgress = loadFunction(
	readAsset('ran-booster-packages.js'),
	'initPackageUpdateProgress',
	{ __: (msg) => msg, sprintf }
);

test('initPackageUpdateProgress ignores poll items whose attempt reference does not match the tracked row', async () => {
	const expectedReference = 'a'.repeat(32);
	const wrongReference = 'b'.repeat(32);
	const badge = { textContent: 'Queued' };
	const row = makeEl(
		{ selectors: { '[data-ran-booster-activity-badge]': badge } },
		{
			'data-attempt-id': '42',
			'data-attempt-reference': expectedReference,
			'data-attempt-state': 'queued',
			'data-package-source': 'branch',
		}
	);
	const pollPayloads = [wrongReference, expectedReference].map(
		(reference) => ({
			success: true,
			data: {
				items: {
					42: {
						attempt_id: 42,
						reference,
						state: 'succeeded',
						label: 'Updated',
						tone: 'ok',
					},
				},
			},
		})
	);
	let scheduledPoll = null;
	const badgeUpdates = [];

	globalThis.document = {
		visibilityState: 'visible',
		addEventListener() {},
		removeEventListener() {},
		dispatchEvent() {},
		querySelector: () => null,
		querySelectorAll: (sel) =>
			sel.includes('data-ran-booster-package-progress') ? [row] : [],
	};
	globalThis.window = {
		CustomEvent: TestCustomEvent,
		URLSearchParams,
		setTimeout(fn) {
			scheduledPoll = fn;
			return 1;
		},
		clearTimeout() {},
		fetch: async () => ({
			ok: true,
			json: async () => pollPayloads.shift(),
		}),
		ranBoosterBadge: {
			update(_el, label, intent) {
				badgeUpdates.push({ label, intent });
			},
		},
		ranBoosterPackageProgress: {
			ajaxUrl: 'https://example.test/wp-admin/admin-ajax.php',
			action: 'ran_booster_package_update_progress',
			nonce: 'test-nonce',
			packageType: 'plugin',
		},
	};

	try {
		initPackageUpdateProgress();
		assert.equal(typeof scheduledPoll, 'function');

		await scheduledPoll();
		assert.equal(row.getAttribute('data-attempt-state'), 'queued');
		assert.deepEqual(badgeUpdates, []);

		await scheduledPoll();
		assert.equal(row.getAttribute('data-attempt-state'), 'succeeded');
		assert.deepEqual(badgeUpdates, [
			{ label: 'Deployment: Succeeded', intent: 'stable' },
		]);
	} finally {
		delete globalThis.document;
		delete globalThis.window;
	}
});
