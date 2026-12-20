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

test('export password errors route by stable code regardless of translated message text', () => {
	const cases = [
		[
			{
				code: 'password_required',
				field: 'password',
				message: 'Choisissez un mot de passe avant d’exporter.',
			},
			'[data-portability-password]',
		],
		[
			{
				code: 'password_weak',
				field: 'password',
				message: 'Passwort ist zu kurz oder zu einfach.',
			},
			'[data-portability-password]',
		],
		[
			{
				code: 'password_mismatch',
				field: 'password_confirmation',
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
		[
			{ field: 'password', message: 'Localized message without code' },
			'[data-portability-password]',
		],
		[
			{
				field: 'password_confirmation',
				message: 'Localized confirmation message without code',
			},
			'[data-portability-password-confirmation]',
		],
	];

	for (const [detail, expected] of cases) {
		assert.equal(exportFieldErrorSelector(detail), expected);
	}
});

test('general, unknown, or text-only export errors fall back to the page-level notice', () => {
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
		{ code: 'sealing_unavailable', message: 'Enable Sodium.' },
		{
			code: 'storage_unavailable',
			field: 'password',
			message: 'Unknown code takes precedence over field.',
		},
		{ code: 400, field: 123 },
	];

	for (const detail of fallbackCases) {
		assert.equal(exportFieldErrorSelector(detail), null);
	}
});

test('import field errors route by stable code or field and fall back on general refusals', () => {
	assert.equal(
		importFieldErrorTarget({
			code: 'blueprint_missing',
			field: 'blueprint',
			message: 'Choisissez un fichier ZIP Blueprint valide.',
		}),
		'blueprint'
	);
	assert.equal(
		importFieldErrorTarget({ code: 'blueprint_missing' }),
		'blueprint'
	);
	assert.equal(importFieldErrorTarget({ field: 'blueprint' }), 'blueprint');
	assert.equal(
		importFieldErrorTarget({
			code: 'archive_unreadable',
			field: 'blueprint',
		}),
		null
	);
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
