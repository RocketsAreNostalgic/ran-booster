import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-feedback.js', import.meta.url),
	'utf8'
);
const DURATION = 10000;

function resolve(href) {
	try {
		const url = new URL(href, 'https://example.test/wp-admin/admin.php');
		return { href: url.href, origin: url.origin, protocol: url.protocol };
	} catch {
		return { href: '', origin: 'null', protocol: '' };
	}
}

function element(extra = {}) {
	const listeners = new Map();
	return {
		className: '',
		style: {},
		removed: false,
		isConnected: true,
		attributes: new Map(),
		listeners,
		append() {},
		remove() {
			this.removed = true;
			this.isConnected = false;
		},
		addEventListener(name, callback) {
			listeners.set(name, callback);
		},
		setAttribute(name, value) {
			this.attributes.set(name, value);
		},
		hasAttribute(name) {
			return this.attributes.has(name);
		},
		matches: () => false,
		closest: () => null,
		getClientRects: () => [{}],
		focus() {
			this.ownerDocument.activeElement = this;
		},
		...extra,
	};
}

/**
 * Run the real host source against a small fake DOM, WordPress runtime and a
 * virtual clock. Nothing here renders markup: the SnackbarList props the host
 * passes are the observable contract.
 *
 * @param {Object} options
 */
function build(options = {}) {
	const {
		components = true,
		cssReady = true,
		renderThrows = false,
		noRender = false,
		readyState = 'complete',
	} = options;
	let clock = 0;
	let nextTimer = 1;
	const timers = new Map();
	const documentListeners = new Map();
	const windowListeners = new Map();
	const roots = [];
	const created = [];
	const targets = new Map();
	const containers = [];
	const noticeNodes = [];
	const document = {
		readyState,
		activeElement: null,
		querySelectorAll(selector) {
			if (selector === '[data-ran-booster-feedback]') {
				return containers.filter((container) => !container.removed);
			}
			if (
				selector === '[data-ran-booster-ui-notice][data-feedback-key]'
			) {
				return noticeNodes;
			}
			return options.candidates?.(selector) ?? [];
		},
		getElementById: (id) => targets.get(id) ?? null,
		querySelector: (selector) => targets.get(selector) ?? null,
		createElement() {
			// Every created node knows which nodes it contains and whether
			// the component rendered into it.
			const node = element({ ownerDocument: document });
			node.inside = new Set();
			node.contains = (candidate) => node.inside.has(candidate);
			node.querySelector = () => (node.rendered ? {} : null);
			created.push(node);
			return node;
		},
		addEventListener(name, callback) {
			documentListeners.set(name, callback);
		},
		body: element(),
	};
	const wpcontent = element();
	targets.set('wpcontent', wpcontent);
	targets.set('ran-booster-notice-icons', {
		content: {
			querySelector: (selector) => ({
				cloneNode: (deep) => ({ selector, deep }),
			}),
		},
	});
	const window = {
		innerWidth: 1000,
		innerHeight: 800,
		location: {
			href: 'https://example.test/wp-admin/admin.php?page=ran-booster',
			origin: 'https://example.test',
		},
		getComputedStyle: () => ({
			paddingLeft: cssReady ? '20px' : '0px',
			backgroundColor: cssReady ? 'rgba(0, 0, 0, 0.85)' : 'transparent',
		}),
		addEventListener(name, callback) {
			windowListeners.set(name, callback);
		},
		setTimeout(callback, delay) {
			const id = nextTimer++;
			timers.set(id, { callback, at: clock + delay });
			return id;
		},
		clearTimeout(id) {
			timers.delete(id);
		},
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
			i18n: { __: (text) => text },
			element: {
				createElement: (component, props) => ({ component, props }),
				flushSync: (callback) => callback(),
				createRoot() {
					const root = {
						notices: [],
						unmounted: false,
						renders: 0,
						render(tree) {
							if (renderThrows) {
								throw new Error('render');
							}
							root.renders++;
							root.notices = tree.props.notices;
							root.onRemove = tree.props.onRemove;
							const host = created.findLast(
								(node) =>
									node.className ===
									'ran-booster-snackbar-host'
							);
							host.rendered =
								!noRender && root.notices.length > 0;
						},
						unmount() {
							root.unmounted = true;
						},
					};
					roots.push(root);
					return root;
				},
			},
			components: components ? { SnackbarList() {} } : {},
		},
	};
	const env = {
		run: () =>
			Function(
				'window',
				'document',
				'Date',
				'URL',
				source
			)(window, document, { now: () => clock }, URL),
		window,
		document,
		roots,
		created,
		targets,
		documentListeners,
		windowListeners,
		get feedback() {
			return window.ranBoosterFeedback;
		},
		get host() {
			return created.findLast(
				(node) => node.className === 'ran-booster-snackbar-host'
			);
		},
		get root() {
			return roots.at(-1);
		},
		get notices() {
			return this.root && !this.root.unmounted ? this.root.notices : [];
		},
		tick(milliseconds) {
			const end = clock + milliseconds;
			for (;;) {
				const due = [...timers.entries()]
					.filter(([, timer]) => timer.at <= end)
					.sort((a, b) => a[1].at - b[1].at)[0];
				if (!due) {
					break;
				}
				timers.delete(due[0]);
				clock = due[1].at;
				due[1].callback();
			}
			clock = end;
		},
		pendingTimers: () => timers.size,
		target(id = 'inline-failure', extra = {}) {
			const node = element({ ownerDocument: document, ...extra });
			targets.set(id, node);
			return node;
		},
		// A node inside the rendered snackbar with the given uid.
		inside(notice, extra = {}) {
			return {
				...extra,
				closest: (selector) =>
					selector === '.components-snackbar'
						? { className: notice.className }
						: null,
			};
		},
		// A coded inline notice: it carries its own key and intent, and the host reads its first paragraph.
		notice({ key, intent, text, link = null, connected = true }) {
			const marks = new Set();
			const node = {
				isConnected: connected,
				text,
				hasAttribute: (name) =>
					name === 'data-ran-booster-ui-notice' || marks.has(name),
				setAttribute: (name) => marks.add(name),
				removeAttribute: (name) => marks.delete(name),
				getAttribute: (name) =>
					({
						'data-feedback-key': key,
						'data-ran-booster-ui-notice-intent': intent,
					})[name] ?? null,
				querySelector: (selector) => {
					if (selector.includes('notice-content')) {
						return { textContent: node.text };
					}
					return link &&
						selector === 'a.ran-booster-feedback__activity'
						? { textContent: link.text, ...resolve(link.href) }
						: null;
				},
			};
			noticeNodes.push(node);
			return node;
		},
		staticContainer(items) {
			const marks = new Set();
			const container = {
				removed: false,
				setAttribute: (name) => marks.add(name),
				hasAttribute: (name) => marks.has(name),
				items: [],
				querySelectorAll: () => [...container.items],
				querySelector: () => container.items[0] ?? null,
				remove() {
					container.removed = true;
				},
			};
			for (const spec of items) {
				const text = { textContent: spec.text };
				const link = spec.link
					? {
							textContent: spec.link.text,
							// Anchors resolve their own href and origin.
							...resolve(spec.link.href),
						}
					: null;
				const itemMarks = new Set();
				const item = {
					removed: false,
					setAttribute: (name) => itemMarks.add(name),
					hasAttribute: (name) => itemMarks.has(name),
					childNodes: link ? [text, link] : [text],
					getAttribute: (name) =>
						({
							'data-feedback-key': spec.key,
							'data-intent': spec.intent,
						})[name] ?? null,
					querySelector: (selector) =>
						selector === 'a.ran-booster-feedback__activity'
							? link
							: null,
					remove() {
						item.removed = true;
						container.items = container.items.filter(
							(candidate) => candidate !== item
						);
					},
				};
				container.items.push(item);
			}
			containers.push(container);
			return container;
		},
	};
	return env;
}

function boot(options) {
	const env = build(options);
	env.run();
	return env;
}

test('a success shows once with the success intent, explicit dismiss and a polite announcement', () => {
	const env = boot();
	assert.equal(env.feedback.show('Saved.'), true);
	assert.equal(env.notices.length, 1);
	const [notice] = env.notices;
	assert.equal(notice.content, 'Saved.');
	assert.equal(notice.explicitDismiss, true);
	assert.match(notice.className, /ran-booster-snackbar--success/);
	assert.equal(
		'spokenMessage' in notice,
		false,
		'The component announces success itself, politely.'
	);
	assert.deepEqual(notice.actions, []);
	assert.equal(env.host.className, 'ran-booster-snackbar-host');
});

