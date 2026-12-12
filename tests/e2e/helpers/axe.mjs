/**
 * Scoped @axe-core/playwright accessibility scanner for RAN Booster admin UI.
 *
 * Scans only Booster's owned surface (#wpbody-content plus any portaled dialog
 * or alertdialog) against WCAG 2.0/2.1/2.2 A + AA tags. Supports two modes via
 * RAN_E2E_AXE_MODE:
 * - report (Wave 0 default): writes structured dry-run JSON without blocking.
 * - enforce: writes the same JSON report and fails on critical/serious issues.
 */

import AxeBuilder from '@axe-core/playwright';
import fs from 'node:fs';
import path from 'node:path';
import { readRuntimeState } from './wp-env.mjs';

const AXE_INCLUDE_SELECTOR =
	'#wpbody-content, [role="dialog"], [role="alertdialog"]';
const AXE_TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];
const BLOCKING_IMPACTS = new Set(['critical', 'serious']);

/**
 * Resolve the configured Axe gate mode.
 *
 * @return {'report' | 'enforce'} Active Axe enforcement mode.
 */
export function getAxeMode() {
	return process.env.RAN_E2E_AXE_MODE === 'enforce' ? 'enforce' : 'report';
}

/**
 * Run a scoped Axe accessibility scan on the current page state and record the
 * structured summary in <artifactsDir>/axe-report.json.
 *
 * @param {import('@playwright/test').Page} page            Active Playwright page.
 * @param {Object}                          context         Scan metadata.
 * @param {string}                          context.journey Journey identifier (e.g. 'J01').
 * @param {string}                          context.state   Human-readable UI state label.
 * @param {string}                          [context.media] Media emulation description.
 * @return {Promise<Object>} Recorded scan summary entry.
 */
export async function scanBoosterAccessibility(
	page,
	{ journey, state, media = 'default' }
) {
	const results = await new AxeBuilder({ page })
		.include(AXE_INCLUDE_SELECTOR)
		.withTags(AXE_TAGS)
		.analyze();

	const violations = results.violations.map((violation) => ({
		id: violation.id,
		impact: violation.impact || 'unknown',
		help: violation.help,
		helpUrl: violation.helpUrl,
		nodeCount: violation.nodes.length,
		targets: violation.nodes.slice(0, 5).map((node) => node.target),
	}));

	const entry = {
		journey,
		state,
		media,
		url: sanitizeUrl(page.url()),
		viewport: page.viewportSize(),
		timestamp: new Date().toISOString(),
		mode: getAxeMode(),
		violationCount: violations.length,
		blockingCount: violations.filter((item) =>
			BLOCKING_IMPACTS.has(item.impact)
		).length,
		violations,
	};

	appendAxeReport(entry);

	if (entry.mode === 'enforce' && entry.blockingCount > 0) {
		const summary = violations
			.filter((item) => BLOCKING_IMPACTS.has(item.impact))
			.map(
				(item) =>
					`[${item.impact}] ${item.id}: ${item.help} (${item.nodeCount} node(s))`
			)
			.join('\n');
		throw new Error(
			`Blocking Axe accessibility violations in ${journey} (${state}, ${media}):\n${summary}`
		);
	}

	return entry;
}

function appendAxeReport(entry) {
	const runtime = readRuntimeState();
	const reportPath = path.join(runtime.artifactsDir, 'axe-report.json');
	fs.mkdirSync(path.dirname(reportPath), { recursive: true });
	let report = { mode: entry.mode, scans: [] };
	if (fs.existsSync(reportPath)) {
		try {
			report = JSON.parse(fs.readFileSync(reportPath, 'utf8'));
		} catch {
			report = { mode: entry.mode, scans: [] };
		}
	}
	report.mode = entry.mode;
	report.scans.push(entry);
	fs.writeFileSync(reportPath, JSON.stringify(report, null, 2), 'utf8');
}

function sanitizeUrl(rawUrl) {
	try {
		const parsed = new URL(rawUrl);
		const paramNames = Array.from(
			new Set(parsed.searchParams.keys())
		).sort();
		return paramNames.length > 0
			? `${parsed.pathname}?${paramNames.join('&')}`
			: parsed.pathname;
	} catch {
		return rawUrl.split(/[?#]/, 1)[0];
	}
}
