// Non-E2E unit tests for assets/ran-booster-section-tabs.js troubleshooting credential
// filtering and validation-error focus/announcement across HTMX swap & settle.
import assert from 'node:assert/strict';
import test from 'node:test';
import { makeEl, readAsset, runAsset } from './helpers.mjs';

const source = readAsset('ran-booster-section-tabs.js');
const REGION_ID = 'ran-booster-troubleshooting-diagnostics-region';

function bootDiagnostics(getRegion, { ranBoosterAnnounce } = {}) {
	const body = {};
	const doc = makeEl({
		readyState: 'loading',
		body,
		activeElement: body,
		querySelector: (sel) => (sel === `#${REGION_ID}` ? getRegion() : null),
	});
	runAsset(source, { doc, win: { ranBoosterAnnounce } });
	return { doc, body, event: { detail: { target: { id: REGION_ID } } } };
}

test('diagnostic region replacements bind credential choices once per new form', () => {
	let region;
	const { doc, event } = bootDiagnostics(() => region);

	for (let i = 0; i < 3; i += 1) {
		let binds = 0;
		const provider = makeEl({ value: 'gh' });
		const origAdd = provider.addEventListener.bind(provider);
		provider.addEventListener = (name, cb) => {
			assert.equal(name, 'change');
			binds += 1;
			origAdd(name, cb);
		};
		const options = [
			{ dataset: { provider: 'gh' } },
			{ dataset: { provider: 'bb' } },
		];
		const credential = {
			options,
			selectedIndex: 0,
			value: 'gh-secret',
			querySelectorAll: () => options,
		};
		const form = {
			dataset: {},
			querySelector: (sel) =>
				sel.endsWith('__provider') ? provider : credential,
		};
		region = { querySelector: () => form };
		doc.fire('htmx:afterSwap', event);
		doc.fire('htmx:afterSwap', event);
		assert.equal(binds, 1);
		assert.equal(options[0].disabled, false);
		assert.equal(options[1].hidden, true);
		provider.value = 'bb';
		provider.fire('change');
		assert.equal(options[0].disabled, true);
		assert.equal(options[1].hidden, false);
		assert.equal(credential.value, '');

		credential.selectedIndex = 1;
		credential.value = 'bb-secret';
		provider.value = '';
		provider.fire('change');
		assert.equal(options[0].disabled, false);
		assert.equal(options[0].hidden, false);
		assert.equal(options[1].disabled, false);
		assert.equal(options[1].hidden, false);
		assert.equal(credential.value, 'bb-secret');
	}

	const singleForm = {
		dataset: {},
		querySelector: (sel) =>
			sel.endsWith('__provider') ? null : { options: [] },
	};
	region = { querySelector: () => singleForm };
	doc.fire('htmx:afterSwap', event);
	assert.equal(
		singleForm.dataset.ranBoosterCredentialChoicesBound,
		undefined
	);
});

test('diagnostics validation error focuses provider select and announces once across swap and settle', () => {
	const announcements = [];
	const region = { contains: () => false };
	const { doc, body, event } = bootDiagnostics(() => region, {
		ranBoosterAnnounce(message, politeness, host) {
			announcements.push({ message, politeness, host });
		},
	});
	let scrolled = 0;
	const details = { open: false };
	const invalidProvider = makeEl({
		ownerDocument: doc,
		closestMap: { details },
		focus(options) {
			this.focusCount += 1;
			this.focusOptions = options;
			doc.activeElement = invalidProvider;
		},
		scrollIntoView: () => (scrolled += 1),
	});
	const errorEl = {
		textContent:
			'Choose a Git provider before checking a saved credential or repository.',
	};
	region.querySelector = (sel) =>
		({
			'#ran-booster-troubleshooting-provider[aria-invalid="true"]':
				invalidProvider,
			'#ran-booster-troubleshooting-provider-error': errorEl,
		})[sel] ?? null;

	doc.fire('htmx:afterSwap', event);
	assert.equal(details.open, true);
	assert.equal(invalidProvider.focusCount, 1);
	assert.equal(invalidProvider.focusOptions.preventScroll, true);
	assert.equal(scrolled, 1);
	assert.deepEqual(announcements, [
		{
			message:
				'Choose a Git provider before checking a saved credential or repository.',
			politeness: 'assertive',
			host: errorEl,
		},
	]);

	doc.activeElement = body;
	doc.fire('htmx:afterSettle', event);
	assert.equal(invalidProvider.focusCount, 2);
	assert.equal(doc.activeElement, invalidProvider);
	assert.equal(announcements.length, 1);
});
