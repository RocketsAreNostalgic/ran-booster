import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster.js', import.meta.url),
	'utf8'
);

function loadInitShellOffset(dependencies) {
	const signature = '\tfunction initShellOffset(';
	const start = source.indexOf(signature);

	assert.notEqual(start, -1, 'The initShellOffset function must exist.');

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

	assert.notEqual(end, -1, 'The initShellOffset function must be complete.');

	return Function(
		...Object.keys(dependencies),
		`"use strict"; return (${source.slice(start, end)});`
	)(...Object.values(dependencies));
}

function harness({ shell, bar }) {
	const writes = [];
	const observers = [];
	const resizeListeners = [];
	const shellElement = {
		getBoundingClientRect: () => ({ height: shell.height }),
	};
	const barElement = bar
		? { getBoundingClientRect: () => ({ bottom: bar.bottom }) }
		: null;
	const document = {
		querySelector: (selector) =>
			selector === 'header.ran-admin-shell' ? shellElement : null,
		getElementById: (id) => (id === 'wpadminbar' ? barElement : null),
		documentElement: {
			style: {
				setProperty(name, value) {
					writes.push([name, value]);
				},
			},
		},
	};
	const window = {
		ResizeObserver: class {
			constructor(callback) {
				this.callback = callback;
				observers.push(this);
			}
			observe(target, options) {
				this.target = target;
				this.options = options;
			}
		},
		getComputedStyle: (element) =>
			element === shellElement
				? { position: shell.position, top: shell.top }
				: { position: bar.position },
		addEventListener(type, listener) {
			if (type === 'resize') {
				resizeListeners.push(listener);
			}
		},
	};

	loadInitShellOffset({ document, window })();

	return { writes, observers, resizeListeners, shell, bar };
}

test('a sticky shell publishes its sticky top plus its height at once', () => {
	const run = harness({
		shell: { position: 'sticky', top: '32px', height: 111.4 },
		bar: { position: 'fixed', bottom: 32 },
	});

	assert.deepEqual(run.writes, [['--ran-booster-shell-offset', '144px']]);
	assert.equal(run.observers.length, 1);
	assert.deepEqual(run.observers[0].options, { box: 'border-box' });
	assert.equal(run.resizeListeners.length, 1);
});

test('a shell that stops sticking still clears a fixed admin bar', () => {
	const run = harness({
		shell: { position: 'relative', top: 'auto', height: 120 },
		bar: { position: 'fixed', bottom: 46 },
	});

	assert.deepEqual(run.writes, [['--ran-booster-shell-offset', '46px']]);
});

test('without a fixed admin bar a non-sticky shell publishes zero', () => {
	const scrolling = harness({
		shell: { position: 'relative', top: 'auto', height: 120 },
		bar: { position: 'absolute', bottom: 46 },
	});
	const absent = harness({
		shell: { position: 'relative', top: 'auto', height: 120 },
		bar: null,
	});

	assert.deepEqual(scrolling.writes, [['--ran-booster-shell-offset', '0px']]);
	assert.deepEqual(absent.writes, [['--ran-booster-shell-offset', '0px']]);
});

test('re-measuring writes only when the offset changes', () => {
	const run = harness({
		shell: { position: 'sticky', top: '32px', height: 112 },
		bar: { position: 'fixed', bottom: 32 },
	});

	run.observers[0].callback();
	run.resizeListeners[0]();
	assert.equal(run.writes.length, 1);

	run.shell.height = 160;
	run.observers[0].callback();
	assert.deepEqual(run.writes.at(-1), [
		'--ran-booster-shell-offset',
		'192px',
	]);

	run.shell.position = 'relative';
	run.resizeListeners[0]();
	assert.deepEqual(run.writes.at(-1), ['--ran-booster-shell-offset', '32px']);
	assert.equal(run.writes.length, 3);
});

