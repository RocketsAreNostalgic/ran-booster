import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import {
	contrastRatio,
	findCssRule,
	parseTopLevelCssRules,
	readAsset,
	resolveColorToken,
	stripCssComments,
} from './helpers.mjs';

/*
 * Popover trigger weight, optical anchor alignment, interactive state parity,
 * WCAG 2.2 AA contrast ratios, and forced-colors contracts across both the
 * JS-enhanced @wordpress/ui Popover.Trigger and the no-JS <details><summary>
 * fallback (#2659).
 */

const mediaRules = (css, query) =>
	[
		...css.matchAll(
			new RegExp(
				`@media\\s+${query}\\s*\\{((?:[^{}]*\\{[^}]*\\})*[^{}]*)\\}`,
				'g'
			)
		),
	].flatMap((match) => parseTopLevelCssRules(match[1]));

function mixSrgb(hexA, pctA, hexB) {
	const channels = (hex) => {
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
	};
	const a = channels(hexA);
	const b = channels(hexB);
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

const foundations = stripCssComments(
	readAsset('ran-booster/00-foundations.css')
);
const primitives = stripCssComments(
	readAsset('ran-booster/25-admin-primitives.css')
);
const primitiveRules = parseTopLevelCssRules(primitives);
const popoverPhp = fs.readFileSync(
	new URL('../../RAN/Admin/Component/Popover.php', import.meta.url),
	'utf8'
);

test('popover anchor aligns triggers optically and resets subject block margins across all five call sites', () => {
	const anchor = findCssRule(primitiveRules, '.ran-booster-popover-anchor');
	assert.match(anchor, /\bdisplay:\s*flex;/);
	assert.match(anchor, /\bflex-wrap:\s*wrap;/);
	assert.match(anchor, /\balign-items:\s*center;/);
	assert.doesNotMatch(anchor, /\balign-items:\s*baseline;/);
	assert.match(anchor, /\bcolumn-gap:\s*var\(--ran-booster-space-6\);/);
	assert.match(anchor, /\brow-gap:\s*var\(--ran-booster-space-4\);/);

	const subjectReset = findCssRule(
		primitiveRules,
		'.ran-booster-admin .ran-booster-popover-anchor > :is(p.description, h2, h3, h4, h5, h6)'
	);
	assert.match(subjectReset, /\bmargin-block:\s*0;/);

	const descMargin = findCssRule(
		primitiveRules,
		'.ran-booster-admin .ran-booster-popover-anchor:has(> p.description)'
	);
	assert.match(
		descMargin,
		/\bmargin-block-start:\s*var\(--ran-booster-space-5\);/
	);

	const titleMargin = findCssRule(
		primitiveRules,
		'.ran-booster-admin .ran-booster-popover-anchor:has(> .ran-booster-section__title)'
	);
	assert.match(
		titleMargin,
		/\bmargin-block-end:\s*var\(--ran-booster-card-heading-gap\);/
	);
});

test('closed no-JS details and enhanced host share 24px flex parity while hidden and open states remain authoritative', () => {
	const inlineHost = findCssRule(
		primitiveRules,
		'.ran-booster-popover:where(:not([hidden], [open])), .ran-booster-popover__host:where(:not([hidden]))'
	);
	assert.match(inlineHost, /\bdisplay:\s*inline-flex;/);
	assert.match(inlineHost, /\bflex:\s*none;/);
	assert.match(inlineHost, /\balign-items:\s*center;/);

	assert.match(
		findCssRule(primitiveRules, '.ran-booster-popover[hidden]'),
		/\bdisplay:\s*none;/
	);
	const openDetails = findCssRule(
		primitiveRules,
		'.ran-booster-popover[open]'
	);
	assert.match(openDetails, /\bdisplay:\s*block;/);
	assert.match(openDetails, /\bflex-basis:\s*100%;/);
});

test('popover triggers meet WCAG 2.2 AA target size, visual weight, contrast, and distinct rest/hover/open/focus states', () => {
	const triggerSelector =
		'.ran-booster-popover > summary, .ran-booster-popover__trigger';
	// Top-level rule parsing excludes @media (forced-colors: active) duplicates.
	assert.equal(
		primitiveRules.filter((rule) => rule.selector === triggerSelector)
			.length,
		1
	);

	const sharedGeometry = findCssRule(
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

	const rest = findCssRule(primitiveRules, triggerSelector);
	assert.match(rest, /\bborder-radius:\s*var\(--ran-booster-radius-pill\);/);
	assert.match(rest, /\bbackground:\s*var\(--ran-booster-surface-info\);/);
	assert.match(rest, /\bcolor:\s*var\(--ran-booster-link\);/);
	const borderMix = rest.match(
		/border:\s*1px solid\s*color-mix\(\s*in srgb,\s*var\(--ran-booster-link\)\s+(\d+)%,\s*var\(--ran-booster-surface\)\s*\);/
	);
	assert.ok(borderMix, 'Expected rest border color-mix on popover triggers');

	const hover = findCssRule(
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

	const open = findCssRule(
		primitiveRules,
		'.ran-booster-popover[open] > summary, .ran-booster-popover__trigger[data-popup-open]'
	);
	assert.match(open, /\bborder-color:\s*var\(--ran-booster-link\);/);
	assert.match(open, /\bbackground:\s*var\(--ran-booster-link\);/);
	assert.match(open, /\bcolor:\s*var\(--ran-booster-surface\);/);

	const openHover = findCssRule(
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

	const focus = findCssRule(
		primitiveRules,
		'.ran-booster-popover > summary:focus-visible, .ran-booster-popover__trigger:focus-visible'
	);
	assert.match(
		focus,
		/\boutline:\s*2px solid var\(--ran-booster-focus-color\);/
	);
	assert.match(focus, /\boutline-offset:\s*2px;/);

	const icon = findCssRule(primitiveRules, '.ran-booster-popover__icon');
	assert.match(icon, /\bstroke-width:\s*2;/);
	assert.doesNotMatch(popoverPhp, /NoticeIcon::status_markup\(/);
	assert.match(
		popoverPhp,
		/<svg class="ran-booster-popover__icon" xmlns="http:\/\/www\.w3\.org\/2000\/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M12 16\.5V10\.75M12 8\.25V7\.25"\/><\/svg>/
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

test('popup close button stays round and borderless and forced-colors active preserves trigger states', () => {
	const close = findCssRule(primitiveRules, '.ran-booster-popover__close');
	assert.match(close, /\bborder:\s*0;/);
	assert.match(close, /\bborder-radius:\s*var\(--ran-booster-radius-pill\);/);
	assert.match(close, /\bbackground:\s*transparent;/);
	assert.match(close, /\bcolor:\s*var\(--ran-booster-text-muted\);/);

	const forced = mediaRules(primitives, '\\(forced-colors:\\s*active\\)');
	const forcedRest = findCssRule(
		forced,
		'.ran-booster-popover > summary, .ran-booster-popover__trigger'
	);
	assert.match(forcedRest, /\bborder-color:\s*ButtonBorder;/);
	assert.match(forcedRest, /\bbackground:\s*ButtonFace;/);
	assert.match(forcedRest, /\bcolor:\s*ButtonText;/);

	const forcedHover = findCssRule(
		forced,
		'.ran-booster-popover > summary:hover, .ran-booster-popover__trigger:hover'
	);
	assert.match(forcedHover, /\bborder-color:\s*Highlight;/);
	assert.match(forcedHover, /\bbackground:\s*ButtonFace;/);
	assert.match(forcedHover, /\bcolor:\s*ButtonText;/);

	const forcedOpen = findCssRule(
		forced,
		'.ran-booster-popover[open] > summary, .ran-booster-popover[open] > summary:hover, .ran-booster-popover__trigger[data-popup-open], .ran-booster-popover__trigger[data-popup-open]:hover'
	);
	assert.match(forcedOpen, /\bborder-color:\s*Highlight;/);
	assert.match(forcedOpen, /\bbackground:\s*Highlight;/);
	assert.match(forcedOpen, /\bcolor:\s*HighlightText;/);
});
