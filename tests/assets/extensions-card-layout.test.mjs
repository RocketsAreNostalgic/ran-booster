import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

/*
 * Extensions cards wrap WordPress's .plugin-card-top inside a static
 * @wordpress/ui Card (.ran-wp-ui-card.ran-wp-ui-box-sizing), switching
 * .plugin-card-top to border-box. These contracts verify that .plugin-card-top
 * reserves border-box height for the top inset, 128px icon tile, and bottom
 * inset, and that .plugin-icon uses consistent logical 24px insets at every
 * card container width (LTR and RTL) so the tile never crosses into
 * .plugin-card-bottom. Also locks the details sidebar icon-link layout,
 * multi-line wrapping, and 24px minimum target-height contract.
 */

const partialsDir = new URL('../../assets/ran-booster/', import.meta.url);
const readCss = (filename) =>
	fs
		.readFileSync(new URL(filename, partialsDir), 'utf8')
		.replace(/\/\*[\s\S]*?\*\//g, '');
const parseRules = (css) =>
	[...css.matchAll(/([^{}]+)\{([^{}]*)\}/g)].map((match) => ({
		selector: match[1].replace(/\s+/g, ' ').trim(),
		body: match[2],
	}));

function findClosingBrace(css, openIndex) {
	let depth = 1;
	for (let i = openIndex + 1; i < css.length; i += 1) {
		if (css[i] === '{') {
			depth += 1;
		} else if (css[i] === '}') {
			depth -= 1;
			if (depth === 0) {
				return i;
			}
		}
	}
	return css.length;
}

function splitAtRules(css) {
	const containers = new Map();
	let topLevelCss = '';
	let cursor = 0;

	while (cursor < css.length) {
		const atIndex = css.indexOf('@', cursor);
		if (atIndex === -1) {
			topLevelCss += css.slice(cursor);
			break;
		}
		topLevelCss += css.slice(cursor, atIndex);
		const openIndex = css.indexOf('{', atIndex);
		if (openIndex === -1) {
			break;
		}
		const closeIndex = findClosingBrace(css, openIndex);
		const prelude = css
			.slice(atIndex, openIndex)
			.replace(/\s+/g, ' ')
			.trim();
		if (prelude.startsWith('@container ')) {
			containers.set(
				prelude.slice('@container '.length),
				parseRules(css.slice(openIndex + 1, closeIndex))
			);
		}
		cursor = closeIndex + 1;
	}

	return { topLevel: parseRules(topLevelCss), containers };
}

function findRule(rules, selector) {
	const rule = rules.find((entry) => entry.selector === selector);
	assert.ok(rule, `Missing CSS rule: ${selector}`);
	return rule.body;
}

function resolvePxToken(css, tokenName) {
	let value = css.match(new RegExp(`${tokenName}:\\s*([^;]+);`))?.[1]?.trim();
	assert.ok(value, `Missing CSS custom property ${tokenName}`);
	while (value.startsWith('var(')) {
		const ref = value.match(/^var\((--[^,)]+)/)?.[1]?.trim();
		assert.ok(ref, `Unparseable var() expression: ${value}`);
		value = css.match(new RegExp(`${ref}:\\s*([^;]+);`))?.[1]?.trim();
		assert.ok(value, `Missing referenced token ${ref}`);
	}
	const px = value.match(/^(\d+(?:\.\d+)?)px$/);
	assert.ok(px, `Expected px value for ${tokenName}, got ${value}`);
	return Number(px[1]);
}

const foundationsCss = readCss('00-foundations.css');
const { topLevel, containers } = splitAtRules(readCss('55-extensions.css'));

test('.plugin-card-top reserves border-box block height and bottom inset to clear the 128px icon tile', () => {
	const body = findRule(
		topLevel,
		'.ran-booster-admin .ran-booster-extensions__grid .plugin-card-top'
	);
	assert.match(body, /\bbox-sizing:\s*border-box;/);
	assert.match(
		body,
		/\bmin-block-size:\s*calc\(\s*var\(--ran-booster-card-inset-block-start\)\s*\+\s*128px\s*\+\s*var\(--ran-booster-space-24\)\s*\);/
	);
	assert.match(
		body,
		/\bpadding-block:\s*var\(--ran-booster-card-inset-block-start\)\s+var\(--ran-booster-space-24\);/
	);
	assert.match(body, /\bpadding-inline:\s*var\(--ran-booster-space-24\);/);

	const insetBlockStart = resolvePxToken(
		foundationsCss,
		'--ran-booster-card-inset-block-start'
	);
	const space24 = resolvePxToken(foundationsCss, '--ran-booster-space-24');
	assert.equal(insetBlockStart, 24);
	assert.equal(space24, 24);
	assert.equal(insetBlockStart + 128 + space24 - (insetBlockStart + 128), 24);
});

test('.plugin-icon uses unconditional logical 24px insets and zero margin across all container widths', () => {
	const body = findRule(
		topLevel,
		'.ran-booster-admin .ran-booster-extensions__grid .plugin-icon'
	);
	assert.match(
		body,
		/\binset-block-start:\s*var\(--ran-booster-card-inset-block-start\);/
	);
	assert.match(
		body,
		/\binset-inline:\s*var\(--ran-booster-space-24\)\s+auto;/
	);
	assert.match(body, /\bmargin:\s*0;/);
	assert.match(body, /\bborder-radius:\s*var\(--ran-booster-radius-card\);/);

	const narrowRules =
		containers.get('ran-booster-extension-card (max-inline-size: 420px)') ??
		[];
	assert.equal(
		narrowRules.some((rule) => rule.selector.includes('.plugin-icon')),
		false,
		'<= 420px container query should rely on the unconditional .plugin-icon offsets'
	);

	const narrowTitle = findRule(
		narrowRules,
		'.ran-booster-admin .ran-booster-extensions__grid .plugin-card .name'
	);
	assert.match(
		narrowTitle,
		/\bmargin-block-start:\s*calc\(128px\s*\+\s*var\(--ran-booster-space-16\)\);/
	);
});

test('horizontal text inset clears the 24px-inset 128px icon tile across medium and wide layouts', () => {
	const textSelector =
		'.ran-booster-admin .ran-booster-extensions__grid .plugin-card .name, .ran-booster-admin .ran-booster-extensions__grid .plugin-card .desc > p';
	const baseStartMargin = Number(
		findRule(topLevel, textSelector).match(
			/\bmargin-inline:\s*(\d+)px\s+0;/
		)?.[1]
	);
	const wideRules =
		containers.get('ran-booster-extension-card (min-inline-size: 512px)') ??
		[];
	const wideStartMargin = Number(
		findRule(wideRules, textSelector).match(
			/\bmargin-inline:\s*(\d+)px\s+136px;/
		)?.[1]
	);

	const space24 = resolvePxToken(foundationsCss, '--ran-booster-space-24');
	const tileInlineEnd = space24 + 128;

	// Text content begins at padding-inline-start (24px) + margin-inline-start (148px) = 172px.
	assert.equal(space24 + baseStartMargin - tileInlineEnd, 20);
	assert.equal(space24 + wideStartMargin - tileInlineEnd, 20);
});

test('details sidebar links align decorative icons across wrapped text and preserve 24px target height', () => {
	const linkRule = findRule(topLevel, '.ran-booster-extension-details__link');
	assert.match(linkRule, /\bbox-sizing:\s*border-box;/);
	assert.match(linkRule, /\bdisplay:\s*inline-flex;/);
	assert.match(linkRule, /\balign-items:\s*flex-start;/);
	assert.match(linkRule, /\bgap:\s*var\(--ran-booster-space-6\);/);
	assert.match(linkRule, /\bmax-inline-size:\s*100%;/);
	assert.match(
		linkRule,
		/\bmin-block-size:\s*var\(--ran-booster-space-24\);/
	);
	assert.match(linkRule, /\bpadding-block:\s*var\(--ran-booster-space-2\);/);
	assert.ok(
		resolvePxToken(foundationsCss, '--ran-booster-space-24') >= 24,
		'Sidebar links must meet WCAG 2.2 AA SC 2.5.8 24px minimum target height'
	);

	const labelRule = findRule(
		topLevel,
		'.ran-booster-extension-details__link > span'
	);
	assert.match(labelRule, /\bmin-inline-size:\s*0;/);
	assert.match(labelRule, /\boverflow-wrap:\s*anywhere;/);

	const iconRule = findRule(
		topLevel,
		'.ran-booster-extension-details__link-icon'
	);
	assert.match(iconRule, /\bflex-shrink:\s*0;/);
	assert.match(iconRule, /\binline-size:\s*var\(--ran-booster-space-14\);/);
	assert.match(iconRule, /\bblock-size:\s*var\(--ran-booster-space-14\);/);
	assert.match(
		iconRule,
		/\bmargin-block-start:\s*var\(--ran-booster-space-3\);/
	);
	assert.equal(resolvePxToken(foundationsCss, '--ran-booster-space-14'), 14);
	assert.equal(resolvePxToken(foundationsCss, '--ran-booster-space-3'), 3);
});
