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
		/\.ran-booster-readiness-item\.ran-booster-push-readiness__item \{\s*grid-template-columns:\s*var\(--ran-booster-space-20\)\s+minmax\(180px, 1\.1fr\) minmax\(0, 1\.1fr\) minmax\(0, auto\);/
	);
	assert.match(
		responsiveCss,
		/@media screen and \(max-width: 782px\)[\s\S]*\.ran-booster-readiness-item\.ran-booster-push-readiness__item \{\s*grid-template-columns: var\(--ran-booster-space-20\) minmax\(0, 1fr\);\s*align-items: start;\s*\}/
	);
});
