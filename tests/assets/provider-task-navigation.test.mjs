// Behavioral and security tests for assets/ran-booster.js provider repository
// filter i18n and Troubleshooting Diagnostics HTMX swap login/fragment guards
// (provider & troubleshooting sub-tabs are now standard WordPress page links).
import assert from 'node:assert/strict';
import test from 'node:test';
import {
	loadFunction,
	makeEl,
	makeEvent,
	readAsset,
	runAsset,
} from './helpers.mjs';

const source = readAsset('ran-booster.js');
const BASE_URL =
	'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=diagnostics';
const DIAG_REGION_ID = 'ran-booster-troubleshooting-diagnostics-region';

test('retired initProviderTaskNavigation and DOMParser are absent from ran-booster.js', () => {
	assert.doesNotMatch(source, /\binitProviderTaskNavigation\b/);
	assert.doesNotMatch(source, /\bDOMParser\b/);
});

test('provider repository filter formats contextual plural translations in JavaScript', () => {
	const input = makeEl();
	const count = { textContent: '' };
	const rows = ['first', 'second'].map((name) => ({
		hidden: false,
		getAttribute: () => name,
	}));
	const root = {
		querySelector: (sel) => (sel.includes('filter') ? input : count),
		querySelectorAll: () => rows,
	};
	const calls = [];
	loadFunction(source, 'initProviderRepositoryFilter', {
		document: root,
		wp: {
			i18n: {
				_nx(single, plural, visible, context, domain) {
					calls.push([single, plural, visible, context, domain]);
					return visible === 1
						? '%d dépôt affiché'
						: '%d dépôts affichés';
				},
				sprintf: (tpl, visible) => tpl.replace('%d', String(visible)),
			},
		},
	})(root);

	input.fire('input');
	assert.equal(count.textContent, '2 dépôts affichés');
	assert.deepEqual(calls, [
		[
			'%d repository shown',
			'%d repositories shown',
			2,
			'Provider table repository count',
			'ran-booster',
		],
	]);
	assert.equal(input.dataset.ranBoosterRepositoryFilterBound, 'true');
});

test('diagnostics form beforeSwap vetoes login and non-fragment 200 responses while allowing valid regions', () => {
	const assigned = [];
	const triggered = [];
	const doc = makeEl({
		readyState: 'complete',
		getElementById: () => null,
		querySelector: () => null,
		querySelectorAll: () => [],
	});
	const win = {
		location: {
			href: `${BASE_URL}#ran-booster-troubleshooting-results`,
			assign: (url) => assigned.push(url),
		},
		addEventListener() {},
	};
	const htmx = {
		config: {},
		trigger: (elt, name, detail) => triggered.push({ elt, name, detail }),
	};
	runAsset(source, { doc, win, globals: { htmx, URL } });

	const diagForm = makeEl();
	const elt = {
		closest: (sel) =>
			sel === 'form[data-ran-booster-enhanced-mutation]'
				? diagForm
				: null,
	};
	const fireSwap = (serverResponse, responseURL = BASE_URL, status = 200) => {
		const detail = {
			target: { id: DIAG_REGION_ID },
			elt,
			requestConfig: { elt },
			serverResponse,
			shouldSwap: true,
			xhr: { status, responseURL },
		};
		const event = makeEvent({ detail });
		doc.fire('htmx:beforeSwap', event);
		return { detail, event };
	};

	// Lapsed session login page vetoes swap and reloads current URL without hash.
	const login = fireSwap(
		'<form id="loginform"></form>',
		'https://attacker.example/landing'
	);
	assert.equal(login.detail.shouldSwap, false);
	assert.equal(login.event.defaultPrevented, true);
	assert.deepEqual(assigned, [BASE_URL]);
	assert.deepEqual(triggered, []);

	// Non-fragment 200 HTML vetoes swap and triggers htmx:swapError on the diagnostics form.
	const proxyErr = fireSwap('<p>Blocked by proxy</p>', BASE_URL);
	assert.equal(proxyErr.detail.shouldSwap, false);
	assert.equal(proxyErr.event.defaultPrevented, true);
	assert.equal(triggered.length, 1);
	assert.equal(triggered[0].elt, diagForm);
	assert.equal(triggered[0].name, 'htmx:swapError');

	// Full HTML document carrying the region ID (stripped HX-Request) is also vetoed.
	const fullDoc = fireSwap(
		`<!DOCTYPE html><html><body><section id="${DIAG_REGION_ID}"></section></body></html>`,
		BASE_URL
	);
	assert.equal(fullDoc.detail.shouldSwap, false);
	assert.equal(fullDoc.event.defaultPrevented, true);
	assert.equal(triggered.length, 2);

	// Valid standalone diagnostics region swaps normally.
	const valid = fireSwap(
		`<section id="${DIAG_REGION_ID}"></section>`,
		BASE_URL
	);
	assert.equal(valid.detail.shouldSwap, true);
	assert.equal(valid.event.defaultPrevented, false);
});
