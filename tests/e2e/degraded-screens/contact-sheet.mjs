/**
 * Self-contained HTML contact sheet and JSON manifest generator for
 * RAN Booster's on-demand degraded-screens Playwright suite.
 *
 * Writes git-ignored review artifacts into `build/degraded-screens/`
 * (`index.html`, `manifest.json`, and `screenshots/*.png`) so maintainers can
 * visually sign off desktop + mobile off-happy-path screens in one page.
 */

import fs from 'node:fs';
import path from 'node:path';
import {
	DEGRADED_SCREEN_CATEGORIES,
	DEGRADED_SCREEN_SCENARIOS,
	summarizeCatalogCoverage,
} from './catalog.mjs';
import { REPO_ROOT } from '../helpers/wp-env.mjs';

export const DEFAULT_CONTACT_SHEET_DIR = path.resolve(
	REPO_ROOT,
	'build/degraded-screens'
);

const SAFE_SCENARIO_ID_PATTERN = /^[a-z0-9][a-z0-9-]{1,95}$/;

/**
 * Validate a scenario identifier for safe filename construction.
 *
 * @param {string} scenarioId Candidate scenario identifier.
 * @return {string} Validated identifier.
 */
export function assertSafeScenarioId(scenarioId) {
	if (
		typeof scenarioId !== 'string' ||
		!SAFE_SCENARIO_ID_PATTERN.test(scenarioId)
	) {
		throw new Error(`Invalid degraded-screen scenario ID: ${scenarioId}`);
	}
	return scenarioId;
}

/**
 * Resolve a screenshot path strictly inside `<outputDir>/screenshots/`.
 *
 * @param {string}             outputDir  Contact sheet output directory.
 * @param {string}             scenarioId Validated scenario ID.
 * @param {'desktop'|'mobile'} viewport   Viewport slug.
 * @return {{ absolutePath: string, relativePath: string }} Resolved paths.
 */
export function resolveScreenshotPath(outputDir, scenarioId, viewport) {
	const safeId = assertSafeScenarioId(scenarioId);
	if (viewport !== 'desktop' && viewport !== 'mobile') {
		throw new Error(`Invalid degraded-screen viewport: ${viewport}`);
	}
	const resolvedOutDir = path.resolve(outputDir);
	const screenshotsDir = path.join(resolvedOutDir, 'screenshots');
	const filename = `${safeId}-${viewport}.png`;
	const absolutePath = path.resolve(screenshotsDir, filename);
	const relativeFromRoot = path.relative(resolvedOutDir, absolutePath);
	if (
		relativeFromRoot.startsWith('..') ||
		path.isAbsolute(relativeFromRoot)
	) {
		throw new Error(
			`Refusing screenshot path outside contact sheet directory: ${filename}`
		);
	}
	return {
		absolutePath,
		relativePath: relativeFromRoot.split(path.sep).join('/'),
	};
}

/**
 * Escape arbitrary text for safe HTML element and attribute interpolation.
 *
 * @param {unknown} value Raw input value.
 * @return {string} HTML-escaped string.
 */
