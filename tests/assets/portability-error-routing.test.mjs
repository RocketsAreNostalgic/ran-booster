import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-portability.js', import.meta.url),
	'utf8'
);

function extractHelper(name) {
	const signature = `function ${name}(`;
	const start = source.indexOf(signature);
	assert.notEqual(start, -1, `Helper ${name} must exist.`);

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
	assert.notEqual(end, -1, `Helper ${name} must be balanced.`);

	return Function(`"use strict"; return (${source.slice(start, end)});`)();
}

const exportFieldErrorSelector = extractHelper('exportFieldErrorSelector');
const importFieldErrorTarget = extractHelper('importFieldErrorTarget');
const orderRowsForApply = extractHelper('orderRowsForApply');
const reviewStartForRequest = extractHelper('reviewStartForRequest');

/*
 * Translated-copy independence is enforced jointly by these pure code-only
 * helpers, the source assertion below verifying zero translated-string
 * comparisons in showPasswordFieldError, and the end-to-end export download
 * test in portability-export-download.test.mjs.
 */
test('export password errors route strictly by stable code regardless of translated message text', () => {
	const cases = [
		[
			{
				code: 'password_required',
				message: 'Choisissez un mot de passe avant d’exporter.',
			},
			'[data-portability-password]',
		],
		[
			{
				code: 'password_weak',
				message: 'Passwort ist zu kurz oder zu einfach.',
			},
			'[data-portability-password]',
		],
		[
			{
				code: 'password_mismatch',
				message: 'パスワードが一致しません。',
			},
			'[data-portability-password-confirmation]',
		],
		[
			{
				code: 'password_mismatch',
				message: 'Arbitrary custom message',
			},
			'[data-portability-password-confirmation]',
		],
	];

	for (const [detail, expected] of cases) {
		assert.equal(exportFieldErrorSelector(detail), expected);
	}
});

test('general, unknown, field-only, or text-only export errors fall back to the page-level notice', () => {
	const fallbackCases = [
		null,
		undefined,
		{},
		{ message: 'Password is too short or too simple.' },
		{ message: 'The passwords do not match. Nothing was exported.' },
		{
			message:
				'Choose a Blueprint password before exporting credentials.',
		},
		{ field: 'password', message: 'Missing code falls back.' },
		{ field: 'password_confirmation', message: 'Missing code falls back.' },
		{ code: 'sealing_unavailable', message: 'Enable Sodium.' },
		{ code: 400 },
	];

	for (const detail of fallbackCases) {
		assert.equal(exportFieldErrorSelector(detail), null);
	}
});

test('import field errors route strictly by stable code and fall back on general refusals', () => {
	assert.equal(
		importFieldErrorTarget({
			code: 'blueprint_missing',
			message: 'Choisissez un fichier ZIP Blueprint valide.',
		}),
		'blueprint'
	);
	assert.equal(importFieldErrorTarget({ field: 'blueprint' }), null);
	assert.equal(importFieldErrorTarget({ code: 'archive_unreadable' }), null);
	assert.equal(importFieldErrorTarget({ code: 'legacy_format' }), null);
	assert.equal(
		importFieldErrorTarget({ message: 'Choose a valid Blueprint ZIP.' }),
		null
	);
	assert.equal(importFieldErrorTarget(null), null);
});

test('portability export field error routing does not compare translated password strings', () => {
	const start = source.indexOf('function showPasswordFieldError(');
	assert.notEqual(start, -1);
	const slice = source.slice(start, start + 1200);
	assert.doesNotMatch(
		slice,
		/The passwords do not match|Choose a Blueprint password|Password is too short/
	);
});

test('orderRowsForApply places parent themes before child themes and preserves independent order', () => {
	const row = (id, applyOrder) => ({
		id,
		getAttribute: (name) =>
			name === 'data-portability-apply-order' ? applyOrder : null,
	});
	assert.deepEqual(
		orderRowsForApply([row('acme-child', '1'), row('storefront', '0')]).map(
			(entry) => entry.id
		),
		['storefront', 'acme-child']
	);
	assert.deepEqual(
		orderRowsForApply([
			row('alpha-plugin', '0'),
			row('a-grandchild', '4'),
			row('b-independent', '1'),
			row('m-parent', '3'),
			row('z-grandparent', '2'),
			row('missing-order', null),
			row('malformed-order', 'bad'),
		]).map((entry) => entry.id),
		[
			'alpha-plugin',
			'b-independent',
			'z-grandparent',
			'm-parent',
			'a-grandchild',
			'missing-order',
			'malformed-order',
		]
	);
});

test('reviewStartForRequest advances preview requests and repeats current window on credential refresh', () => {
	const container = (values) => ({
		querySelector: (selector) =>
			selector in values ? { value: values[selector] } : null,
	});
	const review = container({
		'[data-portability-review-start]': '4',
		'[data-portability-review-current-start]': '2',
	});
	assert.equal(reviewStartForRequest(review, false), '4');
	assert.equal(reviewStartForRequest(review, true), '2');
	assert.equal(
		reviewStartForRequest(
			container({ '[data-portability-review-start]': '0' }),
			false
		),
		null
	);
	assert.equal(
		reviewStartForRequest(
			container({ '[data-portability-review-current-start]': 'bad' }),
			true
		),
		null
	);
	assert.equal(reviewStartForRequest(null, false), null);
});

test('portability JS wires reviewStartForRequest into htmx:configRequest and orderRowsForApply into Apply', () => {
	const configStart = source.indexOf("'htmx:configRequest'");
	assert.notEqual(configStart, -1);
	const configSlice = source.slice(configStart, configStart + 600);
	assert.match(configSlice, /reviewStartForRequest\(review,\s*isRefresh\)/);
	assert.match(configSlice, /params\.review_start\s*=\s*reviewStart;/);

	const applyStart = source.indexOf("apply?.addEventListener('click'");
	assert.notEqual(applyStart, -1);
	const applySlice = source.slice(applyStart, applyStart + 200);
	assert.match(
		applySlice,
		/const rows = orderRowsForApply\(selectedRows\(\)\);/
	);
});
