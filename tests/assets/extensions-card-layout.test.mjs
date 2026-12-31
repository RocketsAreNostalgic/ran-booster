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

function splitMediaBlocks(css) {
	const blocks = [];
	let cursor = 0;

	while (cursor < css.length) {
		const atIndex = css.indexOf('@media', cursor);
		if (atIndex === -1) {
			break;
		}
		const openIndex = css.indexOf('{', atIndex);
		if (openIndex === -1) {
			break;
		}
		const closeIndex = findClosingBrace(css, openIndex);
		blocks.push({
			prelude: css
				.slice(atIndex + '@media'.length, openIndex)
				.replace(/\s+/g, ' ')
				.trim(),
			body: css.slice(openIndex + 1, closeIndex),
		});
		cursor = closeIndex + 1;
	}

	return blocks;
}

const primitivesCss = readCss('25-admin-primitives.css');
const extensionsCss = readCss('55-extensions.css');

test('graphic banners keep uncropped 772/250 geometry and scope height clamps to --fallback only', () => {
	const bannerRule = findRule(topLevel, '.ran-booster-extension-banner');
	assert.match(bannerRule, /\baspect-ratio:\s*772\s*\/\s*250;/);
	assert.doesNotMatch(
		bannerRule,
		/\b(?:max|min)-block-size:/,
		'Graphic banners must not clamp block size or crop artwork'
	);

	const fallbackRule = findRule(
		topLevel,
		'.ran-booster-extension-banner--fallback'
	);
	assert.match(fallbackRule, /\bmax-block-size:\s*min\(250px,\s*32dvh\);/);

	const extMedia = splitMediaBlocks(extensionsCss);
	const mobileMedia = extMedia.find(
		(block) => block.prelude === 'screen and (max-width: 600px)'
	);
	assert.ok(
		mobileMedia,
		'Missing max-width: 600px block in 55-extensions.css'
	);
	const mobileRules = parseRules(mobileMedia.body);
	assert.match(
		findRule(mobileRules, '.ran-booster-extension-banner--fallback'),
		/\bmin-block-size:\s*120px;/
	);
	assert.equal(
		mobileRules.some(
			(rule) => rule.selector === '.ran-booster-extension-banner'
		),
		false,
		'Mobile min-block-size: 120px must stay scoped to --fallback only'
	);

	const collapseMedia = extMedia.find(
		(block) => block.prelude === 'screen and (max-height: 480px)'
	);
	assert.ok(
		collapseMedia,
		'Missing max-height: 480px collapse block in 55-extensions.css'
	);
	assert.match(
		findRule(
			parseRules(collapseMedia.body),
			'.ran-booster-extension-banner:not(.ran-booster-extension-banner--fallback)'
		),
		/\bdisplay:\s*none;/
	);

	const restoreMedia = extMedia.find(
		(block) =>
			block.prelude ===
			'(forced-colors: active), screen and (max-height: 480px)'
	);
	assert.ok(
		restoreMedia,
		'Missing forced-colors/max-height: 480px no-JS heading restore block'
	);
	const restoreBody = findRule(
		parseRules(restoreMedia.body),
		'.ran-booster-extension-details-host__title.screen-reader-text'
	);
	assert.match(restoreBody, /\bposition:\s*static;/);
	assert.match(restoreBody, /\binline-size:\s*auto;/);
	assert.match(restoreBody, /\bblock-size:\s*auto;/);
	assert.match(restoreBody, /\boverflow:\s*visible;/);
	assert.match(restoreBody, /\bclip-path:\s*none;/);
	assert.match(restoreBody, /\bwhite-space:\s*normal;/);
});

