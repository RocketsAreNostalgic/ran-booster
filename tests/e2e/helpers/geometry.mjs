/**
 * Viewport geometry, heading hierarchy, and computed UI shell parity helpers
 * for Playwright E2E journeys and degraded-screens suites.
 *
 * Inspects rendered bounding boxes, heading-level monotonicity, overflow,
 * compact disclosure parity, page-shell header spacing, scrollable table
 * landmarks, and WCAG 2.5.8 target sizes across desktop (1280x800) and
 * mobile (390x844) viewports in both JS-enhanced and no-JS modes.
 */

import { expect } from '@playwright/test';

export const VIEWPORTS = {
	desktop: { width: 1280, height: 800 },
	mobile: { width: 390, height: 844 },
};

/**
 * Assert that the rendered document and WordPress body content do not produce
 * horizontal page overflow at the active viewport width.
 *
 * @param {import('@playwright/test').Page} page    Active Playwright page.
 * @param {string}                          context Label for failure diagnostics.
 * @return {Promise<{ viewportWidth: number, docScrollWidth: number, bodyScrollWidth: number }>} Measured viewport and content widths.
 */
export async function assertNoHorizontalOverflow(page, context) {
	const metrics = await page.evaluate(() => {
		const bodyContent = document.getElementById('wpbody-content');
		return {
			viewportWidth: window.innerWidth,
			docScrollWidth: document.documentElement.scrollWidth,
			bodyClientWidth: bodyContent ? bodyContent.clientWidth : 0,
			bodyScrollWidth: bodyContent ? bodyContent.scrollWidth : 0,
		};
	});

	expect(
		metrics.docScrollWidth,
		`${context}: document overflows horizontally (${metrics.docScrollWidth}px > ${metrics.viewportWidth}px).`
	).toBeLessThanOrEqual(metrics.viewportWidth + 1);

	if (metrics.bodyClientWidth > 0) {
		expect(
			metrics.bodyScrollWidth,
			`${context}: #wpbody-content overflows horizontally (${metrics.bodyScrollWidth}px > ${metrics.bodyClientWidth}px).`
		).toBeLessThanOrEqual(metrics.bodyClientWidth + 1);
	}

	return metrics;
}

/**
 * Assert that two visible elements do not visually overlap in both axes.
 *
 * @param {import('@playwright/test').Locator} first  First rendered element.
 * @param {import('@playwright/test').Locator} second Second rendered element.
 * @param {string}                             label  Human-readable pair description.
 * @return {Promise<void>} Resolves when the pair does not overlap.
 */
export async function assertNoElementOverlap(first, second, label) {
	const boxA = await first.boundingBox();
	const boxB = await second.boundingBox();

	expect(boxA, `${label}: first element has no rendered box.`).not.toBeNull();
	expect(
		boxB,
		`${label}: second element has no rendered box.`
	).not.toBeNull();

	const overlapX =
		Math.min(boxA.x + boxA.width, boxB.x + boxB.width) -
		Math.max(boxA.x, boxB.x);
	const overlapY =
		Math.min(boxA.y + boxA.height, boxB.y + boxB.height) -
		Math.max(boxA.y, boxB.y);
	const overlaps = overlapX > 1 && overlapY > 1;

	expect(
		overlaps,
		`${label}: elements overlap by ${Math.round(overlapX)}x${Math.round(overlapY)}px.`
	).toBe(false);
}

/**
 * Assert that a child element remains horizontally contained inside its
 * enclosing container without clipping.
 *
 * @param {import('@playwright/test').Locator} child     Child element locator.
 * @param {import('@playwright/test').Locator} container Enclosing container locator.
 * @param {string}                             label     Human-readable description.
 * @return {Promise<void>} Resolves when the child stays inside its container.
 */
export async function assertInsideContainer(child, container, label) {
	const childBox = await child.boundingBox();
	const containerBox = await container.boundingBox();

	expect(childBox, `${label}: child has no rendered box.`).not.toBeNull();
	expect(
		containerBox,
		`${label}: container has no rendered box.`
	).not.toBeNull();

	expect(
		childBox.x,
		`${label}: left edge (${childBox.x}) escapes container (${containerBox.x}).`
	).toBeGreaterThanOrEqual(containerBox.x - 1);
	expect(
		childBox.x + childBox.width,
		`${label}: right edge (${childBox.x + childBox.width}) escapes container (${containerBox.x + containerBox.width}).`
	).toBeLessThanOrEqual(containerBox.x + containerBox.width + 1);
}