function swapHarness({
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

	function makeShellElement(state) {
		if (!state) {
			return null;
		}
		const element = {
			isConnected: true,
			state,
			getBoundingClientRect: () => ({ height: state.height }),
		};
		styles.set(element, () =>
			element.isConnected
				? { position: state.position, top: state.top }
				: { position: 'static', top: 'auto' }
		);
		return element;
	}

	let liveShell = makeShellElement(shell);
	const barElement = bar
		? { getBoundingClientRect: () => ({ bottom: bar.bottom }) }
		: null;

	const document = {
		querySelector: (selector) =>
			selector === 'header.ran-admin-shell' ? liveShell : null,
		getElementById: (id) => (id === 'wpadminbar' ? barElement : null),
		addEventListener(type, listener) {
			docListeners.set(type, [
				...(docListeners.get(type) || []),
				listener,
			]);
		},
		documentElement: {
			style: {
				setProperty(name, value) {
					writes.push([name, value]);
				},
			},
		},
	};

	const window = {
		getComputedStyle(element) {
			if (styles.has(element)) {
				return styles.get(element)();
			}
			return { position: bar.position };
		},
		addEventListener(type, listener) {
			if (type === 'resize') {
				resizeListeners.push(listener);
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
		get currentShell() {
			return liveShell;
		},
		replaceShell(nextState) {
			const previous = liveShell;
			if (previous) {
				previous.isConnected = false;
			}
			liveShell = makeShellElement(nextState);
			return { previous, current: liveShell };
		},
		fireDocument(type) {
			(docListeners.get(type) || []).forEach((listener) => listener());
		},
	};
}

test('HTMX swap re-observes the replaced header and keeps sticky offset accurate', () => {
	const run = swapHarness({
		shell: { position: 'sticky', top: '32px', height: 112 },
	});

	assert.deepEqual(run.writes, [['--ran-booster-shell-offset', '144px']]);
	assert.equal(run.observers.length, 1);

	const { previous, current } = run.replaceShell({
		position: 'sticky',
		top: '32px',
		height: 128,
	});
	run.fireDocument('htmx:afterSwap');

	assert.equal(run.observers.length, 1);
	assert.deepEqual(run.observers[0].unobserved, [previous]);
	assert.equal(run.observers[0].target, current);
	assert.deepEqual(run.observers[0].options, { box: 'border-box' });
	assert.deepEqual(run.writes, [
		['--ran-booster-shell-offset', '144px'],
		['--ran-booster-shell-offset', '160px'],
	]);

	// Settling updates the offset if layout shifts without duplicating observe().
	current.state.height = 140;
	run.fireDocument('htmx:afterSettle');
	assert.deepEqual(run.observers[0].observed, [previous, current]);
	assert.deepEqual(run.writes.at(-1), [
		'--ran-booster-shell-offset',
		'172px',
	]);
});

test('ResizeObserver and resize callbacks re-bind after DOM replacement', () => {
	const run = swapHarness({
		shell: { position: 'sticky', top: '32px', height: 112 },
		disconnectOnly: true,
	});

	const { previous, current } = run.replaceShell({
		position: 'sticky',
		top: '32px',
		height: 120,
	});

	// Even before htmx:afterSwap fires, a ResizeObserver tick re-binds to the live header.
	run.observers[0].callback();
	assert.equal(run.observers[0].disconnectCalls, 1);
	assert.equal(run.observers[0].target, current);
	assert.deepEqual(run.writes, [
		['--ran-booster-shell-offset', '144px'],
		['--ran-booster-shell-offset', '152px'],
	]);

	// Subsequent resize updates measure the connected replacement rather than the detached header.
	assert.equal(previous.isConnected, false);
	current.state.height = 150;
	run.resizeListeners[0]();
	assert.deepEqual(run.writes.at(-1), [
		'--ran-booster-shell-offset',
		'182px',
	]);
});

test('swapping to a screen without a shell falls back cleanly and re-attaches later', () => {
	const run = swapHarness({
		shell: { position: 'sticky', top: '32px', height: 112 },
	});

	const { previous } = run.replaceShell(null);
	run.fireDocument('htmx:afterSwap');

	assert.deepEqual(run.observers[0].unobserved, [previous]);
	assert.deepEqual(run.writes, [
		['--ran-booster-shell-offset', '144px'],
		['--ran-booster-shell-offset', '32px'],
	]);

	// A later swap that restores a shell re-attaches cleanly.
	const { current } = run.replaceShell({
		position: 'sticky',
		top: '32px',
		height: 100,
	});
	run.fireDocument('htmx:afterSwap');

	assert.equal(run.observers.length, 1);
	assert.equal(run.observers[0].target, current);
	assert.deepEqual(run.observers[0].options, { box: 'border-box' });
	assert.deepEqual(run.writes.at(-1), [
		'--ran-booster-shell-offset',
		'132px',
	]);
});

test('works without ResizeObserver and avoids duplicate listener registration on re-init', () => {
	const run = swapHarness({
		shell: { position: 'sticky', top: '32px', height: 112 },
		hasResizeObserver: false,
	});

	assert.equal(run.observers.length, 0);
	assert.deepEqual(run.writes, [['--ran-booster-shell-offset', '144px']]);

	// Re-running initShellOffset on the same document does not duplicate listeners.
	run.init();
	assert.equal(run.resizeListeners.length, 1);
	assert.equal(run.docListeners.get('htmx:afterSwap').length, 1);
	assert.equal(run.docListeners.get('htmx:afterSettle').length, 1);

	run.replaceShell({ position: 'sticky', top: '32px', height: 136 });
	run.fireDocument('htmx:afterSwap');
	assert.deepEqual(run.writes.at(-1), [
		'--ran-booster-shell-offset',
		'168px',
	]);

	run.replaceShell(null);
	run.fireDocument('htmx:afterSettle');
	assert.deepEqual(run.writes.at(-1), ['--ran-booster-shell-offset', '32px']);
});