test('dialog Mode 2 graphic banners visually hide the heading, pin RTL close to physical top-right, and restore on forced-colors and <= 480px height', () => {
	const normalizedPrimitives = primitivesCss.replace(/\s+/g, ' ');
	assert.match(
		normalizedPrimitives,
		/\.ran-booster-ui-dialog__banner:has\(\s*\.ran-booster-extension-banner:not\(\s*\.ran-booster-extension-banner--fallback\s*\)\s*\)\s*\{\s*&\s*\.ran-booster-ui-dialog__banner-title\s*\{[^}]*inline-size:\s*1px;[^}]*block-size:\s*1px;[^}]*overflow:\s*hidden;[^}]*clip-path:\s*inset\(50%\);[^}]*white-space:\s*nowrap;[^}]*border:\s*0;[^}]*padding:\s*0;[^}]*margin:\s*-1px;/,
		'Mode 2 banner title hiding rule must outrank max-width: 600px (0,4,0 > 0,2,0)'
	);
	assert.match(
		normalizedPrimitives,
		/&:dir\(rtl\)\s+\[data-wp-ui-dialog-close-icon\]\s*\{[^}]*inset-inline-start:\s*var\(--_banner-close-inset\);[^}]*inset-inline-end:\s*auto;/
	);

	const primMedia = splitMediaBlocks(primitivesCss);
	const mobileMedia = primMedia.find(
		(block) => block.prelude === 'screen and (max-width: 600px)'
	);
	assert.ok(
		mobileMedia,
		'Missing max-width: 600px block in 25-admin-primitives.css'
	);
	assert.match(
		findRule(
			parseRules(mobileMedia.body),
			'.ran-booster-ui-dialog__banner'
		),
		/--_banner-close-inset:\s*var\(--ran-booster-space-8\);/
	);

	const collapseMedia = primMedia.find(
		(block) => block.prelude === 'screen and (max-height: 480px)'
	);
	assert.ok(
		collapseMedia,
		'Missing max-height: 480px collapse block in 25-admin-primitives.css'
	);
	const collapseNorm = collapseMedia.body.replace(/\s+/g, ' ');
	assert.match(collapseNorm, /display:\s*flex;/);
	assert.match(
		collapseNorm,
		/&\s*\.ran-booster-ui-dialog__banner-media\s*\{\s*display:\s*none;\s*\}/
	);
	assert.match(
		collapseNorm,
		/&\s*\.ran-booster-ui-dialog__banner-title\s*\{[^}]*position:\s*static;[^}]*clip-path:\s*none;/
	);
	assert.match(
		collapseNorm,
		/&\s*\[data-wp-ui-dialog-close-icon\]\s*\{[^}]*position:\s*static;/
	);

	const forcedMedia = primMedia.find(
		(block) => block.prelude === '(forced-colors: active)'
	);
	assert.ok(
		forcedMedia,
		'Missing forced-colors: active block in 25-admin-primitives.css'
	);
	const forcedRule = findRule(
		parseRules(forcedMedia.body),
		'.ran-booster-ui-dialog__banner:has( .ran-booster-extension-banner:not( .ran-booster-extension-banner--fallback ) ) .ran-booster-ui-dialog__banner-title'
	);
	assert.match(forcedRule, /\bclip-path:\s*none;/);
	assert.match(forcedRule, /\binline-size:\s*auto;/);
	assert.match(forcedRule, /\bblock-size:\s*auto;/);
	assert.match(forcedRule, /\boverflow:\s*visible;/);
	assert.match(forcedRule, /\bwhite-space:\s*normal;/);
	assert.match(forcedRule, /\bbackground:\s*Canvas;/);
	assert.match(forcedRule, /\bcolor:\s*CanvasText;/);
	assert.match(forcedRule, /\bborder:\s*1px solid CanvasText;/);
});

test('shipped first-party extension PNG banners match exact dimensions, contain no PHP open-tag bytes, and are packaged by release-files.txt', () => {
	const repoRoot = new URL('../../', import.meta.url);
	const manifestLines = fs
		.readFileSync(new URL('release-files.txt', repoRoot), 'utf8')
		.split(/\r?\n/)
		.map((line) => line.trim())
		.filter((line) => line !== '' && !line.startsWith('#'));

	assert.ok(
		manifestLines.includes('assets'),
		'release-files.txt must package the assets directory'
	);

	const pngSignature = Buffer.from([
		0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a,
	]);
	const phpOpenTagBytes = Buffer.from([0x3c, 0x3f]);
	const expectedBanners = [
		['ran-booster-bitbucket', '772x250', 772, 250],
		['ran-booster-bitbucket', '1544x500', 1544, 500],
		['ran-booster-wp-pusher-migrator', '772x250', 772, 250],
		['ran-booster-wp-pusher-migrator', '1544x500', 1544, 500],
	];

	for (const [extensionId, size, width, height] of expectedBanners) {
		const relativePath = `assets/extensions/${extensionId}/banner-${size}.png`;
		assert.equal(
			manifestLines.includes(`!${relativePath}`),
			false,
			`${relativePath} must not be excluded from release-files.txt`
		);
		const data = fs.readFileSync(new URL(relativePath, repoRoot));
		assert.deepEqual(
			data.subarray(0, 8),
			pngSignature,
			`${relativePath} must be a valid PNG`
		);
		assert.equal(
			data.readUInt32BE(16),
			width,
			`${relativePath} width mismatch`
		);
		assert.equal(
			data.readUInt32BE(20),
			height,
			`${relativePath} height mismatch`
		);
		assert.equal(
			data.includes(phpOpenTagBytes),
			false,
			`${relativePath} must not contain PHP open-tag byte sequences`
		);
	}
});