/**
 * Assert that a visible <noscript> fallback containing textFragment renders
 * with non-zero bounding dimensions (Playwright's getByText skips <noscript>).
 *
 * @param {import('@playwright/test').Page} page         Active Playwright page.
 * @param {string}                          textFragment Expected substring inside a visible <noscript>.
 * @return {Promise<void>} Resolves when a matching <noscript> renders visibly.
 */
export async function assertNoscriptVisible(page, textFragment) {
	const found = await page.evaluate((fragment) => {
		const nodes = Array.from(document.querySelectorAll('noscript'));
		return nodes.some((node) => {
			if (!node.textContent || !node.textContent.includes(fragment)) {
				return false;
			}
			const target = node.firstElementChild || node;
			const rect = target.getBoundingClientRect();
			return rect.width > 0 && rect.height > 0;
		});
	}, textFragment);

	expect(
		found,
		`Expected a visible <noscript> block containing "${textFragment}".`
	).toBe(true);
}

/**
 * Assert an interactive target satisfies WCAG 2.2 AA SC 2.5.8 minimum target
 * size (24x24 CSS px).
 *
 * @param {import('@playwright/test').Locator} target     Interactive element.
 * @param {string}                             label      Human-readable control label.
 * @param {number}                             [minPx=24] Minimum CSS px in each dimension.
 * @return {Promise<void>} Resolves when the target meets minimum dimensions.
 */
export async function assertMinimumTargetSize(target, label, minPx = 24) {
	const box = await target.boundingBox();
	expect(box, `${label}: target has no rendered box.`).not.toBeNull();
	expect(
		box.width,
		`${label}: target width ${box.width}px is below ${minPx}px.`
	).toBeGreaterThanOrEqual(minPx);
	expect(
		box.height,
		`${label}: target height ${box.height}px is below ${minPx}px.`
	).toBeGreaterThanOrEqual(minPx);
}

const PARITY_SELECTORS = Object.freeze({
	dlg: '[role="dialog"],[role="alertdialog"]',
	h: ':is(h1,h2,h3,h4,h5,h6):not([role]),[role="heading"][aria-level]',
	tgt: 'button[role="switch"],.ran-booster-copy-value__button',
	host: '[data-ran-booster-ui-disclosure-density="compact"],[data-ran-booster-working-copy-switch]',
	trig: '.ran-booster-ui-disclosure__header>[role="button"],:scope>details>summary',
	h4: 'h4.ran-booster-ui-disclosure__header,:scope>details>summary>[role="heading"][aria-level="4"]',
	meta: '[data-ran-booster-badge],[data-ran-booster-ui-disclosure-meta]:not([hidden]):not(:empty)',
	notice: '[data-ran-booster-ui-notice],.ran-wp-ui-notice,.notice',
	peers: [
		'.ran-booster-identity-mark',
		'.ran-booster-identity-header__title-row',
		'.ran-booster-identity-header__meta',
	],
});

function evaluateHeadingHierarchy(S) {
	const gcs = window.getComputedStyle;
	const isVis = (el) => {
		if (el.closest('[hidden],[inert],[aria-hidden="true"]')) {
			return false;
		}
		const d = el.closest('details:not([open])');
		if (d && el.closest('summary')?.parentElement !== d) {
			return false;
		}
		const cs = gcs(el);
		return (
			cs.display !== 'none' &&
			cs.visibility !== 'hidden' &&
			el.getClientRects().length > 0
		);
	};
	const body = document.getElementById('wpbody-content');
	const dlgs = [...document.querySelectorAll(S.dlg)].filter(
		(d) => isVis(d) && d.getBoundingClientRect().height > 0
	);
	const roots = [
		...(body ? [[body, '#wpbody-content', true]] : []),
		...dlgs.map((d) => [d, d.getAttribute('role') || 'dialog', false]),
	];
	const skips = [];
	const outlines = roots.map(([node, name, isBody]) => {
		const headings = [];
		for (const el of node.querySelectorAll(S.h)) {
			if ((isBody && el.closest(S.dlg)) || !isVis(el)) {
				continue;
			}
			const isAria = el.getAttribute('role') === 'heading';
			const lvl = Number.parseInt(
				(isAria
					? el.getAttribute('aria-level')
					: el.tagName.slice(1)) || '',
				10
			);
			if (!(lvl >= 1 && lvl <= 6)) {
				continue;
			}
			const text = (el.textContent || '').replace(/\s+/g, ' ').trim();
			const prev = headings.at(-1);
			if (prev && lvl > prev.level + 1) {
				skips.push(`${name}: h${prev.level}->h${lvl} "${text}"`);
			}
			headings.push({ level: lvl, text });
		}
		return { root: name, headings };
	});
	return { outlines, violations: skips };
}

