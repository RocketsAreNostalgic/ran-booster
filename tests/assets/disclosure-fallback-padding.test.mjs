import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

/*
 * The server-rendered <details> fallback and the mounted disclosure header
 * must get the same block padding, or the page shifts by the difference when
 * the runtime mounts. The prominent-density fallback rule carries four
 * attribute selectors and a :not(), so the Installation override has to carry
 * at least as many to win for the fallback as it does for the mounted header.
 */

const css = fs.readFileSync(
	'assets/ran-booster/50-troubleshooting-and-activity.css',
	'utf8'
);
const primitives = fs.readFileSync(
	'assets/ran-booster/25-admin-primitives.css',
	'utf8'
);
const packageSettings = fs.readFileSync(
	'assets/ran-booster/65-package-settings.css',
	'utf8'
);

const parseRules = (source) =>
	[
		...source
			.replace(/\/\*[\s\S]*?\*\//g, '')
			.matchAll(/([^{}@]+)\{([^{}]*)\}/g),
	]
		.map((match) => ({
			selector: match[1].replace(/\s+/g, ' ').trim(),
			body: match[2].replace(/\s+/g, ' ').trim(),
		}))
		.filter((rule) => rule.selector);

const branches = (selector) =>
	selector.split(/,(?![^(]*\))/).map((part) => part.trim());

/* [ids, classes/attributes/pseudo-classes, elements]; :not() counts its argument. */
const specificity = (selector) => {
	const flat = selector
		.replace(/\s+/g, ' ')
		.replace(/:not\(/g, '(')
		.replace(/:is\(|:where\(/g, '(');
	const ids = (flat.match(/#[\w-]+/g) || []).length;
	const classes = (flat.match(/\.[\w-]+|\[[^\]]*\]|:[a-z-]+(?!\()/g) || [])
		.length;
	const elements = (
		flat
			.replace(/\[[^\]]*\]|\.[\w-]+|#[\w-]+/g, ' ')
			.match(/(?:^|[\s>+~(])[a-z][\w-]*/g) || []
	).length;
	return [ids, classes, elements];
};

const outranks = (a, b) => {
	for (let i = 0; i < 3; i += 1) {
		if (a[i] !== b[i]) {
			return a[i] > b[i];
		}
	}
	return false;
};

test('the Installation fallback padding outranks the prominent summary rule', () => {
	const rule = css.match(
		/\.ran-booster-admin\s+:is\(\s*\[data-ran-booster-ui-disclosure="installation-section"\],\s*\[data-ran-booster-ui-disclosure="settings-card"\]\s*\)([^{]*?)>\s*details\[data-ran-booster-ui-disclosure-fallback\]\s*>\s*summary\s*\{\s*padding-block:\s*16px;/
	);
	assert.ok(rule, 'the Installation fallback padding rule is missing');
	assert.match(
		rule[1],
		/\[data-ran-booster-ui-disclosure-density\]\[data-ran-booster-ui-disclosure\]/,
		'the fallback selector must repeat the density and disclosure attributes to outrank the prominent rule'
	);
});

test('fallback disclosure headings inherit summary typography across compact and prominent Update source disclosures', () => {
	const primitiveRules = parseRules(primitives);
	const mountedTrigger = primitiveRules.find(
		(rule) =>
			rule.selector ===
			'.ran-booster-admin .ran-booster-ui-disclosure__header > [role="button"]'
	);
	const fallbackSummary = primitiveRules.find(
		(rule) =>
			rule.selector ===
			'.ran-booster-admin [data-ran-booster-ui-disclosure]:not( [data-ran-booster-ui-disclosure="documentation"] ) > details[data-ran-booster-ui-disclosure-fallback] > summary'
	);
	const fallbackTitle = primitiveRules.find(
		(rule) =>
			rule.selector ===
			'.ran-booster-admin [data-ran-booster-ui-disclosure]:not( [data-ran-booster-ui-disclosure="documentation"] ) > details[data-ran-booster-ui-disclosure-fallback] > summary .ran-booster-section__title'
	);

	assert.ok(mountedTrigger, 'mounted disclosure trigger rule is missing');
	assert.ok(fallbackSummary, 'native fallback summary rule is missing');
	assert.ok(fallbackTitle, 'native fallback summary title rule is missing');

	for (const declaration of [
		'font-size: var(--ran-booster-font-size-md);',
		'font-weight: var(--ran-booster-font-weight-medium);',
		'line-height: 20px;',
	]) {
		assert.ok(
			mountedTrigger.body.includes(declaration),
			`mounted trigger missing ${declaration}`
		);
		assert.ok(
			fallbackSummary.body.includes(declaration),
			`fallback summary missing ${declaration}`
		);
	}

	for (const declaration of [
		'font-size: inherit;',
		'font-weight: inherit;',
		'line-height: inherit;',
	]) {
		assert.ok(
			fallbackTitle.body.includes(declaration),
			`fallback summary title missing ${declaration}`
		);
	}

	for (const baseSelector of [
		'.ran-booster-admin .ran-booster-section__title',
		'.ran-booster-admin :is(h2, h3)',
		'.ran-booster-admin :is(h4, h5, h6)',
	]) {
		assert.ok(
			outranks(
				specificity(fallbackTitle.selector),
				specificity(baseSelector)
			),
			`fallback summary title must outrank ${baseSelector}`
		);
	}

	const compactTitleRule = parseRules(packageSettings).find((rule) =>
		branches(rule.selector).includes(
			'.ran-booster-admin [data-ran-booster-ui-disclosure-density="compact"] > details[data-ran-booster-ui-disclosure-fallback] > summary .ran-booster-section__title'
		)
	);
	assert.ok(
		compactTitleRule,
		'compact disclosure fallback title rule is missing in 65-package-settings.css'
	);
	for (const declaration of [
		'font-size: inherit;',
		'font-weight: inherit;',
		'line-height: inherit;',
	]) {
		assert.ok(
			compactTitleRule.body.includes(declaration),
			`compact disclosure title missing ${declaration}`
		);
	}

	const branchReadiness = fs.readFileSync(
		'views/packages/branch-readiness.php',
		'utf8'
	);
	const sourceSettings = fs.readFileSync(
		'views/packages/source-settings.php',
		'utf8'
	);
	const releaseDisplay = fs.readFileSync(
		'RAN/Admin/ReleaseManagement/ReleaseManagementDisplay.php',
		'utf8'
	);

	assert.match(
		releaseDisplay,
		/data-ran-booster-ui-disclosure="package-switch-to-releases"\s+data-ran-booster-ui-disclosure-density="compact"[\s\S]*?data-ran-booster-ui-disclosure-fallback[\s\S]*?<h3[^>]*class="ran-booster-section__title ran-booster-settings-disclosure__label"/
	);
	assert.match(
		branchReadiness,
		/data-ran-booster-ui-disclosure="package-branch-readiness" data-ran-booster-ui-disclosure-density="compact"[\s\S]*?data-ran-booster-ui-disclosure-fallback[\s\S]*?<span[^>]*class="ran-booster-section__title ran-booster-settings-disclosure__label"[^>]*data-ran-booster-ui-disclosure-heading="h4"/
	);
	assert.match(
		sourceSettings,
		/data-ran-booster-ui-disclosure="package-branch-settings" data-ran-booster-ui-disclosure-density="compact"[\s\S]*?data-ran-booster-ui-disclosure-fallback[\s\S]*?<span[^>]*class="ran-booster-section__title ran-booster-settings-disclosure__label"[^>]*data-ran-booster-ui-disclosure-heading="h4"/
	);
});

test('danger-toned disclosures apply the destructive border to both mounted and native fallback markup', () => {
	const primitiveRules = parseRules(primitives);
	const neutralFallbackIndex = primitiveRules.findIndex(
		(rule) =>
			rule.selector ===
			'.ran-booster-admin [data-ran-booster-ui-disclosure]:not( [data-ran-booster-ui-disclosure="documentation"] ) > details[data-ran-booster-ui-disclosure-fallback]'
	);
	const dangerRuleIndex = primitiveRules.findIndex((rule) =>
		rule.selector.includes('[data-ran-booster-ui-disclosure-tone="danger"]')
	);

	assert.notEqual(
		neutralFallbackIndex,
		-1,
		'neutral fallback frame rule is missing'
	);
	assert.notEqual(dangerRuleIndex, -1, 'danger tone border rule is missing');
	assert.ok(
		dangerRuleIndex > neutralFallbackIndex,
		'the danger border rule must follow the neutral fallback frame rule'
	);

	const neutralFallback = primitiveRules[neutralFallbackIndex];
	const dangerRule = primitiveRules[dangerRuleIndex];
	assert.match(
		dangerRule.body,
		/border-color:\s*var\(--ran-booster-status-error-border\)/
	);

	const dangerBranches = branches(dangerRule.selector);
	const mountedBranch = dangerBranches.find((selector) =>
		selector.endsWith('.ran-booster-ui-disclosure')
	);
	const fallbackBranch = dangerBranches.find((selector) =>
		selector.endsWith('> details[data-ran-booster-ui-disclosure-fallback]')
	);

	assert.ok(
		mountedBranch,
		'danger border rule must match mounted .ran-booster-ui-disclosure'
	);
	assert.ok(
		fallbackBranch,
		'danger border rule must match native fallback <details>'
	);
	assert.ok(
		outranks(
			specificity(fallbackBranch),
			specificity(neutralFallback.selector)
		),
		'danger fallback border selector must strictly outrank the neutral fallback frame selector'
	);

	const dangerZoneView = fs.readFileSync(
		'views/packages/danger-zone.php',
		'utf8'
	);
	assert.match(
		dangerZoneView,
		/data-ran-booster-ui-disclosure="package-danger-zone"[^>]*data-ran-booster-ui-disclosure-tone="danger"[^>]*>\s*<details[^>]*data-ran-booster-ui-disclosure-fallback/
	);
});
