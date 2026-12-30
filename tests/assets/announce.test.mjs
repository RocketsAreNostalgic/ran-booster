import assert from 'node:assert/strict';
import test from 'node:test';
import { makeEl, makeEvent, readAsset, runAsset } from './helpers.mjs';

const source = readAsset('ran-booster-announce.js');

function install() {
	const spoken = [];
	const { win } = runAsset(source, {
		win: {
			wp: {
				a11y: {
					speak: (message, politeness) =>
						spoken.push({ message, politeness }),
				},
			},
		},
	});
	return { announce: win.ranBoosterAnnounce, spoken, window: win };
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
		const script = readAsset(file);
		assert.match(script, /window\.ranBoosterAnnounce\(/, file);
		assert.doesNotMatch(script, /wp\??\.a11y/, file);
		assert.doesNotMatch(
			script,
			/setAttribute\(\s*'(role|aria-live)'|(?<!\[)(role|aria-live)="(alert|status|polite|assertive)"/,
			file
		);
	}
});

test('notice-preference.js recovers from AJAX errors and dismisses provider-trust notices with focus and polite announcement', async () => {
	const spoken = [];
	const requests = [];
	const state = 'provider-trust-v1:' + 'a'.repeat(64);
	const heading = makeEl();
	const content = makeEl({}, { 'data-ran-booster-ui-notice-content': '' });
	const button = makeEl({ hidden: true, style: { display: 'none' } });
	const notice = makeEl({
		dataset: { ranBoosterNoticeState: state },
		matchers: {
			'.notice-dismiss': (node) => node === button,
			'[data-ran-booster-notice-preference-mode], .notice-dismiss': (
				node
			) => node === button,
			'[data-ran-booster-ui-notice-content]': (node) => node === content,
			'[data-ran-booster-notice-preference-error]': (node) =>
				node.dataset.ranBoosterNoticePreferenceError === 'true',
		},
	});
	button._closestMap = {
		'[data-ran-booster-notice-preference-mode], .notice-dismiss': button,
		'[data-ran-booster-notice-preference="provider-trust"]': notice,
	};
	notice.append(content, button);
	const doc = makeEl({
		activeElement: button,
		getElementById: (id) =>
			id === 'ran-booster-provider-heading' ? heading : null,
		createElement: () => makeEl(),
		matchers: {
			'[data-ran-booster-notice-preference="provider-trust"]': (node) =>
				node === notice,
		},
	});
	notice.ownerDocument = doc;
	doc.append(notice);

	const responses = [
		{
			ok: false,
			json: () =>
				Promise.resolve({
					success: false,
					data: { message: 'Temporary error.' },
				}),
		},
		{ ok: true, json: () => Promise.resolve({ success: true }) },
	];
	runAsset(readAsset('notice-preference.js'), {
		doc,
		globals: { URLSearchParams },
		win: {
			ranBoosterProviderTrustNotice: {
				ajaxUrl: '/wp-admin/admin-ajax.php',
				action: 'ran_booster_dismiss_development_safety_notice',
				nonce: 'nonce-123',
				dismissedMessage: 'Notice dismissed.',
				errorMessage: 'Failed.',
			},
			ranBoosterAnnounce: (message, politeness) =>
				spoken.push({ message, politeness }),
			fetch: (url, options) => {
				requests.push({ url, options });
				return Promise.resolve(responses.shift());
			},
		},
	});
	assert.equal(button.hidden, false);
	assert.equal(button.style.display, '');

	const clickDismiss = () =>
		doc.fire(
			'click',
			makeEvent({ target: button, stopImmediatePropagation() {} })
		);

	// Failure path resets busy/disabled state, renders error text, keeps notice mounted, and announces assertively.
	clickDismiss();
	assert.equal(notice.getAttribute('aria-busy'), 'true');
	assert.equal(button.getAttribute('aria-disabled'), 'true');
	await new Promise((resolve) => setImmediate(resolve));
	assert.equal(notice.hasAttribute('aria-busy'), false);
	assert.equal(button.hasAttribute('aria-disabled'), false);
	assert.equal(notice.parentElement, doc);
	assert.equal(content.children[0].textContent, 'Temporary error.');
	assert.deepEqual(spoken, [
		{ message: 'Temporary error.', politeness: 'assertive' },
	]);

	// Retry clears prior error, posts mode=dismiss + state, moves focus to heading, removes notice, and announces politely.
	clickDismiss();
	assert.equal(content.children[0].textContent, '');
	await new Promise((resolve) => setImmediate(resolve));
	const params = new URLSearchParams(requests[1].options.body);
	assert.equal(
		params.get('action'),
		'ran_booster_dismiss_development_safety_notice'
	);
	assert.equal(params.get('nonce'), 'nonce-123');
	assert.equal(params.get('mode'), 'dismiss');
	assert.equal(params.get('state'), state);
	assert.equal(notice.parentElement, null);
	assert.equal(heading.focusCount, 1);
	assert.equal(heading.getAttribute('tabindex'), '-1');
	assert.deepEqual(spoken[1], {
		message: 'Notice dismissed.',
		politeness: 'polite',
	});

	// Replaying historyRestore removes a restored notice with the same dismissed state.
	doc.append(notice);
	doc.fire('htmx:historyRestore');
	assert.equal(notice.parentElement, null);
});
