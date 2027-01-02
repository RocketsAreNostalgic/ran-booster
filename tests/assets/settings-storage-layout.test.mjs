// CSS layout, logical RTL alignment, inline code contrast, and forced-colors
// contracts for Settings -> Secure credential storage (#2734).
import assert from 'node:assert/strict';
import test from 'node:test';
import {
	contrastRatio,
	findCssRule,
	parseTopLevelCssRules,
	readAsset,
	resolveColorToken,
	stripCssComments,
} from './helpers.mjs';

const foundations = stripCssComments(
	readAsset('ran-booster/00-foundations.css')
);
const primitives = stripCssComments(
	readAsset('ran-booster/25-admin-primitives.css')
);
const settings = stripCssComments(
	readAsset('ran-booster/65-package-settings.css')
);
const wpdsTokens = stripCssComments(
	readAsset('lib/ran-booster-wpds-tokens.css')
);
const storageRules = [
	...parseTopLevelCssRules(primitives),
	...parseTopLevelCssRules(settings),
];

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

test('storage notes, guidance rows, notices, and doc links align flush with logical properties only', () => {
	assert.doesNotMatch(
		settings,
		/--ran-booster-storage-field-(?:inset|padding-inline|border)/,
		'Retired 9px field-inset tokens must not return.'
	);

	for (const selector of [
		'.ran-booster-admin .ran-booster-onboarding__storage-facts-note',
		'.ran-booster-admin .ran-booster-settings__card--storage .ran-booster-popover-anchor.ran-booster-onboarding__storage-guidance',
		'.ran-booster-admin .ran-booster-settings__card--storage .ran-wp-ui-notice',
		'.ran-booster-admin .ran-booster-settings__card--storage .ran-booster-onboarding__storage-delete-note',
		'.ran-booster-admin .ran-booster-onboarding__storage-documentation, .ran-booster-admin .ran-booster-onboarding__storage-manual',
	]) {
		const body = findCssRule(storageRules, selector);
		assert.match(body, /\bmargin-inline:\s*0;/, selector);
		assert.doesNotMatch(
			body,
			/\b(?:margin|padding|border)-(?:left|right|top|bottom)\b/,
			`${selector} must use logical properties for LTR/RTL parity.`
		);
	}
});

test('inline storage code blends into tinted notices, meets WCAG 2.2 AA contrast, and preserves forced-colors framing', () => {
	const inlineBody = findCssRule(
		storageRules,
		'.ran-booster-admin :is( .ran-booster-onboarding__storage, .ran-booster-settings__card--storage, .ran-booster-onboarding__storage-facts ) code.ran-booster-onboarding__storage-inline, .ran-booster-popover__popup code.ran-booster-onboarding__storage-inline'
	);
	for (const pattern of [
		/\bdisplay:\s*inline;/,
		/\bborder-radius:\s*var\(--ran-booster-radius-control\);/,
		/\bbackground:\s*var\(--ran-booster-surface-subtle\);/,
		/\bcolor:\s*var\(--ran-booster-text\);/,
		/\boverflow-wrap:\s*anywhere;/,
	]) {
		assert.match(inlineBody, pattern);
	}

	const noticeCodeBody = findCssRule(
		storageRules,
		'.ran-booster-admin :is(.ran-booster-onboarding__storage, .ran-booster-settings__card--storage) .ran-wp-ui-notice code.ran-booster-onboarding__storage-inline'
	);
	const bgMix = noticeCodeBody.match(
		/\bbackground:\s*color-mix\(\s*in srgb,\s*currentcolor\s+(\d+)%,\s*transparent\s*\);/
	);
	assert.ok(bgMix, 'Expected tinted notice surface blend for inline code.');
	assert.match(
		noticeCodeBody,
		/\bborder:\s*1px solid color-mix\(\s*in srgb,\s*currentcolor\s+\d+%,\s*transparent\s*\);/
	);
	assert.match(noticeCodeBody, /\bcolor:\s*inherit;/);

	const text = resolveColorToken(foundations, '--ran-booster-text');
	const textMuted = resolveColorToken(
		foundations,
		'--ran-booster-text-muted'
	);
	const surface = resolveColorToken(foundations, '--ran-booster-surface');
	const surfaceSubtle = resolveColorToken(
		foundations,
		'--ran-booster-surface-subtle'
	);
	const wpdsColors = Object.fromEntries(
		[...wpdsTokens.matchAll(/--wpds-color-([a-z-]+):\s*([^;]+);/g)].map(
			([, name, value]) => [name, value.trim()]
		)
	);
	const warningBg = wpdsColors['background-surface-warning-weak'];
	const warningFg = wpdsColors['foreground-content-warning'];
	const warningCodeBg = mixSrgb(warningFg, Number(bgMix[1]), warningBg);

	for (const [label, fg, bg] of [
		['inline code on subtle chip', text, surfaceSubtle],
		['inline code on warning notice chip', warningFg, warningCodeBg],
		['calm delete note muted text on white', textMuted, surface],
		['calm delete note strong text on white', text, surface],
	]) {
		assert.ok(
			contrastRatio(fg, bg) >= 4.5,
			`${label} (${fg} on ${bg}) must meet 4.5:1`
		);
	}

	assert.match(
		primitives,
		/@media\s*\(\s*forced-colors:\s*active\s*\)[\s\S]*code\.ran-booster-onboarding__storage-inline[\s\S]*border:\s*1px solid CanvasText;[\s\S]*background:\s*Canvas;[\s\S]*color:\s*CanvasText;/
	);
	assert.match(
		settings,
		/@media\s*\(\s*forced-colors:\s*active\s*\)[\s\S]*\.ran-booster-onboarding__storage-delete-note\s*\{[^}]*border-block-start-color:\s*CanvasText;[^}]*color:\s*CanvasText;/
	);
});
