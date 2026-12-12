/**
 * Viewport geometry and layout usability helpers for Playwright E2E journeys.
 *
 * Inspects rendered bounding boxes and overflow invariants across desktop
 * (1280x800) and mobile (390x844) viewports without coupling tests to private
 * CSS class names or exact pixel gaps.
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
