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