function evaluateShellParity(S) {
	const gcs = window.getComputedStyle;
	const q = (r, s) => r.querySelector(s);
	const qa = (r, s) => [...r.querySelectorAll(s)];
	const attr = (el, k) => el.getAttribute(k) || '';
	const rect = (el) => el.getBoundingClientRect();
	const vis = (el) => {
		if (!el || el.closest('[hidden],[inert]')) {
			return false;
		}
		const cs = gcs(el);
		const r = rect(el);
		return (
			cs.display !== 'none' &&
			cs.visibility !== 'hidden' &&
			r.width > 0 &&
			r.height > 0
		);
	};
	const hit = (a, b) =>
		Math.min(a.right, b.right) - Math.max(a.left, b.left) > 1 &&
		Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top) > 1;
	const issues = [];
	const seen = new Set();
	for (const el of qa(document, '[id]')) {
		if (el.id && seen.has(el.id)) {
			issues.push(`duplicate id: ${el.id}`);
		}
		if (el.id) {
			seen.add(el.id);
		}
	}

	const roots = [
		document.getElementById('wpbody-content'),
		...qa(document, S.dlg),
	].filter(Boolean);
	for (const root of roots) {
		for (const el of qa(root, '[aria-labelledby]')) {
			for (const id of attr(el, 'aria-labelledby').trim().split(/\s+/)) {
				if (id && !document.getElementById(id)) {
					issues.push(`dangling aria-labelledby: ${id}`);
				}
			}
		}
		for (const el of qa(root, S.tgt).filter(vis)) {
			const r = rect(el);
			const b =
				attr(el, 'role') === 'switch' ? gcs(el, '::before') : null;
			const ok = b?.content && b.content !== 'none';
			const w = Math.max(r.width, ok ? parseFloat(b.width) || 0 : 0);
			const h = Math.max(r.height, ok ? parseFloat(b.height) || 0 : 0);
			if (w < 23.9 || h < 23.9) {
				issues.push(`target<24px (${Math.round(w)}x${Math.round(h)})`);
			}
		}
	}

	const compactDisclosures = [];
	const src = q(document, '.ran-booster-update-source-card');
	for (const host of vis(src) ? qa(src, S.host) : []) {
		const wc = attr(host, 'data-ran-booster-working-copy-switch');
		const trig = q(
			host,
			wc ? 'button[data-ran-booster-working-copy="1"]' : S.trig
		);
		if (!vis(trig)) {
			continue;
		}
		const kind = wc
			? `working-copy-${wc}`
			: attr(host, 'data-ran-booster-ui-disclosure');
		const isSwitchCallout =
			!wc &&
			(kind === 'package-switch-to-releases' ||
				kind === 'package-switch-to-branch') &&
			attr(host, 'data-ran-booster-disclosure-disabled') !== 'true';
		const cs = gcs(
			q(trig, '[data-ran-booster-ui-disclosure-heading]') ?? trig
		);
		compactDisclosures.push({
			kind,
			hasH4: Boolean(wc ? trig.closest('h4') : q(host, S.h4)),
			fontSize: cs.fontSize,
			fontWeight: cs.fontWeight,
			height: Math.round(rect(trig).height),
			hasMeta: !wc && Boolean(q(trig, S.meta)),
			isSwitchCallout,
			backgroundColor: gcs(trig).backgroundColor,
		});
	}

	for (const shell of qa(document, '.ran-booster-page-shell').filter(vis)) {
		const hdr = q(shell, ':scope>header.ran-booster-identity-header');
		if (!vis(hdr)) {
			if (!shell.classList.contains('ran-booster-onboarding--setup')) {
				issues.push('page-shell missing visible identity-header');
			}
			continue;
		}
		const kids = [...shell.children];
		if (kids.find(vis) !== hdr) {
			issues.push('identity-header not first visible child');
		}
		const hR = rect(hdr);
		const nodes = qa(shell, '*');
		const hIdx = nodes.indexOf(hdr);
		for (const n of qa(shell, S.notice).filter(vis)) {
			if (nodes.indexOf(n) <= hIdx || rect(n).top < hR.bottom - 1) {
				issues.push('shell notice precedes identity-header');
			}
		}
		const next = kids.slice(kids.indexOf(hdr) + 1).find(vis);
		if (next) {
			const mb = Math.round(parseFloat(gcs(hdr).marginBottom) || 0);
			const gap = Math.round(rect(next).top - hR.bottom);
			if (Math.abs(mb - 24) > 1 || Math.abs(gap - mb) > 1) {
				issues.push(`header gap drift (mb=${mb}, gap=${gap})`);
			}
		}
		const cta = q(hdr, ':scope>.ran-booster-identity-header__actions');
		if (vis(cta)) {
			const aR = rect(cta);
			for (const s of S.peers) {
				const peer = q(hdr, `:scope>${s}`);
				if (vis(peer) && hit(aR, rect(peer))) {
					issues.push(`CTA overlaps ${s}`);
				}
			}
		}
	}

	for (const w of qa(document, '.ran-booster-data-table-wrap').filter(vis)) {
		if (
			w.scrollWidth > w.clientWidth &&
			(attr(w, 'role') !== 'region' ||
				w.tabIndex < 0 ||
				!attr(w, 'aria-label').trim())
		) {
			issues.push('scrollable table wrap missing landmark attrs');
		}
	}
	return {
		issues,
		compactDisclosures,
		forcedColors: window.matchMedia('(forced-colors: active)').matches,
	};
}