test('each intent uses its matching decorative notice template icon', () => {
	for (const intent of ['success', 'info', 'warning', 'error']) {
		const env = boot();
		const options =
			intent === 'warning' || intent === 'error'
				? { intent, target: env.target() }
				: { intent };
		env.feedback.show('Message', options);
		let children;
		env.notices[0].icon.props.ref({
			replaceChildren: (...nodes) => {
				children = nodes;
			},
		});
		assert.deepEqual(children, [
			{
				selector: `[data-ran-booster-notice-icon="${intent}"]`,
				deep: true,
			},
		]);
	}
});

test('a success dismisses itself after exactly the one universal duration', () => {
	const env = boot();
	env.feedback.show('Saved.');
	env.tick(DURATION - 1);
	assert.equal(env.notices.length, 1);
	env.tick(1);
	assert.equal(env.notices.length, 0);
	assert.equal(env.root.unmounted, true);
	assert.equal(env.host.removed, true);
});

test('the duration is one constant owned by the host, never set per call', () => {
	assert.equal(source.match(/\b10000\b/g).length, 1);
	assert.equal(source.match(/const DURATION = 10000;/g).length, 1);
	assert.doesNotMatch(source, /options\.(duration|timeout)|duration:/);
	assert.doesNotMatch(source, /setTimeout\([^)]*\b\d{3,}\b/);
});

test('hover pauses the timer and resumes with the remaining time', () => {
	const env = boot();
	env.feedback.show('Saved.');
	const [notice] = env.notices;
	env.tick(4000);
	env.host.listeners.get('pointerover')({ target: env.inside(notice) });
	assert.equal(env.pendingTimers(), 0);
	env.tick(60000);
	assert.equal(env.notices.length, 1);
	env.host.listeners.get('pointerout')({
		target: env.inside(notice),
		relatedTarget: null,
	});
	env.tick(5999);
	assert.equal(env.notices.length, 1);
	env.tick(1);
	assert.equal(env.notices.length, 0);
});

test('focus pauses the timer and hover plus focus must both release it', () => {
	const env = boot();
	env.feedback.show('Saved.');
	const [notice] = env.notices;
	const node = env.inside(notice);
	env.tick(2000);
	env.host.listeners.get('focusin')({ target: node });
	env.host.listeners.get('pointerover')({ target: node });
	env.tick(30000);
	env.host.listeners.get('pointerout')({
		target: node,
		relatedTarget: null,
	});
	env.tick(30000);
	assert.equal(env.notices.length, 1, 'Focus still holds the item.');
	env.host.listeners.get('focusout')({
		target: node,
		relatedTarget: null,
	});
	env.tick(7999);
	assert.equal(env.notices.length, 1);
	env.tick(1);
	assert.equal(env.notices.length, 0);
});

test('moving between controls inside one item does not release the pause', () => {
	const env = boot();
	env.feedback.show('Saved.');
	const [notice] = env.notices;
	const first = env.inside(notice);
	const second = env.inside(notice);
	env.host.listeners.get('focusin')({ target: first });
	env.host.listeners.get('focusout')({
		target: first,
		relatedTarget: second,
	});
	env.tick(DURATION * 3);
	assert.equal(env.notices.length, 1);
});

test('pausing one item leaves the others on their own timers', () => {
	const env = boot();
	env.feedback.show('One.');
	env.tick(1000);
	env.feedback.show('Two.');
	const one = env.notices[0];
	env.host.listeners.get('pointerover')({ target: env.inside(one) });
	env.tick(DURATION);
	assert.deepEqual(
		env.notices.map((notice) => notice.content),
		['One.']
	);
});

test('Escape inside an item dismisses only that item', () => {
	const env = boot();
	env.feedback.show('One.');
	env.feedback.show('Two.');
	const [one] = env.notices;
	const keydown = env.host.listeners.get('keydown');
	keydown({ key: 'Enter', target: env.inside(one) });
	keydown({ key: 'Escape', target: { closest: () => null } });
	assert.equal(env.notices.length, 2);
	keydown({ key: 'Escape', target: env.inside(one) });
	assert.deepEqual(
		env.notices.map((notice) => notice.content),
		['Two.']
	);
});

test('the dismiss control removes one item and a late call for it is ignored', () => {
	const env = boot();
	env.feedback.show('One.');
	env.feedback.show('Two.');
	const [one, two] = env.notices;
	const { onRemove } = env.root;
	onRemove(one.id);
	assert.deepEqual(
		env.notices.map((notice) => notice.id),
		[two.id]
	);
	assert.doesNotThrow(() => onRemove(one.id));
	assert.equal(env.notices.length, 1);
});

test('at most three show and the oldest success is evicted first', () => {
	const env = boot();
	for (const text of ['One.', 'Two.', 'Three.', 'Four.']) {
		env.feedback.show(text);
	}
	assert.deepEqual(
		env.notices.map((notice) => notice.content),
		['Two.', 'Three.', 'Four.']
	);
	env.feedback.show('Five.');
	assert.deepEqual(
		env.notices.map((notice) => notice.content),
		['Three.', 'Four.', 'Five.']
	);
	env.tick(DURATION);
	assert.equal(env.notices.length, 0, 'Evicted items left no stray timer.');
});

test('a pointer to a persistent error is never evicted while a success can be', () => {
	const env = boot();
	const target = env.target();
	env.feedback.show('Release check failed.', {
		intent: 'error',
		id: 'pointer',
		target,
	});
	env.feedback.show('One.');
	env.feedback.show('Two.');
	env.feedback.show('Three.');
	assert.deepEqual(
		env.notices.map((notice) => notice.content),
		['Release check failed.', 'Two.', 'Three.']
	);
	env.feedback.show('Four.');
	assert.deepEqual(
		env.notices.map((notice) => notice.content),
		['Release check failed.', 'Three.', 'Four.']
	);
});

test('three pointers are never evicted: a new success is spoken, not shown, and a new pointer is omitted', () => {
	const env = boot();
	const spoken = [];
	env.window.wp.a11y = {
		speak: (message, level) => spoken.push([message, level]),
	};
	for (const id of ['a', 'b', 'c']) {
		env.feedback.show(`Pointer ${id}.`, {
			intent: id === 'b' ? 'warning' : 'error',
			id,
			target: env.target(`target-${id}`),
		});
	}
	const before = env.notices.map((notice) => notice.content);
	assert.equal(env.feedback.show('Saved.'), false);
	assert.equal(
		env.feedback.show('Pointer d.', {
			intent: 'error',
			id: 'd',
			target: env.target('target-d'),
		}),
		false
	);
	assert.deepEqual(
		env.notices.map((notice) => notice.content),
		before
	);
	const container = env.staticContainer([
		{ key: 's', intent: 'success', text: 'Settings saved.' },
	]);
	env.feedback.consume();
	assert.equal(container.items.length, 1, 'The static result stays.');
	assert.deepEqual(spoken, [['Settings saved.', 'polite']]);
});

test('two successes and a pointer: a new success evicts the oldest success', () => {
	const env = boot();
	env.feedback.show('One.');
	env.feedback.show('Failed.', {
		intent: 'error',
		id: 'p',
		target: env.target(),
	});
	env.feedback.show('Two.');
	env.feedback.show('Three.');
	assert.deepEqual(
		env.notices.map((notice) => notice.content),
		['Failed.', 'Two.', 'Three.']
	);
	env.feedback.show('Four.');
	env.feedback.show('Five.');
	assert.deepEqual(
		env.notices.map((notice) => notice.content),
		['Failed.', 'Four.', 'Five.']
	);
});

test('a pointer renders silent, untimed and dismissible, and only with a connected inline target', () => {
	const env = boot();
	assert.equal(
		env.feedback.show('Failed.', { intent: 'error', id: 'x' }),
		false,
		'An error never shows without the inline element it points to.'
	);
	const gone = env.target('gone');
	gone.isConnected = false;
	assert.equal(
		env.feedback.show('Failed.', {
			intent: 'error',
			id: 'x',
			target: gone,
		}),
		false
	);
	assert.equal(env.notices.length, 0);
	assert.equal(env.host, undefined, 'No host is mounted for a refusal.');

	const target = env.target();
	assert.equal(
		env.feedback.show('Failed.', { intent: 'error', id: 'x', target }),
		true
	);
	const [notice] = env.notices;
	assert.match(notice.className, /ran-booster-snackbar--error/);
	assert.equal(notice.explicitDismiss, true);
	assert.equal(notice.spokenMessage, '');
	assert.deepEqual(notice.actions, []);
	assert.equal(env.pendingTimers(), 0);
	env.tick(DURATION * 100);
	assert.equal(env.notices.length, 1, 'A pointer never auto-dismisses.');
	env.root.onRemove(notice.id);
	assert.equal(env.notices.length, 0);
});

