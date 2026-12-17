/**
 * Deterministic unit tests for the degraded-screens catalog and HTML contact
 * sheet generator (run automatically via `pnpm test:e2e:unit`).
 */

import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';
import {
	DEGRADED_SCREEN_CATEGORIES,
	DEGRADED_SCREEN_SCENARIOS,
	getScenarioDefinition,
	summarizeCatalogCoverage,
} from './catalog.mjs';
import {
	assertSafeScenarioId,
	escapeHtml,
	loadRecordedScenarios,
	prepareContactSheetRun,
	recordScenarioResult,
	renderContactSheetHtml,
	resolveScreenshotPath,
	writeContactSheet,
} from './contact-sheet.mjs';

test('catalog defines all 9 active categories and valid unique scenarios', () => {
	assert.equal(DEGRADED_SCREEN_CATEGORIES.length, 9);
	assert.deepEqual(
		DEGRADED_SCREEN_CATEGORIES.map((category) => category.id),
		[1, 2, 3, 4, 5, 6, 7, 8, 9]
	);

	const coverage = summarizeCatalogCoverage();
	assert.deepEqual(coverage.plannedCategories, []);
	assert.equal(
		coverage.coveredCategories.length + coverage.partialCategories.length,
		9
	);
	assert.equal(coverage.totalScenarios, DEGRADED_SCREEN_SCENARIOS.length);

	for (const category of DEGRADED_SCREEN_CATEGORIES) {
		if (category.status === 'partial') {
			assert.ok(
				Array.isArray(category.remaining) &&
					category.remaining.length > 0,
				`Partial category ${category.id} must list remaining uncovered states`
			);
		} else if (category.status === 'covered') {
			assert.ok(
				!category.remaining || category.remaining.length === 0,
				`Covered category ${category.id} must not list remaining uncovered states`
			);
		}
		const categoryScenarios = DEGRADED_SCREEN_SCENARIOS.filter(
			(item) => item.categoryId === category.id
		);
		assert.ok(
			categoryScenarios.length > 0,
			`Category ${category.id} must have at least one executable scenario`
		);
	}

	const seenIds = new Set();
	for (const scenario of DEGRADED_SCREEN_SCENARIOS) {
		assert.equal(
			seenIds.has(scenario.id),
			false,
			`Duplicate ID: ${scenario.id}`
		);
		seenIds.add(scenario.id);
		assert.equal(assertSafeScenarioId(scenario.id), scenario.id);
		assert.equal(getScenarioDefinition(scenario.id).id, scenario.id);
		assert.ok(scenario.expectedSignals.length > 0);
	}
});

test('resolveScreenshotPath rejects path traversal and invalid viewports', () => {
	const outDir = path.join(os.tmpdir(), 'ran-degraded-test-paths');
	const desktop = resolveScreenshotPath(
		outDir,
		'cat2-storage-key-without-path',
		'desktop'
	);
	assert.equal(
		desktop.relativePath,
		'screenshots/cat2-storage-key-without-path-desktop.png'
	);
	assert.throws(() => resolveScreenshotPath(outDir, '../escape', 'desktop'));
	assert.throws(() => resolveScreenshotPath(outDir, 'cat2-valid', 'tablet'));
});