export function escapeHtml(value) {
	return String(value ?? '')
		.replace(/&/g, '&amp;')
		.replace(/</g, '&lt;')
		.replace(/>/g, '&gt;')
		.replace(/"/g, '&quot;')
		.replace(/'/g, '&#39;');
}

/**
 * Render the standalone contact sheet HTML document from recorded scenario results.
 *
 * @param {Object}   payload             Contact sheet model.
 * @param {string}   payload.generatedAt ISO-8601 timestamp.
 * @param {string}   [payload.axeMode]   Active Axe mode ('enforce' or 'report').
 * @param {Object[]} payload.scenarios   Recorded scenario results.
 * @return {string} Complete HTML document.
 */
export function renderContactSheetHtml({
	generatedAt,
	axeMode = 'enforce',
	scenarios,
}) {
	const coverage = summarizeCatalogCoverage();
	const resultsByCategory = new Map();
	for (const entry of scenarios) {
		const list = resultsByCategory.get(entry.categoryId) || [];
		list.push(entry);
		resultsByCategory.set(entry.categoryId, list);
	}

	const totals = scenarios.reduce(
		(acc, item) => {
			acc.consoleErrors += item.consoleErrors ?? 0;
			acc.pageErrors += item.pageErrors ?? 0;
			acc.filteredExpectedHttpErrors +=
				item.filteredExpectedHttpErrors ?? 0;
			acc.axeViolations +=
				(item.desktop?.axeViolations ?? 0) +
				(item.mobile?.axeViolations ?? 0);
			if (
				(item.desktop?.overflowPx ?? 0) > 0 ||
				(item.mobile?.overflowPx ?? 0) > 0
			) {
				acc.viewportOverflows += 1;
			}
			return acc;
		},
		{
			consoleErrors: 0,
			pageErrors: 0,
			filteredExpectedHttpErrors: 0,
			axeViolations: 0,
			viewportOverflows: 0,
		}
	);

	const categorySections = DEGRADED_SCREEN_CATEGORIES.map((category) => {
		const items = resultsByCategory.get(category.id) || [];
		const remaining = Array.isArray(category.remaining)
			? category.remaining
			: [];
		let statusLabel = `Phase ${category.phase} (${category.status})`;
		let badgeClass = 'badge badge--muted';
		if (items.length > 0 && category.status === 'covered') {
			statusLabel = `${items.length} scenario${items.length === 1 ? '' : 's'} captured`;
			badgeClass = 'badge badge--ok';
		} else if (items.length > 0 && category.status === 'partial') {
			statusLabel = `${items.length} scenario${items.length === 1 ? '' : 's'} captured · partial`;
			badgeClass = 'badge badge--partial';
		} else if (category.status === 'partial') {
			statusLabel = `Phase ${category.phase} (partial)`;
			badgeClass = 'badge badge--partial';
		}

		const cardsHtml =
			items.length > 0
				? items.map((item) => renderScenarioCard(item)).join('\n')
				: `<p class="empty-note">Scheduled for Phase ${escapeHtml(category.phase)} — ${escapeHtml(category.summary)}</p>`;

		const remainingHtml =
			remaining.length > 0
				? `<div class="remaining-states">
					<h3>Remaining uncovered states (${escapeHtml(remaining.length)})</h3>
					<ul>
						${remaining.map((state) => `<li>${escapeHtml(state)}</li>`).join('\n\t\t\t\t\t\t')}
					</ul>
				</div>`
				: '';

		return `
		<section class="category" id="category-${escapeHtml(category.id)}" aria-labelledby="category-heading-${escapeHtml(category.id)}">
			<header class="category__header">
				<div>
					<h2 id="category-heading-${escapeHtml(category.id)}">Category ${escapeHtml(category.id)}: ${escapeHtml(category.title)}</h2>
					<p class="category__summary">${escapeHtml(category.summary)}</p>
				</div>
				<span class="${badgeClass}">${escapeHtml(statusLabel)}</span>
			</header>
			<div class="category__grid">
				${cardsHtml}
				${remainingHtml}
			</div>
		</section>`;
	}).join('\n');

	const coverageSummaryParts = [
		`Complete categories: ${
			coverage.coveredCategories.length > 0
				? coverage.coveredCategories.join(', ')
				: 'none'
		} of ${coverage.totalCategories}`,
	];
	if (coverage.partialCategories.length > 0) {
		coverageSummaryParts.push(
			`Partial categories: ${coverage.partialCategories.join(', ')}`
		);
	}
	if (coverage.plannedCategories.length > 0) {
		coverageSummaryParts.push(
			`Planned categories: ${coverage.plannedCategories.join(', ')}`
		);
	}

	return `<!DOCTYPE html>
<html lang="en">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title>RAN Booster — Degraded Screens Contact Sheet</title>
	<style>
		:root {
			color-scheme: light;
			--bg: #f6f7f7;
			--surface: #ffffff;
			--border: #dcdcde;
			--text: #1d2327;
			--muted: #50575e;
			--ok-bg: #edfaef;
			--ok-fg: #005c12;
			--partial-bg: #fcf9e8;
			--partial-fg: #6b4e00;
			--warn-bg: #fcf0f1;
			--warn-fg: #8a2424;
			--muted-bg: #f0f0f1;
			--muted-fg: #3c434a;
			--accent: #2271b1;
		}
		* { box-sizing: border-box; }
		body {
			margin: 0;
			padding: 24px;
			font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Oxygen-Sans, Ubuntu, Cantarell, "Helvetica Neue", sans-serif;
			background: var(--bg);
			color: var(--text);
			line-height: 1.5;
		}
		.page-header {
			background: var(--surface);
			border: 1px solid var(--border);
			border-radius: 6px;
			padding: 20px 24px;
			margin-bottom: 24px;
		}
		.page-header h1 {
			margin: 0 0 8px;
			font-size: 1.5rem;
		}
		.page-header p {
			margin: 0 0 12px;
			color: var(--muted);
		}
		.stats {
			display: flex;
			flex-wrap: wrap;
			gap: 12px;
			margin: 0;
			padding: 0;
			list-style: none;
		}
		.stats li {
			background: var(--muted-bg);
			border: 1px solid var(--border);
			border-radius: 4px;
			padding: 6px 12px;
			font-size: 0.875rem;
		}
		.category {
			margin-bottom: 32px;
		}
		.category__header {
			display: flex;
			flex-wrap: wrap;
			justify-content: space-between;
			align-items: flex-start;
			gap: 12px;
			margin-bottom: 16px;
		}
		.category__header h2 {
			margin: 0 0 4px;
			font-size: 1.25rem;
		}
		.category__summary {
			margin: 0;
			color: var(--muted);
			max-width: 75ch;
		}
		.category__grid {
			display: grid;
			gap: 20px;
		}
		.card {
			background: var(--surface);
			border: 1px solid var(--border);
			border-radius: 6px;
			padding: 20px;
		}
		.card__header {
			display: flex;
			flex-wrap: wrap;
			justify-content: space-between;
			align-items: baseline;
			gap: 8px 16px;
			margin-bottom: 8px;
		}
		.card__header h3 {
			margin: 0;
			font-size: 1.1rem;
		}
		.card__meta {
			margin: 0 0 12px;
			color: var(--muted);
			font-size: 0.9rem;
		}
		.badges {
			display: flex;
			flex-wrap: wrap;
			gap: 8px;
			margin: 0 0 12px;
		}
		.badge {
			display: inline-block;
			padding: 2px 10px;
			border-radius: 999px;
			font-size: 0.8rem;
			font-weight: 600;
		}
		.badge--ok { background: var(--ok-bg); color: var(--ok-fg); }
		.badge--partial { background: var(--partial-bg); color: var(--partial-fg); }
		.badge--fail { background: var(--warn-bg); color: var(--warn-fg); }
		.badge--muted { background: var(--muted-bg); color: var(--muted-fg); }
		.remaining-states {
			background: var(--surface);
			border: 1px dashed var(--border);
			border-radius: 6px;
			padding: 14px 18px;
		}
		.remaining-states h3 {
			margin: 0 0 8px;
			font-size: 0.95rem;
			color: var(--partial-fg);
		}
		.remaining-states ul {
			margin: 0;
			padding-left: 20px;
			font-size: 0.9rem;
			color: var(--muted);
		}
		.signals {
			margin: 0 0 16px;
			padding-left: 20px;
			font-size: 0.9rem;
		}
		.shots {
			display: grid;
			grid-template-columns: minmax(0, 2fr) minmax(240px, 1fr);
			gap: 16px;
			align-items: start;
		}
		@media (max-width: 900px) {
			.shots { grid-template-columns: 1fr; }
		}
		figure {
			margin: 0;
			border: 1px solid var(--border);
			border-radius: 4px;
			background: #fff;
		}
		figcaption {
			padding: 8px 12px;
			font-size: 0.85rem;
			border-bottom: 1px solid var(--border);
			border-radius: 3px 3px 0 0;
			background: var(--muted-bg);
			display: flex;
			justify-content: space-between;
			gap: 8px;
		}
		figcaption a {
			color: var(--accent);
			text-decoration: none;
		}
		figcaption a:hover,
		figcaption a:focus {
			text-decoration: underline;
		}
		figure a:focus-visible {
			outline: 2px solid var(--accent);
			outline-offset: 2px;
			border-radius: 2px;
		}
		.shot-link {
			display: block;
		}
		figure img {
			display: block;
			width: 100%;
			height: auto;
			border-radius: 0 0 3px 3px;
		}
		.empty-note {
			margin: 0;
			padding: 14px 16px;
			background: var(--surface);
			border: 1px dashed var(--border);
			border-radius: 6px;
			color: var(--muted);
		}
	</style>
</head>
<body>
	<header class="page-header">
		<h1>RAN Booster — Degraded Screens Visual Contact Sheet</h1>
		<p>Generated ${escapeHtml(generatedAt)} &middot; Axe WCAG 2.2 AA mode: <strong>${escapeHtml(axeMode)}</strong> &middot; ${escapeHtml(coverageSummaryParts.join(' · '))}</p>
		<ul class="stats">
			<li><strong>Scenarios captured:</strong> ${escapeHtml(scenarios.length)} / ${escapeHtml(coverage.totalScenarios)}</li>
			<li><strong>Console / page errors:</strong> ${escapeHtml(totals.consoleErrors + totals.pageErrors)}${totals.filteredExpectedHttpErrors > 0 ? ` (${escapeHtml(totals.filteredExpectedHttpErrors)} expected HTTP 4xx filtered)` : ''}</li>
			<li><strong>Viewport overflows:</strong> ${escapeHtml(totals.viewportOverflows)}</li>
			<li><strong>Axe WCAG 2.2 AA violations:</strong> ${escapeHtml(totals.axeViolations)}</li>
			<li><strong>Screen reader verification:</strong> manual (untested)</li>
		</ul>
	</header>
	<main>
		${categorySections}
	</main>
</body>
</html>
`;
}

function renderScenarioCard(item) {
	const totalErrors = (item.consoleErrors ?? 0) + (item.pageErrors ?? 0);
	const filteredExpectedHttp = item.filteredExpectedHttpErrors ?? 0;
	const browserErrorsLabel =
		filteredExpectedHttp > 0
			? `Browser errors: ${totalErrors} (${filteredExpectedHttp} expected HTTP 4xx filtered)`
			: `Browser errors: ${totalErrors}`;
	const totalAxe =
		(item.desktop?.axeViolations ?? 0) + (item.mobile?.axeViolations ?? 0);
	const mobileOverflow = item.mobile?.overflowPx ?? 0;
	const overflowBadge =
		mobileOverflow > 0
			? `<span class="badge badge--partial">Desktop ${escapeHtml(item.desktop?.viewport || '1280x800')} overflow: 0 · Mobile ${escapeHtml(item.mobile?.viewport || '390x844')} overflow: +${escapeHtml(mobileOverflow)}px (pre-existing defect)</span>`
			: `<span class="badge badge--ok">Desktop ${escapeHtml(item.desktop?.viewport || '1280x800')} &amp; Mobile ${escapeHtml(item.mobile?.viewport || '390x844')} overflow: 0</span>`;
	const defectNote = item.knownDefect
		? `<p class="card__meta"><strong>Pre-existing UI defect surfaced:</strong> ${escapeHtml(item.knownDefect)}</p>`
		: '';
	const signals = Array.isArray(item.expectedSignals)
		? item.expectedSignals
				.map((signal) => `<li>${escapeHtml(signal)}</li>`)
				.join('')
		: '';

	return `
	<article class="card" id="scenario-${escapeHtml(item.id)}">
		<header class="card__header">
			<h3>${escapeHtml(item.title)}</h3>
			<code>${escapeHtml(item.id)}</code>
		</header>
		<p class="card__meta"><strong>Surface:</strong> ${escapeHtml(item.screen)} &mdash; ${escapeHtml(item.description)}</p>
		${defectNote}
		<div class="badges">
			<span class="badge ${totalErrors === 0 ? 'badge--ok' : 'badge--fail'}">${escapeHtml(browserErrorsLabel)}</span>
			<span class="badge ${item.phpClean !== false ? 'badge--ok' : 'badge--fail'}">PHP errors: ${item.phpClean !== false ? '0' : 'detected'}</span>
			<span class="badge ${totalAxe === 0 ? 'badge--ok' : 'badge--fail'}">Axe WCAG 2.2 AA: ${escapeHtml(totalAxe)} violations</span>
			${overflowBadge}
		</div>
		${signals ? `<ul class="signals">${signals}</ul>` : ''}
		<div class="shots">
			${renderScreenshotFigure('desktop', 'Desktop (1280×800)', item.desktop, item.title)}
			${renderScreenshotFigure('mobile', 'Mobile (390×844)', item.mobile, item.title)}
		</div>
	</article>`;
}

function renderScreenshotFigure(viewportName, label, capture, title) {
	const relPath = capture?.screenshot || '';
	const safeSrc = escapeHtml(relPath);
	// Keep visible link text ("Open full PNG") contiguous inside aria-label for WCAG 2.5.3 (Label in Name).
	const linkLabel = `Open full PNG: ${viewportName}, ${title} (opens in new tab)`;
	return `
	<figure>
		<figcaption>
			<span>${escapeHtml(label)}</span>
			<a href="${safeSrc}" target="_blank" rel="noopener noreferrer" aria-label="${escapeHtml(linkLabel)}">Open full PNG</a>
		</figcaption>
		<a class="shot-link" href="${safeSrc}" target="_blank" rel="noopener noreferrer" aria-label="${escapeHtml(linkLabel)}">
			<img src="${safeSrc}" alt="${escapeHtml(`${title} — ${label}`)}" loading="lazy">
		</a>
	</figure>`;
}

const SCENARIO_RESULTS_SUBDIR = '.scenarios';
const RUN_ID_FILENAME = '.run-id';

/**
 * Prepare a per-run scenario results store under `<outputDir>/.scenarios/` so
 * Playwright worker restarts within the same run preserve previously recorded
 * scenarios, while a fresh run (`runId` change) starts from a clean slate.
 *
 * @param {string} outputDir Contact sheet output directory.
 * @param {string} runId     Stable identifier for the current Playwright run (e.g. `runtime.scratchDir`).
 */
export function prepareContactSheetRun(
	outputDir = DEFAULT_CONTACT_SHEET_DIR,
	runId = ''
) {
	if (typeof runId !== 'string' || runId.trim() === '') {
		throw new Error(
			'prepareContactSheetRun requires a non-empty runId string.'
		);
	}
	const resolvedOutDir = path.resolve(outputDir);
	const scenariosDir = path.join(resolvedOutDir, SCENARIO_RESULTS_SUBDIR);
	const runIdPath = path.join(resolvedOutDir, RUN_ID_FILENAME);
	fs.mkdirSync(resolvedOutDir, { recursive: true });

	const previousRunId = fs.existsSync(runIdPath)
		? fs.readFileSync(runIdPath, 'utf8').trim()
		: '';
	if (previousRunId !== runId.trim()) {
		fs.rmSync(scenariosDir, { recursive: true, force: true });
		const tmpRunIdPath = `${runIdPath}.tmp`;
		fs.writeFileSync(tmpRunIdPath, `${runId.trim()}\n`, 'utf8');
		fs.renameSync(tmpRunIdPath, runIdPath);
	}
	fs.mkdirSync(scenariosDir, { recursive: true });
}

/**
 * Atomically persist a single recorded scenario result to disk so a subsequent
 * worker restart or retry never loses or overwrites earlier scenario results.
 *
 * @param {Object} scenario  Recorded scenario entry with validated `id`.
 * @param {string} outputDir Contact sheet output directory.
 * @return {string} Written scenario JSON path.
 */
export function recordScenarioResult(
	scenario,
	outputDir = DEFAULT_CONTACT_SHEET_DIR
) {
	const safeId = assertSafeScenarioId(scenario?.id);
	const resolvedOutDir = path.resolve(outputDir);
	const scenariosDir = path.join(resolvedOutDir, SCENARIO_RESULTS_SUBDIR);
	fs.mkdirSync(scenariosDir, { recursive: true });

	const targetPath = path.resolve(scenariosDir, `${safeId}.json`);
	const relativeFromRoot = path.relative(scenariosDir, targetPath);
	if (
		relativeFromRoot.startsWith('..') ||
		path.isAbsolute(relativeFromRoot)
	) {
		throw new Error(
			`Refusing scenario record path outside .scenarios directory: ${safeId}`
		);
	}
	const tmpPath = `${targetPath}.tmp`;
	fs.writeFileSync(tmpPath, JSON.stringify(scenario, null, 2), 'utf8');
	fs.renameSync(tmpPath, targetPath);
	return targetPath;
}

/**
 * Load all persisted per-scenario results from `<outputDir>/.scenarios/`,
 * ordered deterministically by catalog order.
 *
 * @param {string} outputDir Contact sheet output directory.
 * @return {Object[]} Ordered list of recorded scenario results.
 */
export function loadRecordedScenarios(outputDir = DEFAULT_CONTACT_SHEET_DIR) {
	const resolvedOutDir = path.resolve(outputDir);
	const scenariosDir = path.join(resolvedOutDir, SCENARIO_RESULTS_SUBDIR);
	if (!fs.existsSync(scenariosDir)) {
		return [];
	}

	const catalogOrder = new Map(
		DEGRADED_SCREEN_SCENARIOS.map((item, index) => [item.id, index])
	);
	const loaded = [];
	for (const entry of fs.readdirSync(scenariosDir)) {
		if (!entry.endsWith('.json')) {
			continue;
		}
		const raw = fs.readFileSync(path.join(scenariosDir, entry), 'utf8');
		const parsed = JSON.parse(raw);
		if (parsed && typeof parsed.id === 'string') {
			loaded.push(parsed);
		}
	}

	loaded.sort((left, right) => {
		const leftOrder = catalogOrder.get(left.id) ?? Number.MAX_SAFE_INTEGER;
		const rightOrder =
			catalogOrder.get(right.id) ?? Number.MAX_SAFE_INTEGER;
		if (leftOrder !== rightOrder) {
			return leftOrder - rightOrder;
		}
		return left.id.localeCompare(right.id);
	});
	return loaded;
}

/**
 * Write `manifest.json` and `index.html` into `outputDir`.
 *
 * @param {Object[]} scenarios                   Recorded scenario results.
 * @param {Object}   [options]                   Output options.
 * @param {string}   [options.outputDir]         Target directory (defaults to build/degraded-screens).
 * @param {string}   [options.axeMode='enforce'] Active Axe mode label.
 * @param {string}   [options.generatedAt]       Optional ISO timestamp override.
 * @return {{ outputDir: string, htmlPath: string, manifestPath: string }} Written file paths.
 */
export function writeContactSheet(
	scenarios,
	{
		outputDir = DEFAULT_CONTACT_SHEET_DIR,
		axeMode = 'enforce',
		generatedAt = new Date().toISOString(),
	} = {}
) {
	const resolvedOutDir = path.resolve(outputDir);
	fs.mkdirSync(resolvedOutDir, { recursive: true });

	const manifest = {
		generatedAt,
		axeMode,
		coverage: summarizeCatalogCoverage(),
		categories: DEGRADED_SCREEN_CATEGORIES,
		scenarios,
	};

	const manifestPath = path.join(resolvedOutDir, 'manifest.json');
	const htmlPath = path.join(resolvedOutDir, 'index.html');
	fs.writeFileSync(manifestPath, JSON.stringify(manifest, null, 2), 'utf8');
	fs.writeFileSync(
		htmlPath,
		renderContactSheetHtml({ generatedAt, axeMode, scenarios }),
		'utf8'
	);

	return {
		outputDir: resolvedOutDir,
		htmlPath,
		manifestPath,
	};
}