test('a warning is a pointer too, with its own intent class and no timer', () => {
	const env = boot();
	env.feedback.show('Saved, with a warning.', {
		intent: 'warning',
		id: 'w',
		target: env.target(),
	});
	assert.match(env.notices[0].className, /ran-booster-snackbar--warning/);
	assert.equal(env.notices[0].spokenMessage, '');
	assert.equal(env.pendingTimers(), 0);
});

test('the pointer action focuses the inline failure, making a plain element focusable', () => {
	const env = boot();
	const plain = env.target('plain', { textContent: 'Additional guidance.' });
	plain.querySelectorAll = (selector) => (selector === 'p' ? [plain] : []);
	env.feedback.show('Failed.', { intent: 'error', id: 'p', target: plain });
	env.notices[0].actions[0].onClick();
	assert.equal(plain.attributes.get('tabindex'), '-1');
	assert.equal(env.document.activeElement, plain);

	const field = env.target('field', {
		matches: (s) => s.includes('input'),
		textContent: 'Additional guidance.',
	});
	field.querySelectorAll = (selector) =>
		selector.includes('textarea') ? [field] : [];
	env.feedback.show('Failed too.', {
		intent: 'error',
		id: 'f',
		target: field,
	});
	env.notices[1].actions[0].onClick();
	assert.equal(field.attributes.has('tabindex'), false);
	assert.equal(env.document.activeElement, field);
});

test('an info stands alone: polite, timed like a success, with no pointer and no target needed', () => {
	const env = boot();
	assert.equal(
		env.feedback.show('Not run.', { intent: 'info', id: 'i' }),
		true
	);
	const [notice] = env.notices;
	assert.match(notice.className, /ran-booster-snackbar--info/);
	assert.equal('spokenMessage' in notice, false);
	assert.deepEqual(notice.actions, []);
	env.tick(DURATION - 1);
	assert.equal(env.notices.length, 1);
	env.tick(1);
	assert.equal(env.notices.length, 0);
});

test('a static info is converted without a target and does not qualify a success', () => {
	const env = boot();
	const container = env.staticContainer([
		{ key: 'i', intent: 'info', text: 'Check not run.' },
		{ key: 's', intent: 'success', text: 'Saved.' },
	]);
	env.feedback.consume();
	assert.equal(container.items.length, 0);
	assert.deepEqual(
		env.notices.map((notice) => notice.className.match(/--(\w+)/)[1]),
		['info', 'success']
	);
});

test('an unknown intent or empty or non-string message shows nothing', () => {
	const env = boot();
	const target = env.target();
	assert.equal(env.feedback.show('Hi.', { intent: 'notice', target }), false);
	assert.equal(env.feedback.show('   '), false);
	assert.equal(env.feedback.show(undefined), false);
	assert.equal(env.feedback.show({ toString: () => 'Object text' }), false);
	assert.equal(env.notices.length, 0);
	env.feedback.show('  Trimmed.  ');
	assert.equal(env.notices[0].content, 'Trimmed.');
});

test('the same id shows once and restarts the timer instead of stacking', () => {
	const env = boot();
	env.feedback.show('Saved.');
	env.tick(6000);
	assert.equal(env.feedback.show('Saved.'), true);
	assert.equal(env.notices.length, 1);
	assert.equal(env.root.renders, 1, 'No second snackbar was rendered.');
	env.tick(9999);
	assert.equal(env.notices.length, 1);
	env.tick(1);
	assert.equal(env.notices.length, 0);
	env.feedback.show('Other copy.', { id: 'same' });
	env.feedback.show('Other copy.', { id: 'same' });
	assert.equal(env.notices.length, 1);
	assert.equal(env.notices[0].content, 'Other copy.');
});

test('a different message with the same key is its own item and an identical repeat still dedupes', () => {
	const env = boot();
	env.feedback.show('Changed 2 plugins to Disabled.', { id: 'bulk_policy' });
	env.tick(4000);
	env.feedback.show('Changed 2 plugins to Automatic.', {
		id: 'bulk_policy',
	});
	assert.deepEqual(
		env.notices.map((notice) => notice.content),
		['Changed 2 plugins to Disabled.', 'Changed 2 plugins to Automatic.']
	);
	// An identical repeat only resets that item's timer.
	env.tick(4000);
	env.feedback.show('Changed 2 plugins to Disabled.', { id: 'bulk_policy' });
	assert.equal(env.notices.length, 2);
	env.tick(DURATION - 1);
	assert.equal(env.notices.length, 1, 'The untouched item expired first.');
	assert.equal(env.notices[0].content, 'Changed 2 plugins to Disabled.');
	env.tick(1);
	assert.equal(env.notices.length, 0);
});

test('a success then a warning with the same key are two items, the warning a persistent pointer', () => {
	const env = boot();
	const target = env.target('plugins-result', {
		matches: () => true,
		setAttribute() {},
	});
	env.feedback.show('Changed 2 plugins to Enabled.', {
		id: 'bulk_plugin_state',
	});
	assert.equal(
		env.feedback.show('Changed 1 plugin; skipped 1.', {
			id: 'bulk_plugin_state',
			intent: 'warning',
			target,
		}),
		true
	);
	assert.equal(env.notices.length, 2);
	assert.match(env.notices[0].className, /--success/);
	assert.deepEqual(env.notices[0].actions, []);
	assert.match(env.notices[1].className, /--warning/);
	assert.deepEqual(env.notices[1].actions, []);
	env.tick(DURATION);
	assert.deepEqual(
		env.notices.map((notice) => notice.content),
		['Changed 1 plugin; skipped 1.'],
		'Only the success dismissed itself.'
	);
});

test('two pointers with the same key and different copy both stay until dismissed and share the one target', () => {
	const env = boot();
	const target = env.target('plugins-result', {
		matches: () => true,
		setAttribute() {},
	});
	env.feedback.show('First.', { id: 'bulk_error', intent: 'error', target });
	env.feedback.show('Second.', { id: 'bulk_error', intent: 'error', target });
	assert.equal(env.notices.length, 2);
	assert.equal(env.pendingTimers(), 0);
	env.tick(DURATION * 3);
	assert.equal(env.notices.length, 2);
});

test('different messages with the same key respect the queue limit', () => {
	const env = boot();
	for (const text of ['A.', 'B.', 'C.', 'D.']) {
		env.feedback.show(text, { id: 'bulk_policy' });
	}
	assert.deepEqual(
		env.notices.map((notice) => notice.content),
		['B.', 'C.', 'D.']
	);
});

test('a success may carry one link action built by the caller', () => {
	const env = boot();
	env.feedback.show('Queued 3 updates.', {
		action: { label: 'View activity', url: '/activity' },
	});
	assert.deepEqual(env.notices[0].actions, [
		{ label: 'View activity', url: '/activity' },
	]);
});

test('an unavailable host shows nothing so the caller keeps its own result', () => {
	assert.equal(
		boot({ components: false }).feedback.show('Saved.'),
		false,
		'SnackbarList missing'
	);
	const noStyle = boot({ cssReady: false });
	assert.equal(noStyle.feedback.show('Saved.'), false, 'styles missing');
	assert.equal(noStyle.host, undefined);
	const noRoot = boot();
	noRoot.window.wp.element.createRoot = undefined;
	assert.equal(noRoot.feedback.show('Saved.'), false, 'createRoot missing');
	const broken = boot({ renderThrows: true });
	assert.equal(broken.feedback.show('Saved.'), false, 'render failure');
	assert.equal(broken.host.removed, true, 'A failed host is removed.');
	assert.equal(broken.root.unmounted, true);
});

