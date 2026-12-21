import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster.js', import.meta.url),
	'utf8'
);

function loadInitShellOffset(dependencies) {
	const start = source.indexOf('\tfunction initShellOffset(');
	assert.notEqual(start, -1, 'The initShellOffset function must exist.');
	let depth = 0;
	let end = -1;
	for (let i = source.indexOf('{', start); i < source.length; i++) {
		if (source[i] === '{') {
			depth += 1;
		} else if (source[i] === '}') {
			depth -= 1;
			if (depth === 0) {
				end = i + 1;
				break;
			}
		}
	}
	assert.notEqual(end, -1, 'The initShellOffset function must be complete.');
	return Function(
		...Object.keys(dependencies),
		`"use strict"; return (${source.slice(start, end)});`
	)(...Object.values(dependencies));
}

function createHarness({
	shell,
	bar = { position: 'fixed', bottom: 32 },
	hasResizeObserver = true,
	disconnectOnly = false,
}) {
	const writes = [];
	const observers = [];
	const resizeListeners = [];
	const docListeners = new Map();
	const styles = new WeakMap();

	const makeShell = (state) => {
		if (!state) {
			return null;
		}
		const el = {
			isConnected: true,
			state,
			getBoundingClientRect: () => ({ height: state.height }),
		};
		styles.set(el, () =>
			el.isConnected
				? { position: state.position, top: state.top }
				: { position: 'static', top: 'auto' }
		);
		return el;
	};

	let liveShell = makeShell(shell);
	const barEl = bar
		? { getBoundingClientRect: () => ({ bottom: bar.bottom }) }
		: null;
	const document = {
		querySelector: (sel) =>
			sel === 'header.ran-admin-shell' ? liveShell : null,
		getElementById: (id) => (id === 'wpadminbar' ? barEl : null),
		addEventListener(type, fn) {
			docListeners.set(type, [...(docListeners.get(type) || []), fn]);
		},
		documentElement: {
			style: {
				setProperty: (name, value) => writes.push([name, value]),
			},
		},
	};
	const window = {
		getComputedStyle: (el) =>
			styles.has(el) ? styles.get(el)() : { position: bar.position },
		addEventListener(type, fn) {
			if (type === 'resize') {
				resizeListeners.push(fn);
			}
		},
	};
	if (hasResizeObserver) {
		class FakeResizeObserver {
			constructor(callback) {
				this.callback = callback;
				this.observed = [];
				this.unobserved = [];
				this.disconnectCalls = 0;
				observers.push(this);
			}
			observe(target, options) {
				this.target = target;
				this.options = options;
				this.observed.push(target);
			}
			disconnect() {
				this.disconnectCalls += 1;
			}
		}
		if (!disconnectOnly) {
			FakeResizeObserver.prototype.unobserve = function (target) {
				this.unobserved.push(target);
			};
		}
		window.ResizeObserver = FakeResizeObserver;
	}

	const init = loadInitShellOffset({ document, window });
	init();

	return {
		writes,
		observers,
		resizeListeners,
		docListeners,
		init,
		shell,
		replaceShell(next) {
			const previous = liveShell;
			if (previous) {
				previous.isConnected = false;
			}
			liveShell = makeShell(next);
			return { previous, current: liveShell };
		},
		fireDocument: (type) =>
			(docListeners.get(type) || []).forEach((fn) => fn()),
	};
}

test('sticky, non-sticky, and bar-less shells publish exact offsets and deduplicate writes', () => {
	const sticky = createHarness({
		shell: { position: 'sticky', top: '32px', height: 111.4 },
		bar: { position: 'fixed', bottom: 32 },
	});
	assert.deepEqual(sticky.writes, [['--ran-booster-shell-offset', '144px']]);
	assert.deepEqual(sticky.observers[0].options, { box: 'border-box' });

	sticky.observers[0].callback();
	sticky.resizeListeners[0]();
	assert.equal(sticky.writes.length, 1);

	sticky.shell.height = 160;
	sticky.observers[0].callback();
	assert.deepEqual(sticky.writes.at(-1), [
		'--ran-booster-shell-offset',
		'192px',
	]);

	sticky.shell.position = 'relative';
	sticky.resizeListeners[0]();
	assert.deepEqual(sticky.writes.at(-1), [
		'--ran-booster-shell-offset',
		'32px',
	]);

	const nonSticky = createHarness({
		shell: { position: 'relative', top: 'auto', height: 120 },
		bar: { position: 'fixed', bottom: 46 },
	});
	assert.deepEqual(nonSticky.writes, [
		['--ran-booster-shell-offset', '46px'],
	]);

	for (const bar of [{ position: 'absolute', bottom: 46 }, null]) {
		const zero = createHarness({
			shell: { position: 'relative', top: 'auto', height: 120 },
			bar,
		});
		assert.deepEqual(zero.writes, [['--ran-booster-shell-offset', '0px']]);
	}
});

test('HTMX swaps, disconnect-only observers, shell removal, and ResizeObserver-less re-init stay accurate', () => {
	const swapped = createHarness({
		shell: { position: 'sticky', top: '32px', height: 112 },
	});
	const { previous, current } = swapped.replaceShell({
		position: 'sticky',
		top: '32px',
		height: 128,
	});
	swapped.fireDocument('htmx:afterSwap');
	assert.deepEqual(swapped.observers[0].unobserved, [previous]);
	assert.equal(swapped.observers[0].target, current);
	assert.deepEqual(swapped.writes.at(-1), [
		'--ran-booster-shell-offset',
		'160px',
	]);

	current.state.height = 140;
	swapped.fireDocument('htmx:afterSettle');
	assert.deepEqual(swapped.observers[0].observed, [previous, current]);
	assert.deepEqual(swapped.writes.at(-1), [
		'--ran-booster-shell-offset',
		'172px',
	]);

	swapped.replaceShell(null);
	swapped.fireDocument('htmx:afterSwap');
	assert.deepEqual(swapped.writes.at(-1), [
		'--ran-booster-shell-offset',
		'32px',
	]);

	const restored = swapped.replaceShell({
		position: 'sticky',
		top: '32px',
		height: 100,
	});
	swapped.fireDocument('htmx:afterSwap');
	assert.equal(swapped.observers[0].target, restored.current);
	assert.deepEqual(swapped.writes.at(-1), [
		'--ran-booster-shell-offset',
		'132px',
	]);

	const disconnectOnly = createHarness({
		shell: { position: 'sticky', top: '32px', height: 112 },
		disconnectOnly: true,
	});
	const next = disconnectOnly.replaceShell({
		position: 'sticky',
		top: '32px',
		height: 120,
	});
	disconnectOnly.observers[0].callback();
	assert.equal(disconnectOnly.observers[0].disconnectCalls, 1);
	assert.equal(disconnectOnly.observers[0].target, next.current);
	assert.deepEqual(disconnectOnly.writes.at(-1), [
		'--ran-booster-shell-offset',
		'152px',
	]);

	const noRo = createHarness({
		shell: { position: 'sticky', top: '32px', height: 112 },
		hasResizeObserver: false,
	});
	assert.equal(noRo.observers.length, 0);
	noRo.init();
	assert.equal(noRo.resizeListeners.length, 1);
	assert.equal(noRo.docListeners.get('htmx:afterSwap').length, 1);
	assert.equal(noRo.docListeners.get('htmx:afterSettle').length, 1);
	noRo.replaceShell({ position: 'sticky', top: '32px', height: 136 });
	noRo.fireDocument('htmx:afterSwap');
	assert.deepEqual(noRo.writes.at(-1), [
		'--ran-booster-shell-offset',
		'168px',
	]);
});
