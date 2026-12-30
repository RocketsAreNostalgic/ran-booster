import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-announce.js', import.meta.url),
	'utf8'
);
const assets = new URL('../../assets/', import.meta.url);

function install() {
	const spoken = [];
	const window = {
		wp: {
			a11y: {
				speak: (message, politeness) =>
					spoken.push({ message, politeness }),
			},
		},
	};
	vm.runInNewContext(source, { window });
	return { announce: window.ranBoosterAnnounce, spoken, window };
}

function host(attributes = {}) {
	return {
		closest: () =>
			Object.keys(attributes).length
				? { getAttribute: (name) => attributes[name] ?? null }
				: null,
	};
}

test('speaks through wp.a11y.speak with polite by default and assertive for errors', () => {
	const { announce, spoken } = install();
	assert.equal(announce('  Saved.  '), true);
	assert.equal(announce('Failed.', 'assertive'), true);
	assert.equal(announce('Unknown level.', 'loud'), true);
	assert.deepEqual(spoken, [
		{ message: 'Saved.', politeness: 'polite' },
		{ message: 'Failed.', politeness: 'assertive' },
		{ message: 'Unknown level.', politeness: 'polite' },
	]);
});

test('empty or non-string messages are not spoken', () => {
	const { announce, spoken } = install();
	assert.equal(announce(''), false);
	assert.equal(announce('   '), false);
	assert.equal(announce(undefined), false);
	assert.equal(announce(null, 'assertive'), false);
	assert.deepEqual(spoken, []);
});

test('a host inside active rendered live markup is not spoken a second time', () => {
	const { announce, spoken } = install();
	assert.equal(
		announce('Rendered.', 'assertive', host({ role: 'alert' })),
		false
	);
	assert.equal(
		announce('Rendered.', 'polite', host({ 'aria-live': 'polite' })),
		false
	);
	assert.equal(
		announce('Muted.', 'assertive', host({ 'aria-live': 'off' })),
		true
	);
	assert.equal(announce('Plain.', 'polite', host()), true);
	assert.deepEqual(spoken, [
		{ message: 'Muted.', politeness: 'assertive' },
		{ message: 'Plain.', politeness: 'polite' },
	]);
});

test('the consolidated scripts announce only through the helper', () => {
	for (const file of [
		'ran-booster-enhanced-mutations.js',
		'ran-booster-portability.js',
		'ran-booster-settings.js',
		'ran-booster-repository-picker.js',
		'ran-booster-extensions.js',
		'notice-preference.js',
	]) {
		const script = fs.readFileSync(new URL(file, assets), 'utf8');
		assert.match(script, /window\.ranBoosterAnnounce\(/, file);
		assert.doesNotMatch(script, /wp\??\.a11y/, file);
		assert.doesNotMatch(
			script,
			/setAttribute\(\s*'(role|aria-live)'|(?<!\[)(role|aria-live)="(alert|status|polite|assertive)"/,
			file
		);
	}
});

test('notice-preference.js reveals dismiss button, posts provider-trust state, manages focus, and announces politely', async () => {
	const script = fs.readFileSync(
		new URL('notice-preference.js', assets),
		'utf8'
	);
	const listeners = new Map();
	const spoken = [];
	const requests = [];
	let focused = null;
	let removed = false;
	const state = 'provider-trust-v1:' + 'a'.repeat(64);
	const heading = {
		attrs: {},
		setAttribute(name, value) {
			this.attrs[name] = value;
		},
		focus() {
			focused = this;
		},
	};
	const button = {
		hidden: true,
		disabled: false,
		style: { display: 'none' },
		dataset: {},
		attrs: {},
		getAttribute(name) {
			return this.attrs[name] ?? null;
		},
		setAttribute(name, value) {
			this.attrs[name] = value;
		},
		removeAttribute(name) {
			delete this.attrs[name];
		},
		closest(selector) {
			if (selector.includes('.notice-dismiss')) {
				return this;
			}
			return selector ===
				'[data-ran-booster-notice-preference="provider-trust"]'
				? notice
				: null;
		},
	};
	const notice = {
		dataset: { ranBoosterNoticeState: state },
		ownerDocument: { activeElement: button },
		attrs: {},
		setAttribute(name, value) {
			this.attrs[name] = value;
		},
		removeAttribute(name) {
			delete this.attrs[name];
		},
		contains(node) {
			return node === button;
		},
		querySelector(selector) {
			return selector === '.notice-dismiss' ? button : null;
		},
		querySelectorAll(selector) {
			return selector.includes('.notice-dismiss') ? [button] : [];
		},
		remove() {
			removed = true;
		},
	};
	const document = {
		getElementById(id) {
			return id === 'ran-booster-provider-heading' ? heading : null;
		},
		querySelector() {
			return null;
		},
		querySelectorAll(selector) {
			return selector ===
				'[data-ran-booster-notice-preference="provider-trust"]'
				? [notice]
				: [];
		},
		addEventListener(type, fn) {
			listeners.set(type, fn);
		},
	};
	const window = {
		ranBoosterProviderTrustNotice: {
			ajaxUrl: '/wp-admin/admin-ajax.php',
			action: 'ran_booster_dismiss_development_safety_notice',
			nonce: 'nonce-123',
			dismissedMessage: 'Notice dismissed.',
			errorMessage: 'Failed.',
		},
		ranBoosterAnnounce(message, politeness) {
			spoken.push({ message, politeness });
		},
		fetch(url, options) {
			requests.push({ url, options });
			return Promise.resolve({
				ok: true,
				json: () => Promise.resolve({ success: true }),
			});
		},
	};
	vm.runInNewContext(script, { window, document, URLSearchParams });
	assert.equal(button.hidden, false);
	assert.equal(button.style.display, '');

	listeners.get('click')({
		target: button,
		preventDefault() {},
		stopImmediatePropagation() {},
	});
	assert.equal(notice.attrs['aria-busy'], 'true');
	assert.equal(button.attrs['aria-disabled'], 'true');
	await new Promise((resolve) => setImmediate(resolve));

	assert.equal(requests.length, 1);
	const params = new URLSearchParams(requests[0].options.body);
	assert.equal(
		params.get('action'),
		'ran_booster_dismiss_development_safety_notice'
	);
	assert.equal(params.get('nonce'), 'nonce-123');
	assert.equal(params.get('mode'), 'dismiss');
	assert.equal(params.get('state'), state);
	assert.equal(removed, true);
	assert.equal(focused, heading);
	assert.equal(heading.attrs.tabindex, '-1');
	assert.deepEqual(spoken, [
		{ message: 'Notice dismissed.', politeness: 'polite' },
	]);

	// Replaying historyRestore removes a restored notice with the same dismissed state.
	removed = false;
	listeners.get('htmx:historyRestore')();
	assert.equal(removed, true);
});
