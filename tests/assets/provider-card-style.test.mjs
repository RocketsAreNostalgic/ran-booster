import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const css = fs.readFileSync(
	new URL('../../assets/ran-booster/30-provider-cards.css', import.meta.url),
	'utf8'
);
const responsiveCss = fs.readFileSync(
	new URL('../../assets/ran-booster/80-responsive.css', import.meta.url),
	'utf8'
);

test('provider Card spacing targets static Card hosts and preserves native section insets', () => {
	for (const host of ['.ran-booster-provider-section']) {
		assert.ok(
			css.includes(
				`${host}[data-ran-booster-card="provider"].ran-booster-card\n\t.ran-booster-card__content {\n\tpadding: 0;`
			)
		);
	}
});

test('provider Card rules no longer depend on a mounted React host', () => {
	assert.doesNotMatch(
		css,
		/data-ran-booster-ui-mounted|ran-booster-card__mount/
	);
});

test('Push-to-Deploy readiness rows lay out across desktop and 782px without dead grid rules', () => {
	assert.doesNotMatch(css, /\.ran-booster-repository-integration-status\b/);
	assert.doesNotMatch(
		css,
		/\.ran-booster-provider-disclosure > summary span\b/
	);
	assert.match(
		css,
		/\.ran-booster-readiness-item\.ran-booster-push-readiness__item \{\s*grid-template-columns:\s*var\(--ran-booster-space-20\)\s+minmax\(180px, 34%\) minmax\(0, 1fr\) auto;/
	);
	assert.match(
		responsiveCss,
		/@media screen and \(max-width: 782px\)[\s\S]*\.ran-booster-readiness-item\.ran-booster-push-readiness__item \{\s*grid-template-columns: var\(--ran-booster-space-20\) minmax\(0, 1fr\);\s*align-items: start;\s*\}/
	);
});

test('receiver setup tabs take the thin section navigation tab metrics', () => {
	const shellCss = fs.readFileSync(
		new URL('../../assets/ran-admin-shell.css', import.meta.url),
		'utf8'
	);
	const foundationsCss = fs.readFileSync(
		new URL('../../assets/ran-booster/00-foundations.css', import.meta.url),
		'utf8'
	);
	const body = (source, selector) => {
		const start = source.indexOf(`${selector} {`);
		assert.notEqual(start, -1, selector);
		return source.slice(
			start + selector.length + 2,
			source.indexOf('}', start)
		);
	};
	const declarations = (block) =>
		Object.fromEntries(
			Array.from(block.matchAll(/([\w-]+):\s*([^;]+);/g), (match) => [
				match[1],
				match[2].trim(),
			])
		);
	const space = (name) =>
		new RegExp(`--ran-booster-${name}: ([^;]+);`).exec(foundationsCss)?.[1];
	const resolve = (value) =>
		value.replace(/var\(--ran-booster-([\w-]+)\)/g, (_, name) =>
			space(name)
		);

	const thin = declarations(body(shellCss, '.ran-section-navigation--thin'));
	const link = declarations(
		body(shellCss, '.ran-section-navigation .ran-section-navigation__link')
	);
	const tablistSelector =
		'.ran-booster-admin\n\t.ran-booster-provider-receiver\n\t.ran-booster-provider-receiver__tablist';
	const tablist = declarations(body(css, tablistSelector));
	const tab = declarations(
		body(
			css,
			'.ran-booster-admin .ran-booster-provider-receiver__tablist > [role="tab"]'
		)
	);
	const frame = declarations(
		body(
			css,
			'.ran-booster-admin\n\t.ran-booster-provider-receiver__tablist\n\t> [role="tab"]::before,\n.ran-booster-admin\n\t.ran-booster-provider-receiver__tablist\n\t> [role="tab"]::after'
		)
	);
	const nonFocusAfter = declarations(
		body(
			css,
			'.ran-booster-admin\n\t.ran-booster-provider-receiver__tablist\n\t> [role="tab"]:not(:focus-visible)::after'
		)
	);
	const indicator = declarations(
		body(
			css,
			'.ran-booster-admin\n\t.ran-booster-provider-receiver__tablist\n\t> [role="presentation"]'
		)
	);

	assert.equal(resolve(tablist.gap), thin.gap);
	assert.equal(tab['box-sizing'], 'border-box');
	assert.equal(tab['block-size'], thin['--ran-section-link-height']);
	assert.equal(tab['font-weight'], thin['--ran-section-link-weight']);
	assert.equal(resolve(tab['padding-inline']), link.padding);
	assert.equal(tab['line-height'], link['line-height']);
	assert.equal(
		tab['border-block-end'],
		`${thin['--ran-section-indicator-size']} solid transparent`
	);
	assert.equal(indicator['block-size'], thin['--ran-section-indicator-size']);
	assert.equal(indicator['background-color'], 'var(--wp-admin-theme-color)');
	assert.equal(
		resolve(frame['inset-block']),
		thin['--ran-section-focus-inset']
	);
	assert.equal(resolve(frame['inset-inline']), '2px');
	assert.equal(frame['outline-width'], '2px');
	assert.equal(frame['outline-offset'], '-2px');
	assert.equal(frame['background-color'], 'transparent');
	assert.equal(frame['box-shadow'], 'none');
	assert.equal(nonFocusAfter.opacity, '0');
	// Hover draws the neutral underline, never the library's filled pill or WHCM box.
	assert.match(
		css,
		/@media \(hover: hover\) \{\s*\.ran-booster-admin\s+\.ran-booster-provider-receiver__tablist\s+> \[role="tab"\]:not\(\[aria-selected="true"\], \[data-disabled\]\):hover \{\s*border-block-end-color: var\(--wpds-color-stroke-surface-neutral-strong\);/
	);
	assert.match(
		css,
		/@media \(forced-colors: active\) and \(hover: hover\) \{\s*\.ran-booster-admin\s+\.ran-booster-provider-receiver__tablist\s+> \[role="tab"\]:not\(\[aria-selected="true"\], \[data-disabled\]\):hover \{\s*border-block-end-color: Highlight;/
	);
});