test('the host mounts once inside the Booster frame, not the content column', () => {
	const env = boot();
	const mounted = [];
	const frame = element();
	frame.append = (child) => {
		child.parentNode = frame;
		mounted.push(['frame', child]);
	};
	env.targets.set('.wrap.ran-booster-admin', frame);
	env.targets.get('wpcontent').append = (child) =>
		mounted.push(['wpcontent', child]);
	env.feedback.show('One.');
	env.feedback.show('Two.');
	assert.deepEqual(mounted, [['frame', env.host]]);
	assert.equal(env.roots.length, 1);
});

test('a swap that replaces the frame re-parents the host into the new frame', () => {
	const env = boot();
	const first = element();
	const second = element();
	first.append = (child) => (child.parentNode = first);
	second.append = (child) => (child.parentNode = second);
	env.targets.set('.wrap.ran-booster-admin', first);
	env.feedback.show('One.');
	assert.equal(env.host.parentNode, first);
	env.targets.set('.wrap.ran-booster-admin', second);
	env.documentListeners.get('htmx:afterSwap')?.();
	assert.equal(env.host.parentNode, second);
	assert.equal(env.roots.length, 1);
});

test('without a Booster frame the host falls back to the content column', () => {
	const env = boot();
	let appendedTo = null;
	env.targets.get('wpcontent').append = (child) => {
		appendedTo = child;
	};
	env.feedback.show('One.');
	assert.equal(appendedTo, env.host);
});

test('a server-rendered success becomes a snackbar and leaves no duplicate', () => {
	const env = boot();
	const container = env.staticContainer([
		{
			key: 'settings_saved',
			intent: 'success',
			text: 'Settings saved. ',
			link: {
				text: 'View activity',
				href: '/wp-admin/admin.php?page=activity',
			},
		},
	]);
	env.feedback.consume();
	assert.equal(env.notices.length, 1);
	assert.equal(
		env.notices[0].content,
		'Settings saved.',
		'The link text is not part of the message.'
	);
	assert.deepEqual(env.notices[0].actions, [
		{
			label: 'View activity',
			url: 'https://example.test/wp-admin/admin.php?page=activity',
		},
	]);
	assert.equal(container.items.length, 0);
	assert.equal(container.removed, true);
	env.feedback.consume();
	assert.equal(env.notices.length, 1, 'A second pass adds nothing.');
	assert.equal(env.root.renders, 1);
});

test('a link to another origin or a script URL is dropped, never made an action', () => {
	for (const href of [
		'https://evil.test/x',
		'javascript:alert(1)',
		'http://[bad',
	]) {
		const env = boot();
		env.staticContainer([
			{
				key: 'k',
				intent: 'success',
				text: 'Done.',
				link: { text: 'Open', href },
			},
		]);
		env.feedback.consume();
		assert.deepEqual(env.notices[0].actions, [], href);
	}
});

