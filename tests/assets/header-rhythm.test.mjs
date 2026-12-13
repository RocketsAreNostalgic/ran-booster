/**
 * Cross-stylesheet header-rhythm token and inline-padding anti-bypass contract.
 *
 * Rendered disclosure and header layout across desktop, mobile, and no-JS states
 * is verified in real browsers by #1046 Playwright journeys (J01–J14). This suite
 * retains only the unreplaced cross-stylesheet token invariants documented in
 * docs/admin-composition-contract.md (without a custom CSS specificity engine).
 */
import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const root = new URL('../../assets/', import.meta.url);
const read = (name) => fs.readFileSync(new URL(name, root), 'utf8');
const foundations = read('ran-booster/00-foundations.css');

const parse = (css) =>
	[...css.replace(/\/\*[\s\S]*?\*\//g, '').matchAll(/([^{}@]+)\{([^{}]*)\}/g)]
		.map((m) => ({
			selector: m[1].replace(/\s+/g, ' ').trim(),
			body: m[2].replace(/\s+/g, ' ').trim(),
		}))
		.filter((r) => r.selector);

const branches = (selector) =>
	selector.split(/,(?![^(]*\))/).map((x) => x.trim());

const space = (name) => {
	const m = foundations.match(
		new RegExp(`${name}:\\s*var\\(--ran-booster-space-(\\d+)\\)`)
	);
	assert.ok(m, `${name} must be defined from a space token`);
	return Number(m[1]);
};

const TOKENS =
	/--ran-booster-(?:header-inset-inline|panel-header-inset-inline|settings-card-inset|receiver-inset)\b/;
const HEADER_OR_BODY =
	/(?:header|[-_]body|entry-row|__actions|\[role="button"\]|> summary)$/;

/* The declared inline values of a padding declaration, each as written. */
const inlineValues = (property, value) => {
	const parts = [];
	let nesting = 0;
	let current = '';
	for (const ch of value.trim()) {
		if (ch === '(') {
			nesting += 1;
		}
		if (ch === ')') {
			nesting -= 1;
		}
		if (/\s/.test(ch) && nesting === 0) {
			if (current) {
				parts.push(current);
			}
			current = '';
		} else {
			current += ch;
		}
	}
	if (current) {
		parts.push(current);
	}
	switch (property) {
		case 'padding-inline':
			return parts.slice(0, 2);
		case 'padding-inline-start':
		case 'padding-inline-end':
		case 'padding-left':
		case 'padding-right':
			return parts.slice(0, 1);
		case 'padding':
			if (parts.length === 1) {
				return parts;
			}
			if (parts.length === 2 || parts.length === 3) {
				return [parts[1]];
			}
			return [parts[1], parts[3]];
		default:
			return [];
	}
};

/* Every header, body, entry row, trigger or summary declaration whose inline padding is not a token and not zero. */
const bypasses = (css) => {
	const found = [];
	for (const r of parse(css)) {
		if (!branches(r.selector).some((b) => HEADER_OR_BODY.test(b))) {
			continue;
		}
		for (const declaration of r.body.split(';')) {
			const [property, ...rest] = declaration.split(':');
			const name = property.trim();
			const value = rest.join(':').trim();
			const bad = inlineValues(name, value).filter(
				(v) => !TOKENS.test(v) && !/^0(?:px)?$/.test(v)
			);
			if (bad.length) {
				found.push(`${r.selector} => ${name}: ${value}`);
			}
		}
	}
	return found;
};

test('the header rhythm tokens are defined once, from the space scale', () => {
	assert.equal(space('--ran-booster-header-inset-inline'), 24);
	assert.equal(space('--ran-booster-header-trigger-inset-block'), 18);
	assert.equal(space('--ran-booster-panel-header-inset-inline'), 18);
	assert.equal(space('--ran-booster-panel-header-inset-block'), 16);
});

test('the section inset narrows once, at the compact boundary, for every consumer', () => {
	const narrow = foundations.match(
		/@media screen and \(max-width: 480px\)\s*\{\s*:root\s*\{([^}]*)\}/
	);
	assert.ok(narrow, 'the 480px token override is missing');
	assert.match(
		narrow[1],
		/--ran-booster-header-inset-inline:\s*var\(--ran-booster-space-16\)/
	);
});

test('a header or body inline-padding bypass is detected whatever its spelling', () => {
	const bypass = [
		'.a .ran-booster-troubleshooting__disclosure-body { padding-inline: 12px; }',
		'.a .ran-booster-package-danger-zone__actions { padding-inline: 12px; }',
		'.a .ran-booster-settings-section__header { padding-left: 12px; }',
		'.a .ran-booster-settings-section__header { padding-inline-start: 12px; }',
		'.a .ran-booster-settings-section__body { padding-inline: 1rem; }',
		'.a .ran-booster-settings-section__body { padding-inline: 12px; margin-inline: var(--ran-booster-header-inset-inline); }',
		'.a .ran-booster-settings-section__body { padding: 8px var(--ran-booster-space-16) 8px; }',
		'.a .x > summary { padding: 8px 12px 8px 12px; }',
	];
	for (const css of bypass) {
		assert.equal(bypasses(css).length, 1, css);
	}
	for (const ok of [
		'.a .ran-booster-settings-section__body { padding-inline: var(--ran-booster-header-inset-inline); }',
		'.a .ran-booster-troubleshooting__entry-row { padding: 16px var(--ran-booster-header-inset-inline); }',
		'.a .ran-booster-disclosure__body > :first-child { margin-block-start: 0; }',
		'.a .x > summary { padding-block: 16px; }',
	]) {
		assert.deepEqual(bypasses(ok), [], ok);
	}
});

test('no stylesheet gives a Card or disclosure header or body its own inline inset', () => {
	/*
	 * Documented exceptions, each with its role in the contract: the page frame,
	 * the modal dialog header, the Documentation chapter summary (compact
	 * profile) and the compact disclosure baseline (generic body, mounted button
	 * and native fallback), which prominent rules outrank.
	 */
	const exceptions = [
		'25-admin-primitives.css :: .ran-booster-admin .ran-booster-page-shell__header => padding-inline: var(--ran-booster-space-24)',
		'25-admin-primitives.css :: .ran-booster-admin .ran-booster-page-shell__body => padding-inline: var(--ran-booster-space-24)',
		'25-admin-primitives.css :: .ran-booster-admin .ran-booster-disclosure > summary => padding-inline: var(--ran-booster-space-16)',
		'25-admin-primitives.css :: .ran-booster-admin .ran-booster-disclosure__body => padding: var(--ran-booster-space-16)',
		'25-admin-primitives.css :: .ran-booster-admin .ran-booster-page-shell__header, .ran-booster-admin .ran-booster-page-shell__body => padding-inline: var(--ran-booster-space-18)',
		'25-admin-primitives.css :: .ran-booster-dialog__header => padding-inline-start: var(--ran-booster-space-20)',
		'25-admin-primitives.css :: .ran-booster-admin .ran-booster-ui-disclosure__header > [role="button"] => padding: 8px 16px',
		'25-admin-primitives.css :: .ran-booster-admin [data-ran-booster-ui-disclosure]:not( [data-ran-booster-ui-disclosure="documentation"] ) > details[data-ran-booster-ui-disclosure-fallback] > summary => padding: 8px 16px',
		'ran-booster-documentation.css :: .ran-booster-admin .ran-booster-documentation__section.ran-booster-disclosure > summary => padding-inline-end: calc(3 * var(--ran-booster-space-16))',
	];
	const sheets = [
		...fs
			.readdirSync(new URL('ran-booster/', root))
			.map((f) => `ran-booster/${f}`),
		...fs
			.readdirSync(root)
			.filter((f) => f.endsWith('.css') && f !== 'ran-admin-shell.css'),
	];
	const found = sheets.flatMap((sheet) =>
		bypasses(read(sheet)).map((d) => `${sheet.split('/').pop()} :: ${d}`)
	);
	assert.deepEqual(found, exceptions);
});
