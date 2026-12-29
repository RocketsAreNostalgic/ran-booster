import assert from 'node:assert/strict';
import test from 'node:test';
import vm from 'node:vm';
import { createWpStub, makeEl, readAsset } from './helpers.mjs';

const source = readAsset('ran-booster-secure-inputs.js');

function fixture(clipboard, text = '/private/proposed path') {
	const timers = new Map();
	const selected = [];
	const value = { dataset: {}, textContent: text, isConnected: true };
	const status = makeEl({
		dataset: {
			copiedMessage: 'Copied',
			copyFailedMessage: 'Select and copy',
		},
	});
	const root = {
		querySelector: (selector) =>
			selector === '[data-copy-value]' ? value : status,
	};
	const button = makeEl({ closest: () => root }, { 'aria-label': 'Copy' });
	const document = makeEl({
		readyState: 'loading',
		createRange: () => ({
			selectNodeContents: (node) => selected.push(node),
		}),
	});
	let changed;
	const wp = createWpStub({ doc: document });
	const window = {
		wp,
		MutationObserver: class {
			constructor(callback) {
				changed = callback;
			}
			observe() {}
			disconnect() {}
		},
		navigator: { clipboard },
		getSelection: () => ({ removeAllRanges() {}, addRange() {} }),
		clearTimeout: (id) => timers.delete(id),
		setTimeout: (fn) => {
			const id = timers.size + 1;
			timers.set(id, fn);
			return id;
		},
	};
	value.ownerDocument = {
		createRange: document.createRange,
		defaultView: window,
	};
	vm.runInNewContext(source, { document, window, wp });
	return {
		click: () =>
			Promise.all(
				(document._listeners.get('click') ?? []).map((entry) =>
					entry.fn({
						target: {
							closest: (selector) =>
								selector === '[data-copy-value-button]'
									? button
									: null,
						},
					})
				)
			),
		value,
		status,
		window,
		button,
		selected,
		timers,
		changed: () => changed(),
	};
}

test('copies the current displayed value and resets confirmed feedback', async () => {
	const copied = [];
	const f = fixture({ writeText: async (value) => copied.push(value) });
	f.value.textContent = '/actual & current';
	await f.click();
	assert.deepEqual(copied, ['/actual & current']);
	assert.equal(f.status.textContent, 'Copied');
	assert.equal(f.button.classList.contains('is-copied'), true);
	assert.equal(f.status.classList.contains('screen-reader-text'), true);
	[...f.timers.values()][0]();
	assert.equal(f.status.textContent, '');
});

test('denied and unavailable clipboard select the displayed value and report failure', async () => {
	for (const clipboard of [
		undefined,
		{
			writeText: async () => {
				throw new Error('denied');
			},
		},
	]) {
		const f = fixture(clipboard);
		await f.click();
		assert.deepEqual(f.selected, [f.value]);
		assert.equal(f.status.textContent, 'Select and copy');
		assert.equal(f.status.classList.contains('screen-reader-text'), false);
		assert.equal(f.button.disabled, false);
	}
});

test('does not announce stale success after a refreshed value or copy empty text', async () => {
	let resolve;
	const f = fixture({
		writeText: () =>
			new Promise((done) => {
				resolve = done;
			}),
	});
	const pending = f.click();
	f.value.textContent = '/new';
	resolve();
	await pending;
	assert.equal(f.status.textContent, '');
	f.value.textContent = '';
	await f.click();
	assert.equal(f.button.disabled, true);
});

test('changing a displayed value clears prior confirmed feedback', async () => {
	const f = fixture({ writeText: async () => {} });
	await f.click();
	f.value.textContent = '/updated';
	f.changed();
	assert.equal(f.status.textContent, '');
	assert.equal(f.button.classList.contains('is-copied'), false);
	assert.equal(f.timers.size, 0);
});

test('selection failure gives truthful visible manual-copy guidance', async () => {
	const f = fixture(undefined);
	f.window.getSelection = () => null;
	await f.click();
	assert.equal(
		f.status.textContent,
		'Clipboard access failed. Select the value and use your browser copy command.'
	);
	assert.equal(f.status.classList.contains('screen-reader-text'), false);
});