test('the message is only the fixed item text, not the URL, storage or any other source', () => {
	assert.doesNotMatch(
		source.slice(
			0,
			source.indexOf(
				"document.addEventListener('htmx:historyItemCreated'"
			)
		),
		/location\.(search|hash)|URLSearchParams|document\.cookie|localStorage|sessionStorage|innerHTML|insertAdjacentHTML|fetch\(|XMLHttpRequest/
	);
	const env = boot();
	env.window.location.search = '?message=Injected';
	env.staticContainer([{ key: 'k', intent: 'success', text: 'Fixed copy.' }]);
	env.feedback.consume();
	assert.equal(env.notices[0].content, 'Fixed copy.');
});

test('a coded failure notice becomes only a pointer to itself and stays in the page', () => {
	const env = boot();
	const notice = env.notice({
		key: 'check_failed',
		intent: 'error',
		text: 'The release check failed.',
	});
	assert.equal(env.feedback.consume(), 1);
	assert.equal(env.notices.length, 1);
	assert.equal(env.notices[0].content, 'The release check failed.');
	assert.match(env.notices[0].className, /--error/);
	assert.deepEqual(env.notices[0].actions, []);
	assert.equal(notice.hasAttribute('data-ran-booster-feedback-taken'), true);
	// A later pass does not take the same notice again.
	assert.equal(env.feedback.consume(), 0);
	assert.equal(env.notices.length, 1);
});

test('a queue summary notice stays in the page while the host shows its sentence with the Activity link', () => {
	const env = boot();
	const notice = env.notice({
		key: 'bulk_update_queue',
		intent: 'success',
		text: 'Queued 2 plugins for sequential branch reinstall. Skipped: 0.',
		link: {
			text: 'View Activity',
			href: '/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=activity',
		},
	});
	assert.equal(env.feedback.consume(), 1);
	assert.equal(
		env.notices[0].content,
		'Queued 2 plugins for sequential branch reinstall. Skipped: 0.'
	);
	assert.match(env.notices[0].className, /--success/);
	assert.equal(env.notices[0].actions[0].label, 'View Activity');
	assert.match(env.notices[0].actions[0].url, /panel=activity$/);
	// The progress notice is not a duplicate to remove: it stays, visible.
	assert.equal(notice.isConnected, true);
	assert.notEqual(notice.hidden, true);
	assert.equal(notice.hasAttribute('data-ran-booster-feedback-taken'), true);
	// A later pass does not show it again.
	assert.equal(env.feedback.consume(), 0);
	assert.equal(env.notices.length, 1);
});

test('a pointer to a coded notice goes once the notice is hidden or released, and stays while it keeps its result', () => {
	const env = boot();
	const released = env.notice({
		key: 'package_edit_failed',
		intent: 'error',
		text: 'The package changed.',
	});
	const hidden = env.notice({
		key: 'refresh_check_failed',
		intent: 'error',
		text: 'The release check failed.',
	});
	const queue = env.notice({
		key: 'bulk_update_queue',
		intent: 'warning',
		text: 'Queued 2 plugins. Skipped: 1.',
	});
	const delivery = env.target('delivery', { hidden: false });
	assert.equal(env.feedback.consume(), 3);
	assert.equal(
		env.feedback.show('Delivered.', {
			intent: 'warning',
			target: delivery,
		}),
		false
	);
	// A live progress rewrite keeps the queue result, so its pointer stays.
	queue.text = 'Queued 2 plugins. 1 running. Skipped: 1.';
	// Clearing the taken mark releases a notice for a new result.
	released.removeAttribute('data-ran-booster-feedback-taken');
	hidden.hidden = true;
	assert.equal(env.feedback.consume(), 1);
	assert.deepEqual(
		env.notices.map((notice) => notice.content),
		['Queued 2 plugins. Skipped: 1.', 'The package changed.']
	);
	// A target the host did not take from a notice is left to the caller.
	delivery.hidden = true;
	assert.equal(
		env.feedback.show('Delivered.', {
			intent: 'warning',
			target: delivery,
		}),
		true
	);
	assert.equal(env.feedback.show('Saved.'), false);
	assert.equal(env.notices.length, 3);
});

test('a hidden coded notice gets no pointer until it is shown', () => {
	const env = boot();
	const notice = env.notice({
		key: 'package_edit_failed',
		intent: 'error',
		text: 'The package changed.',
	});
	notice.hidden = true;
	assert.equal(env.feedback.consume(), 0);
	assert.equal(env.notices.length, 0);
	assert.equal(notice.hasAttribute('data-ran-booster-feedback-taken'), false);
	notice.hidden = false;
	assert.equal(env.feedback.consume(), 1);
	assert.deepEqual(
		env.notices.map((item) => item.content),
		['The package changed.']
	);
});

test('a coded notice that is no longer in the page is never shown, so a failure is never snackbar-only', () => {
	const env = boot();
	env.notice({
		key: 'a',
		intent: 'warning',
		text: 'Gone.',
		connected: false,
	});
	assert.equal(env.feedback.consume(), 0);
	assert.equal(env.notices.length, 0);
});

test('an info notice is one element: a timed snackbar reads its first paragraph and the notice stays', () => {
	const env = boot();
	const notice = env.notice({
		key: 'refresh_recent',
		intent: 'info',
		text: ' Checked a moment ago. ',
	});
	assert.equal(env.feedback.consume(), 1);
	assert.equal(env.notices[0].content, 'Checked a moment ago.');
	assert.match(env.notices[0].className, /--info/);
	assert.equal(env.notices[0].actions.length, 0);
	assert.equal(notice.hasAttribute('data-ran-booster-feedback-taken'), true);
	env.tick(DURATION);
	assert.equal(env.notices.length, 0);
});

test('when the host cannot render, the confirmed static result stays visible', () => {
	for (const options of [
		{ components: false },
		{ cssReady: false },
		{ renderThrows: true },
	]) {
		const env = boot(options);
		env.target('inline-failure');
		const container = env.staticContainer([
			{ key: 's', intent: 'success', text: 'Saved.' },
		]);
		env.feedback.consume();
		assert.equal(container.items.length, 1);
		assert.equal(container.removed, false);
	}
});

test('unknown static intents are left alone', () => {
	const env = boot();
	const container = env.staticContainer([
		{ key: 'x', intent: 'notice', text: 'Something.' },
	]);
	env.feedback.consume();
	assert.equal(container.items.length, 1);
	assert.equal(env.notices.length, 0);
});

test('static items convert on load and after each HTMX swap', () => {
	const loading = boot({ readyState: 'loading' });
	loading.staticContainer([{ key: 'a', intent: 'success', text: 'First.' }]);
	assert.equal(loading.notices.length, 0, 'Waits for the document.');
	loading.documentListeners.get('DOMContentLoaded')();
	assert.equal(loading.notices.length, 1);

	const ready = boot();
	ready.staticContainer([{ key: 'b', intent: 'success', text: 'Second.' }]);
	ready.documentListeners.get('htmx:afterSwap')();
	assert.equal(ready.notices.length, 1);
	assert.equal(ready.notices[0].content, 'Second.');
});

test('pagehide and htmx history restore tear the host down', () => {
	for (const event of ['pagehide', 'htmx:historyRestore']) {
		const env = boot();
		env.feedback.show('Saved.');
		env.feedback.show('Failed.', {
			intent: 'error',
			id: 'e',
			target: env.target(),
		});
		const listeners =
			event === 'pagehide' ? env.windowListeners : env.documentListeners;
		listeners.get(event)();
		assert.equal(env.root.unmounted, true, event);
		assert.equal(env.host.removed, true, event);
		assert.equal(env.pendingTimers(), 0, event);
		assert.doesNotThrow(() => env.tick(DURATION * 2));
		listeners.get(event)();
		env.feedback.show('After.');
		assert.equal(
			env.roots.length,
			2,
			'A later result mounts a fresh host.'
		);
		assert.equal(env.notices[0].content, 'After.');
	}
});

function fakeControl(options = {}) {
	return {
		isConnected: options.connected !== false,
		disabled: Boolean(options.disabled),
		getClientRects: () => (options.hidden ? [] : [{}]),
		getBoundingClientRect: () =>
			options.offscreen
				? { left: 0, top: -50, right: 50, bottom: -10 }
				: { left: 10, top: 10, right: 50, bottom: 50 },
		focus(settings) {
			assert.deepEqual(settings, { preventScroll: true });
			options.attempts?.push(options.name);
			if (!options.fail) {
				this.ownerDocument.activeElement = this;
			}
		},
	};
}

test('dismissing the item that holds focus returns focus to the first eligible control in the viewport', () => {
	const attempts = [];
	const make = (name, extra) =>
		Object.assign(fakeControl({ name, attempts, ...extra }), {
			ownerDocument: null,
		});
	const hidden = make('hidden', { hidden: true });
	const disabled = make('disabled', { disabled: true });
	const disconnected = make('disconnected', { connected: false });
	const failed = make('failed', { fail: true });
	const visible = make('visible');
	const offscreen = make('offscreen', { offscreen: true });
	const returnControl = make('return-control');
	const env = boot({
		candidates: (selector) =>
			selector.includes('save-numeric-bottom')
				? [offscreen]
				: [hidden, disabled, disconnected, failed, visible],
	});
	for (const node of [
		hidden,
		disabled,
		disconnected,
		failed,
		visible,
		offscreen,
		returnControl,
	]) {
		node.ownerDocument = env.document;
	}
	env.feedback.show('Saved.', { returnControl });
	const [notice] = env.notices;
	const inner = env.inside(notice);
	env.host.inside.add(inner);
	env.document.activeElement = inner;
	env.host.listeners.get('keydown')({ key: 'Escape', target: inner });
	assert.deepEqual(attempts, ['return-control']);
	assert.equal(env.document.activeElement, returnControl);
});

test('without a return control the next eligible candidate takes focus', () => {
	const attempts = [];
	const failed = fakeControl({ name: 'failed', fail: true, attempts });
	const visible = fakeControl({ name: 'visible', attempts });
	const offscreen = fakeControl({
		name: 'offscreen',
		offscreen: true,
		attempts,
	});
	const env = boot({
		candidates: (selector) =>
			selector.includes('save-numeric-bottom')
				? [offscreen]
				: [failed, visible],
	});
	for (const node of [failed, visible, offscreen]) {
		node.ownerDocument = env.document;
	}
	env.feedback.show('Saved.');
	const inner = env.inside(env.notices[0]);
	env.host.inside.add(inner);
	env.document.activeElement = inner;
	env.root.onRemove(env.notices[0].id);
	assert.deepEqual(attempts, ['failed', 'visible']);
	assert.equal(env.document.activeElement, visible);
});

test('focus is left alone when no candidate is visible or focus is elsewhere', () => {
	const env = boot({
		candidates: () => [
			Object.assign(fakeControl({ offscreen: true }), {
				ownerDocument: null,
				focus: () => assert.fail('Off-screen control was focused.'),
			}),
		],
	});
	env.feedback.show('One.');
	env.feedback.show('Two.');
	const [one, two] = env.notices;
	const inner = env.inside(one);
	env.host.inside.add(inner);
	env.document.activeElement = inner;
	env.root.onRemove(one.id);
	assert.equal(env.document.activeElement, inner);

	const outside = {};
	env.document.activeElement = outside;
	env.root.onRemove(two.id);
	assert.equal(env.document.activeElement, outside);
});

test('an item expiring or evicted never takes focus from a different item', () => {
	const env = boot({
		candidates: () => [
			Object.assign(fakeControl({}), {
				ownerDocument: null,
				focus: () => assert.fail('Focus was stolen.'),
			}),
		],
	});
	env.feedback.show('One.');
	env.feedback.show('Two.');
	const two = env.notices[1];
	const inner = env.inside(two);
	env.host.inside.add(inner);
	env.document.activeElement = inner;
	env.host.listeners.get('focusin')({ target: inner });
	env.tick(DURATION);
	assert.deepEqual(
		env.notices.map((notice) => notice.content),
		['Two.']
	);
	env.feedback.show('Three.');
	env.feedback.show('Four.');
	assert.equal(env.notices.length, 3);
	assert.equal(env.document.activeElement, inner);
});

test('a repeated result refreshes the control focus returns to', () => {
	const env = boot({
		candidates: () => [],
	});
	const first = { ...env.target('first'), isConnected: false };
	const second = env.target('second');
	env.feedback.show('Saved.', { returnControl: first });
	env.feedback.show('Saved.', { returnControl: second });
	const inner = env.inside(env.notices[0]);
	env.host.inside.add(inner);
	env.document.activeElement = inner;
	second.getClientRects = () => [{}];
	second.getBoundingClientRect = () => ({
		left: 1,
		top: 1,
		right: 2,
		bottom: 2,
	});
	second.disabled = false;
	second.focus = () => {
		env.document.activeElement = second;
	};
	env.root.onRemove(env.notices[0].id);
	assert.equal(env.document.activeElement, second);
});

function pointers(env, ids = ['a', 'b', 'c']) {
	const targets = {};
	for (const id of ids) {
		targets[id] = env.target(`target-${id}`);
		env.feedback.show(`Pointer ${id}.`, {
			intent: 'error',
			id,
			target: targets[id],
		});
	}
	return targets;
}

test('a pointer whose inline target was swapped away is dropped and frees its slot', () => {
	const env = boot();
	const targets = pointers(env);
	targets.a.isConnected = false;
	assert.equal(env.feedback.show('Saved.'), true);
	assert.deepEqual(
		env.notices.map((notice) => notice.content),
		['Pointer b.', 'Pointer c.', 'Saved.']
	);
});

test('consume drops stale pointers and unmounts when none is left', () => {
	const env = boot();
	const targets = pointers(env, ['a', 'b']);
	targets.a.isConnected = false;
	env.feedback.consume();
	assert.deepEqual(
		env.notices.map((notice) => notice.content),
		['Pointer b.']
	);
	targets.b.isConnected = false;
	env.documentListeners.get('htmx:afterSwap')();
	assert.equal(env.root.unmounted, true);
	assert.equal(env.host.removed, true);
});

test('a repeated pointer refreshes its target and Show details follows it', () => {
	const env = boot();
	const first = env.target('first');
	const second = env.target('second');
	for (const node of [first, second]) {
		node.textContent = 'Additional guidance.';
		node.querySelectorAll = (selector) => (selector === 'p' ? [node] : []);
	}
	env.feedback.show('Failed.', { intent: 'error', id: 'p', target: first });
	const [{ actions }] = env.notices;
	env.feedback.show('Failed.', { intent: 'error', id: 'p', target: second });
	assert.equal(env.notices.length, 1);
	actions[0].onClick();
	assert.equal(env.document.activeElement, second);
	assert.equal(first.attributes.has('tabindex'), false);
});

test('a repeated success is spoken again, a first one is announced by the component', () => {
	const env = boot();
	const spoken = [];
	env.window.wp.a11y = { speak: (...args) => spoken.push(args) };
	env.feedback.show('Saved.');
	assert.deepEqual(spoken, []);
	env.feedback.show('Saved.');
	env.feedback.show('Saved.');
	assert.deepEqual(spoken, [
		['Saved.', 'polite'],
		['Saved.', 'polite'],
	]);
});

test('an unshown static success is spoken once however many passes follow', () => {
	for (const options of [{}, { components: false }]) {
		const env = boot(options);
		const spoken = [];
		env.window.wp.a11y = { speak: (...args) => spoken.push(args) };
		pointers(env);
		env.staticContainer([
			{ key: 's', intent: 'success', text: 'Settings saved.' },
		]);
		env.feedback.consume();
		env.feedback.consume();
		env.documentListeners.get('htmx:afterSwap')();
		env.documentListeners.get('htmx:afterSwap')();
		assert.deepEqual(spoken, [['Settings saved.', 'polite']]);
	}
});

test('the Activity action needs an http or https link on this origin', () => {
	for (const href of [
		'blob:https://example.test/abc',
		'ftp://example.test/x',
	]) {
		const env = boot();
		env.staticContainer([
			{
				key: 'k',
				intent: 'success',
				text: 'Done.',
				link: { text: 'Open', href },
			},
		]);
		env.feedback.consume();
		assert.deepEqual(env.notices[0].actions, [], href);
	}
});

test('the public entry cannot be replaced or changed', () => {
	const env = boot();
	const descriptor = Object.getOwnPropertyDescriptor(
		env.window,
		'ranBoosterFeedback'
	);
	assert.equal(descriptor.writable, false);
	assert.equal(descriptor.configurable, false);
	assert.equal(Object.isFrozen(descriptor.value), true);
	assert.throws(() => {
		'use strict';
		env.window.ranBoosterFeedback = {};
	});
});

test('evicting the item that holds focus returns focus to a control', () => {
	const returnControl = Object.assign(fakeControl({}), {
		ownerDocument: null,
	});
	const env = boot();
	returnControl.ownerDocument = env.document;
	env.feedback.show('One.', { returnControl });
	env.feedback.show('Two.');
	env.feedback.show('Three.');
	const inner = env.inside(env.notices[0]);
	env.host.inside.add(inner);
	env.document.activeElement = inner;
	env.feedback.show('Four.');
	assert.equal(env.document.activeElement, returnControl);
	assert.deepEqual(
		env.notices.map((notice) => notice.content),
		['Two.', 'Three.', 'Four.']
	);
});

test('a snackbar that did not render is refused and torn down', () => {
	const env = boot({ noRender: true });
	assert.equal(env.feedback.show('Saved.'), false);
	assert.equal(env.host.removed, true);
	assert.equal(env.root.unmounted, true);
});

test('no stylesheet rule hides a feedback result: a coded notice is the only element', () => {
	const css = fs.readFileSync(
		new URL(
			'../../assets/ran-booster/25-admin-primitives.css',
			import.meta.url
		),
		'utf8'
	);
	assert.doesNotMatch(css, /data-feedback-target/);
	assert.doesNotMatch(
		css,
		/\.ran-booster-feedback__item[^{]*\{[^}]*display:\s*none/
	);
	assert.doesNotMatch(source, /data-feedback-target/);
});

test('a taken success strips the result arguments on first render', () => {
	const env = build();
	const replaced = [];
	env.window.history = {
		state: null,
		replaceState: (state, title, url) => replaced.push(String(url)),
	};
	env.window.location.href =
		'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=a&ran_booster_result=install&ran_booster_package=a&_ran_booster_notice_nonce=n&ran_booster_bulk_changed=2&ran_booster_extension_result=installed';
	env.staticContainer([
		{ key: 'package_install', intent: 'success', text: 'Installed.' },
	]);
	env.run();
	assert.equal(env.notices.length, 1);
	assert.deepEqual(replaced, [
		'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=a',
	]);
});

test('a lock refusal landing keeps failure URL parameters on reload while cleanResultUrl still strips the lock token', () => {
	const env = build();
	const replaced = [];
	env.window.history = {
		state: null,
		replaceState: (state, title, url) => replaced.push(String(url)),
	};
	env.window.location.href =
		'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&ran_booster_interaction_operation=core%3Adelete-access-profile&ran_booster_interaction_target=t&ran_booster_interaction_outcome=unexpected_failure&ran_booster_interaction_return=r&ran_booster_interaction_error_region=e&ran_booster_interaction_lock=1700000000.123456789123456789123456789&_ran_booster_interaction_nonce=n';
	env.notice({
		key: 'interaction_unexpected_failure',
		intent: 'error',
		text: 'We could not complete that request. Please try again.',
	});
	env.run();
	assert.equal(env.notices.length, 1);
	assert.deepEqual(replaced, []);
	env.window.ranBoosterFeedback.cleanResultUrl();
	assert.deepEqual(replaced, [
		'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials',
	]);
});

test('a Core provider interaction landing focuses the section heading, and nothing else does', () => {
	const HEADING = '[data-ran-booster-provider-profile-focus]';
	const landing = (query, { heading = true, items = true } = {}) => {
		const env = build();
		env.window.history = { state: null, replaceState() {} };
		env.window.location.href = `https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh${query}`;
		const node = element({ ownerDocument: env.document });
		if (heading) {
			env.targets.set(HEADING, node);
		}
		if (items) {
			env.staticContainer([
				{ key: 'k', intent: 'success', text: 'Credential removed.' },
			]);
		}
		env.run();
		return env.document.activeElement === node;
	};
	const marker = (operation) =>
		`&ran_booster_interaction_operation=${operation}&ran_booster_interaction_target=t&_ran_booster_interaction_nonce=n`;

	assert.equal(landing(marker('core:delete-access-profile')), true);
	assert.equal(landing(marker('core:delete-webhook-profile')), true);
	// A page without the heading is unaffected, and so is a landing the host took nothing from.
	assert.equal(
		landing(marker('core:delete-access-profile'), { heading: false }),
		false
	);
	assert.equal(
		landing(marker('core:delete-access-profile'), { items: false }),
		false
	);
	// An add-on's operation, or no interaction marker, leaves focus alone.
	assert.equal(landing(marker('addon:remove-row')), false);
	assert.equal(landing('&ran_booster_result=install'), false);
});

test('the address is kept when the host takes nothing or on a later swap', () => {
	const env = build({ components: false });
	const replaced = [];
	env.window.history = {
		state: null,
		replaceState: (state, title, url) => replaced.push(String(url)),
	};
	env.window.location.href =
		'https://example.test/wp-admin/admin.php?ran_booster_result=install&_ran_booster_notice_nonce=n';
	env.staticContainer([
		{ key: 'package_install', intent: 'success', text: 'Installed.' },
	]);
	env.run();
	assert.deepEqual(replaced, [], 'host unavailable: result stays static');
	env.feedback.consume();
	assert.deepEqual(replaced, [], 'a swap never strips the address');
});

test('only result arguments are stripped and foreign arguments survive', () => {
	const env = build();
	const replaced = [];
	env.window.history = {
		state: { keep: true },
		replaceState: (state, title, url) =>
			replaced.push([state, String(url)]),
	};
	env.window.location.href =
		'https://example.test/wp-admin/admin.php?page=ran-booster-extensions&s=term&ran_booster_bulk_error=stale&ran_booster_extension_id=x&ran_booster_extension_result=installed&utm=1';
	env.staticContainer([
		{ key: 'extension_installed', intent: 'success', text: 'Done.' },
	]);
	env.run();
	assert.deepEqual(replaced, [
		[
			{ keep: true },
			'https://example.test/wp-admin/admin.php?page=ran-booster-extensions&s=term&utm=1',
		],
	]);
});

test('a failing replaceState never throws out of the host', () => {
	const env = build();
	env.window.history = {
		state: null,
		replaceState() {
			throw new Error('blocked');
		},
	};
	env.window.location.href =
		'https://example.test/wp-admin/admin.php?ran_booster_result=install&_ran_booster_notice_nonce=n';
	env.staticContainer([
		{ key: 'package_install', intent: 'success', text: 'Installed.' },
	]);
	assert.doesNotThrow(() => env.run());
	assert.equal(env.notices.length, 1);
});

test('a notice that left the page stays unshown and the address is kept', () => {
	const env = build();
	const replaced = [];
	env.window.history = {
		state: null,
		replaceState: (state, title, url) => replaced.push(String(url)),
	};
	env.window.location.href =
		'https://example.test/wp-admin/admin.php?ran_booster_bulk_error=stale&_ran_booster_bulk_notice_nonce=n';
	env.notice({
		key: 'bulk_error',
		intent: 'error',
		text: 'Stale.',
		connected: false,
	});
	env.run();
	assert.equal(env.notices.length, 0);
	assert.deepEqual(replaced, []);
});

// The result address is stripped on first render for every consumed result,
// so a reload or Back shows no earlier result.
function loadEnv(href, items, { notices = [] } = {}) {
	const env = build();
	const replaced = [];
	env.window.history = {
		state: { htmx: true },
		replaceState: (state, title, url) =>
			replaced.push([state, String(url)]),
	};
	env.window.location.href = href;
	notices.forEach((spec) => env.notice(spec));
	const container = env.staticContainer(items);
	return { env, replaced, container };
}

const BASE = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins';
const FAILURE_URL = `${BASE}&ran_booster_bulk_error=stale&_ran_booster_bulk_notice_nonce=n&package=a`;
const FAILURE = {
	key: 'bulk_error',
	intent: 'error',
	text: 'Stale.',
};

test('a native General Settings success clears its marker only after the host displays it', () => {
	const page =
		'https://example.test/wp-admin/admin.php?page=ran-booster-settings&keep=1';
	const anchor = '#ran-booster-general-heading';
	const url = `${page}&general_saved=1${anchor}`;
	const item = {
		key: 'general_saved',
		intent: 'success',
		text: 'Settings saved.',
	};
	const { env, replaced, container } = loadEnv(url, [item]);
	env.run();
	assert.equal(env.notices[0].content, item.text);
	assert.equal(container.removed, true);
	assert.deepEqual(replaced, [[{ htmx: true }, page + anchor]]);

	const unshown = loadEnv(url, [item]);
	delete unshown.env.window.wp.components.SnackbarList;
	unshown.env.run();
	assert.equal(unshown.container.removed, false);
	assert.deepEqual(unshown.replaced, []);
});

test('a shown webhook success strips its signed result and keeps the repository address', () => {
	const page =
		'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=101';
	const query =
		'webhook_management_result=configuration_confirmed&webhook_management_operation=validate&webhook_management_state=succeeded&webhook_management_ping=ping_requested&webhook_management_ping_state=succeeded&webhook_management_since=1800000000&webhook_management_provider=gh&webhook_management_repository=101&_ran_booster_webhook_result_nonce=n';
	const { env, replaced } = loadEnv(`${page}&${query}#webhook`, [], {
		notices: [
			{
				key: 'webhook_management_configuration_confirmed',
				intent: 'success',
				text: 'Settings match.',
			},
		],
	});
	env.run();
	assert.equal(env.notices[0].content, 'Settings match.');
	assert.deepEqual(replaced, [[{ htmx: true }, page + '#webhook']]);
});

test('a shown recovery result clears the signed package arguments and keeps navigation', () => {
	const page = `${BASE}&recovery=1&recovery_target=a&relink=a`;
	const query =
		'ran_booster_result=unlink&ran_booster_package=a&_ran_booster_notice_nonce=n';
	const { env, replaced } = loadEnv(`${page}&${query}#details`, [
		{
			key: 'package_unlink',
			intent: 'success',
			text: 'Management removed.',
		},
	]);
	env.run();
	assert.equal(env.notices.length, 1);
	assert.deepEqual(replaced, [[{ htmx: true }, page + '#details']]);
});

test('a rate-limited save warning notice keeps its URL parameters on load while cleanResultUrl clears signed retry details (#998)', () => {
	const page = `${BASE}&package=a`;
	const result =
		'ran_booster_result=edit-rate-limited&ran_booster_package=a&_ran_booster_notice_nonce=n&ran_booster_retry_provider=gh&ran_booster_retry_at=1800000000';
	const { env, replaced } = loadEnv(`${page}&${result}#settings`, [], {
		notices: [
			{
				key: 'package_edit_unverified',
				intent: 'warning',
				text: 'Saved using existing details.',
			},
		],
	});
	env.run();
	assert.equal(env.notices.length, 1);
	assert.deepEqual(replaced, []);
	env.window.ranBoosterFeedback.cleanResultUrl();
	assert.deepEqual(replaced, [[{ htmx: true }, page + '#settings']]);
});

test('a taken failure notice preserves failure URL arguments so reload keeps the inline notice (#998)', () => {
	const { env, replaced } = loadEnv(FAILURE_URL, [], {
		notices: [FAILURE],
	});
	env.run();
	assert.deepEqual(
		env.notices.map((notice) => notice.content),
		['Stale.']
	);
	assert.deepEqual(replaced, []);
});

test('a taken bulk queue notice strips the bulk result arguments, so a reload shows no summary', () => {
	const bulk =
		'ran_booster_bulk_operation=queue-update&ran_booster_bulk_selected=2&ran_booster_bulk_changed=0&ran_booster_bulk_unchanged=0&ran_booster_bulk_queued=2&ran_booster_bulk_skips=&ran_booster_bulk_runner=scheduled&ran_booster_bulk_error=&_ran_booster_bulk_notice_nonce=n';
	const { env, replaced } = loadEnv(`${BASE}&${bulk}&package=a`, [], {
		notices: [
			{
				key: 'bulk_update_queue',
				intent: 'success',
				text: 'Queued 2 plugins for sequential branch reinstall. Skipped: 0.',
			},
		],
	});
	env.run();
	assert.equal(env.notices.length, 1);
	assert.deepEqual(replaced, [[{ htmx: true }, `${BASE}&package=a`]]);
});

test('a consumed release check failure preserves its URL arguments so reload keeps the inline failure notice (#998)', () => {
	const url = `${BASE}&ran_booster_release_result=refresh_check_failed&ran_booster_release_success=0&ran_booster_release_result_nonce=n`;
	const { env, replaced } = loadEnv(url, [], {
		notices: [
			{
				key: 'refresh_check_failed',
				intent: 'error',
				text: 'Failed.',
			},
		],
	});
	env.run();
	assert.deepEqual(replaced, []);
});

test('a success item alongside a failure notice preserves failure URL parameters and keeps the failure record in the page (#998)', () => {
	const { env, replaced } = loadEnv(
		`${FAILURE_URL}&ran_booster_result=install&_ran_booster_notice_nonce=m`,
		[{ key: 'package_install', intent: 'success', text: 'Installed.' }],
		{ notices: [FAILURE] }
	);
	env.run();
	assert.equal(env.notices.length, 2);
	assert.deepEqual(replaced, []);
});

test('a taken info item strips the address too', () => {
	const { env, replaced } = loadEnv(
		`${BASE}&ran_booster_result=install&_ran_booster_notice_nonce=n`,
		[{ key: 'x_info', intent: 'info', text: 'Checked.' }]
	);
	env.run();
	assert.equal(replaced.length, 1);
});

// Documentation-level check, not a pin: a stripped address has no items, so
// the old host passed this too. The failure-pointer and mixed-container tests
// above are the pins.
test('a reload or Back to the stripped address shows no result and no snackbar', () => {
	const { env, replaced } = loadEnv(`${BASE}&package=a`, []);
	env.run();
	assert.equal(env.notices.length, 0);
	assert.deepEqual(replaced, []);
});

test('a page with no result argument and a flash item is unaffected', () => {
	const { env, replaced } = loadEnv(BASE, [
		{ key: 'release_check_current', intent: 'success', text: 'Checked.' },
	]);
	env.run();
	assert.deepEqual(
		env.notices.map((notice) => notice.content),
		['Checked.']
	);
	assert.deepEqual(replaced, []);
});

const SIGNED_URL =
	'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&ran_booster_interaction_operation=o&ran_booster_interaction_target=t&ran_booster_interaction_outcome=success&ran_booster_interaction_return=r&ran_booster_interaction_error_region=e&_ran_booster_interaction_nonce=n';

test('a taken signed outcome shows its text and strips the interaction marker', () => {
	const { env, replaced } = loadEnv(SIGNED_URL, [
		{
			key: 'interaction_success',
			intent: 'success',
			text: 'Add-on saved.',
		},
	]);
	env.run();
	assert.deepEqual(
		env.notices.map((notice) => notice.content),
		['Add-on saved.']
	);
	assert.deepEqual(replaced, [
		[
			{ htmx: true },
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh',
		],
	]);
});

test('a reload on the stripped signed address shows nothing and strips nothing', () => {
	const { env, replaced } = loadEnv(
		'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh',
		[]
	);
	env.run();
	assert.equal(env.notices.length, 0);
	assert.deepEqual(replaced, []);
});

// A notice the host cannot show does not count as taken, so the address is
// left as it is.
test('an unshown notice does not count as taken and the address is left alone', () => {
	const { env, replaced } = loadEnv(FAILURE_URL, [], {
		notices: [{ ...FAILURE, connected: false }],
	});
	env.run();
	assert.equal(env.notices.length, 0);
	assert.deepEqual(replaced, []);
});

test('duplicate and whitespace detail omit the action, including after a repeat', () => {
	const env = boot();
	const target = env.target();
	const paragraph = element({
		textContent: ' Failed.  \n',
		ownerDocument: env.document,
	});
	target.querySelectorAll = (selector) =>
		selector === 'p' ? [paragraph, element({ textContent: '  \n ' })] : [];
	env.feedback.show('Failed.', { intent: 'warning', id: 'rate', target });
	assert.deepEqual(env.notices[0].actions, []);
	paragraph.textContent = 'Try again later.';
	env.feedback.show('Failed.', { intent: 'warning', id: 'rate', target });
	assert.equal(env.notices[0].actions[0].label, 'Show details');
	paragraph.textContent = ' Failed. ';
	env.feedback.show('Failed.', { intent: 'warning', id: 'rate', target });
	assert.deepEqual(env.notices[0].actions, []);
	assert.equal(env.pendingTimers(), 0);
});

test('details opens native or enhanced disclosure and focuses its trigger', () => {
	for (const enhanced of [false, true]) {
		const env = boot();
		const target = env.target();
		const native = { open: false };
		let clicks = 0;
		let scrolled = false;
		const trigger = element({
			ownerDocument: env.document,
			matches: (selector) => (selector === 'summary' ? !enhanced : true),
			parentElement: enhanced ? {} : native,
			getAttribute: () => 'false',
			click: () => clicks++,
			scrollIntoView: () => {
				scrolled = true;
			},
		});
		target.querySelectorAll = (selector) =>
			(
				enhanced
					? selector.includes('aria-expanded')
					: selector === 'details > summary'
			)
				? [trigger]
				: [];
		env.feedback.show('Failed.', { intent: 'error', target });
		env.notices[0].actions[0].onClick();
		assert.equal(env.document.activeElement, trigger);
		assert.equal(scrolled, true);
		assert.equal(native.open, !enhanced);
		assert.equal(clicks, enhanced ? 1 : 0);
	}
});

test('a linked action is focused and never followed automatically', () => {
	const env = boot();
	const target = env.target();
	let clicks = 0;
	const link = element({
		ownerDocument: env.document,
		matches: () => true,
		click: () => clicks++,
	});
	target.querySelectorAll = (selector) =>
		selector.includes('a[href]') ? [link] : [];
	env.feedback.show('Failed.', { intent: 'error', target });
	env.notices[0].actions[0].onClick();
	assert.equal(env.document.activeElement, link);
	assert.equal(clicks, 0);
});

test('a coded notice with data-feedback-summary uses the concise summary and offers Show details when extra paragraphs exist', () => {
	const env = build();
	const replaced = [];
	env.window.history = {
		state: { htmx: true },
		replaceState: (state, title, url) =>
			replaced.push([state, String(url)]),
	};
	env.window.location.href =
		'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=101&webhook_management_result=configuration_drift&webhook_management_operation=validate&webhook_management_state=succeeded&webhook_management_ping=skipped&webhook_management_provider=gh&webhook_management_repository=101&webhook_management_marker=0123456789abcdef0123456789abcdef&_ran_booster_webhook_result_nonce=n';
	const p1 = element({
		textContent:
			'Settings: The webhook settings on GitHub do not match this site. Repair it to update them.',
		ownerDocument: env.document,
	});
	const p2 = element({
		textContent: 'Ping: Skipped because the settings did not match.',
		ownerDocument: env.document,
	});
	const notice = env.notice({
		key: 'webhook_management_configuration_drift',
		intent: 'error',
		text: p1.textContent,
	});
	const baseGetAttribute = notice.getAttribute;
	notice.getAttribute = (name) =>
		name === 'data-feedback-summary'
			? 'The webhook settings on GitHub do not match this site. Repair it to update them.'
			: baseGetAttribute(name);
	notice.querySelectorAll = (selector) => (selector === 'p' ? [p1, p2] : []);
	const baseQuerySelector = notice.querySelector;
	notice.querySelector = (selector) =>
		selector === '[data-ran-booster-ui-notice-content]'
			? {
					querySelectorAll: (child) =>
						child === 'p' ? [p1, p2] : [],
				}
			: baseQuerySelector(selector);
	env.run();

	assert.equal(env.notices.length, 1);
	assert.equal(
		env.notices[0].content,
		'The webhook settings on GitHub do not match this site. Repair it to update them.'
	);
	assert.equal(env.notices[0].actions[0].label, 'Show details');
	assert.deepEqual(replaced, []);
});

test('a coded notice with a title part uses the title as its pointer summary instead of the description paragraph', () => {
	const env = build();
	const notice = env.notice({
		key: 'refresh_check_failed',
		intent: 'error',
		text: 'Booster could not finish the check. Try again; if it repeats, see Activity.',
	});
	const title = element({
		textContent: 'The release check failed.',
		ownerDocument: env.document,
	});
	const baseQuerySelector = notice.querySelector;
	notice.querySelector = (selector) =>
		selector === '.ran-wp-ui-notice__title'
			? title
			: baseQuerySelector(selector);
	env.run();

	assert.equal(env.notices.length, 1);
	assert.equal(env.notices[0].content, 'The release check failed.');
});

test('save-and-check pairs preserve failure URLs on error/warning notices while success landings strip only result args (#998)', () => {
	const cases = [
		{
			url: 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php&ran_booster_result=edit&ran_booster_package=example%2Fexample.php&_ran_booster_notice_nonce=n&ran_booster_release_save_check=failed&_ran_booster_release_save_nonce=rn',
			key: 'package_release_check',
			intent: 'error',
			expected: null,
		},
		{
			url: 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php&ran_booster_result=edit&ran_booster_package=example%2Fexample.php&_ran_booster_notice_nonce=n&ran_booster_repository_branch_check=0123456789abcdef&_ran_booster_repository_branch_nonce=bn',
			key: 'package_branch_check',
			intent: 'warning',
			expected: null,
		},
		{
			url: 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php&source_view=branch&ran_booster_open_advanced=1&ran_booster_repository_branch_check=0123456789abcdef&_ran_booster_repository_branch_nonce=bn&general_saved=1#ran-booster-branch-readiness',
			key: 'general_saved',
			intent: 'success',
			expected:
				'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php&source_view=branch&ran_booster_open_advanced=1&ran_booster_repository_branch_check=0123456789abcdef&_ran_booster_repository_branch_nonce=bn#ran-booster-branch-readiness',
		},
	];

	for (const item of cases) {
		const env = build();
		const replaced = [];
		env.window.history = {
			state: { save: true },
			replaceState: (state, title, url) =>
				replaced.push([state, String(url)]),
		};
		env.window.location.href = item.url;
		env.notice({
			key: item.key,
			intent: item.intent,
			text: 'Result notice.',
		});
		env.run();
		assert.deepEqual(
			replaced,
			item.expected ? [[{ save: true }, item.expected]] : []
		);
	}
});
