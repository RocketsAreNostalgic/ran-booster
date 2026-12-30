import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

/*
 * Popover trigger weight, optical anchor alignment, interactive state parity,
 * WCAG 2.2 AA contrast ratios, and forced-colors contracts across both the
 * JS-enhanced @wordpress/ui Popover.Trigger and the no-JS <details><summary>
 * fallback (#2659).
 */

const rootDir = new URL('../../', import.meta.url);
const readFile = (relativePath) =>
	fs.readFileSync(new URL(relativePath, rootDir), 'utf8');
const stripComments = (css) => css.replace(/\/\*[\s\S]*?\*\//g, '');
const parseRules = (css) =>
	[...css.matchAll(/([^{}@]+)\{([^{}]*)\}/g)].map((match) => ({
		selector: match[1].replace(/\s+/g, ' ').trim(),
		body: match[2],
	}));
const mediaRules = (css, query) =>
	[
		...css.matchAll(
			new RegExp(
				`@media\\s+${query}\\s*\\{((?:[^{}]*\\{[^}]*\\})*[^{}]*)\\}`,
				'g'
			)
		),
	].flatMap((match) => parseRules(match[1]));

const foundations = stripComments(
	readFile('assets/ran-booster/00-foundations.css')
);
const primitivesRaw = readFile('assets/ran-booster/25-admin-primitives.css');
const primitives = stripComments(primitivesRaw);
const primitiveRules = parseRules(primitives);
const popoverPhp = readFile('RAN/Admin/Component/Popover.php');

function extractTokenValue(css, tokenName) {
	const match = css.match(new RegExp(`${tokenName}:\\s*([^;]+);`));
	assert.ok(match, `Missing CSS custom property ${tokenName}`);
	return match[1].trim();
}

function resolveColorToken(css, tokenName) {
	let value = extractTokenValue(css, tokenName);
	while (value.startsWith('var(')) {
		const inner = value.match(/^var\((--[^,)]+)/);
		assert.ok(inner, `Unparseable var() expression: ${value}`);
		value = extractTokenValue(css, inner[1].trim());
	}
	return value;
}

function parseHex(hex) {
	const clean = hex.replace('#', '');
	const full =
		clean.length === 3
			? clean
					.split('')
					.map((char) => char + char)
					.join('')
			: clean;
	return [0, 2, 4].map((offset) =>
		parseInt(full.slice(offset, offset + 2), 16)
	);
}

function mixSrgb(hexA, pctA, hexB) {
	const a = parseHex(hexA);
	const b = parseHex(hexB);
	const t = pctA / 100;
	return (
		'#' +
		[0, 1, 2]
			.map((i) =>
				Math.round(a[i] * t + b[i] * (1 - t))
					.toString(16)
					.padStart(2, '0')
			)
			.join('')
	);
}

function relativeLuminance(hex) {
	const [r, g, b] = parseHex(hex).map((channel) => {
		const srgb = channel / 255;
		return srgb <= 0.04045
			? srgb / 12.92
			: Math.pow((srgb + 0.055) / 1.055, 2.4);
	});
	return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

function contrastRatio(hexA, hexB) {
	const l1 = relativeLuminance(hexA);
	const l2 = relativeLuminance(hexB);
	return (Math.max(l1, l2) + 0.05) / (Math.min(l1, l2) + 0.05);
}

function findRule(rules, selector) {
	const found = rules.find((rule) => rule.selector === selector);
	assert.ok(found, `Missing CSS rule: ${selector}`);
	return found.body;
}

test('popover anchor aligns triggers optically and resets subject block margins across all five call sites', () => {
	const anchor = findRule(primitiveRules, '.ran-booster-popover-anchor');
	assert.match(anchor, /\bdisplay:\s*flex;/);
	assert.match(anchor, /\bflex-wrap:\s*wrap;/);
	assert.match(anchor, /\balign-items:\s*center;/);
	assert.doesNotMatch(anchor, /\balign-items:\s*baseline;/);
	assert.match(anchor, /\bcolumn-gap:\s*var\(--ran-booster-space-6\);/);
	assert.match(anchor, /\brow-gap:\s*var\(--ran-booster-space-4\);/);

	const subjectReset = findRule(
		primitiveRules,
		'.ran-booster-admin .ran-booster-popover-anchor > :is(p.description, h2, h3, h4, h5, h6)'
	);
	assert.match(subjectReset, /\bmargin-block:\s*0;/);

	const descMargin = findRule(
		primitiveRules,
		'.ran-booster-admin .ran-booster-popover-anchor:has(> p.description)'
	);
	assert.match(
		descMargin,
		/\bmargin-block-start:\s*var\(--ran-booster-space-5\);/
	);

	const titleMargin = findRule(
		primitiveRules,
		'.ran-booster-admin .ran-booster-popover-anchor:has(> .ran-booster-section__title)'
	);
	assert.match(
		titleMargin,
		/\bmargin-block-end:\s*var\(--ran-booster-card-heading-gap\);/
	);
});

test('closed no-JS details and enhanced host share 24px flex parity while hidden and open states remain authoritative', () => {
	const inlineHost = findRule(
		primitiveRules,
		'.ran-booster-popover:where(:not([hidden], [open])), .ran-booster-popover__host:where(:not([hidden]))'
	);
	assert.match(inlineHost, /\bdisplay:\s*inline-flex;/);
	assert.match(inlineHost, /\bflex:\s*none;/);
	assert.match(inlineHost, /\balign-items:\s*center;/);

	assert.match(
		findRule(primitiveRules, '.ran-booster-popover[hidden]'),
		/\bdisplay:\s*none;/
	);
	const openDetails = findRule(primitiveRules, '.ran-booster-popover[open]');
	assert.match(openDetails, /\bdisplay:\s*block;/);
	assert.match(openDetails, /\bflex-basis:\s*100%;/);
});

test('popover triggers meet WCAG 2.2 AA target size, visual weight, contrast, and distinct rest/hover/open/focus states', () => {
	const sharedGeometry = findRule(
		primitiveRules,
		'.ran-booster-popover > summary, .ran-booster-popover__trigger, .ran-booster-popover__close'
	);
	assert.match(
		sharedGeometry,
		/\bmin-inline-size:\s*var\(--ran-booster-space-24\);/
	);
	assert.match(
		sharedGeometry,
		/\bmin-block-size:\s*var\(--ran-booster-space-24\);/
	);

	const rest = findRule(
		primitiveRules,
		'.ran-booster-popover > summary, .ran-booster-popover__trigger'
	);
	assert.match(
		rest,
		/\bborder-radius:\s*var\(--ran-booster-radius-control\);/
	);
	assert.match(rest, /\bbackground:\s*var\(--ran-booster-surface-info\);/);
	assert.match(rest, /\bcolor:\s*var\(--ran-booster-link\);/);
	const borderMix = rest.match(
		/border:\s*1px solid\s*color-mix\(\s*in srgb,\s*var\(--ran-booster-link\)\s+(\d+)%,\s*var\(--ran-booster-surface\)\s*\);/
	);
	assert.ok(borderMix, 'Expected rest border color-mix on popover triggers');

	const hover = findRule(
		primitiveRules,
		'.ran-booster-popover > summary:hover, .ran-booster-popover__trigger:hover'
	);
	assert.match(hover, /\bborder-color:\s*var\(--ran-booster-link\);/);
	assert.match(hover, /\bcolor:\s*var\(--ran-booster-text-info-strong\);/);
	const hoverMix = hover.match(
		/background:\s*color-mix\(\s*in srgb,\s*var\(--ran-booster-link\)\s+(\d+)%,\s*var\(--ran-booster-surface\)\s*\);/
	);
	assert.ok(
		hoverMix,
		'Expected hover background color-mix on popover triggers'
	);

	const open = findRule(
		primitiveRules,
		'.ran-booster-popover[open] > summary, .ran-booster-popover__trigger[data-popup-open]'
	);
	assert.match(open, /\bborder-color:\s*var\(--ran-booster-link\);/);
	assert.match(open, /\bbackground:\s*var\(--ran-booster-link\);/);
	assert.match(open, /\bcolor:\s*var\(--ran-booster-surface\);/);

	const openHover = findRule(
		primitiveRules,
		'.ran-booster-popover[open] > summary:hover, .ran-booster-popover__trigger[data-popup-open]:hover'
	);
	assert.match(
		openHover,
		/\bborder-color:\s*var\(--ran-booster-text-info-strong\);/
	);
	assert.match(
		openHover,
		/\bbackground:\s*var\(--ran-booster-text-info-strong\);/
	);
	assert.match(openHover, /\bcolor:\s*var\(--ran-booster-surface\);/);

	const focus = findRule(
		primitiveRules,
		'.ran-booster-popover > summary:focus-visible, .ran-booster-popover__trigger:focus-visible'
	);
	assert.match(
		focus,
		/\boutline:\s*2px solid var\(--ran-booster-focus-color\);/
	);
	assert.match(focus, /\boutline-offset:\s*2px;/);

	const icon = findRule(primitiveRules, '.ran-booster-popover__icon');
	assert.match(icon, /\bstroke-width:\s*1\.85;/);
	assert.match(
		popoverPhp,
		/NoticeIcon::status_markup\(\s*'info',\s*'ran-booster-popover__icon',\s*20\s*\)/
	);

	// Verify computed WCAG 2.2 AA contrast ratios from 00-foundations.css tokens.
	const surface = resolveColorToken(foundations, '--ran-booster-surface');
	const surfaceSubtle = resolveColorToken(
		foundations,
		'--ran-booster-surface-subtle'
	);
	const surfaceInfo = resolveColorToken(
		foundations,
		'--ran-booster-surface-info'
	);
	const link = resolveColorToken(foundations, '--ran-booster-link');
	const infoStrong = resolveColorToken(
		foundations,
		'--ran-booster-text-info-strong'
	);
	const restBorder = mixSrgb(link, Number(borderMix[1]), surface);
	const hoverBg = mixSrgb(link, Number(hoverMix[1]), surface);

	for (const [label, fg, bg, minRatio] of [
		['rest icon on info tint', link, surfaceInfo, 4.5],
		['rest border on white surface', restBorder, surface, 3.0],
		['rest border on subtle surface', restBorder, surfaceSubtle, 3.0],
		['rest border on info tint', restBorder, surfaceInfo, 3.0],
		['hover icon on hover tint', infoStrong, hoverBg, 4.5],
		['hover border on white surface', link, surface, 3.0],
		['open icon on link fill', surface, link, 4.5],
		['open fill on subtle surface', link, surfaceSubtle, 3.0],
		['open+hover icon on strong info fill', surface, infoStrong, 4.5],
	]) {
		assert.ok(
			contrastRatio(fg, bg) >= minRatio,
			`${label} (${fg} on ${bg}) must meet ${minRatio.toFixed(1)}:1`
		);
	}
});

test('popup close button stays borderless and forced-colors active preserves trigger states', () => {
	const close = findRule(primitiveRules, '.ran-booster-popover__close');
	assert.match(close, /\bborder:\s*0;/);
	assert.match(close, /\bbackground:\s*transparent;/);
	assert.match(close, /\bcolor:\s*var\(--ran-booster-text-muted\);/);

	const forced = mediaRules(primitives, '\\(forced-colors:\\s*active\\)');
	const forcedRest = findRule(
		forced,
		'.ran-booster-popover > summary, .ran-booster-popover__trigger'
	);
	assert.match(forcedRest, /\bborder-color:\s*ButtonBorder;/);
	assert.match(forcedRest, /\bbackground:\s*ButtonFace;/);
	assert.match(forcedRest, /\bcolor:\s*ButtonText;/);

	const forcedHover = findRule(
		forced,
		'.ran-booster-popover > summary:hover, .ran-booster-popover__trigger:hover'
	);
	assert.match(forcedHover, /\bborder-color:\s*Highlight;/);
	assert.match(forcedHover, /\bbackground:\s*ButtonFace;/);
	assert.match(forcedHover, /\bcolor:\s*ButtonText;/);

	const forcedOpen = findRule(
		forced,
		'.ran-booster-popover[open] > summary, .ran-booster-popover[open] > summary:hover, .ran-booster-popover__trigger[data-popup-open], .ran-booster-popover__trigger[data-popup-open]:hover'
	);
	assert.match(forcedOpen, /\bborder-color:\s*Highlight;/);
	assert.match(forcedOpen, /\bbackground:\s*Highlight;/);
	assert.match(forcedOpen, /\bcolor:\s*HighlightText;/);
});