/**
 * Assert WCAG/axe-core monotonic +1 heading order (`curr <= prev + 1`) across
 * visible native headings and `[role="heading"][aria-level]` inside
 * `#wpbody-content` and open `[role="dialog"]` / `[role="alertdialog"]`.
 *
 * @param {import('@playwright/test').Page} page    Active Playwright page.
 * @param {string}                          context Label for failure diagnostics.
 * @return {Promise<Array<{ root: string, headings: Array<{ level: number, text: string }> }>>} Per-root outlines.
 */
export async function assertHeadingHierarchy(page, context) {
	const { outlines, violations } = await page.evaluate(
		evaluateHeadingHierarchy,
		PARITY_SELECTORS
	);
	expect(violations, `${context}: heading-level skips`).toEqual([]);
	return outlines;
}

/**
 * Assert computed UI shell parity: Update source compact disclosures (relative
 * font-size, font-weight, aligned heights), zero dangling aria-labelledby or
 * duplicate IDs, .ran-booster-page-shell header order/24px gap/CTA non-overlap,
 * scrollable data-table landmarks, and WCAG 2.5.8 >= 24px switch/copy targets.
 *
 * @param {import('@playwright/test').Page} page    Active Playwright page.
 * @param {string}                          context Label for failure diagnostics.
 * @return {Promise<Object>} Measured parity report.
 */
export async function assertShellComputedParity(page, context) {
	const report = await page.evaluate(evaluateShellParity, PARITY_SELECTORS);
	expect(report.issues, `${context}: shell parity`).toEqual([]);
	const ds = report.compactDisclosures;
	const spread = (xs) => Math.max(...xs) - Math.min(...xs);
	if (ds.length > 1) {
		expect(new Set(ds.map((s) => s.fontSize)).size, context).toBe(1);
	}
	const routine = ds.filter((s) => !s.isSwitchCallout);
	const callouts = ds.filter((s) => s.isSwitchCallout);
	if (routine.length > 1) {
		expect(new Set(routine.map((s) => s.fontWeight)).size, context).toBe(1);
		for (const g of [
			routine.filter((s) => !s.hasMeta),
			routine.filter((s) => s.hasMeta),
		]) {
			if (g.length > 1) {
				expect(
					spread(g.map((s) => s.height)),
					context
				).toBeLessThanOrEqual(2);
			}
		}
		expect(
			spread(routine.map((s) => s.height)),
			context
		).toBeLessThanOrEqual(6);
	}
	for (const callout of callouts) {
		expect(callout.fontWeight, `${context}: ${callout.kind}`).toBe('600');
		if (!report.forcedColors) {
			expect(callout.backgroundColor, `${context}: ${callout.kind}`).toBe(
				'rgb(240, 240, 241)'
			);
		}
		if (routine.length > 0) {
			expect(
				callout.height,
				`${context}: ${callout.kind} taller than compact`
			).toBeGreaterThan(Math.min(...routine.map((s) => s.height)));
		}
	}
	return report;
}
