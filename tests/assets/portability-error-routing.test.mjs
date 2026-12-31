import assert from 'node:assert/strict';
import test from 'node:test';
import { FakeElement, loadFunction, readAsset, runAsset } from './helpers.mjs';

const source = readAsset('ran-booster-portability.js');
const exportFieldErrorSelector = loadFunction(
	source,
	'exportFieldErrorSelector'
);
const importFieldErrorTarget = loadFunction(source, 'importFieldErrorTarget');
const orderRowsForApply = loadFunction(source, 'orderRowsForApply');
const reviewStartForRequest = loadFunction(source, 'reviewStartForRequest');

test('export password errors route strictly by stable code regardless of translated message text', () => {
	for (const [detail, expected] of [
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
			{ code: 'password_mismatch', message: 'Arbitrary custom message' },
			'[data-portability-password-confirmation]',
		],
	]) {
		assert.equal(exportFieldErrorSelector(detail), expected);
	}
});

test('general, unknown, field-only, or text-only export errors fall back to the page-level notice', () => {
	for (const detail of [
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
	]) {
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
	for (const detail of [
		{ field: 'blueprint' },
		{ code: 'archive_unreadable' },
		{ code: 'legacy_format' },
		{ message: 'Choose a valid Blueprint ZIP.' },
		null,
	]) {
		assert.equal(importFieldErrorTarget(detail), null);
	}
});

test('portability export field error routing does not compare translated password strings', () => {
	const start = source.indexOf('function showPasswordFieldError(');
	assert.notEqual(start, -1);
	assert.doesNotMatch(
		source.slice(start, start + 1200),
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
	assert.match(
		source.slice(applyStart, applyStart + 200),
		/const rows = orderRowsForApply\(selectedRows\(\)\);/
	);
});

test('portability export password errors delegate to ranBoosterNotice.setFieldError while preserving aria-describedby hints', () => {
	const span = new FakeElement('span');
	const indicator = new FakeElement('p', {
		id: 'pw-err',
		hidden: true,
		querySelector: (s) => (s === 'span' ? span : null),
	});
	const pwInput = new FakeElement(
		'input',
		{},
		{ 'data-error-target': 'pw-err', 'aria-describedby': 'pw-hint' }
	);
	const doc = new FakeElement('document', {
		getElementById: (id) => (id === 'pw-err' ? indicator : null),
	});
	pwInput.ownerDocument = doc;
	const spoken = [];
	const win = {
		document: doc,
		ranBoosterAnnounce: (text, p) => spoken.push([text, p]),
	};
	runAsset(readAsset('ran-booster-notice.js'), { doc, win });
	const showPasswordFieldError = loadFunction(
		source,
		'showPasswordFieldError',
		{
			exportFieldErrorSelector,
			form: {
				querySelector: (s) =>
					s === '[data-portability-password]' ? pwInput : null,
			},
			window: win,
		},
		{ indent: '\t\t' }
	);
	assert.equal(
		showPasswordFieldError('Enter a password.', {
			code: 'password_required',
		}),
		true
	);
	assert.equal(span.textContent, 'Enter a password.');
	assert.equal(indicator.hidden, false);
	assert.equal(pwInput.getAttribute('aria-invalid'), 'true');
	assert.equal(pwInput.getAttribute('aria-describedby'), 'pw-err pw-hint');
	assert.equal(pwInput.focusCount, 1);
	assert.deepEqual(spoken, [['Enter a password.', 'assertive']]);
});