test('writeContactSheet escapes untrusted content, satisfies WCAG 2.5.3 Label in Name, and renders captures', () => {
	const tmpDir = fs.mkdtempSync(
		path.join(os.tmpdir(), 'ran-degraded-contact-sheet-')
	);
	try {
		assert.equal(
			escapeHtml(`<script>"a"&'b'</script>`),
			'&lt;script&gt;&quot;a&quot;&amp;&#39;b&#39;&lt;/script&gt;'
		);

		const sampleScenario = {
			...getScenarioDefinition('cat2-storage-key-without-path'),
			title: 'Storage <reset> & "recovery"',
			consoleErrors: 0,
			pageErrors: 0,
			phpClean: true,
			desktop: {
				viewport: '1280x800',
				axeViolations: 0,
				screenshot:
					'screenshots/cat2-storage-key-without-path-desktop.png',
			},
			mobile: {
				viewport: '390x844',
				axeViolations: 0,
				screenshot:
					'screenshots/cat2-storage-key-without-path-mobile.png',
			},
		};

		const result = writeContactSheet([sampleScenario], {
			outputDir: tmpDir,
			axeMode: 'enforce',
			generatedAt: '2026-12-17T00:00:00.000Z',
		});

		const html = fs.readFileSync(result.htmlPath, 'utf8');
		const manifest = JSON.parse(
			fs.readFileSync(result.manifestPath, 'utf8')
		);

		assert.match(html, /Storage &lt;reset&gt; &amp; &quot;recovery&quot;/);
		assert.doesNotMatch(html, /Storage <reset>/);
		assert.match(
			html,
			/screenshots\/cat2-storage-key-without-path-desktop\.png/
		);
		assert.match(
			html,
			/screenshots\/cat2-storage-key-without-path-mobile\.png/
		);
		// WCAG 2.5.3 (Label in Name): visible text "Open full PNG" must appear contiguously inside aria-label.
		assert.match(
			html,
			/aria-label="Open full PNG: desktop, Storage &lt;reset&gt; &amp; &quot;recovery&quot; \(opens in new tab\)">Open full PNG<\/a>/
		);
		assert.match(
			html,
			/aria-label="Open full PNG: mobile, Storage &lt;reset&gt; &amp; &quot;recovery&quot; \(opens in new tab\)">Open full PNG<\/a>/
		);
		assert.match(html, /1 scenario captured · partial/);
		assert.match(html, /Remaining uncovered states/);
		assert.match(html, /PHP &lt; 8\.3 bootstrap guard notice/);
		assert.doesNotMatch(html, /figure\s*\{[^}]*overflow:\s*hidden/);
		assert.equal(manifest.scenarios.length, 1);
		assert.equal(manifest.axeMode, 'enforce');
		assert.equal(
			renderContactSheetHtml({
				generatedAt: '2026-12-17T00:00:00.000Z',
				axeMode: 'enforce',
				scenarios: [sampleScenario],
			}),
			html
		);

		const defectHtml = renderContactSheetHtml({
			generatedAt: '2026-12-17T00:00:00.000Z',
			axeMode: 'enforce',
			scenarios: [
				{
					...sampleScenario,
					filteredExpectedHttpErrors: 2,
					knownDefect: 'Pre-existing +10px mobile overflow',
					mobile: { ...sampleScenario.mobile, overflowPx: 10 },
				},
			],
		});
		assert.match(
			defectHtml,
			/<li><strong>Viewport overflows:<\/strong> 1<\/li>/
		);
		assert.match(
			defectHtml,
			/Console \/ page errors:<\/strong> 0 \(2 expected HTTP 4xx filtered\)/
		);
		assert.match(
			defectHtml,
			/Browser errors: 0 \(2 expected HTTP 4xx filtered\)/
		);
		assert.match(
			defectHtml,
			/Mobile 390x844 overflow: \+10px \(pre-existing defect\)/
		);
		assert.match(defectHtml, /Pre-existing \+10px mobile overflow/);
	} finally {
		fs.rmSync(tmpDir, { recursive: true, force: true });
	}
});

test('per-scenario persistence preserves results across same-run worker restarts and resets on new run', () => {
	const tmpDir = fs.mkdtempSync(
		path.join(os.tmpdir(), 'ran-degraded-persistence-')
	);
	try {
		const first = {
			...getScenarioDefinition('cat2-storage-key-without-path'),
			consoleErrors: 0,
			pageErrors: 0,
			phpClean: true,
		};
		const second = {
			...getScenarioDefinition(
				'cat1-provider-clashes-and-troubleshooting'
			),
			consoleErrors: 0,
			pageErrors: 0,
			phpClean: true,
		};

		// Worker 1 starts run A and records first scenario.
		prepareContactSheetRun(tmpDir, 'run-alpha');
		recordScenarioResult(first, tmpDir);
		assert.deepEqual(
			loadRecordedScenarios(tmpDir).map((item) => item.id),
			[first.id]
		);

		// Worker 2 restarts within the same run A and records second scenario (must not overwrite first!).
		prepareContactSheetRun(tmpDir, 'run-alpha');
		recordScenarioResult(second, tmpDir);
		// Must return in canonical catalog order (cat1 before cat2).
		assert.deepEqual(
			loadRecordedScenarios(tmpDir).map((item) => item.id),
			[second.id, first.id]
		);

		// Fresh run B starts and clears stale run A scenario records.
		prepareContactSheetRun(tmpDir, 'run-beta');
		assert.deepEqual(loadRecordedScenarios(tmpDir), []);
	} finally {
		fs.rmSync(tmpDir, { recursive: true, force: true });
	}
});
