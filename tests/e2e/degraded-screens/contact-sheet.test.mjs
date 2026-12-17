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
	getScenarioDefinition,
	PHASE1_SCENARIOS,
	summarizeCatalogCoverage,
} from './catalog.mjs';
import {
	assertSafeScenarioId,
	escapeHtml,
	renderContactSheetHtml,
	resolveScreenshotPath,
	writeContactSheet,
} from './contact-sheet.mjs';

test('catalog defines all 9 categories and valid unique Phase 1 scenarios', () => {
	assert.equal(DEGRADED_SCREEN_CATEGORIES.length, 9);
	assert.deepEqual(
		DEGRADED_SCREEN_CATEGORIES.map((category) => category.id),
		[1, 2, 3, 4, 5, 6, 7, 8, 9]
	);

	const coverage = summarizeCatalogCoverage();
	assert.deepEqual(coverage.coveredCategories, [2, 4, 9]);
	assert.deepEqual(coverage.plannedCategories, [1, 3, 5, 6, 7, 8]);
	assert.equal(coverage.totalScenarios, PHASE1_SCENARIOS.length);

	const seenIds = new Set();
	for (const scenario of PHASE1_SCENARIOS) {
		assert.equal(
			seenIds.has(scenario.id),
			false,
			`Duplicate ID: ${scenario.id}`
		);
		seenIds.add(scenario.id);
		assert.equal(assertSafeScenarioId(scenario.id), scenario.id);
		assert.equal(getScenarioDefinition(scenario.id).id, scenario.id);
		assert.equal(
			coverage.coveredCategories.includes(scenario.categoryId),
			true,
			`Scenario ${scenario.id} must belong to a Phase 1 covered category`
		);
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

test('writeContactSheet escapes untrusted content and renders desktop + mobile captures', () => {
	const tmpDir = fs.mkdtempSync(
		path.join(os.tmpdir(), 'ran-degraded-contact-sheet-')
	);
	try {
		assert.equal(
			escapeHtml(`<script>"a"&'b'</script>`),
			'&lt;script&gt;&quot;a&quot;&amp;&#39;b&#39;&lt;/script&gt;'
		);

		const sampleScenario = {
			...PHASE1_SCENARIOS[0],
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
		assert.match(html, /Phase 2 \(planned\)/);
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
	} finally {
		fs.rmSync(tmpDir, { recursive: true, force: true });
	}
});
